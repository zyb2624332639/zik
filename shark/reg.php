<?php
require_once __DIR__ . '/lib/hz.php';
if (shark_current_user()) { header('Location: app.php'); exit; }
$invite = isset($_GET['action']) ? preg_replace('/[^a-zA-Z0-9_]/', '', $_GET['action']) : '';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>鲨鱼码 - 注册</title>
<link rel="stylesheet" href="assets/layuiadmin/layui/css/layui.css">
<link rel="stylesheet" href="assets/layuiadmin/style/admin.css">
<link rel="stylesheet" href="assets/layuiadmin/style/login.css">
<style>
.layadmin-user-login-main{width:420px;max-width:92vw;}
.layadmin-user-login-header .shark-logo{font-size:42px;line-height:1;margin-bottom:6px;}
.layadmin-user-login-header h2{color:#1E9FFF;font-size:26px;}
.field-label{position:absolute;left:1px;top:1px;bottom:1px;width:92px;line-height:38px;text-align:center;font-size:14px;color:#666;background:#f7f7f7;border-right:1px solid #e6e6e6;border-radius:2px 0 0 2px;z-index:1;pointer-events:none;}
.layui-form-item .layui-input{padding-left:104px;}
.reg-tip{color:#999;font-size:12px;margin-top:6px;}
</style>
</head>
<body>
<div class="layadmin-user-login layadmin-user-display-show" id="LAY-user-login">
  <div class="layadmin-user-login-main">
    <div class="layadmin-user-login-box layadmin-user-login-header">
      <div class="shark-logo">🦈</div>
      <h2>注册鲨鱼码</h2>
      <p>注册即送邀请返利资格</p>
    </div>
    <div class="layadmin-user-login-box layui-form" style="padding:20px;">
      <div class="layui-form-item">
        <label class="field-label">账号</label>
        <input type="text" id="f-user" placeholder="英文字母开头，6-20位字母数字" class="layui-input">
      </div>
      <div class="layui-form-item">
        <label class="field-label">密码</label>
        <input type="password" id="f-pass" placeholder="6-32位，建议字母数字组合" class="layui-input">
      </div>
      <div class="layui-form-item">
        <label class="field-label">确认密码</label>
        <input type="password" id="f-pass2" placeholder="再次输入密码" class="layui-input">
      </div>
      <div class="layui-form-item" id="invite-box" style="<?php echo $invite ? '' : 'display:none;'; ?>">
        <label class="field-label">邀请人</label>
        <input type="text" id="f-invite" value="<?php echo htmlspecialchars($invite); ?>" readonly class="layui-input" style="background:#f7f7f7;">
      </div>
      <div class="layui-form-item">
        <button class="layui-btn layui-btn-fluid" id="reg-btn">注 册</button>
      </div>
      <div class="reg-tip">
        通过邀请链接注册，邀请人可获得您首次充值金额 5% 的返利<br>
        <a href="index.php" class="layadmin-link" style="color:#1E9FFF;">已有账号？返回登录</a>
      </div>
    </div>
  </div>
  <div class="layui-trans layadmin-user-login-footer">
    <p>© 2026 <a href="#" style="color:#20a53a;">鲨鱼码 SharkMa</a></p>
  </div>
</div>
<script src="assets/layuiadmin/layui/layui.all.js"></script>
<script>
layui.use(['layer'], function(){
  var $ = layui.$, layer = layui.layer;
  $('#reg-btn').on('click', function(){
    var user = $('#f-user').val().trim(), pass = $('#f-pass').val(), pass2 = $('#f-pass2').val();
    var inviter = $('#f-invite').val() || '';
    if (!/^[a-zA-Z][a-zA-Z0-9]{5,19}$/.test(user)) { layer.msg('账号需以英文字母开头，6-20位字母数字', {offset:'15px'}); return; }
    if (pass.length < 6 || pass.length > 32) { layer.msg('密码长度需 6-32 位', {offset:'15px'}); return; }
    if (pass !== pass2) { layer.msg('两次密码不一致', {offset:'15px'}); return; }
    var li = layer.msg('正在注册...', {icon:16, shade:0.4, time:0});
    $.ajax({
      url: 'api.php?action=register', type: 'POST',
      data: {username: user, password: pass, inviter: inviter},
      dataType: 'json',
      success: function(res){
        layer.close(li);
        if (res.code === 0) {
          layer.msg('注册成功，即将跳转登录', {offset:'15px', time: 1500}, function(){ location.href = 'index.php'; });
        } else {
          layer.msg(res.msg || '注册失败', {offset:'15px'});
        }
      },
      error: function(){ layer.close(li); layer.msg('网络错误，请重试', {offset:'15px'}); }
    });
  });
});
</script>
</body>
</html>
