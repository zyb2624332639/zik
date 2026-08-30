<?php
/**
 * 鲨鱼码 支付宝充值接口
 *  action=create  POST amount=xx       创建订单，返回支付二维码 URL
 *  action=query   GET  order_id=xx     查询订单状态（本地+支付宝查单兜底）
 *  action=notify  POST(支付宝异步)      验签发货
 *  action=return  GET(支付宝同步返回)   支付结果页
 */
require_once __DIR__ . '/lib/hz.php';
require_once __DIR__ . '/lib/alipay.php';

function shark_alipay() {
    return new AlipayTool(ALIPAY_APP_ID, ALIPAY_PRIVATE_KEY, ALIPAY_ALIPAY_PUBLIC_KEY, ALIPAY_SANDBOX);
}
function shark_pay_urls() {
    $base = shark_site_url('');
    return [
        'notify' => $base . 'pay.php?action=notify',
        'return' => $base . 'pay.php?action=return',
    ];
}

// 订单支付成功后的发货逻辑（幂等）
function shark_fulfill_order($order) {
    if ($order['status'] === 'SUCCESS') return $order;
    $order['status'] = 'SUCCESS';
    $order['pay_time'] = date('Y-m-d H:i:s');
    shark_order_save($order);

    // 1. 余额到账
    [$ok, , $bal] = shark_balance_change($order['uid'], $order['amount'], 'recharge',
        '在线充值 订单号:' . $order['out_trade_no']);
    shark_log("充值到账: {$order['username']} 金额={$order['amount']} 订单={$order['out_trade_no']} ok=" . ($ok ? '1' : '0'));

    // 2. 首充返利：被邀请人首次在线充值，邀请人得 5%
    $user = shark_user_by_id($order['uid']);
    if ($user && !empty($user['inviter_uid']) && empty($user['rebate_done'])) {
        $rebate = round(floatval($order['amount']) * SHARK_REBATE_RATE, 2);
        if ($rebate > 0) {
            [$rok] = shark_balance_change($user['inviter_uid'], $rebate, 'rebate',
                '邀请好友 ' . $order['username'] . ' 首充返利');
            if ($rok) {
                shark_rebate_add([
                    'uid' => $user['inviter_uid'],
                    'from_user' => $order['username'],
                    'amount' => number_format($rebate, 2, '.', ''),
                    'recharge_amount' => $order['amount'],
                    'sm' => '好友 ' . $order['username'] . ' 首次在线充值 ' . $order['amount'] . ' 元，返利5%',
                ]);
                shark_log("首充返利: {$user['inviter']} 获得 {$rebate} 元（来自 {$order['username']} 充值 {$order['amount']}）");
            }
        }
        shark_user_update($order['uid'], ['rebate_done' => true]);
    }
    return $order;
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';

// ==================== 支付宝异步通知 ====================
if ($action === 'notify') {
    if (!ALIPAY_ENABLED) { echo 'fail'; exit; }
    $params = $_POST;
    unset($params['action']);
    $ali = shark_alipay();
    $verified = false;
    try { $verified = $ali->verifySign($params); } catch (\Throwable $e) {}

    $outNo = $params['out_trade_no'] ?? '';
    $order = $outNo ? shark_order_find($outNo) : null;

    // 验签失败 → 主动查单兜底（坏公钥免疫）
    if (!$verified && $order) {
        try {
            $q = $ali->tradeQuery($outNo);
            if ($q && isset($q['trade_status']) && in_array($q['trade_status'], ['TRADE_SUCCESS', 'TRADE_FINISHED'])) {
                if (number_format(floatval($q['total_amount'] ?? 0), 2) === number_format(floatval($order['amount']), 2)) {
                    $verified = true;
                }
            }
        } catch (\Throwable $e) {}
    }
    if (!$verified) { shark_log("支付宝通知验签失败: $outNo"); echo 'fail'; exit; }

    $tradeStatus = $params['trade_status'] ?? '';
    if (in_array($tradeStatus, ['TRADE_SUCCESS', 'TRADE_FINISHED']) && $order) {
        if (number_format(floatval($params['total_amount'] ?? 0), 2) !== number_format(floatval($order['amount']), 2)) {
            shark_log("支付宝通知金额不匹配: $outNo");
            echo 'fail'; exit;
        }
        shark_fulfill_order($order);
    }
    echo 'success';
    exit;
}

// ==================== 以下接口需要登录 ====================
$user = shark_current_user();
if (!$user) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['code' => -1, 'msg' => '请先登录'], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'create') {
    header('Content-Type: application/json; charset=utf-8');
    if (!ALIPAY_ENABLED) {
        echo json_encode(['code' => -1, 'msg' => '在线充值维护中，请联系客服'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $amount = round(floatval($_POST['amount'] ?? $_GET['amount'] ?? 0), 2);
    if ($amount < 1 || $amount > 5000) {
        echo json_encode(['code' => -1, 'msg' => '充值金额需在 1-5000 元之间'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $outNo = 'PAY' . date('YmdHis') . substr(bin2hex(random_bytes(4)), 0, 8);
    $order = [
        'out_trade_no' => $outNo,
        'uid' => $user['uid'],
        'username' => $user['username'],
        'amount' => number_format($amount, 2, '.', ''),
        'status' => 'WAIT_BUYER_PAY',
        'created_at' => date('Y-m-d H:i:s'),
        'pay_time' => '',
    ];
    shark_order_save($order);
    $urls = shark_pay_urls();
    $ali = shark_alipay();
    $payUrl = $ali->pagePayUrl($outNo, $amount, SHARK_NAME . '余额充值', $urls['return'], $urls['notify']);
    shark_log("创建充值订单: {$user['username']} 金额={$amount} 订单={$outNo}");
    echo json_encode(['code' => 0, 'msg' => '订单创建成功', 'order_id' => $outNo, 'url' => $payUrl], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'query') {
    header('Content-Type: application/json; charset=utf-8');
    $outNo = $_GET['order_id'] ?? '';
    $order = shark_order_find($outNo);
    if (!$order || $order['uid'] !== $user['uid']) {
        echo json_encode(['code' => -1, 'msg' => '订单不存在'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    // 未支付：主动查单兜底
    if ($order['status'] !== 'SUCCESS' && ALIPAY_ENABLED) {
        try {
            $ali = shark_alipay();
            $q = $ali->tradeQuery($outNo);
            if ($q && isset($q['trade_status']) && in_array($q['trade_status'], ['TRADE_SUCCESS', 'TRADE_FINISHED'])) {
                if (number_format(floatval($q['total_amount'] ?? 0), 2) === number_format(floatval($order['amount']), 2)) {
                    $order = shark_fulfill_order($order);
                }
            }
        } catch (\Throwable $e) {}
    }
    $fresh = shark_user_by_id($user['uid']);
    echo json_encode([
        'code' => 0,
        'status' => $order['status'],
        'amount' => $order['amount'],
        'balance' => $fresh['balance'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'return') {
    // 同步返回：展示结果页（实际到账以异步通知/查单为准）
    $outNo = $_GET['out_trade_no'] ?? '';
    $order = $outNo ? shark_order_find($outNo) : null;
    if ($order && $order['status'] !== 'SUCCESS') {
        try {
            $ali = shark_alipay();
            $q = $ali->tradeQuery($outNo);
            if ($q && in_array($q['trade_status'] ?? '', ['TRADE_SUCCESS', 'TRADE_FINISHED'])) {
                shark_fulfill_order($order);
                $order = shark_order_find($outNo);
            }
        } catch (\Throwable $e) {}
    }
    $ok = $order && $order['status'] === 'SUCCESS';
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>支付结果 - ' . SHARK_NAME . '</title>
    <link rel="stylesheet" href="assets/layuiadmin/layui/css/layui.css">
    <style>body{background:#f2f2f2;font-family:-apple-system,BlinkMacSystemFont,"PingFang SC",sans-serif}.box{max-width:420px;margin:80px auto;background:#fff;border-radius:12px;padding:40px 30px;text-align:center;box-shadow:0 4px 20px rgba(0,0,0,.08)}.ic{font-size:56px}.t{font-size:20px;font-weight:600;margin:15px 0;color:#333}.m{color:#666;font-size:14px;line-height:1.8}</style>
    </head><body><div class="box">';
    if ($ok) {
        echo '<div class="ic">✅</div><div class="t">充值成功</div><div class="m">订单号：' . htmlspecialchars($outNo) . '<br>充值金额：' . htmlspecialchars($order['amount']) . ' 元<br>余额已到账，请刷新页面查看</div>';
    } else {
        echo '<div class="ic">⏳</div><div class="t">支付处理中</div><div class="m">若已付款，余额将在 1 分钟内自动到账<br>订单号：' . htmlspecialchars($outNo) . '</div>';
    }
    echo '<br><a href="app.php" class="layui-btn">返回平台</a></div></body></html>';
    exit;
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode(['code' => -1, 'msg' => '未知操作'], JSON_UNESCAPED_UNICODE);
