<?php
/**
 * 客户取卡页面 v10.5 - 验证码极速拦截版
 *
 * v10.5 修复内容：
 * 1. 【关键bug修复】页面关闭/离开时自动释放号码（pagehide+sendBeacon），
 *    解决用户关页面后号码一直挂在鲨鱼平台导致"取号已超限A"的问题
 * 2. 【关键】修复 reget_code 接口调用（后端已实现）
 * 3. 【关键】修复 activate_listen 接口调用（后端已实现）
 * 4. 新增声音提醒 + 浏览器标题闪烁 + 手机震动，验证码到达立即通知
 * 5. 优化等待界面：实时显示已等待时间，分阶段提示
 * 6. 超过60秒显示排查建议，超过120秒显示"重新发送验证码"指引
 * 7. 输错验证码重新拦截：每阶段最多重新拦截1次（共2次机会）
 * 8. 电脑端超时回退到电脑步骤页，无需刷新
 * 9. 网络异常自动重试，不中断轮询
 */
ob_start();
require_once dirname(__DIR__, 2) . '/index.php';
ob_end_clean();

$token = safe_token($_GET['token'] ?? '');
// 【v10.4修复】不用http_response_code(404)，否则nginx会拦截显示默认404页面
if (strlen($token) !== TOKEN_LEN) {
    http_response_code(200);
    show_simple_page('⚠️', '链接无效', '链接格式不正确，请检查您的链接是否完整。', '#ef4444');
}

// 【v10.4修复】同时查活跃文件和归档文件，防止已完成的token被归档后404
$found = find_token_anywhere($token);
if (!$found) {
    http_response_code(200);
    show_simple_page('⚠️', '链接无效或已使用', '该取卡链接不存在或已失效。如您刚完成支付，请等待几秒后刷新；如问题持续请联系客服。', '#ef4444');
}

list($t, $isArchived, $tokens) = $found;

// 如果token在归档中且状态为done/viewed，恢复到活跃文件
if ($isArchived && in_array($t['status'], ['done', 'viewed'], true)) {
    restore_token_from_archive($token);
    $tokens = load_tokens();
    $t = $tokens[$token] ?? $t;
}

$status = $t['status'];

// 过期检查（链接永久有效，此处仅做异常状态兜底）
if (isset($t['expire_ts']) && $t['expire_ts'] < time() && empty($t['phone'])) {
    show_simple_page('⏰', '链接已过期', '该链接已过期，请联系卖家重新获取。', '#f59e0b');
    exit;
}

$page_csrf = csrf_token();

// viewed状态
if ($status === 'viewed') {
    $codes = $t['codes'] ?? [];
    $phoneCode = $codes[1] ?? '';
    $pcCode = $codes[2] ?? ($t['yzm'] ?? '');
    $loginMode = $t['login_mode'] ?? 'both';
    show_used_page($t['phone'], $phoneCode, $pcCode, $loginMode);
    exit;
}

// expired状态：如果有手机号，允许恢复（链接永久有效）
if ($status === 'expired') {
    if (!empty($t['phone'])) {
        // 有手机号，恢复到got_phone状态让用户可以继续
        $tokens = load_tokens();
        if (isset($tokens[$token])) {
            $tokens[$token]['status'] = 'got_phone';
            $tokens[$token]['poll_count'] = 0;
            $tokens[$token]['error'] = '';
            save_tokens($tokens);
        }
        // 重新加载状态
        $t = $tokens[$token] ?? $t;
        $status = 'got_phone';
    } else {
        // 没有手机号的过期链接，重置为pending让用户重新获取
        $tokens = load_tokens();
        if (isset($tokens[$token])) {
            $tokens[$token]['status'] = 'pending';
            $tokens[$token]['error'] = '';
            save_tokens($tokens);
        }
        $t = $tokens[$token] ?? $t;
        $status = 'pending';
    }
}

// 统一设置为两步流程
if (empty($t['login_type']) || $t['login_type'] !== 'both') {
    $upd = false;
    if (empty($t['login_type'])) { $tokens[$token]['login_type'] = 'both'; $upd = true; }
    if (empty($t['total_stages']) || intval($t['total_stages']) !== 2) { $tokens[$token]['total_stages'] = 2; $upd = true; }
    if (empty($t['stage'])) { $tokens[$token]['stage'] = 1; $upd = true; }
    if (empty($t['stage_info'])) {
        $tokens[$token]['stage_info'] = default_stage_info();
        $upd = true;
    }
    if (empty($t['reget_count'])) {
        $tokens[$token]['reget_count'] = default_reget_count();
        $upd = true;
    }
    if ($upd) {
        save_tokens($tokens);
        $t = $tokens[$token];
    }
}

// 确保 reget_count 存在
if (!isset($t['reget_count']) || !is_array($t['reget_count'])) {
    $tokens[$token]['reget_count'] = default_reget_count();
    save_tokens($tokens);
    $t = $tokens[$token];
}

$init_phone   = $t['phone'] ?? '';
$init_status  = $status;
$init_stage   = intval($t['stage'] ?? 1);
$init_codes   = $t['codes'] ?? [];
$init_poll    = intval($t['poll_count'] ?? 0);
$init_reget   = $t['reget_count'] ?? default_reget_count();

// ===== 页面函数 =====
function show_simple_page($icon, $title, $msg, $color = '#667eea', $showRetry = false) {
    $retryBtn = $showRetry ? '<button class="btn-primary" onclick="location.reload()">🔄 重新获取</button>' : '';
    // 【安全修复v10.4】添加随机填充防止token枚举（有效/无效响应大小差异过大）
    $pad = str_repeat('<!--' . bin2hex(random_bytes(2500)) . '-->', 10);
    echo <<<HTML
<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{$title}</title>
<style>
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",sans-serif;background:linear-gradient(135deg,{$color},#764ba2);min-height:100vh;display:flex;justify-content:center;align-items:center;padding:20px}
.card{background:#fff;border-radius:24px;padding:48px 32px;max-width:480px;width:100%;text-align:center;box-shadow:0 25px 80px rgba(0,0,0,.25)}
.icon{font-size:72px;margin-bottom:20px}
h1{font-size:26px;color:#1a202c;margin-bottom:14px;font-weight:800}
p{font-size:15px;color:#64748b;line-height:1.9;margin-bottom:28px}
.btn-primary{display:inline-block;padding:16px 44px;background:linear-gradient(135deg,{$color},#764ba2);color:#fff;border:none;border-radius:16px;font-size:16px;font-weight:700;cursor:pointer;text-decoration:none}
.footer{margin-top:24px;font-size:12px;color:rgba(255,255,255,.8);text-align:center}
</style></head>
<body><div class="card"><div class="icon">{$icon}</div><h1>{$title}</h1><p>{$msg}</p>{$retryBtn}</div>
<div class="footer">© Trae账号登录系统 · v10.5</div>{$pad}</body></html>
HTML;
    exit;
}

function show_used_page($phone, $phoneCode, $pcCode, $loginMode = 'both') {
    $codes_html = '';
    if ($phone) {
        $codes_html .= '<div class="info-box"><div class="info-label">📱 登录手机号（手机和电脑都用此号）</div><div class="info-value phone-val">' . e($phone) . '</div></div>';
    }
    if ($phoneCode) {
        $codes_html .= '<div class="info-box code-box-final"><div class="info-label">🔐 手机端验证码</div><div class="info-value code-val">' . e($phoneCode) . '</div></div>';
    }
    if ($pcCode) {
        $codes_html .= '<div class="info-box code-box-final"><div class="info-label">💻 电脑端验证码</div><div class="info-value code-val">' . e($pcCode) . '</div></div>';
    }
    if ($loginMode === 'mobile_only') {
        $title = '手机登录成功';
        $desc = '下次需要等电脑再次打开本链接即可';
    } else {
        $title = '登录成功';
        $desc = '您已成功完成手机和电脑端登录，祝您使用愉快！';
    }
    echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $title . '</title>
    <style>
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",sans-serif;background:linear-gradient(160deg,#10b981,#059669);min-height:100vh;display:flex;justify-content:center;align-items:center;padding:20px}
.card{background:#fff;border-radius:28px;padding:48px 32px;max-width:520px;width:100%;box-shadow:0 30px 80px rgba(0,0,0,.25)}
.icon{font-size:72px;text-align:center;margin-bottom:16px}
h1{font-size:28px;color:#065f46;text-align:center;margin-bottom:10px;font-weight:800}
.desc{font-size:14px;color:#64748b;text-align:center;line-height:1.9;margin-bottom:28px}
.info-box{background:linear-gradient(135deg,#f0fdf4,#dcfce7);border:2px solid #86efac;border-radius:20px;padding:24px;margin-bottom:14px}
.info-box.code-box-final{background:linear-gradient(135deg,#fef2f2,#fee2e2);border:2px solid #fca5a5}
.info-label{font-size:13px;color:#64748b;margin-bottom:8px;font-weight:700}
.info-value{font-size:32px;font-weight:800;color:#166534;font-family:monospace;letter-spacing:4px;text-align:center}
.info-value.code-val{color:#dc2626;font-size:48px;letter-spacing:12px}
.info-value.phone-val{font-size:26px;letter-spacing:3px}
.footer{margin-top:28px;font-size:12px;color:rgba(255,255,255,.8);text-align:center}
</style></head><body>
    <div class="card"><div class="icon">✅</div><h1>' . $title . '</h1><p class="desc">' . $desc . '</p>' . $codes_html . '
    <div class="footer">© ' . date('Y') . ' ' . e(SITE_NAME) . '</div></div></body></html>';
    exit;
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,user-scalable=no">
<title>Trae账号登录</title>
<style>
*{margin:0;padding:0;box-sizing:border-box;-webkit-tap-highlight-color:transparent}
body{font-family:-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",sans-serif;background:linear-gradient(135deg,#667eea 0%,#764ba2 50%,#f093fb 100%);min-height:100vh;padding:12px;padding-bottom:40px;display:flex;justify-content:center}
.container{width:100%;max-width:500px}
.card{background:rgba(255,255,255,.98);border-radius:24px;padding:24px 18px;box-shadow:0 30px 80px rgba(0,0,0,.2);animation:fadeUp .5s ease}
@keyframes fadeUp{from{opacity:0;transform:translateY(30px)}to{opacity:1;transform:translateY(0)}}
@keyframes pulse{0%,100%{box-shadow:0 0 0 0 rgba(102,126,234,.4)}50%{box-shadow:0 0 0 12px rgba(102,126,234,0)}}
@keyframes spin{to{transform:rotate(360deg)}}
@keyframes shake{0%,100%{transform:translateX(0)}20%,60%{transform:translateX(-4px)}40%,80%{transform:translateX(4px)}}
@keyframes glow{0%,100%{box-shadow:0 0 20px rgba(220,38,38,.15)}50%{box-shadow:0 0 40px rgba(220,38,38,.35)}}
@keyframes bounce{0%,100%{transform:translateY(0)}50%{transform:translateY(-8px)}}
@keyframes ringPulse{0%{transform:scale(1);opacity:1}100%{transform:scale(1.4);opacity:0}}
@keyframes liveBlink{0%,100%{opacity:1}50%{opacity:.3}}
.live-dot{display:inline-block;width:8px;height:8px;background:#fff;border-radius:50%;margin-right:6px;animation:liveBlink 1.2s infinite;vertical-align:middle}

.header{text-align:center;margin-bottom:14px}
.logo{width:56px;height:56px;background:linear-gradient(135deg,#667eea,#764ba2);border-radius:16px;display:flex;align-items:center;justify-content:center;margin:0 auto 10px;font-size:26px;box-shadow:0 10px 25px rgba(102,126,234,.35)}
h1{font-size:20px;color:#1a202c;margin-bottom:2px;font-weight:800}
.subtitle{font-size:11px;color:#94a3b8;font-weight:500}

.steps{display:flex;justify-content:center;gap:8px;margin-bottom:14px;align-items:center}
.step-item{display:flex;align-items:center;gap:8px}
.step-dot{width:36px;height:36px;border-radius:50%;background:#e2e8f0;color:#94a3b8;display:flex;align-items:center;justify-content:center;font-size:14px;font-weight:800;border:3px solid transparent;transition:all .4s}
.step-dot.active{background:linear-gradient(135deg,#667eea,#764ba2);color:#fff;animation:pulse 2s infinite}
.step-dot.done{background:linear-gradient(135deg,#10b981,#059669);color:#fff}
.step-label{font-size:12px;color:#94a3b8;font-weight:700}
.step-item.done .step-label{color:#059669}
.step-item.active .step-label{color:#667eea;font-weight:800}
.step-line{width:36px;height:4px;background:#e2e8f0;border-radius:2px}
.step-line.done{background:linear-gradient(90deg,#10b981,#059669)}

.notice{border-radius:12px;padding:12px 14px;margin-bottom:10px;font-size:12px;line-height:1.7}
.notice-warn{background:linear-gradient(135deg,#fffbeb,#fef3c7);border:2px solid #fcd34d;color:#92400e}
.notice-info{background:linear-gradient(135deg,#eff6ff,#dbeafe);border:2px solid #bfdbfe;color:#1e40af}
.notice-success{background:linear-gradient(135deg,#f0fdf4,#dcfce7);border:2px solid #86efac;color:#166534}
.notice-error{background:linear-gradient(135deg,#fef2f2,#fee2e2);border:2px solid #fca5a5;color:#991b1b;animation:shake .5s ease}
.notice > b{display:block;margin-bottom:6px;font-size:14px;font-weight:800}
.notice li b{display:inline;font-weight:800}
.notice ol,.notice ul{padding-left:22px;margin-top:8px}
.notice li{margin-bottom:5px}

.btn{display:block;width:100%;padding:14px;border:none;border-radius:14px;font-size:15px;font-weight:800;cursor:pointer;transition:all .2s;text-align:center;letter-spacing:.5px}
.btn-primary{background:linear-gradient(135deg,#667eea,#764ba2);color:#fff;box-shadow:0 8px 25px rgba(102,126,234,.35)}
.btn-primary:hover{transform:translateY(-2px);box-shadow:0 12px 35px rgba(102,126,234,.5)}
.btn-primary:active{transform:scale(.97)}
.btn-primary:disabled{background:#cbd5e1;cursor:not-allowed;box-shadow:none;transform:none;opacity:.7}
.btn-success{background:linear-gradient(135deg,#10b981,#059669);color:#fff;box-shadow:0 8px 25px rgba(16,185,129,.35)}
.btn-success:hover{transform:translateY(-2px);box-shadow:0 12px 35px rgba(16,185,129,.5)}
.btn-success:disabled{background:#cbd5e1;cursor:not-allowed;box-shadow:none;transform:none;opacity:.7}
.btn-outline{background:#fff;border:2px solid #e2e8f0;color:#475569;margin-top:10px;font-weight:700}
.btn-outline:hover{border-color:#667eea;color:#667eea;background:#f8fafc}
.btn-outline:disabled{opacity:.5;cursor:not-allowed}
.btn-danger{background:linear-gradient(135deg,#ef4444,#dc2626);color:#fff;box-shadow:0 8px 25px rgba(239,68,68,.3)}

.phone-box{background:linear-gradient(135deg,#667eea,#764ba2);border-radius:16px;padding:20px 16px;text-align:center;color:#fff;margin-bottom:10px;box-shadow:0 10px 30px rgba(102,126,234,.3)}
.phone-label{font-size:11px;opacity:.9;margin-bottom:8px;letter-spacing:2px;font-weight:700}
.phone-number{font-size:26px;font-weight:800;letter-spacing:2px;font-family:monospace;margin-bottom:12px;word-break:break-all;text-shadow:0 2px 10px rgba(0,0,0,.15)}
.copy-btn{background:rgba(255,255,255,.2);border:2px solid rgba(255,255,255,.3);color:#fff;padding:8px 22px;border-radius:20px;font-size:13px;font-weight:700;cursor:pointer;transition:all .2s}
.copy-btn:hover{background:rgba(255,255,255,.3);transform:scale(1.02)}
.copy-btn.copied{background:rgba(16,185,129,.9);border-color:rgba(16,185,129,.9)}

.code-box{background:linear-gradient(135deg,#fef2f2,#fee2e2);border:3px solid #f87171;border-radius:16px;padding:20px 16px;text-align:center;margin-bottom:10px;animation:glow 2s ease-in-out infinite}
.code-label{font-size:13px;color:#dc2626;margin-bottom:10px;font-weight:800;letter-spacing:1px}
.code-value{font-size:48px;font-weight:900;color:#dc2626;letter-spacing:8px;font-family:monospace;margin-bottom:12px;text-shadow:0 3px 12px rgba(220,38,38,.25);animation:fadeUp .5s ease;word-break:break-all}

.attempt-badge{display:inline-block;background:#fef3c7;color:#92400e;padding:4px 12px;border-radius:12px;font-size:11px;font-weight:700;margin-bottom:10px}

.stage-badge{display:inline-block;background:linear-gradient(135deg,#667eea,#764ba2);color:#fff;padding:6px 14px;border-radius:20px;font-size:12px;font-weight:700;margin-bottom:10px}
.stage-badge.done{background:linear-gradient(135deg,#10b981,#059669)}

.waiting{text-align:center;padding:20px 0}
.spinner-ring{position:relative;width:100px;height:100px;margin:0 auto 16px}
.spinner-ring svg{transform:rotate(-90deg)}
.spinner-ring .ring-bg{fill:none;stroke:#e8ecf1;stroke-width:6}
.spinner-ring .ring-fg{fill:none;stroke:url(#waitGrad);stroke-width:6;stroke-linecap:round;transition:stroke-dashoffset .5s linear}
.spinner-center{position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);text-align:center}
.spinner-center .elapsed{font-size:24px;font-weight:900;color:#667eea;line-height:1}
.spinner-center .elapsed-label{font-size:10px;color:#94a3b8;margin-top:2px}
.wait-text{font-size:16px;color:#1e293b;font-weight:700;margin-bottom:4px}
.wait-sub{font-size:13px;color:#94a3b8;line-height:1.6}
.wait-dots::after{content:'';animation:dots 1.5s infinite}
@keyframes dots{0%{content:''}25%{content:'.'}50%{content:'..'}75%{content:'...'}}

.guide-steps{background:#f8fafc;border-radius:12px;padding:12px;margin-bottom:10px;border:1px solid #e2e8f0}
.guide-step{display:flex;gap:10px;align-items:center;padding:8px 0;border-bottom:1px solid #e2e8f0;font-size:13px;color:#475569;line-height:1.5}
.guide-step:last-child{border-bottom:none}
.guide-num{width:22px;height:22px;border-radius:50%;background:linear-gradient(135deg,#667eea,#764ba2);color:#fff;display:flex;align-items:center;justify-content:center;font-size:11px;font-weight:800;flex-shrink:0}
.guide-step>div:last-child{flex:1;min-width:0}

.troubleshoot{background:linear-gradient(135deg,#fffbeb,#fef3c7);border:2px solid #fcd34d;border-radius:12px;padding:14px;margin-bottom:10px;font-size:12px;color:#92400e;line-height:1.8;animation:fadeUp .3s ease;overflow-wrap:break-word;word-break:break-word}
.troubleshoot b{color:#78350f;font-weight:800;display:block;margin-bottom:6px}
.troubleshoot ol{padding-left:20px}
.troubleshoot li{margin-bottom:4px;overflow-wrap:break-word;word-break:break-word}

.safe-tip{background:linear-gradient(135deg,#ecfdf5,#d1fae5);border:2px solid #6ee7b7;border-radius:12px;padding:12px;margin-bottom:10px;font-size:12px;color:#065f46;line-height:1.7;text-align:center;font-weight:600}
.safe-tip b{color:#064e3b;font-weight:800;font-size:14px;display:block;margin-bottom:4px}

.tip-box{background:linear-gradient(135deg,#fef3c7,#fde68a);border-radius:10px;padding:10px;margin-bottom:10px;font-size:11px;color:#92400e;line-height:1.7;border:1px solid #fcd34d}
.tip-box b{color:#78350f;font-weight:800}

.footer{text-align:center;margin-top:16px;font-size:11px;color:rgba(255,255,255,.8)}

@media(min-width:768px){
    body{padding:30px;padding-top:40px}
    .container{max-width:560px}
    .card{padding:44px 38px;border-radius:32px}
    .logo{width:72px;height:72px;font-size:36px;border-radius:20px}
    h1{font-size:26px}
    .subtitle{font-size:13px}
    .phone-number{font-size:34px;letter-spacing:4px}
    .code-value{font-size:56px;letter-spacing:12px}
    .notice{font-size:14px;padding:18px 20px}
    .btn{padding:20px;font-size:17px;border-radius:18px}
    .stage-badge{font-size:14px;padding:9px 20px}
}
/* 右下角悬浮按钮 */
.float-btns{position:fixed;right:12px;bottom:20px;z-index:9999;display:flex;flex-direction:column;gap:8px}
.float-btn{display:flex;align-items:center;gap:6px;padding:10px 14px;border-radius:24px;border:none;font-size:13px;font-weight:600;cursor:pointer;box-shadow:0 4px 14px rgba(0,0,0,.25);color:#fff;transition:all .2s;white-space:nowrap}
.float-btn:active{transform:scale(.95)}
.float-cs{background:linear-gradient(135deg,#667eea,#764ba2)}
.float-order{background:linear-gradient(135deg,#f093fb,#f5576c)}
/* 订单查询弹窗 */
.order-modal-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:99999;justify-content:center;align-items:flex-start;padding:20px 0;overflow-y:auto}
.order-modal-overlay.show{display:flex}
.order-modal{background:#fff;border-radius:16px;padding:24px;width:90%;max-width:420px;box-shadow:0 8px 32px rgba(0,0,0,.3);max-height:85vh;overflow-y:auto;margin:auto;position:relative}
.order-modal h3{font-size:17px;margin:0 0 16px;color:#1f2937;padding-right:30px}
.order-modal input{width:100%;padding:12px;border:2px solid #e5e7eb;border-radius:10px;font-size:15px;box-sizing:border-box}
.order-modal input:focus{outline:none;border-color:#667eea}
.order-modal .modal-btns{display:flex;gap:8px;margin-top:14px}
.order-modal .modal-btns button{flex:1;padding:11px;border-radius:10px;border:none;font-size:14px;font-weight:600;cursor:pointer}
.modal-query{background:#667eea;color:#fff}
.modal-close{background:#f3f4f6;color:#374151}
.modal-close-x{position:absolute;top:12px;right:16px;font-size:22px;color:#999;cursor:pointer;background:none;border:none;line-height:1;padding:0;z-index:10}
.modal-close-x:hover{color:#333}
/* 获取手机号选择弹窗 */
.modal-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:99998;justify-content:center;align-items:center;padding:20px}
.modal-overlay.show{display:flex}
.modal-content{background:#fff;border-radius:16px;padding:24px;width:90%;max-width:420px;box-shadow:0 8px 32px rgba(0,0,0,.3);position:relative;animation:modalIn .2s ease-out}
@keyframes modalIn{from{opacity:0;transform:scale(.95)}to{opacity:1;transform:scale(1)}}
.get-phone-modal .btn{margin:0}
.order-result{margin-top:12px;font-size:13px;padding:10px;border-radius:8px;display:none;line-height:1.6}
.order-result.success{display:block;background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0}
.order-result.error{display:block;background:#fef2f2;color:#991b1b;border:1px solid #fecaca}
.order-link-item{background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:10px;margin:8px 0}
.order-link-item .ol-num{font-weight:700;color:#333;font-size:13px;margin-bottom:4px}
.order-link-item .ol-url{font-family:monospace;font-size:10px;color:#64748b;word-break:break-all;margin-bottom:6px}
.order-link-item .ol-row{display:flex;gap:8px;align-items:center;margin:3px 0;font-size:12px}
.order-link-item .ol-label{color:#64748b;font-weight:600;min-width:75px}
.order-link-item .ol-val{font-family:monospace;font-weight:700;color:#1f2937}
.order-link-item .ol-val.code{color:#dc2626;font-size:14px}
.order-link-item .ol-copy{font-size:10px;padding:2px 8px;background:#3b82f6;color:#fff;border:none;border-radius:4px;cursor:pointer;margin-left:4px}
.order-link-item .ol-copy:hover{background:#2563eb}
.order-link-item .ol-copy.copied{background:#059669}
</style>
</head>
<body>
<div class="container">
    <div class="card" id="mainCard"></div>
    <div class="footer">© <?=date('Y')?> <?=e(SITE_NAME)?> · v10.4</div>
</div>
<script>
// ===== 配置 =====
const TOKEN = '<?=e($token)?>';
const CSRF = '<?=e($page_csrf)?>';
const MAX_POLL = <?=MAX_POLL?>;
const MAX_REGET = <?=MAX_REGET?>;
const POLL_INTERVAL_MS = 1000; // 1秒轮询，更快检测验证码

// ===== 初始状态 =====
const INIT = {
    status: '<?=e($init_status)?>',
    phone: <?=json_encode($init_phone)?>,
    stage: <?=$init_stage?>,
    codes: <?=json_encode($init_codes)?>,
    pollCount: <?=$init_poll?>,
    regetCount: <?=json_encode($init_reget)?>,
};

// ===== 运行时状态 =====
let currentStage = INIT.stage;
let pollCount = INIT.pollCount || 0;
let regetCount = INIT.regetCount || {1:0, 2:0};
let elapsedSec = 0;
let elapsedTimer = null;
let pollTimer = null;
let pollInProgress = false;
let originalTitle = document.title;
let titleBlinkTimer = null;
let audioCtx = null;

// ===== 工具函数 =====
function $(id) { return document.getElementById(id); }

function copyText(text, btn) {
    // 优先用 Clipboard API（需安全上下文 HTTPS/localhost）
    if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(text).then(() => {
            showCopied(btn);
        }).catch(() => {
            fallbackCopy(text, btn);
        });
        return;
    }
    fallbackCopy(text, btn);
}
function fallbackCopy(text, btn) {
    var ta = document.createElement('textarea');
    ta.value = text;
    ta.style.position = 'fixed';
    ta.style.left = '-9999px';
    ta.style.top = '0';
    document.body.appendChild(ta);
    ta.focus();
    ta.select();
    try { document.execCommand('copy'); showCopied(btn); } catch(e) {}
    document.body.removeChild(ta);
}
function showCopied(btn) {
    if (!btn) return;
    var orig = btn.textContent;
    btn.textContent = '✓ 已复制';
    btn.classList.add('copied');
    setTimeout(function(){ btn.textContent = orig; btn.classList.remove('copied'); }, 2000);
}

async function post(action, data) {
    const fd = new FormData();
    fd.append('csrf', CSRF);
    if (data) Object.keys(data).forEach(k => fd.append(k, data[k]));
    const r = await fetch(`?action=${action}&token=${TOKEN}`, { method: 'POST', body: fd });
    return r.json();
}

async function get(action) {
    const r = await fetch(`?action=${action}&token=${TOKEN}`);
    return r.json();
}

// ===== 声音 + 标题通知 =====
function playNotificationSound() {
    try {
        if (!audioCtx) audioCtx = new (window.AudioContext || window.webkitAudioContext)();
        // 播放三声短促提示音
        [0, 0.15, 0.3].forEach((delay, i) => {
            const osc = audioCtx.createOscillator();
            const gain = audioCtx.createGain();
            osc.connect(gain);
            gain.connect(audioCtx.destination);
            osc.frequency.value = i === 2 ? 880 : 660;
            osc.type = 'sine';
            gain.gain.setValueAtTime(0, audioCtx.currentTime + delay);
            gain.gain.linearRampToValueAtTime(0.3, audioCtx.currentTime + delay + 0.02);
            gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + delay + 0.12);
            osc.start(audioCtx.currentTime + delay);
            osc.stop(audioCtx.currentTime + delay + 0.15);
        });
    } catch(e) {}
}

function startTitleBlink(text) {
    stopTitleBlink();
    let blink = false;
    titleBlinkTimer = setInterval(() => {
        document.title = blink ? originalTitle : text;
        blink = !blink;
    }, 800);
}

function stopTitleBlink() {
    if (titleBlinkTimer) { clearInterval(titleBlinkTimer); titleBlinkTimer = null; }
    document.title = originalTitle;
}

function vibrate() {
    if (navigator.vibrate) navigator.vibrate([200, 100, 200]);
}

function notifyCodeArrived() {
    playNotificationSound();
    vibrate();
    startTitleBlink('🔔 验证码已到达！');
}

// 页面可见性变化时恢复标题
document.addEventListener('visibilitychange', () => {
    if (!document.hidden) stopTitleBlink();
});

// ===== 步骤指示器 =====
function renderSteps(stage) {
    const phoneDone = stage >= 2;
    const phoneActive = stage === 1;
    const pcDone = stage >= 3;
    const pcActive = stage === 2;
    return `
        <div class="steps">
            <div class="step-item ${phoneDone?'done':(phoneActive?'active':'')}">
                <div class="step-dot ${phoneDone?'done':(phoneActive?'active':'')}">${phoneDone?'✓':'1'}</div>
                <div class="step-label">手机登录</div>
            </div>
            <div class="step-line ${phoneDone?'done':''}"></div>
            <div class="step-item ${pcDone?'done':(pcActive?'active':'')}">
                <div class="step-dot ${pcDone?'done':(pcActive?'active':'')}">${pcDone?'✓':'2'}</div>
                <div class="step-label">电脑登录</div>
            </div>
        </div>
    `;
}

function renderHeader() {
    return `
        <div class="header">
            <div class="logo">🔐</div>
            <h1>Trae 账号登录</h1>
            <div class="subtitle">请按步骤操作，约1-2分钟完成</div>
        </div>
    `;
}

// ===== 各页面渲染 =====

function renderWelcome() {
    return renderHeader() + `
        <div class="safe-tip">
            <b>🔒 安全登录提示</b>
            为保障账号安全、防止他人挤号<br>
            请严格按照顺序：先手机登录，再电脑登录
        </div>
        <div class="notice notice-info">
            <b>📋 操作流程</b>
            <ol>
                <li>点击下方按钮获取临时手机号</li>
                <li>用<b>手机Trae App</b>输入手机号并点击获取验证码，<b>系统将自动接收验证码</b>，无需手动操作</li>
                <li>手机登录成功后，继续<b>电脑端</b>登录，使用同一手机号，验证码同样自动接收</li>
            </ol>
        </div>
        <div class="notice notice-warn">
            <b>⚠️ 重要提醒</b>
            必须先完成手机端登录，才能进行电脑端登录。同一手机号接收两次验证码。<br>
            请保持本页面打开，验证码到达时会有声音、震动和标签页闪烁提醒，不错过任何消息。
        </div>
        <button class="btn btn-primary" onclick="confirmMobileStart()">📱 获取手机号，开始登录</button>
    `;
}

function renderLoading(text) {
    return renderHeader() + `
        <div class="waiting">
            <div class="spinner-ring">
                <svg width="100" height="100" viewBox="0 0 100 100">
                    <defs><linearGradient id="waitGrad" x1="0%" y1="0%" x2="100%" y2="100%">
                        <stop offset="0%" stop-color="#667eea"/><stop offset="100%" stop-color="#764ba2"/>
                    </linearGradient></defs>
                    <circle class="ring-bg" cx="50" cy="50" r="44"/>
                    <circle class="ring-fg" cx="50" cy="50" r="44" stroke-dasharray="276" stroke-dashoffset="69" style="animation:spin 1.5s linear infinite;transform-origin:center"/>
                </svg>
                <div class="spinner-center"><div style="font-size:28px">⏳</div></div>
            </div>
            <div class="wait-text">${text || '正在处理'}<span class="wait-dots"></span></div>
        </div>
    `;
}

function renderPhoneStep(phone) {
    // 【关键优化】号码展示 + 自动监听 合二为一
    // 获取号码后立即开始轮询，用户不需要点"我已发送"按钮
    const circumference = 2 * Math.PI * 44;
    const offset = circumference * 0.25;
    return renderHeader() + renderSteps(1) + `
        <div class="stage-badge" style="background:linear-gradient(135deg,#10b981,#059669)">
            <span class="live-dot"></span> 正在自动接收手机端验证码
        </div>
        <div class="phone-box">
            <div class="phone-label">📱 您的临时登录手机号</div>
            <div class="phone-number">${phone}</div>
            <button class="copy-btn" onclick="copyText('${phone}',this)">📋 复制手机号</button>
        </div>
        <div class="guide-steps">
            <div class="guide-step"><div class="guide-num">1</div><div>打开<b>手机上的 Trae App</b></div></div>
            <div class="guide-step"><div class="guide-num">2</div><div>选择<b>"手机号登录"</b>，粘贴上面的手机号</div></div>
            <div class="guide-step"><div class="guide-num">3</div><div>点击<b>"获取验证码"</b>，然后回到本页等待</div></div>
        </div>
        <div class="waiting" style="padding:12px 0">
            <div class="spinner-ring" style="width:72px;height:72px;margin:0 auto 10px">
                <svg width="72" height="72" viewBox="0 0 100 100">
                    <defs><linearGradient id="waitGrad" x1="0%" y1="0%" x2="100%" y2="100%">
                        <stop offset="0%" stop-color="#10b981"/><stop offset="100%" stop-color="#059669"/>
                    </linearGradient></defs>
                    <circle class="ring-bg" cx="50" cy="50" r="44"/>
                    <circle class="ring-fg" cx="50" cy="50" r="44"
                        stroke-dasharray="${circumference}" stroke-dashoffset="${offset}"
                        style="animation:spin 2s linear infinite;transform-origin:center"/>
                </svg>
                <div class="spinner-center">
                    <div class="elapsed" id="elapsedTime" style="font-size:18px">0s</div>
                </div>
            </div>
            <div class="wait-text" id="waitText" style="font-size:14px">⏳ 系统正在自动接收验证码<span class="wait-dots"></span></div>
            <div class="wait-sub" id="waitSub" style="font-size:12px">请在Trae中点击"获取验证码"，收到后会有声音提醒</div>
        </div>
        <div id="troubleshootArea"></div>
        <div id="regetArea" style="display:none;text-align:center">
            <button class="btn btn-outline" style="margin-top:8px" onclick="regetCode()">🔄 验证码输错了？重新拦截</button>
        </div>
        <div style="margin-top:8px;text-align:center;padding-top:8px;border-top:1px solid #f0f0f0">
            <button class="btn btn-outline" style="font-size:14px" onclick="reGetPhone()">🔄 换一个号码</button>
            <button class="btn btn-outline" style="margin-top:6px;border-color:#ef4444;color:#ef4444;font-size:13px" onclick="blacklistAndReGetPhone()">🚫 拉黑此号并换号</button>
            <div style="font-size:11px;color:#9ca3af;margin-top:4px">收不到验证码？建议拉黑后换号</div>
        </div>
    `;
}

function renderWaiting(phone, stage) {
    const stepLabel = stage === 1 ? '第一步：手机端登录' : '第二步：电脑端登录';
    const circumference = 2 * Math.PI * 44;
    const offset = circumference * 0.25;
    const isMobile = stage === 1;

    return renderHeader() + renderSteps(stage) + `
        <div class="stage-badge">⏳ ${stepLabel}</div>
        <div class="phone-box" style="padding:14px 16px">
            <div class="phone-label">📱 手机号${isMobile ? '' : '（与手机端同一号码）'}</div>
            <div class="phone-number" style="font-size:22px;margin-bottom:0">${phone}</div>
        </div>
        <div class="waiting">
            <div class="spinner-ring">
                <svg width="100" height="100" viewBox="0 0 100 100">
                    <defs><linearGradient id="waitGrad" x1="0%" y1="0%" x2="100%" y2="100%">
                        <stop offset="0%" stop-color="#10b981"/><stop offset="100%" stop-color="#059669"/>
                    </linearGradient></defs>
                    <circle class="ring-bg" cx="50" cy="50" r="44"/>
                    <circle class="ring-fg" cx="50" cy="50" r="44"
                        stroke-dasharray="${circumference}" stroke-dashoffset="${offset}"
                        style="animation:spin 2s linear infinite;transform-origin:center"/>
                </svg>
                <div class="spinner-center">
                    <div class="elapsed" id="elapsedTime">0s</div>
                    <div class="elapsed-label">已等待</div>
                </div>
            </div>
            <div class="wait-text" id="waitText">正在接收验证码<span class="wait-dots"></span></div>
            <div class="wait-sub" id="waitSub">验证码通常在30秒内到达</div>
        </div>
        <div id="troubleshootArea"></div>
        <div id="regetArea" style="display:none;text-align:center">
            <button class="btn btn-outline" style="margin-top:8px" onclick="regetCode()">🔄 验证码输错了？重新拦截</button>
        </div>
        ${isMobile ? `
        <div style="margin-top:12px;text-align:center;padding-top:8px;border-top:1px solid #f0f0f0">
            <button class="btn btn-outline" style="font-size:14px;padding:12px 24px;border-color:#667eea;color:#667eea;font-weight:600" onclick="reGetPhone()">
                🔄 换一个号码
            </button>
            <button class="btn btn-outline" style="margin-top:6px;border-color:#ef4444;color:#ef4444;font-size:13px" onclick="blacklistAndReGetPhone()">
                🚫 拉黑此号并换号
            </button>
            <div style="font-size:11px;color:#9ca3af;margin-top:4px">收不到验证码？建议拉黑后换号</div>
        </div>` : ''}
    `;
}

function renderPhoneCode(phone, code, stageRegetCount) {
    const rc = stageRegetCount || 0;
    const attempt = rc + 1;
    const attemptBadge = rc > 0 ? `<div class="attempt-badge">第 ${attempt} 次拦截（共${MAX_REGET+1}次机会）</div>` : '';
    const regetBtnHtml = rc < MAX_REGET
        ? `<button class="btn btn-outline" style="margin-top:8px" onclick="regetCode()">🔄 验证码输错了？重新拦截（剩余${MAX_REGET-rc}次）</button>`
        : `<div style="text-align:center;margin-top:8px;font-size:11px;color:#f59e0b;font-weight:700">⚠ 已达最大拦截次数，请认真填写验证码</div>`;

    return renderHeader() + renderSteps(2) + `
        <div class="stage-badge done">✅ 手机端验证码已获取</div>
        ${attemptBadge}
        <div class="phone-box" style="padding:14px 16px">
            <div class="phone-label">📱 手机号（手机和电脑登录都用这个号码）</div>
            <div class="phone-number" style="font-size:20px">${phone}</div>
            <button class="copy-btn" onclick="copyText('${phone}',this)">📋 复制手机号</button>
        </div>
        <div class="code-box">
            <div class="code-label">🔐 手机端验证码</div>
            <div class="code-value">${code}</div>
            <button class="copy-btn" style="background:#dc2626;border-color:#dc2626" onclick="copyText('${code}',this)">📋 一键复制验证码</button>
        </div>
        <div class="notice notice-success" style="margin-bottom:8px;line-height:1.6">
            <b>🎯 验证码已收到</b> 复制红色验证码填入手机Trae完成登录。
        </div>
        <button class="btn btn-primary" onclick="goToPcStep()">➡️ 手机已登录，继续电脑登录（同一手机号）</button>
        ${regetBtnHtml}
        <!-- v11.7：隐藏仅手机登录按钮，用户无需此选项 -->
    `;
}

function renderPcStep(phone) {
    // 电脑端同样：号码展示 + 自动监听 合二为一
    const circumference = 2 * Math.PI * 44;
    const offset = circumference * 0.25;
    return renderHeader() + renderSteps(2) + `
        <div class="stage-badge" style="background:linear-gradient(135deg,#10b981,#059669)">
            <span class="live-dot"></span> 正在自动接收电脑端验证码
        </div>
        <div class="phone-box" style="padding:14px 16px">
            <div class="phone-label">📱 使用同一手机号</div>
            <div class="phone-number" style="font-size:22px">${phone}</div>
            <button class="copy-btn" onclick="copyText('${phone}',this)">📋 复制手机号</button>
        </div>
        <div class="guide-steps">
            <div class="guide-step"><div class="guide-num">1</div><div>打开<b>电脑 Trae 客户端</b>或访问 <b>www.trae.cn</b></div></div>
            <div class="guide-step"><div class="guide-num">2</div><div>选择<b>手机号登录</b>，输入上方手机号</div></div>
            <div class="guide-step"><div class="guide-num">3</div><div>点击<b>"获取验证码"</b>，本页将自动接收</div></div>
        </div>
        <div class="waiting" style="padding:12px 0">
            <div class="spinner-ring" style="width:72px;height:72px;margin:0 auto 10px">
                <svg width="72" height="72" viewBox="0 0 100 100">
                    <defs><linearGradient id="waitGradPc" x1="0%" y1="0%" x2="100%" y2="100%">
                        <stop offset="0%" stop-color="#667eea"/><stop offset="100%" stop-color="#764ba2"/>
                    </linearGradient></defs>
                    <circle class="ring-bg" cx="50" cy="50" r="44"/>
                    <circle class="ring-fg" cx="50" cy="50" r="44"
                        stroke-dasharray="${circumference}" stroke-dashoffset="${offset}"
                        style="animation:spin 2s linear infinite;transform-origin:center;stroke:url(#waitGradPc)"/>
                </svg>
                <div class="spinner-center">
                    <div class="elapsed" id="elapsedTime" style="font-size:18px">0s</div>
                </div>
            </div>
            <div class="wait-text" id="waitText" style="font-size:14px">⏳ 系统正在自动接收验证码<span class="wait-dots"></span></div>
            <div class="wait-sub" id="waitSub" style="font-size:12px">请在电脑Trae中点击"获取验证码"，收到后会有声音提醒</div>
        </div>
        <div id="troubleshootArea"></div>
        <div id="regetArea" style="display:none;text-align:center">
            <button class="btn btn-outline" style="margin-top:8px" onclick="regetCode()">🔄 验证码输错了？重新拦截</button>
        </div>
        <button class="btn btn-outline" onclick="backToPhoneCode()">↩️ 返回查看手机验证码</button>
    `;
}

function renderPcCode(phone, code, stageRegetCount) {
    const rc = stageRegetCount || 0;
    const attempt = rc + 1;
    const attemptBadge = rc > 0 ? `<div class="attempt-badge">第 ${attempt} 次拦截（共${MAX_REGET+1}次机会）</div>` : '';
    const regetBtnHtml = rc < MAX_REGET
        ? `<button class="btn btn-outline" style="margin-top:8px" onclick="regetCode()">🔄 验证码输错了？重新拦截（剩余${MAX_REGET-rc}次）</button>`
        : `<div style="text-align:center;margin-top:8px;font-size:11px;color:#f59e0b;font-weight:700">⚠ 已达最大拦截次数，请认真填写验证码</div>`;

    return renderHeader() + renderSteps(3) + `
        <div class="stage-badge done">✅ 电脑端验证码已获取</div>
        ${attemptBadge}
        <div class="phone-box" style="padding:14px 16px">
            <div class="phone-label">📱 手机号</div>
            <div class="phone-number" style="font-size:20px">${phone}</div>
        </div>
        <div class="code-box">
            <div class="code-label">🔐 电脑端验证码</div>
            <div class="code-value">${code}</div>
            <button class="copy-btn" style="background:#dc2626;border-color:#dc2626" onclick="copyText('${code}',this)">📋 一键复制验证码</button>
        </div>
        <div class="notice notice-success" style="margin-bottom:8px;line-height:1.6">
            <b>🎉 手机+电脑均已就绪</b> 复制红色验证码到电脑Trae完成登录后，点击下方按钮结束。
        </div>
        <button class="btn btn-success" onclick="markViewed()">✅ 登录完成</button>
        ${regetBtnHtml}
    `;
}

// ===== 业务逻辑 =====

async function getPhone() {
    $('mainCard').innerHTML = renderLoading('正在获取手机号');
    try {
        const res = await post('get_phone', {});
        if (res.code !== 0) {
            $('mainCard').innerHTML = renderHeader() + `
                <div class="notice notice-error" style="margin-bottom:10px"><b>❌ ${res.msg}</b></div>
                <div style="font-size:12px;color:#6b7280;text-align:center;margin-bottom:14px;line-height:1.7">
                    系统正在自动重试获取号码，请稍等几秒后点击下方按钮重试
                </div>
                <button class="btn btn-primary" onclick="getPhone()">🔄 重新获取手机号</button>
                <button class="btn btn-outline" style="margin-top:8px" onclick="location.reload()">↩ 刷新页面</button>
            `;
            return;
        }
        currentStage = 1;
        pollCount = 0;
        INIT.phone = res.data.phone;
        INIT.status = res.data.status;
        if (res.data.codes) INIT.codes = res.data.codes;
        if (res.data.reget_count) regetCount = res.data.reget_count;
        renderProperState();
    } catch(e) {
        $('mainCard').innerHTML = renderHeader() + `
            <div class="notice notice-error" style="margin-bottom:10px"><b>❌ 网络连接失败</b></div>
            <div style="font-size:12px;color:#6b7280;text-align:center;margin-bottom:14px">请检查网络连接后重试</div>
            <button class="btn btn-primary" onclick="getPhone()">🔄 重新获取手机号</button>
        `;
    }
}

function renderProperState() {
    stopTimers();
    const s = INIT.status;
    const phone = INIT.phone;
    const codes = INIT.codes || {};

    if (!phone || s === 'pending') {
        $('mainCard').innerHTML = renderWelcome();
        return;
    }

    if (s === 'done') {
        if (codes[2]) $('mainCard').innerHTML = renderPcCode(phone, codes[2], regetCount[2]);
        else if (codes[1]) $('mainCard').innerHTML = renderPhoneCode(phone, codes[1], regetCount[1]);
        else $('mainCard').innerHTML = renderWelcome();
        return;
    }

    if (s === 'mobile_done') {
        // 手机登录已完成，进入电脑端步骤
        currentStage = 2;
        $('mainCard').innerHTML = renderPcStep(phone);
        // 自动激活电脑端监听
        post('start_polling', {}).then(res => {
            if (res.code === 0) {
                if (res.data.reget_count) regetCount = res.data.reget_count;
                if (res.data.stage) currentStage = res.data.stage;
                INIT.status = 'polling';
                pollCount = 0;
                elapsedSec = 0;
                startTimers();
            }
        }).catch(() => {});
        return;
    }

    if (s === 'code_ready') {
        if (codes[2]) $('mainCard').innerHTML = renderPcCode(phone, codes[2], regetCount[2]);
        else if (codes[1]) $('mainCard').innerHTML = renderPhoneCode(phone, codes[1], regetCount[1]);
        else {
            // code_ready但没有code，说明刚进入电脑阶段，显示电脑步骤并自动开始轮询
            $('mainCard').innerHTML = renderPcStep(phone);
            startTimers();
        }
        return;
    }

    if (s === 'polling') {
        // 【关键】polling状态：如果已有当前阶段的验证码，显示验证码；否则显示号码+等待界面并自动轮询
        if (codes[currentStage]) {
            if (currentStage === 1) {
                $('mainCard').innerHTML = renderPhoneCode(phone, codes[currentStage], regetCount[currentStage]);
            } else {
                $('mainCard').innerHTML = renderPcCode(phone, codes[currentStage], regetCount[currentStage]);
            }
        } else {
            // 没有验证码，显示号码+等待界面（根据当前阶段决定显示手机还是电脑步骤）
            if (currentStage === 2) {
                $('mainCard').innerHTML = renderPcStep(phone);
            } else {
                $('mainCard').innerHTML = renderPhoneStep(phone);
            }
            startTimers();
        }
        return;
    }

    if (s === 'got_phone') {
        // 兼容旧状态：立即转为polling
        if (codes[1]) $('mainCard').innerHTML = renderPhoneCode(phone, codes[1], regetCount[1]);
        else {
            $('mainCard').innerHTML = renderPhoneStep(phone);
            startTimers();
        }
        return;
    }

    // 兜底
    if (codes[2]) $('mainCard').innerHTML = renderPcCode(phone, codes[2], regetCount[2]);
    else if (codes[1]) $('mainCard').innerHTML = renderPhoneCode(phone, codes[1], regetCount[1]);
    else if (phone) { $('mainCard').innerHTML = renderPhoneStep(phone); startTimers(); }
    else $('mainCard').innerHTML = renderWelcome();
}

async function startPolling() {
    const btn = document.querySelector('.btn-success');
    if (btn) { btn.disabled = true; btn.textContent = '正在启动...'; }

    try {
        const res = await post('start_polling', {});
        if (res.code !== 0) {
            // 电脑端启动失败，回到电脑步骤页让用户重试
            const isPc = currentStage === 2;
            $('mainCard').innerHTML = renderHeader() + `
                <div class="notice notice-error" style="margin-bottom:10px"><b>❌ ${res.msg}</b></div>
                <button class="btn btn-primary" onclick="startPolling()">🔄 重新尝试</button>
                ${isPc ? '<button class="btn btn-outline" onclick="backToPhoneCode()">↩️ 返回</button>' : ''}
            `;
            return;
        }

        if (res.data.reget_count) regetCount = res.data.reget_count;

        // 后台已缓冲到验证码
        if (res.data.yzm) {
            stopTimers();
            handleCodeReceived(res.data.yzm, res.data.stage || currentStage, res.data.phone, res.data.status);
            return;
        }

        currentStage = res.data.stage || currentStage;
        pollCount = 0;
        elapsedSec = 0;
        INIT.status = 'polling';
        // 显示号码+等待界面（根据阶段选择手机或电脑步骤）
        if (currentStage === 2) {
            $('mainCard').innerHTML = renderPcStep(INIT.phone);
        } else {
            $('mainCard').innerHTML = renderPhoneStep(INIT.phone);
        }
        startTimers();
    } catch(e) {
        $('mainCard').innerHTML = renderHeader() + `
            <div class="notice notice-error"><b>❌ 网络错误</b>请检查网络后重试</div>
            <button class="btn btn-primary" onclick="startPolling()">🔄 重新尝试</button>
        `;
    }
}

function startTimers() {
    stopTimers();
    elapsedSec = 0;
    elapsedTimer = setInterval(updateElapsed, 1000);
    updateElapsed();
    pollTimer = setInterval(pollCode, POLL_INTERVAL_MS);
    pollCode(); // 立即查一次
}

function stopTimers() {
    if (elapsedTimer) { clearInterval(elapsedTimer); elapsedTimer = null; }
    if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
    pollInProgress = false;
}

function updateElapsed() {
    elapsedSec++;
    const el = $('elapsedTime');
    if (el) {
        if (elapsedSec < 60) el.textContent = elapsedSec + 's';
        else el.textContent = Math.floor(elapsedSec/60) + 'm' + (elapsedSec%60) + 's';
    }

    const waitText = $('waitText');
    const waitSub = $('waitSub');
    const troubleshootArea = $('troubleshootArea');
    const regetArea = $('regetArea');

    const stageLabel = currentStage === 1 ? '手机Trae' : '电脑Trae';

    // 分阶段提示（v11.9.6: 60s→120s，给用户更多等待时间）
    if (elapsedSec <= 30) {
        if (waitSub) waitSub.textContent = `请在${stageLabel}中点击"获取验证码"，收到后会有声音提醒`;
    } else if (elapsedSec <= 120) {
        if (waitSub) waitSub.textContent = `仍在等待，请确认已在${stageLabel}点击"获取验证码"按钮`;
        if (troubleshootArea && !troubleshootArea.innerHTML && currentStage === 1) {
            troubleshootArea.innerHTML = `
                <div class="troubleshoot" style="border-color:#f59e0b;background:#fffbeb">
                    <b>💡 小提示：</b>如果Trae提示"发送太频繁"，请等待60秒后再点一次。如果反复收不到验证码，可点击下方按钮拉黑并换号。
                </div>
                <div style="text-align:center;margin-top:8px">
                    <button class="btn btn-outline" style="border-color:#ef4444;color:#ef4444;font-size:14px" onclick="blacklistAndReGetPhone()">🚫 拉黑此号并换号</button>
                </div>
            `;
        }
    } else if (elapsedSec <= 180) {
        if (waitSub) waitSub.textContent = '等待时间较长，请确认操作步骤正确';
        if (troubleshootArea) {
            troubleshootArea.innerHTML = `
                <div class="troubleshoot">
                    <b>🔍 超过120秒未收到？请检查：</b>
                    <ol>
                        <li>是否已在${stageLabel}点击<b>"获取验证码"</b>按钮</li>
                        <li>手机号是否输入正确（${INIT.phone}）</li>
                        <li>Trae是否提示"发送频繁"，请等1分钟后重试</li>
                        <li>手机信号是否正常，能否接收短信</li>
                        <li>请<b>不要关闭本页面</b>，系统正在持续监听</li>
                    </ol>
                </div>
                ${currentStage === 1 ? `
                <div style="text-align:center;margin-top:8px">
                    <button class="btn btn-danger" style="font-size:14px" onclick="blacklistAndReGetPhone()">🚫 拉黑此号并换号</button>
                    <button class="btn btn-outline" style="margin-top:6px;font-size:13px" onclick="reGetPhone()">🔄 仅换号（不拉黑）</button>
                </div>` : ''}
            `;
        }
    } else {
        if (waitSub) waitSub.textContent = '系统仍在持续监听，请耐心等待...';
        if (regetArea) regetArea.style.display = 'block';
    }
}

function handleCodeReceived(code, stage, phone, status) {
    stopTimers();
    notifyCodeArrived();

    if (!INIT.codes) INIT.codes = {};
    INIT.codes[stage] = code;
    INIT.phone = phone || INIT.phone;
    INIT.status = status || INIT.status;
    currentStage = stage;

    if (stage === 1) {
        $('mainCard').innerHTML = renderPhoneCode(INIT.phone, code, regetCount[1]);
    } else {
        $('mainCard').innerHTML = renderPcCode(INIT.phone, code, regetCount[2]);
    }
}

async function pollCode() {
    if (pollInProgress) return;
    pollInProgress = true;
    pollCount++;

    if (pollCount > MAX_POLL) {
        stopTimers();
        const isMobile = currentStage === 1;
        $('mainCard').innerHTML = renderHeader() + `
            <div class="notice notice-error">
                <b>⏰ 验证码获取超时</b>
                等待约12分钟未收到Trae验证码。${isMobile ? '建议拉黑此号并更换新号码。' : '请确认已在电脑Trae点击"获取验证码"，然后重新操作。'}
            </div>
            ${isMobile
                ? '<button class="btn btn-danger" onclick="blacklistAndReGetPhone()">🚫 拉黑并换号</button><button class="btn btn-outline" style="margin-top:8px" onclick="reGetPhone()">🔄 仅换号（不拉黑）</button>'
                : '<button class="btn btn-primary" onclick="backToPcStep()">↩️ 返回电脑步骤重试</button>'}
        `;
        pollInProgress = false;
        return;
    }

    try {
        const res = await get('poll_code');

        if (res.code === 0 && res.data.yzm) {
            if (res.data.reget_count) regetCount = res.data.reget_count;
            handleCodeReceived(res.data.yzm, res.data.stage || currentStage, res.data.phone, res.data.status);
        } else if (res.code === 1) {
            // 后端返回错误（如电脑端超时回退）
            stopTimers();
            const isPc = currentStage === 2;
            $('mainCard').innerHTML = renderHeader() + `
                <div class="notice notice-error" style="margin-bottom:10px"><b>❌ ${res.msg}</b></div>
                ${isPc
                    ? '<button class="btn btn-primary" onclick="backToPcStep()">↩️ 返回电脑步骤重试</button>'
                    : '<button class="btn btn-danger" onclick="blacklistAndReGetPhone()">🚫 拉黑并换号</button><button class="btn btn-outline" style="margin-top:8px" onclick="reGetPhone()">🔄 仅换号（不拉黑）</button>'}
            `;
        }
        // code=0,msg=wait 继续轮询
    } catch(e) {
        // 网络错误，继续重试（不增加pollCount以避免误超时）
        pollCount--;
    }
    pollInProgress = false;
}

function confirmPcStart() {
    showModal({
        title: '💻 继续电脑登录',
        body: '<p style="margin:0 0 8px;font-size:15px;color:#1f2937;line-height:1.6">点此按钮开始接收，然后去电脑 Trae 粘贴号码点发送验证码。</p><p style="margin:0;font-size:12px;color:#64748b;line-height:1.6">浏览器不要关，小窗口挂着即可，验证码会自动显示。</p>',
        confirmText: '▶️ 开始接收电脑验证码',
        cancelText: '↩️ 返回手机验证码',
        onConfirm: function() {
            closeModal();
            startPcPolling();
        },
        onCancel: function() {
            closeModal();
        }
    });
}

function startPcPolling() {
    if (!INIT.codes || !INIT.codes[1]) {
        alert('请先获取手机端验证码并完成手机登录！');
        return;
    }
    stopTitleBlink();
    stopTimers();
    currentStage = 2;
    INIT.status = 'code_ready';
    // 显示电脑步骤界面（带自动轮询动画）
    $('mainCard').innerHTML = renderPcStep(INIT.phone);
    // 调用后端切换到电脑阶段并自动开始轮询
    post('start_polling', {}).then(res => {
        if (res.code === 0) {
            if (res.data.reget_count) regetCount = res.data.reget_count;
            if (res.data.stage) currentStage = res.data.stage;
            INIT.status = 'polling';
            pollCount = 0;
            elapsedSec = 0;
            startTimers();
        } else {
            $('mainCard').innerHTML = renderHeader() + `
                <div class="notice notice-error" style="margin-bottom:10px"><b>❌ ${res.msg}</b></div>
                <button class="btn btn-primary" onclick="confirmPcStart()">🔄 重新尝试</button>
                <button class="btn btn-outline" style="margin-top:8px" onclick="backToPhoneCode()">↩️ 返回手机验证码</button>
            `;
        }
    }).catch(() => {
        // 【v10.2修复】网络错误时不盲目启动轮询，显示重试按钮
        $('mainCard').innerHTML = renderHeader() + `
            <div class="notice notice-error" style="margin-bottom:10px">
                <b>❌ 网络连接失败</b>
                无法启动电脑端验证码监听，请检查网络后重试。
            </div>
            <button class="btn btn-primary" onclick="confirmPcStart()">🔄 重新尝试</button>
            <button class="btn btn-outline" style="margin-top:8px" onclick="backToPhoneCode()">↩️ 返回手机验证码</button>
        `;
    });
}

function goToPcStep() {
    if (!INIT.codes || !INIT.codes[1]) {
        alert('请先获取手机端验证码并完成手机登录！');
        return;
    }
    confirmPcStart();
}

function backToPhoneCode() {
    if (INIT.codes && INIT.codes[1]) {
        currentStage = 1;
        $('mainCard').innerHTML = renderPhoneCode(INIT.phone, INIT.codes[1], regetCount[1]);
    } else {
        renderProperState();
    }
}

function backToPcStep() {
    stopTimers();
    currentStage = 2;
    INIT.status = 'polling';
    $('mainCard').innerHTML = renderPcStep(INIT.phone);
    // 确保后端在电脑阶段轮询状态
    post('start_polling', {}).then(res => {
        if (res.code === 0 && res.data.reget_count) regetCount = res.data.reget_count;
    }).catch(()=>{});
    pollCount = 0;
    elapsedSec = 0;
    startTimers();
}

async function markViewed() {
    await post('mark_viewed');
    location.reload();
}

async function finishMobileOnly() {
    if (!confirm('确定已用手机登录成功了吗？\n\n手机号将继续保留，你可以随时用同一手机号继续电脑端登录。')) return;
    stopTimers();
    stopTitleBlink();
    try {
        const res = await post('finish_mobile_only');
        if (res.code === 0) {
            INIT.status = 'mobile_done';
            goToPcStep();
        } else {
            alert(res.msg || '操作失败，请重试');
        }
    } catch(e) {
        alert('网络错误，请重试');
    }
}

async function reGetPhone() {
    stopTimers();
    stopTitleBlink();
    $('mainCard').innerHTML = renderLoading('正在更换号码');
    try {
        await post('cancel_phone');
        const res = await post('get_phone', {});
        if (res.code !== 0) {
            $('mainCard').innerHTML = renderHeader() + `
                <div class="notice notice-error" style="margin-bottom:10px"><b>❌ ${res.msg}</b></div>
                <div style="font-size:12px;color:#6b7280;text-align:center;margin-bottom:14px;line-height:1.7">
                    系统正在自动重试获取号码，请稍等几秒后点击按钮重试
                </div>
                <button class="btn btn-primary" onclick="reGetPhone()">🔄 重新获取号码</button>
                <button class="btn btn-outline" style="margin-top:8px" onclick="location.reload()">↩ 返回</button>
            `;
            return;
        }
        currentStage = 1;
        pollCount = 0;
        INIT.phone = res.data.phone;
        INIT.status = res.data.status;
        INIT.codes = res.data.codes || {};
        if (res.data.reget_count) regetCount = res.data.reget_count;
        else regetCount = {1:0, 2:0};
        renderProperState();
    } catch(e) {
        $('mainCard').innerHTML = renderHeader() + `
            <div class="notice notice-error" style="margin-bottom:10px"><b>❌ 网络连接失败</b></div>
            <div style="font-size:12px;color:#6b7280;text-align:center;margin-bottom:14px">请检查网络连接后重试</div>
            <button class="btn btn-primary" onclick="reGetPhone()">🔄 重新获取号码</button>
        `;
    }
}

async function blacklistAndReGetPhone() {
    if (!confirm('确定要拉黑当前号码并更换新号码吗？\n\n拉黑后该号码将不再被分配，适用于收不到验证码的情况。')) return;
    stopTimers();
    stopTitleBlink();
    $('mainCard').innerHTML = renderLoading('正在拉黑号码并更换');
    try {
        await post('blacklist_phone');
        const res = await post('get_phone', {});
        if (res.code !== 0) {
            $('mainCard').innerHTML = renderHeader() + `
                <div class="notice notice-error" style="margin-bottom:10px"><b>❌ ${res.msg}</b></div>
                <div style="font-size:12px;color:#6b7280;text-align:center;margin-bottom:14px;line-height:1.7">
                    号码已拉黑，正在自动获取新号码，请稍等几秒后点击按钮重试
                </div>
                <button class="btn btn-primary" onclick="getPhone()">🔄 重新获取手机号</button>
                <button class="btn btn-outline" style="margin-top:8px" onclick="location.reload()">↩ 返回</button>
            `;
            return;
        }
        currentStage = 1;
        pollCount = 0;
        INIT.phone = res.data.phone;
        INIT.status = res.data.status;
        INIT.codes = res.data.codes || {};
        if (res.data.reget_count) regetCount = res.data.reget_count;
        else regetCount = {1:0, 2:0};
        renderProperState();
    } catch(e) {
        $('mainCard').innerHTML = renderHeader() + `
            <div class="notice notice-error" style="margin-bottom:10px"><b>❌ 网络连接失败</b></div>
            <div style="font-size:12px;color:#6b7280;text-align:center;margin-bottom:14px">请检查网络连接后重试</div>
            <button class="btn btn-primary" onclick="getPhone()">🔄 重新获取手机号</button>
        `;
    }
}

async function regetCode() {
    stopTimers();
    stopTitleBlink();
    $('mainCard').innerHTML = renderLoading('正在重新开启拦截');

    try {
        const res = await post('reget_code', {});
        if (res.code !== 0) {
            $('mainCard').innerHTML = renderHeader() + `
                <div class="notice notice-error" style="margin-bottom:10px"><b>❌ ${res.msg}</b></div>
                <button class="btn btn-outline" onclick="renderProperState()">↩️ 返回</button>
            `;
            return;
        }

        if (res.data.reget_count) regetCount = res.data.reget_count;
        currentStage = res.data.stage || currentStage;
        pollCount = 0;
        elapsedSec = 0;
        INIT.status = 'polling';
        // 清除当前阶段的旧验证码
        if (INIT.codes) delete INIT.codes[currentStage];

        // 显示号码+等待界面（根据阶段）
        if (currentStage === 2) {
            $('mainCard').innerHTML = renderPcStep(INIT.phone);
        } else {
            $('mainCard').innerHTML = renderPhoneStep(INIT.phone);
        }
        startTimers();
    } catch(e) {
        $('mainCard').innerHTML = renderHeader() + `
            <div class="notice notice-error"><b>❌ 网络错误，请重试</b></div>
            <button class="btn btn-outline" onclick="regetCode()">🔄 重新尝试</button>
        `;
    }
}

// ===== 页面关闭/离开时自动释放号码 =====
// 【bug修复】用户关闭页面或切走后，号码一直挂在鲨鱼平台导致"取号已超限A"。
// 使用 pagehide + sendBeacon 保证请求在页面卸载时仍能发出。
let _releasedOnUnload = false;
function releaseOnUnload() {
    if (_releasedOnUnload) return;
    // 仅在持有号码(polling/got_phone)时释放，避免无意义请求
    if (INIT && INIT.status && (INIT.status === 'polling' || INIT.status === 'got_phone')) {
        _releasedOnUnload = true;
        try {
            const fd = new FormData();
            fd.append('csrf', CSRF);
            // sendBeacon 不受页面卸载影响，可靠送达
            navigator.sendBeacon(`?action=cancel_phone&token=${encodeURIComponent(TOKEN)}`, fd);
        } catch(e) {}
    }
}
window.addEventListener('pagehide', releaseOnUnload);
window.addEventListener('beforeunload', releaseOnUnload);
// 移动端切后台超过一定时间也视为离开（部分浏览器 pagehide 不触发）
// 90秒与服务端 STALE_POLL_SEC 一致；用户正常切到Trae点"获取验证码"再切回通常<30秒，不会误杀
document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') {
        setTimeout(() => {
            if (document.visibilityState === 'hidden') releaseOnUnload();
        }, 90000);
    }
});

// ===== 页面初始化 =====
function init() {
    renderProperState();
}

init();
</script>
<!-- 右下角悬浮按钮 -->
<div class="float-btns">
<button class="float-btn float-order" onclick="openOrderModal()">📋 查询订单</button>
</div>
<!-- 订单查询弹窗 -->
<div class="order-modal-overlay" id="orderOverlay" onclick="if(event.target===this)closeOrderModal()">
<div class="order-modal">
<button class="modal-close-x" onclick="closeOrderModal()">×</button>
<h3>查询支付宝订单</h3>
<input type="text" id="orderInput" placeholder="输入订单号 / 支付宝交易号 / Token" autocomplete="off">
<div class="modal-btns">
<button class="modal-query" onclick="queryOrder()">查询</button>
<button class="modal-close" onclick="closeOrderModal()">关闭</button>
</div>
<div class="order-result" id="orderResult"></div>
</div>
</div>

<!-- 通用弹窗容器 -->
<div id="universalModal" style="display:none;z-index:10000;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.5);align-items:center;justify-content:center;padding:20px">
    <div style="background:#fff;border-radius:12px;max-width:360px;width:100%;padding:24px;box-shadow:0 20px 60px rgba(0,0,0,0.3);position:relative">
        <button onclick="closeModal()" style="position:absolute;top:12px;right:12px;background:none;border:none;font-size:22px;cursor:pointer;color:#9ca3af;padding:0;width:28px;height:28px;line-height:28px;text-align:center">×</button>
        <h3 id="modalTitle" style="margin:0 0 12px;font-size:17px;color:#1f2937"></h3>
        <div id="modalBody" style="margin-bottom:20px"></div>
        <div id="modalButtons" style="display:flex;gap:10px;flex-wrap:wrap"></div>
    </div>
</div>

<script>
// 通用弹窗函数
var _modalCallbacks = {};
function showModal(opts) {
    var modal = document.getElementById('universalModal');
    document.getElementById('modalTitle').textContent = opts.title || '';
    document.getElementById('modalBody').innerHTML = opts.body || '';
    var btns = document.getElementById('modalButtons');
    btns.innerHTML = '';
    _modalCallbacks = {};

    if (opts.cancelText) {
        var cancelBtn = document.createElement('button');
        cancelBtn.textContent = opts.cancelText;
        cancelBtn.style.cssText = 'flex:1;min-width:100px;padding:10px 16px;border:1px solid #d1d5db;background:#fff;border-radius:8px;font-size:14px;cursor:pointer;color:#4b5563';
        cancelBtn.onmouseover = function(){this.style.background='#f9fafb'};
        cancelBtn.onmouseout = function(){this.style.background='#fff'};
        cancelBtn.onclick = function(){ if (opts.onCancel) opts.onCancel(); };
        btns.appendChild(cancelBtn);
    }

    if (opts.confirmText) {
        var confirmBtn = document.createElement('button');
        confirmBtn.textContent = opts.confirmText;
        confirmBtn.style.cssText = 'flex:1;min-width:100px;padding:10px 16px;border:none;background:linear-gradient(135deg,#667eea,#764ba2);color:#fff;border-radius:8px;font-size:14px;cursor:pointer;font-weight:500';
        confirmBtn.onmouseover = function(){this.style.opacity='0.9'};
        confirmBtn.onmouseout = function(){this.style.opacity='1'};
        confirmBtn.onclick = function(){ if (opts.onConfirm) opts.onConfirm(); };
        btns.appendChild(confirmBtn);
    }

    modal.style.display = 'flex';
}
function closeModal() {
    document.getElementById('universalModal').style.display = 'none';
}
function confirmMobileStart() {
    showModal({
        title: '📱 获取手机号',
        body: '<p style="margin:0 0 8px;font-size:15px;color:#1f2937;line-height:1.6">点此按钮获取手机号，获取后粘贴到手机 Trae App 点发送验证码。</p><p style="margin:0;font-size:12px;color:#64748b;line-height:1.6">浏览器不要关，小窗口挂着即可，验证码会自动显示。</p>',
        confirmText: '✅ 获取手机号',
        cancelText: '💻 我先在电脑上登录的',
        onConfirm: function() {
            closeModal();
            getPhone();
        },
        onCancel: function() {
            closeModal();
            showModal({
                title: '📱→💻 请先完成手机登录',
                body: '<p style="margin:0;font-size:14px;color:#1f2937;line-height:1.8">Trae 用手机验证码登录就是<b>自动注册</b>，请先在手机上登录完成，再用同一账号登录电脑。</p>',
                confirmText: '✅ 我知道了',
                onConfirm: closeModal
            });
        }
    });
}
function goToSwitchDevice(){
    // 跳转到换设备登录页面
    var currentUrl=window.location.href;
    var switchUrl=currentUrl.replace(/get\.php/,'switch.php');
    if(switchUrl===currentUrl){
        switchUrl='switch.php'+window.location.search;
    }
    window.location.href=switchUrl;
}
function openOrderModal(){
document.getElementById('orderOverlay').classList.add('show');
document.getElementById('orderInput').value='';
document.getElementById('orderInput').focus();
var r=document.getElementById('orderResult');
r.className='order-result';r.textContent='';
}
function closeOrderModal(){
document.getElementById('orderOverlay').classList.remove('show');
}
function copyOrderLink(url,btn){
    if(navigator.clipboard&&window.isSecureContext){
        navigator.clipboard.writeText(url).then(function(){btn.textContent='已复制';btn.classList.add('copied');setTimeout(function(){btn.textContent='复制';btn.classList.remove('copied')},1500)});
    }else{
        var t=document.createElement('textarea');t.value=url;t.style.position='fixed';t.style.opacity=0;document.body.appendChild(t);t.select();document.execCommand('copy');document.body.removeChild(t);btn.textContent='已复制';btn.classList.add('copied');setTimeout(function(){btn.textContent='复制';btn.classList.remove('copied')},1500);
    }
}
function queryOrder(){
var inp=document.getElementById('orderInput');
var oid=inp.value.trim();
var r=document.getElementById('orderResult');
if(!oid){r.className='order-result error';r.textContent='请输入订单号/交易号/Token';return;}
r.className='order-result';r.textContent='查询中...';
fetch('?action=query_order&q='+encodeURIComponent(oid))
.then(function(res){return res.json();})
.then(function(d){
if(d.code!==0){r.className='order-result error';r.textContent=d.msg||'查询失败';return;}
var s=d.data;
var statusMap={'WAIT_BUYER_PAY':'⏳ 等待支付','TRADE_SUCCESS':'✅ 已支付','TRADE_FINISHED':'✅ 已完成','TRADE_CLOSED':'❌ 已关闭'};
var st=statusMap[s.status]||s.status;
var html='<b>订单号：</b>'+s.out_trade_no+'<br><b>金额：</b>'+s.total_amount+'元<br><b>状态：</b>'+st;
if(s.paid_at) html+='<br><b>支付时间：</b>'+s.paid_at;
if(s.gift_count&&s.gift_count>0){
    html+='<br><b style="color:#059669">🎁 赠送：</b>'+s.gift_count+'个（'+(s.bonus_label||'促销')+'）';
    html+='<br><b>实发数量：</b>'+(s.total_links||s.link_details.length||s.links.length)+'个（购买'+s.quantity+'+赠送'+s.gift_count+'）';
}
if(s.link_details&&s.link_details.length>0){
    html+='<hr style="margin:8px 0;border:none;border-top:1px solid #e2e8f0"><b>📋 取卡链接详情（'+s.link_details.length+'个）：</b>';
    s.link_details.forEach(function(ld){
        var isGift=ld.index>s.quantity;
        html+='<div class="order-link-item"'+(isGift?' style="border-color:#6ee7b7;background:#f0fdf4"':'')+'>';
        html+='<div class="ol-num">#'+ld.index+' '+(isGift?'<span style="font-size:11px;color:#10b981;font-weight:700">🎁 赠送</span> ':'')+(ld.status?'<span style="font-size:11px;color:#64748b">('+ld.status+')</span>':'')+'</div>';
        html+='<div class="ol-url">'+ld.url+'</div>';
        html+='<button class="ol-copy" onclick="copyOrderLink(\''+ld.url.replace(/'/g,"\\'")+'\',this)">复制链接</button>';
        if(ld.phone){html+='<div class="ol-row"><span class="ol-label">手机号：</span><span class="ol-val">'+ld.phone+'</span></div>';}
        if(ld.code1){html+='<div class="ol-row"><span class="ol-label">手机验证码：</span><span class="ol-val code">'+ld.code1+'</span></div>';}
        if(ld.code2){html+='<div class="ol-row"><span class="ol-label">电脑验证码：</span><span class="ol-val code">'+ld.code2+'</span></div>';}
        html+='</div>';
    });
}else if(s.links&&s.links.length>0){
    html+='<br><b>取卡链接：</b>'+s.links.length+'个';
}
r.className='order-result success';r.innerHTML=html;
})
.catch(function(){r.className='order-result error';r.textContent='网络错误，请重试';});
}
document.getElementById('orderInput').addEventListener('keydown',function(e){if(e.key==='Enter')queryOrder();});
</script>
</body>
</html>
