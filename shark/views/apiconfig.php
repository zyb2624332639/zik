<?php
/**
 * 鲨鱼码 - API 配置
 * 兼容豪猪码电脑客户端/脚本：把 API 地址改为本站 api.php，
 * 账号填鲨鱼码用户名，密码/密钥填本页 API密钥 即可直接使用
 */
require_once __DIR__ . '/../lib/hz.php';
$user = shark_require_login();
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>API配置 - 鲨鱼码</title>
<meta name="renderer" content="webkit">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link rel="stylesheet" href="../assets/layuiadmin/layui/css/layui.css" media="all">
<script src="../assets/layuiadmin/layui/layui.all.js"></script>
</head>
<body>
<div class="layui-form layui-form-pane" style="padding:20px 0 0 0;">
<div class="layui-col-md8" style="padding:10px;">
<div class="layui-card">
  <div class="layui-card-header" style="font-weight:600;">🔧 API 配置（兼容豪猪码客户端/脚本）</div>
  <div class="layui-card-body">
    <div class="layui-form-item">
      <label class="layui-form-label">API 地址</label>
      <div class="layui-input-block" style="display:flex;">
        <input disabled type="text" id="api_url" class="layui-input">
        <button class="layui-btn layui-btn-sm" id="copy-url" style="margin-left:10px;">复制</button>
      </div>
    </div>
    <div class="layui-form-item">
      <label class="layui-form-label">API-账号</label>
      <div class="layui-input-block" style="display:flex;">
        <input disabled type="text" id="api_user" class="layui-input" value="<?php echo htmlspecialchars($user['username']); ?>">
        <button class="layui-btn layui-btn-sm" id="copy-user" style="margin-left:10px;">复制</button>
      </div>
    </div>
    <div class="layui-form-item">
      <label class="layui-form-label">API-密钥</label>
      <div class="layui-input-block" style="display:flex;">
        <input disabled type="text" id="api_pass" class="layui-input" value="<?php echo htmlspecialchars($user['api_token']); ?>">
        <button class="layui-btn layui-btn-sm" id="copy-pass" style="margin-left:10px;">复制</button>
      </div>
    </div>
    <div class="layui-form-item">
      <div class="layui-input-block">
        <button class="layui-btn layui-btn-danger" id="reset-pass">重置密钥</button>
      </div>
    </div>
    <blockquote class="layui-elem-quote" style="line-height:1.9;color:#666;">
      <b style="color:#FF5722;">使用方法（豪猪码电脑客户端/接码脚本通用）：</b><br>
      1. 打开豪猪码客户端/脚本的 API 设置；<br>
      2. API 地址/接口地址 填写上方 <b>API 地址</b>；<br>
      3. 账号填写 <b><?php echo htmlspecialchars($user['username']); ?></b>，密码/密钥填写上方 <b>API-密钥</b>；<br>
      4. 登录成功后即可像使用豪猪码一样取号/收码，扣费走鲨鱼码余额，收到验证码才扣费；<br>
      5. 支持接口：login / getPhone / getMessage / cancelRecv / cancelAllRecv / addBlacklist / getSummary；<br>
      6. 重置密钥后，所有已登录的客户端/脚本需要重新填写新密钥。
    </blockquote>
  </div>
</div>
</div>
</div>
<script>
layui.use(['layer'], function () {
  var $ = layui.$, layer = layui.layer;
  $.get('../api.php?action=userinfo', function (res) {
    if (res.code === 0) {
      $('#api_url').val(res.api_url);
      $('#api_user').val(res.username);
      $('#api_pass').val(res.api_token);
    }
  }, 'json');
  function copyText(t, ok) {
    if (navigator.clipboard) {
      navigator.clipboard.writeText(t).then(function(){ layer.msg(ok); }, function(){ layer.msg('复制失败，请手动复制'); });
    } else {
      var i = $('<input>').val(t).appendTo('body').select();
      document.execCommand('copy'); i.remove(); layer.msg(ok);
    }
  }
  $('#copy-url').on('click', function(){ copyText($('#api_url').val(), 'API地址已复制'); });
  $('#copy-user').on('click', function(){ copyText($('#api_user').val(), 'API账号已复制'); });
  $('#copy-pass').on('click', function(){ copyText($('#api_pass').val(), 'API密钥已复制'); });
  $('#reset-pass').on('click', function () {
    layer.confirm('重置密钥后，所有已登录的客户端/脚本都需要重新填写新密钥，确定重置吗？', function (idx) {
      layer.close(idx);
      $.post('../api.php?action=reset_token', function (res) {
        if (res.code === 0) { $('#api_pass').val(res.api_token); layer.msg('密钥已重置'); }
        else layer.msg(res.msg || '重置失败', {icon: 2});
      }, 'json');
    });
  });
});
</script>
</body>
</html>
