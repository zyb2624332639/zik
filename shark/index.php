<?php
require_once __DIR__ . '/lib/hz.php';
if (shark_current_user()) { header('Location: app.php'); exit; }
$invite = isset($_GET['action']) ? preg_replace('/[^a-zA-Z0-9_]/', '', $_GET['action']) : '';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<title>鲨鱼码 - 登录</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link rel="stylesheet" href="assets/layuiadmin/layui/css/layui.css" media="all">
<link rel="stylesheet" href="assets/layuiadmin/style/admin.css" media="all">
<link rel="stylesheet" href="assets/layuiadmin/style/login.css" media="all">
<style>
.layadmin-user-login-header .shark-logo{font-size:46px;line-height:1;margin-bottom:8px;}
.layadmin-user-login-header h2{color:#1E9FFF;}
.banner-tip{text-align:center;color:#999;font-size:13px;margin-top:8px;line-height:1.7;}
</style>
</head>
<body>
<div class="layadmin-user-login layadmin-user-display-show" id="LAY-user-login">
  <div class="layadmin-user-login-main">
    <div class="layadmin-user-login-box layadmin-user-login-header">
      <div class="shark-logo">🦈</div>
      <h2>鲨鱼码</h2>
      <p>专业短信验证码接收平台</p>
    </div>
    <div class="layadmin-user-login-box layadmin-user-login-body layui-form">
      <div class="layui-form-item">
        <label class="layadmin-user-login-icon layui-icon layui-icon-username" for="username"></label>
        <input type="text" name="username" id="username" lay-verify="required" placeholder="用户名" class="layui-input" value="">
      </div>
      <div class="layui-form-item">
        <label class="layadmin-user-login-icon layui-icon layui-icon-password" for="password"></label>
        <input type="password" name="password" id="password" lay-verify="required" placeholder="密码" class="layui-input" value="">
      </div>
      <div class="layui-form-item" style="margin-bottom: 10px;">
        <a href="reg.php<?php echo $invite ? '?action='.htmlspecialchars($invite) : ''; ?>" class="layadmin-user-jump-change layadmin-link" style="color:#1E9FFF;">注册新账号</a>
        <span style="float:right;color:#999;font-size:13px;">邀请注册享返利</span>
      </div>
      <div class="layui-form-item">
        <button class="layui-btn layui-btn-fluid" lay-submit lay-filter="login-submit">登 入</button>
      </div>
    </div>
    <div class="banner-tip">
      仅提供短信接收服务，请勿绑定重要业务<br>
      <a href="progress.php" style="color:#1E9FFF;">📋 项目进度 / 交接日志</a>
    </div>
  </div>
  <div class="layui-trans layadmin-user-login-footer">
    <p>© 2026 <a href="#" style="color:#20a53a;">鲨鱼码 SharkMa</a></p>
  </div>
</div>
<script src="assets/layuiadmin/layui/layui.all.js"></script>
<script>
layui.use(['form', 'layer'], function(){
  var $ = layui.$, form = layui.form, layer = layui.layer;
  form.on('submit(login-submit)', function(){
    var username = $('#username').val(), password = $('#password').val();
    if (!username || !password) { layer.msg('请输入账号和密码', {offset:'15px'}); return false; }
    var li = layer.msg('正在登录...', {icon:16, shade:0.4, time:0});
    $.ajax({
      url: 'api.php?action=login', type: 'POST',
      data: {username: username, password: password},
      dataType: 'json',
      success: function(res){
        layer.close(li);
        if (res.code === 0) {
          layer.msg('登录成功', {offset:'15px', time: 1000}, function(){ location.href = 'app.php'; });
        } else {
          layer.msg(res.msg || '登录失败', {offset:'15px'});
        }
      },
      error: function(){ layer.close(li); layer.msg('网络错误，请重试', {offset:'15px'}); }
    });
    return false;
  });
});
</script>
</body>
</html>
