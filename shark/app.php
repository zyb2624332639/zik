<?php
require_once __DIR__ . '/lib/hz.php';
$user = shark_require_login();
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>鲨鱼码 - 管理中心</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link rel="stylesheet" href="assets/layuiadmin/layui/css/layui.css" media="all">
<link rel="stylesheet" href="assets/layuiadmin/style/admin.css" media="all">
<style>
.layui-logo{font-size:18px;font-weight:600;color:#fff;letter-spacing:2px;}
.layui-logo .shark{margin-right:6px;}
#mainFrame{width:100%;height:100%;border:0;}
.layui-body{bottom:0;background:#f2f2f2;}
.balance-badge{color:#FFB800;font-weight:600;margin-right:10px;}
</style>
</head>
<body class="layui-layout-body">
<div class="layui-layout layui-layout-admin" id="LAY_app">
  <div class="layui-header">
    <ul class="layui-nav layui-layout-left">
      <li class="layui-nav-item"><a href="javascript:;" id="flexBtn"><i class="layui-icon layui-icon-shrink-right"></i></a></li>
      <li class="layui-nav-item layui-hide-xs"><a href="javascript:;"><b>🦈 鲨鱼码</b> 短信验证码接收平台</a></li>
    </ul>
    <ul class="layui-nav layui-layout-right">
      <li class="layui-nav-item">
        <a href="javascript:;">
          <span class="balance-badge">余额：<span id="top-balance">--</span> 元</span>
          <i class="layui-icon layui-icon-username"></i> <?php echo htmlspecialchars($user['username']); ?>
        </a>
        <dl class="layui-nav-child">
          <dd><a href="javascript:;" onclick="go('views/pay.php')">在线充值</a></dd>
          <dd><a href="progress.php" target="_blank">📋 项目交接日志</a></dd>
          <dd><a href="logout.php">退出登录</a></dd>
        </dl>
      </li>
    </ul>
  </div>

  <div class="layui-side layui-bg-black" id="side">
    <div class="layui-logo"><span class="shark">🦈</span>鲨鱼码</div>
    <div class="layui-side-scroll">
      <ul class="layui-nav layui-nav-tree" lay-filter="sideMenu">
        <li class="layui-nav-item layui-nav-itemed">
          <a href="javascript:;"><i class="layui-icon layui-icon-cellphone"></i> 接码中心</a>
          <dl class="layui-nav-child">
            <dd class="layui-this"><a href="javascript:;" data-url="views/duanxin.php">信息接收</a></dd>
          </dl>
        </li>
        <li class="layui-nav-item">
          <a href="javascript:;"><i class="layui-icon layui-icon-rmb"></i> 财务中心</a>
          <dl class="layui-nav-child">
            <dd><a href="javascript:;" data-url="views/pay.php">在线充值</a></dd>
            <dd><a href="javascript:;" data-url="views/records.php">充值/消费记录</a></dd>
          </dl>
        </li>
        <li class="layui-nav-item">
          <a href="javascript:;"><i class="layui-icon layui-icon-friends"></i> 推广中心</a>
          <dl class="layui-nav-child">
            <dd><a href="javascript:;" data-url="views/fanli.php">邀请返利</a></dd>
          </dl>
        </li>
        <li class="layui-nav-item">
          <a href="javascript:;"><i class="layui-icon layui-icon-set"></i> 开发者</a>
          <dl class="layui-nav-child">
            <dd><a href="javascript:;" data-url="views/apiconfig.php">API配置</a></dd>
          </dl>
        </li>
      </ul>
    </div>
  </div>

  <div class="layui-body" id="LAY_app_body">
    <iframe id="mainFrame" name="mainFrame" src="views/duanxin.php"></iframe>
  </div>
</div>
<script src="assets/layuiadmin/layui/layui.all.js"></script>
<script>
layui.use(['element', 'layer'], function(){
  var $ = layui.$, element = layui.element;
  window.go = function(url){ $('#mainFrame').attr('src', url); };
  $('[data-url]').on('click', function(){
    var url = $(this).data('url');
    $('#mainFrame').attr('src', url);
    $('.layui-nav-child dd').removeClass('layui-this');
    $(this).parent('dd').addClass('layui-this');
  });
  $('#flexBtn').on('click', function(){
    var side = $('#side');
    if (side.is(':visible')) { side.hide(); $('.layui-body').css('left', 0); }
    else { side.show(); $('.layui-body').css('left', '200px'); }
  });
  function refreshBalance(){
    $.get('api.php?action=userinfo', function(res){
      if (res.code === 0) $('#top-balance').text(res.balance);
      if (res.need_login) location.href = 'index.php';
    }, 'json');
  }
  refreshBalance();
  setInterval(refreshBalance, 5000);
});
</script>
</body>
</html>
