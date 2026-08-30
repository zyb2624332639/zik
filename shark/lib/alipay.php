<?php
/**
 * 支付宝网页支付工具类（轻量版，无需Composer）
 * 支持：电脑网站支付(alipay.trade.page.pay)、交易查询、异步通知验签
 */
class AlipayTool
{
    private $appId;
    private $gatewayUrl;
    private $privateKey;       // 商户应用私钥（PEM格式）
    private $alipayPublicKey;  // 支付宝公钥（PEM格式）
    private $charset = 'UTF-8';
    private $signType = 'RSA2';

    /**
     * 构造函数
     * @param string $appId 应用ID
     * @param string $privateKey 商户私钥（PEM格式字符串或文件路径）
     * @param string $alipayPublicKey 支付宝公钥（PEM格式字符串或文件路径）
     * @param bool $sandbox 是否使用沙箱环境
     */
    public function __construct($appId, $privateKey, $alipayPublicKey, $sandbox = false)
    {
        $this->appId = $appId;
        $this->gatewayUrl = $sandbox
            ? 'https://openapi-sandbox.dl.alipaydev.com/gateway.do'
            : 'https://openapi.alipay.com/gateway.do';
        $this->privateKey = $this->formatKey($privateKey, 'PRIVATE KEY');
        $this->alipayPublicKey = $this->formatKey($alipayPublicKey, 'PUBLIC KEY');
    }

    /**
     * 格式化密钥为PEM格式
     * 自动识别PKCS1和PKCS8格式的私钥
     */
    private function formatKey($key, $type)
    {
        // 如果是文件路径
        if (strpos($key, '-----') === false && file_exists($key)) {
            $key = file_get_contents($key);
        }
        // 如果已经是PEM格式
        if (strpos($key, '-----BEGIN') !== false) {
            return $key;
        }
        // 去除空白
        $key = trim($key);

        if ($type === 'PRIVATE KEY') {
            // PKCS8格式私钥以 MIIEv 开头，必须用 PRIVATE KEY（不能用RSA PRIVATE KEY）
            // PKCS1格式私钥以 MIIEpA 或 MIICXA 等开头，用 RSA PRIVATE KEY
            if (strpos($key, 'MIIEv') === 0 || strpos($key, 'MIIEvg') === 0) {
                // PKCS8 格式
                return "-----BEGIN PRIVATE KEY-----\n"
                    . chunk_split($key, 64, "\n")
                    . "-----END PRIVATE KEY-----";
            }
            // 默认尝试PKCS1
            return "-----BEGIN RSA PRIVATE KEY-----\n"
                . chunk_split($key, 64, "\n")
                . "-----END RSA PRIVATE KEY-----";
        }
        // RSA公钥
        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split($key, 64, "\n")
            . "-----END PUBLIC KEY-----";
    }

    /**
     * 生成签名
     */
    private function generateSign($params)
    {
        ksort($params);
        $signStr = '';
        $i = 0;
        foreach ($params as $k => $v) {
            if ($v === '' || $v === null || $k === 'sign') continue;
            if ($i++) $signStr .= '&';
            $signStr .= $k . '=' . $v;
        }
        openssl_sign($signStr, $sign, $this->privateKey, OPENSSL_ALGO_SHA256);
        return base64_encode($sign);
    }

    /**
     * 验证签名
     */
    public function verifySign($params)
    {
        if (empty($params['sign'])) return false;
        $sign = $params['sign'];
        $signType = $params['sign_type'] ?? $this->signType;

        ksort($params);
        $signStr = '';
        $i = 0;
        foreach ($params as $k => $v) {
            // 【v10.5修复】验签时必须排除 sign 和 sign_type，支付宝生成通知签名时排除了这两个参数
            if ($v === '' || $v === null || $k === 'sign' || $k === 'sign_type') continue;
            if ($i++) $signStr .= '&';
            $signStr .= $k . '=' . $v;
        }

        $publicKey = $this->alipayPublicKey;
        if ($signType === 'RSA2') {
            $result = openssl_verify($signStr, base64_decode($sign), $publicKey, OPENSSL_ALGO_SHA256);
        } else {
            $result = openssl_verify($signStr, base64_decode($sign), $publicKey, OPENSSL_ALGO_SHA1);
        }
        return $result === 1;
    }

    /**
     * 构建电脑网站支付表单HTML（alipay.trade.page.pay）
     * 直接输出此HTML到页面即可自动跳转到支付宝
     *
     * @param string $outTradeNo 商户订单号
     * @param string $totalAmount 订单金额（元，精确到分）
     * @param string $subject 订单标题
     * @param string $returnUrl 支付完成后同步跳转地址
     * @param string $notifyUrl 异步通知地址
     * @param array $extra 可选参数（body, timeout_express等）
     * @return string 自动提交的表单HTML
     */
    public function pagePay($outTradeNo, $totalAmount, $subject, $returnUrl, $notifyUrl, $extra = [])
    {
        $bizContent = array_merge([
            'out_trade_no' => $outTradeNo,
            'total_amount' => number_format(floatval($totalAmount), 2, '.', ''),
            'subject' => $subject,
            'product_code' => 'FAST_INSTANT_TRADE_PAY',
            'qr_pay_mode' => '2', // 模式2：扫码+登录支付都支持
        ], $extra);

        $params = [
            'app_id' => $this->appId,
            'method' => 'alipay.trade.page.pay',
            'charset' => $this->charset,
            'sign_type' => $this->signType,
            'timestamp' => date('Y-m-d H:i:s'),
            'version' => '1.0',
            'notify_url' => $notifyUrl,
            'return_url' => $returnUrl,
            'biz_content' => json_encode($bizContent, JSON_UNESCAPED_UNICODE),
        ];

        $params['sign'] = $this->generateSign($params);

        // 生成自动提交表单（多重保险：meta跳转 + onload + 定时器 + 手动按钮）
        $html = '<!DOCTYPE html><html><head><meta charset="utf-8">';
        $html .= '<meta name="viewport" content="width=device-width,initial-scale=1">';
        $html .= '<title>正在跳转到支付宝...</title>';
        $html .= '<meta http-equiv="Cache-Control" content="no-cache,no-store">';
        $html .= '</head><body>';
        $html .= '<div style="text-align:center;padding:60px 20px;font-family:-apple-system,BlinkMacSystemFont,\'PingFang SC\',sans-serif;">';
        $html .= '<div style="font-size:56px;margin-bottom:20px;">⏳</div>';
        $html .= '<div style="font-size:20px;color:#333;font-weight:600;">正在跳转到支付宝收银台</div>';
        $html .= '<div style="font-size:14px;color:#999;margin-top:10px;">请稍候，如果没有自动跳转请点击下方按钮</div>';
        $html .= '</div>';
        $html .= '<form id="alipay_submit" name="alipay_submit" action="' . htmlspecialchars($this->gatewayUrl) . '" method="POST">';
        foreach ($params as $k => $v) {
            $html .= '<input type="hidden" name="' . htmlspecialchars($k) . '" value="' . htmlspecialchars($v) . '">';
        }
        $html .= '<div style="text-align:center;margin-top:10px;">';
        $html .= '<button type="submit" style="padding:14px 50px;background:#1677ff;color:#fff;border:none;border-radius:10px;font-size:18px;cursor:pointer;font-weight:600;box-shadow:0 4px 15px rgba(22,119,255,.4);">立即前往支付宝支付</button>';
        $html .= '</div>';
        $html .= '</form>';
        $html .= '<script>
        (function(){
            var form=document.getElementById("alipay_submit");
            var submitted=false;
            function doSubmit(){
                if(submitted)return;
                submitted=true;
                form.submit();
            }
            if(document.readyState==="loading"){
                document.addEventListener("DOMContentLoaded",doSubmit);
            }else{
                doSubmit();
            }
            window.onload=doSubmit;
            setTimeout(doSubmit,300);
            setTimeout(doSubmit,1000);
        })();
        </script>';
        $html .= '</body></html>';

        return $html;
    }

    /**
     * 生成电脑网站支付的跳转 URL（用于生成二维码扫码支付）
     * 与 pagePay 参数一致，但返回完整 GET URL 而非 HTML 表单
     */
    public function pagePayUrl($outTradeNo, $totalAmount, $subject, $returnUrl, $notifyUrl, $extra = [])
    {
        $bizContent = array_merge([
            'out_trade_no' => $outTradeNo,
            'total_amount' => number_format(floatval($totalAmount), 2, '.', ''),
            'subject' => $subject,
            'product_code' => 'FAST_INSTANT_TRADE_PAY',
            'qr_pay_mode' => '2',
        ], $extra);
        $params = [
            'app_id' => $this->appId,
            'method' => 'alipay.trade.page.pay',
            'charset' => $this->charset,
            'sign_type' => $this->signType,
            'timestamp' => date('Y-m-d H:i:s'),
            'version' => '1.0',
            'notify_url' => $notifyUrl,
            'return_url' => $returnUrl,
            'biz_content' => json_encode($bizContent, JSON_UNESCAPED_UNICODE),
        ];
        $params['sign'] = $this->generateSign($params);
        return $this->gatewayUrl . '?' . http_build_query($params);
    }

    /**
     * 查询交易状态（alipay.trade.query）
     * @param string $outTradeNo 商户订单号
     * @param string $tradeNo 支付宝交易号（可选）
     * @return array|false 返回交易信息数组，失败返回false
     */
    public function tradeQuery($outTradeNo, $tradeNo = '')
    {
        $bizContent = ['out_trade_no' => $outTradeNo];
        if ($tradeNo) $bizContent['trade_no'] = $tradeNo;

        $params = [
            'app_id' => $this->appId,
            'method' => 'alipay.trade.query',
            'charset' => $this->charset,
            'sign_type' => $this->signType,
            'timestamp' => date('Y-m-d H:i:s'),
            'version' => '1.0',
            'biz_content' => json_encode($bizContent, JSON_UNESCAPED_UNICODE),
        ];

        $params['sign'] = $this->generateSign($params);

        $url = $this->gatewayUrl . '?' . http_build_query($params);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $result = curl_exec($ch);
        curl_close($ch);

        if (!$result) return false;
        $data = json_decode($result, true);
        if (!$data) return false;

        $key = 'alipay_trade_query_response';
        if (isset($data[$key]) && $data[$key]['code'] === '10000') {
            return $data[$key];
        }
        return false;
    }

    /**
     * 退款接口（alipay.trade.refund）
     * @param string $outTradeNo 商户订单号
     * @param string $refundAmount 退款金额
     * @param string $refundReason 退款原因
     * @return array|false
     */
    public function tradeRefund($outTradeNo, $refundAmount, $refundReason = '用户申请退款')
    {
        $bizContent = [
            'out_trade_no' => $outTradeNo,
            'refund_amount' => number_format(floatval($refundAmount), 2, '.', ''),
            'refund_reason' => $refundReason,
        ];

        $params = [
            'app_id' => $this->appId,
            'method' => 'alipay.trade.refund',
            'charset' => $this->charset,
            'sign_type' => $this->signType,
            'timestamp' => date('Y-m-d H:i:s'),
            'version' => '1.0',
            'biz_content' => json_encode($bizContent, JSON_UNESCAPED_UNICODE),
        ];

        $params['sign'] = $this->generateSign($params);

        $url = $this->gatewayUrl . '?' . http_build_query($params);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $result = curl_exec($ch);
        curl_close($ch);

        if (!$result) return false;
        $data = json_decode($result, true);
        $key = 'alipay_trade_refund_response';
        if (isset($data[$key]) && $data[$key]['code'] === '10000') {
            return $data[$key];
        }
        return false;
    }
}
