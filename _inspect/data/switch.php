<?php
/**
 * 换设备登录页面 v1.0
 *
 * 功能：
 * 1. 用户输入已成功获取过验证码的手机号
 * 2. 系统重新从豪猪获取该号码并开启短信拦截
 * 3. 实时轮询显示新验证码
 * 4. 最多可重新拦截2次（共3次机会）
 *
 * 入口：主页右上角"换设备入口"按钮
 */
ob_start();
require_once __DIR__ . '/index.php';
ob_end_clean();

$csrf = csrf_token();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,user-scalable=no">
<title>换设备登录 - <?=e(SITE_NAME)?></title>
<style>
*{margin:0;padding:0;box-sizing:border-box;-webkit-tap-highlight-color:transparent}
body{font-family:-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",sans-serif;background:linear-gradient(135deg,#10b981 0%,#059669 40%,#667eea 100%);min-height:100vh;padding:12px;padding-bottom:40px;display:flex;justify-content:center}
.container{width:100%;max-width:500px}
.card{background:rgba(255,255,255,.98);border-radius:24px;padding:28px 20px;box-shadow:0 30px 80px rgba(0,0,0,.2);animation:fadeUp .5s ease}
@keyframes fadeUp{from{opacity:0;transform:translateY(30px)}to{opacity:1;transform:translateY(0)}}
@keyframes pulse{0%,100%{box-shadow:0 0 0 0 rgba(16,185,129,.4)}50%{box-shadow:0 0 0 12px rgba(16,185,129,0)}}
@keyframes spin{to{transform:rotate(360deg)}}
@keyframes glow{0%,100%{box-shadow:0 0 20px rgba(220,38,38,.15)}50%{box-shadow:0 0 40px rgba(220,38,38,.35)}}
@keyframes liveBlink{0%,100%{opacity:1}50%{opacity:.3}}
@keyframes shake{0%,100%{transform:translateX(0)}20%,60%{transform:translateX(-4px)}40%,80%{transform:translateX(4px)}}

.header{text-align:center;margin-bottom:20px}
.logo{width:60px;height:60px;background:linear-gradient(135deg,#10b981,#059669);border-radius:16px;display:flex;align-items:center;justify-content:center;margin:0 auto 12px;font-size:28px;box-shadow:0 10px 25px rgba(16,185,129,.35)}
h1{font-size:20px;color:#1a202c;margin-bottom:4px;font-weight:800}
.subtitle{font-size:12px;color:#94a3b8;font-weight:500;line-height:1.6}

/* 输入页 */
.input-section{margin-bottom:16px}
.input-label{font-size:13px;color:#475569;font-weight:700;margin-bottom:8px;display:block}
.input-wrap{position:relative}
.phone-input{width:100%;padding:16px 16px 16px 48px;border:2px solid #e2e8f0;border-radius:14px;font-size:18px;font-weight:600;color:#1a202c;background:#f8fafc;transition:all .2s;letter-spacing:1px}
.phone-input:focus{outline:none;border-color:#10b981;background:#fff;box-shadow:0 0 0 4px rgba(16,185,129,.1)}
.phone-input::placeholder{color:#cbd5e1;font-weight:400;font-size:15px}
.input-icon{position:absolute;left:16px;top:50%;transform:translateY(-50%);font-size:20px;opacity:.6}

.notice{border-radius:12px;padding:12px 14px;margin-bottom:14px;font-size:12px;line-height:1.7}
.notice-info{background:linear-gradient(135deg,#ecfdf5,#d1fae5);border:2px solid #6ee7b7;color:#065f46}
.notice-warn{background:linear-gradient(135deg,#fffbeb,#fef3c7);border:2px solid #fcd34d;color:#92400e}
.notice-error{background:linear-gradient(135deg,#fef2f2,#fee2e2);border:2px solid #fca5a5;color:#991b1b;animation:shake .5s ease}
.notice > b{display:block;margin-bottom:4px;font-size:14px;font-weight:800}

.btn{display:block;width:100%;padding:15px;border:none;border-radius:14px;font-size:16px;font-weight:800;cursor:pointer;transition:all .2s;text-align:center;letter-spacing:.5px}
.btn-primary{background:linear-gradient(135deg,#10b981,#059669);color:#fff;box-shadow:0 8px 25px rgba(16,185,129,.35)}
.btn-primary:hover:not(:disabled){transform:translateY(-2px);box-shadow:0 12px 35px rgba(16,185,129,.5)}
.btn-primary:active:not(:disabled){transform:scale(.97)}
.btn-primary:disabled{background:#cbd5e1;cursor:not-allowed;box-shadow:none;transform:none;opacity:.7}
.btn-outline{background:#fff;border:2px solid #e2e8f0;color:#475569;margin-top:10px;font-weight:700}
.btn-outline:hover{border-color:#10b981;color:#10b981;background:#f0fdf4}
.btn-danger{background:linear-gradient(135deg,#ef4444,#dc2626);color:#fff;box-shadow:0 8px 25px rgba(239,68,68,.3);margin-top:10px}
.btn-danger:hover:not(:disabled){transform:translateY(-2px);box-shadow:0 12px 35px rgba(239,68,68,.5)}

/* 轮询等待页 */
.waiting-section{text-align:center}
.waiting-icon{width:80px;height:80px;margin:0 auto 16px;position:relative}
.waiting-icon .ring{position:absolute;inset:0;border:4px solid #e2e8f0;border-top-color:#10b981;border-radius:50%;animation:spin 1s linear infinite}
.waiting-icon .emoji{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;font-size:32px}
.waiting-title{font-size:18px;color:#1a202c;font-weight:800;margin-bottom:6px}
.waiting-desc{font-size:13px;color:#64748b;margin-bottom:16px;line-height:1.7}
.waiting-timer{display:inline-flex;align-items:center;gap:6px;background:#f0fdf4;border:2px solid #6ee7b7;border-radius:20px;padding:6px 16px;font-size:13px;color:#065f46;font-weight:700;margin-bottom:16px}
.waiting-timer .dot{width:8px;height:8px;background:#10b981;border-radius:50%;animation:liveBlink 1.2s infinite}
.waiting-phone{background:linear-gradient(135deg,#10b981,#059669);border-radius:14px;padding:16px;text-align:center;color:#fff;margin-bottom:14px;box-shadow:0 6px 20px rgba(16,185,129,.25)}
.waiting-phone .label{font-size:11px;opacity:.9;margin-bottom:6px;letter-spacing:1px;font-weight:600}
.waiting-phone .num{font-size:24px;font-weight:800;letter-spacing:2px;font-family:monospace}

/* 验证码展示 */
.code-box{background:linear-gradient(135deg,#fef2f2,#fee2e2);border:3px solid #f87171;border-radius:16px;padding:24px 16px;text-align:center;margin-bottom:14px;animation:glow 2s ease-in-out infinite}
.code-label{font-size:14px;color:#dc2626;margin-bottom:12px;font-weight:800;letter-spacing:1px}
.code-value{font-size:52px;font-weight:900;color:#dc2626;letter-spacing:10px;font-family:monospace;margin-bottom:14px;text-shadow:0 3px 12px rgba(220,38,38,.25);animation:fadeUp .5s ease}
.copy-btn{background:rgba(220,38,38,.1);border:2px solid rgba(220,38,38,.2);color:#dc2626;padding:8px 24px;border-radius:20px;font-size:13px;font-weight:700;cursor:pointer;transition:all .2s}
.copy-btn:hover{background:rgba(220,38,38,.15);transform:scale(1.02)}
.copy-btn.copied{background:rgba(16,185,129,.9);border-color:rgba(16,185,129,.9);color:#fff}

/* 重新拦截区域 */
.reget-section{margin-top:12px}
.reget-info{font-size:12px;color:#64748b;text-align:center;margin-top:10px}
.reget-count{display:inline-flex;gap:4px;margin-top:6px}
.reget-dot{width:10px;height:10px;border-radius:50%;background:#e2e8f0}
.reget-dot.used{background:#10b981}
.reget-dot.current{background:#f59e0b;animation:pulse 1.5s infinite}

.footer{text-align:center;margin-top:18px;font-size:11px;color:rgba(255,255,255,.55)}
.footer a{color:rgba(255,255,255,.75);text-decoration:none}
.footer a:hover{color:rgba(255,255,255,.95)}
.top-right-btns{position:fixed;top:14px;right:14px;z-index:9998;display:flex;gap:8px}
.top-right-btn{display:flex;align-items:center;gap:4px;padding:8px 14px;border-radius:20px;border:none;font-size:13px;font-weight:600;cursor:pointer;text-decoration:none;color:#fff;box-shadow:0 4px 14px rgba(0,0,0,.25);transition:all .3s;white-space:nowrap}
.top-right-btn:hover{transform:translateY(-1px);box-shadow:0 6px 20px rgba(0,0,0,.35)}
.top-right-cs{background:linear-gradient(135deg,#667eea,#764ba2)}

.toast{position:fixed;top:20px;left:50%;transform:translateX(-50%) translateY(-80px);background:#1a202c;color:#fff;padding:12px 22px;border-radius:10px;font-size:13px;box-shadow:0 8px 30px rgba(0,0,0,.3);z-index:9999;transition:transform .35s cubic-bezier(.16,1,.3,1);max-width:90vw;text-align:center}
.toast.show{transform:translateX(-50%) translateY(0)}
.toast.err{background:#dc2626}
.toast.ok{background:#10b981}

.hidden{display:none!important}

/* 小屏适配（≤359px 如iPhone SE/小屏安卓）：验证码52px+10px字距会溢出约29px，缩小字号 */
@media (max-width:359px){
.code-value{font-size:40px;letter-spacing:6px}
.phone-input{font-size:17px}
h1{font-size:18px}
}
</style>
</head>
<body>
<div class="top-right-btns">
<a class="top-right-btn top-right-cs" href="https://qun.qq.com/universal-share/share?ac=1&authKey=f2sUOhZmQEyCKhmlY3Djl7FxFUOmErSsPCOhQUNq7XXL%2BCJDnaxdDlU4jMG7M%2BD1&busi_data=eyJncm91cENvZGUiOiI5NTcwODkzOTQiLCJ0b2tlbiI6ImlsYm9VdEN0Zjh1eW9TVFBsczZ5MGozb1BjREliajZ3WllBcWtjeEliZlQzeFlzazhISlF2WWd3WUVYQUF0dE8iLCJ1aW4iOiIyNjI0MzMyNjM5In0%3D&data=mCZcT8Epe_e-CZ0fg-d9mAUdeJ6EAm8ZU8sG4MXlfQEQ0V8CttiOUxiIrjsQyC-kpr1xfABXC993hlvLF3xQaA&svctype=4&tempid=h5_group_info" target="_blank" rel="nofollow">💬 联系客服</a>
</div>
<div class="container">
<div class="card">
    <div class="header">
        <div class="logo">🔄</div>
        <h1>换设备登录</h1>
        <div class="subtitle">输入已获取过验证码的手机号，重新拦截验证码</div>
    </div>

    <!-- 阶段1：输入手机号 -->
    <div id="inputStage">
        <div class="notice notice-info">
            <b>📋 使用说明</b>
            输入您之前在本平台<b>成功获取过验证码</b>的手机号，系统将重新为您拦截新的验证码。每次最多可重新拦截<b>2次</b>（共3次机会）。
        </div>

        <div class="input-section">
            <label class="input-label">📱 请输入您的手机号</label>
            <div class="input-wrap">
                <span class="input-icon">📱</span>
                <input type="tel" class="phone-input" id="phoneInput" placeholder="请输入11位手机号" maxlength="11" autocomplete="off" inputmode="numeric">
            </div>
        </div>

        <div id="inputError"></div>

        <button class="btn btn-primary" id="startBtn" onclick="startSwitch()">
            <span id="startBtnText">🚀 开始拦截验证码</span>
        </button>
    </div>

    <!-- 阶段2：等待验证码 -->
    <div id="waitingStage" class="hidden">
        <div class="waiting-section">
            <div class="waiting-icon">
                <div class="ring"></div>
                <div class="emoji">📱</div>
            </div>
            <div class="waiting-title" id="waitingTitle">正在拦截验证码...</div>
            <div class="waiting-desc" id="waitingDesc">请在新的设备上使用下方手机号登录Trae，系统将自动拦截验证码</div>
            <div class="waiting-timer"><span class="dot"></span>已等待 <span id="waitTime">0</span> 秒</div>
            <div class="waiting-phone">
                <div class="label">拦截手机号</div>
                <div class="num" id="waitPhone">---</div>
            </div>
            <div id="waitingNotice"></div>
        </div>
    </div>

    <!-- 阶段3：验证码展示 -->
    <div id="codeStage" class="hidden">
        <div class="header" style="margin-bottom:16px">
            <div class="logo" style="background:linear-gradient(135deg,#10b981,#059669)">✅</div>
            <h1>验证码已获取</h1>
        </div>
        <div class="waiting-phone" style="background:linear-gradient(135deg,#10b981,#059669)">
            <div class="label">手机号</div>
            <div class="num" id="codePhone">---</div>
        </div>
        <div class="code-box">
            <div class="code-label">🔐 您的验证码</div>
            <div class="code-value" id="codeValue">------</div>
            <button class="copy-btn" id="copyBtn" onclick="copyCode()">📋 复制验证码</button>
        </div>
        <div class="reget-section">
            <button class="btn btn-danger" id="regetBtn" onclick="regetCode()">
                🔄 重新拦截验证码
            </button>
            <div class="reget-info">
                剩余重新拦截次数
                <div class="reget-count" id="regetDots"></div>
            </div>
        </div>
    </div>
</div>
<div class="footer">
    © <?=date('Y')?> <?=e(SITE_NAME)?> · <a href="<?=e(site_url())?>">返回首页</a>
</div>
</div>
<div class="toast" id="toast"></div>

<script>
var csrf = '<?=$csrf?>';
var sessionId = null;
var currentPhone = '';
var pollTimer = null;
var waitTimer = null;
var waitSeconds = 0;
var regetCount = 0;
var maxReget = 2;
var currentCode = '';

// ========== 工具函数 ==========
function showToast(msg, type) {
    var t = document.getElementById('toast');
    t.textContent = msg;
    t.className = 'toast show' + (type === 'err' ? ' err' : type === 'ok' ? ' ok' : '');
    setTimeout(function(){ t.className = 'toast'; }, 3000);
}

function showNotice(containerId, type, html) {
    var el = document.getElementById(containerId);
    if (!el) return;
    el.innerHTML = '<div class="notice notice-' + type + '">' + html + '</div>';
}

function clearNotice(containerId) {
    var el = document.getElementById(containerId);
    if (el) el.innerHTML = '';
}

// ========== 阶段切换 ==========
function showStage(stage) {
    document.getElementById('inputStage').classList.toggle('hidden', stage !== 'input');
    document.getElementById('waitingStage').classList.toggle('hidden', stage !== 'waiting');
    document.getElementById('codeStage').classList.toggle('hidden', stage !== 'code');
}

// ========== 开始拦截 ==========
function startSwitch() {
    var phone = document.getElementById('phoneInput').value.trim().replace(/\D/g, '');
    if (phone.length < 11) {
        showToast('请输入正确的11位手机号', 'err');
        return;
    }

    var btn = document.getElementById('startBtn');
    btn.disabled = true;
    document.getElementById('startBtnText').textContent = '⏳ 正在获取号码...';
    clearNotice('inputError');

    fetch('?action=switch_start', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'phone=' + encodeURIComponent(phone) + '&csrf=' + encodeURIComponent(csrf)
    })
    .then(function(r){ return r.json(); })
    .then(function(d) {
        btn.disabled = false;
        document.getElementById('startBtnText').textContent = '🚀 开始拦截验证码';
        if (d.code !== 0) {
            showNotice('inputError', 'error', '<b>❌ ' + (d.msg || '操作失败') + '</b>');
            return;
        }
        sessionId = d.data.session_id;
        currentPhone = d.data.phone;
        regetCount = d.data.reget_count || 0;
        csrf = d.data.csrf || csrf;

        // 如果已有验证码（恢复会话），直接展示
        if (d.data.status === 'code_ready' && d.data.code) {
            currentCode = d.data.code;
            showCodeStage(d.data.code, d.data.phone);
            return;
        }

        // 进入等待阶段
        showStage('waiting');
        document.getElementById('waitPhone').textContent = currentPhone;
        waitSeconds = 0;
        startWaitTimer();
        startPolling();
    })
    .catch(function(err) {
        btn.disabled = false;
        document.getElementById('startBtnText').textContent = '🚀 开始拦截验证码';
        showNotice('inputError', 'error', '<b>❌ 网络错误</b>请检查网络后重试');
    });
}

// ========== 等待计时器 ==========
function startWaitTimer() {
    stopWaitTimer();
    waitSeconds = 0;
    document.getElementById('waitTime').textContent = '0';
    waitTimer = setInterval(function() {
        waitSeconds++;
        document.getElementById('waitTime').textContent = waitSeconds;
        // 超过60秒提示
        if (waitSeconds === 60) {
            showNotice('waitingNotice', 'warn', '<b>⏰ 已等待60秒</b>请确认已在新设备上使用此手机号登录Trae，并触发了发送验证码');
        }
        if (waitSeconds === 120) {
            showNotice('waitingNotice', 'warn', '<b>⏰ 已等待120秒</b>如长时间未收到验证码，可点击"重新拦截"按钮重试');
        }
    }, 1000);
}

function stopWaitTimer() {
    if (waitTimer) { clearInterval(waitTimer); waitTimer = null; }
}

// ========== 轮询验证码 ==========
function startPolling() {
    stopPolling();
    pollOnce();
    pollTimer = setInterval(pollOnce, 1500); // v10.6: 2s→1.5s
}

function stopPolling() {
    if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
}

function pollOnce() {
    if (!sessionId) return;
    fetch('?action=switch_poll&session_id=' + encodeURIComponent(sessionId))
    .then(function(r){ return r.json(); })
    .then(function(d) {
        if (d.code === 0 && d.data.status === 'code_ready' && d.data.yzm) {
            stopPolling();
            stopWaitTimer();
            currentCode = d.data.yzm;
            regetCount = d.data.reget_count || 0;
            showCodeStage(d.data.yzm, d.data.phone);
        } else if (d.code === 1) {
            // 超时或错误
            stopPolling();
            stopWaitTimer();
            showNotice('waitingNotice', 'error', '<b>❌ ' + (d.msg || '拦截失败') + '</b>请点击下方按钮重试');
            // 显示重新拦截按钮
            var waitingStage = document.getElementById('waitingStage');
            var existingBtn = document.getElementById('timeoutRegetBtn');
            if (!existingBtn) {
                var btn = document.createElement('button');
                btn.id = 'timeoutRegetBtn';
                btn.className = 'btn btn-danger';
                btn.style.marginTop = '14px';
                btn.textContent = '🔄 重新拦截验证码';
                btn.onclick = function() { regetCode(); };
                waitingStage.querySelector('.waiting-section').appendChild(btn);
            }
            if (d.data && d.data.reget_count !== undefined) {
                regetCount = d.data.reget_count;
            }
        }
        // code === 0 && wait: 继续等待
    })
    .catch(function(err) {
        // 网络错误，不中断轮询
    });
}

// ========== 展示验证码 ==========
function showCodeStage(code, phone) {
    showStage('code');
    document.getElementById('codeValue').textContent = code;
    document.getElementById('codePhone').textContent = phone || currentPhone;
    currentCode = code;

    // 更新重新拦截按钮状态
    updateRegetUI();

    // 声音提醒
    playBeep();
    // 标题闪烁
    flashTitle('✅ 验证码已获取！');
}

function updateRegetUI() {
    var remaining = maxReget - regetCount;
    var btn = document.getElementById('regetBtn');
    var dots = document.getElementById('regetDots');

    // 更新按钮
    if (remaining <= 0) {
        btn.disabled = true;
        btn.textContent = '🚫 已用完重新拦截次数';
        btn.style.opacity = '0.5';
        btn.style.cursor = 'not-allowed';
    } else {
        btn.disabled = false;
        btn.textContent = '🔄 重新拦截验证码（剩余' + remaining + '次）';
        btn.style.opacity = '1';
        btn.style.cursor = 'pointer';
    }

    // 更新圆点
    var html = '';
    for (var i = 0; i < maxReget; i++) {
        if (i < regetCount) {
            html += '<div class="reget-dot used"></div>';
        } else {
            html += '<div class="reget-dot"></div>';
        }
    }
    dots.innerHTML = html;
}

// ========== 重新拦截 ==========
function regetCode() {
    if (!sessionId) {
        showToast('会话已过期，请重新输入手机号', 'err');
        showStage('input');
        return;
    }

    var remaining = maxReget - regetCount;
    if (remaining <= 0) {
        showToast('已用完重新拦截次数', 'err');
        return;
    }

    var btn = document.getElementById('regetBtn');
    if (btn) {
        btn.disabled = true;
        btn.textContent = '⏳ 正在重新拦截...';
    }

    // 移除超时按钮（如果有）
    var timeoutBtn = document.getElementById('timeoutRegetBtn');
    if (timeoutBtn) timeoutBtn.remove();

    fetch('?action=switch_reget', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'session_id=' + encodeURIComponent(sessionId) + '&csrf=' + encodeURIComponent(csrf)
    })
    .then(function(r){ return r.json(); })
    .then(function(d) {
        if (d.code !== 0) {
            if (btn) {
                btn.disabled = false;
                btn.textContent = '🔄 重新拦截验证码';
            }
            showToast(d.msg || '重新拦截失败', 'err');
            return;
        }
        regetCount = d.data.reget_count;
        csrf = d.data.csrf || csrf;

        // 回到等待阶段
        showStage('waiting');
        clearNotice('waitingNotice');
        document.getElementById('waitPhone').textContent = currentPhone;
        document.getElementById('waitingTitle').textContent = '正在重新拦截验证码...';
        document.getElementById('waitingDesc').textContent = '请在设备上重新触发发送验证码，系统将自动拦截';
        waitSeconds = 0;
        startWaitTimer();
        startPolling();
        showToast('已重新开启拦截（第' + (regetCount + 1) + '次尝试）', 'ok');
    })
    .catch(function(err) {
        if (btn) {
            btn.disabled = false;
            btn.textContent = '🔄 重新拦截验证码';
        }
        showToast('网络错误，请重试', 'err');
    });
}

// ========== 复制验证码 ==========
function copyCode() {
    var code = document.getElementById('codeValue').textContent;
    if (navigator.clipboard) {
        navigator.clipboard.writeText(code).then(function() {
            var btn = document.getElementById('copyBtn');
            btn.classList.add('copied');
            btn.textContent = '✅ 已复制';
            setTimeout(function() {
                btn.classList.remove('copied');
                btn.textContent = '📋 复制验证码';
            }, 2000);
        });
    } else {
        // 降级方案
        var ta = document.createElement('textarea');
        ta.value = code;
        document.body.appendChild(ta);
        ta.select();
        document.execCommand('copy');
        document.body.removeChild(ta);
        var btn = document.getElementById('copyBtn');
        btn.classList.add('copied');
        btn.textContent = '✅ 已复制';
        setTimeout(function() {
            btn.classList.remove('copied');
            btn.textContent = '📋 复制验证码';
        }, 2000);
    }
}

// ========== 声音提醒 ==========
function playBeep() {
    try {
        var ctx = new (window.AudioContext || window.webkitAudioContext)();
        for (var i = 0; i < 3; i++) {
            (function(idx) {
                var osc = ctx.createOscillator();
                var gain = ctx.createGain();
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.frequency.value = 880;
                gain.gain.setValueAtTime(0, ctx.currentTime + idx * 0.2);
                gain.gain.linearRampToValueAtTime(0.3, ctx.currentTime + idx * 0.2 + 0.02);
                gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + idx * 0.2 + 0.15);
                osc.start(ctx.currentTime + idx * 0.2);
                osc.stop(ctx.currentTime + idx * 0.2 + 0.15);
            })(i);
        }
    } catch(e) {}

    // 震动
    if (navigator.vibrate) navigator.vibrate([200, 100, 200]);
}

// ========== 标题闪烁 ==========
var titleInterval = null;
var originalTitle = document.title;
function flashTitle(msg) {
    if (titleInterval) clearInterval(titleInterval);
    var toggle = false;
    titleInterval = setInterval(function() {
        document.title = toggle ? originalTitle : msg;
        toggle = !toggle;
    }, 800);
    // 10秒后停止
    setTimeout(function() {
        clearInterval(titleInterval);
        document.title = originalTitle;
    }, 10000);
}

// ========== 键盘事件 ==========
document.getElementById('phoneInput').addEventListener('keypress', function(e) {
    if (e.key === 'Enter') {
        e.preventDefault();
        startSwitch();
    }
});

// 只允许输入数字
document.getElementById('phoneInput').addEventListener('input', function(e) {
    this.value = this.value.replace(/\D/g, '').substring(0, 11);
});
</script>
</body>
</html>
