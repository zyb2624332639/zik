<?php
/**
 * 鲨鱼码 - 在线充值（支付宝网页支付，扫码/跳转）
 * 复刻豪猪码 pay/index 布局：金额输入 + 二维码 + 轮询到账
 */
require_once __DIR__ . '/../lib/hz.php';
$user = shark_require_login();
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>在线充值 - 鲨鱼码</title>
<meta name="renderer" content="webkit">
<meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link rel="stylesheet" href="../assets/layuiadmin/layui/css/layui.css" media="all">
<script src="../assets/layuiadmin/layui/layui.all.js"></script>
<script src="../assets/layuiadmin/lib/jquery.qrcode.min.js"></script>
<style>
.flex-container{display:flex;gap:20px;}
.info-block{width:55%;}
.qr-block{width:45%;}
#qrcode{display:flex;justify-content:center;align-items:center;min-height:260px;}
#qrcode canvas,#qrcode table{margin:0 auto;}
.qr-tip{margin-top:10px;color:#666;font-size:14px;text-align:center;}
.amt-quick{margin:10px 0;}
.amt-quick .layui-btn{margin-right:8px;}
@media screen and (max-width:768px){.flex-container{flex-direction:column;}.info-block,.qr-block{width:100% !important;}}
</style>
</head>
<body>
<div class="layui-form layui-form-pane" style="padding: 20px 0 0 0;">
<div class="layui-col-md11" style="padding: 10px">
<div class="layui-card">
  <div class="layui-card-header" style="font-weight:600;font-size:15px;">
    🦈 鲨鱼码在线充值 <span style="color:#999;font-weight:normal;font-size:13px;">（支付宝安全支付，付款后自动到账）</span>
  </div>
  <div class="layui-card-body">
    <div class="layui-form-item">
      <label class="layui-form-label">充值渠道</label>
      <div class="layui-input-inline" style="width:40%;">
        <select disabled><option>支付宝（官方扫码支付）</option></select>
      </div>
      <label class="layui-form-label" style="width:90px;">当前余额</label>
      <div class="layui-input-inline" style="width:120px;">
        <input class="layui-input" id="curBalance" value="<?php echo htmlspecialchars($user['balance']); ?>" disabled style="color:#FF5722;font-weight:600;">
      </div>
    </div>
    <div class="layui-form-item">
      <label class="layui-form-label">输入金额</label>
      <div class="layui-input-inline" style="width:160px;">
        <input id="amount" type="number" min="1" max="5000" placeholder="输入充值金额" autocomplete="off" class="layui-input">
      </div>
      <button class="layui-btn" onclick="Gopay()">确认充值</button>
    </div>
    <div class="amt-quick">
      <span style="color:#999;font-size:13px;margin-right:8px;">快捷金额：</span>
      <button class="layui-btn layui-btn-sm layui-btn-primary" onclick="$('#amount').val(10)">10元</button>
      <button class="layui-btn layui-btn-sm layui-btn-primary" onclick="$('#amount').val(50)">50元</button>
      <button class="layui-btn layui-btn-sm layui-btn-primary" onclick="$('#amount').val(100)">100元</button>
      <button class="layui-btn layui-btn-sm layui-btn-primary" onclick="$('#amount').val(500)">500元</button>
      <button class="layui-btn layui-btn-sm layui-btn-primary" onclick="$('#amount').val(1000)">1000元</button>
    </div>
  </div>
  <br>
  <div class="layui-card-body">
    <div class="flex-container">
      <blockquote class="layui-elem-quote qr-block" style="text-align:center;display:none;" id="qrBox">
        <div id="timeout" style="margin-bottom:10px;font-weight:bold;color:#FF5722;"></div>
        <div id="qrcode"></div>
        <div class="qr-tip">请使用 <b>支付宝</b> 扫码支付<br>或 <a id="payLink" href="#" target="_blank" style="color:#1E9FFF;">点击此处在新窗口打开支付页</a></div>
        <div class="qr-tip" style="color:#999;">订单号：<span id="orderNo"></span></div>
      </blockquote>
      <blockquote class="layui-elem-quote info-block" style="color: red;line-height: 2;">
        1：充值前请确认页面地址为鲨鱼码官方站点，谨防假冒<br>
        2：生成二维码后，请在 <b>180 秒</b> 内完成支付，超时订单自动失效<br>
        3：付款成功后余额 <b>自动到账</b>，无需联系客服；如超过 3 分钟未到账请联系客服处理<br>
        4：充值余额仅可用于本站短信接收服务消费，收码才扣费，未收到验证码不扣费<br>
        5：通过好友邀请链接注册的用户，首次充值后邀请人可获得 <b>5%</b> 返利<br>
        6：充值记录可在「财务中心 - 充值/消费记录」中查询
      </blockquote>
    </div>
  </div>
</div>
</div>
</div>
<script>
layui.use(['layer'], function () {
  var $ = layui.$, layer = layui.layer;
  var orderId = '', Nums = 0, pollTimer = null;

  window.Gopay = function () {
    var val = parseFloat($('#amount').val());
    if (!val || val < 1) { layer.msg('请输入正确的充值金额（最低1元）', {icon: 2, offset: '15px'}); return; }
    if (val > 5000) { layer.msg('单次充值不能超过 5000 元', {icon: 2, offset: '15px'}); return; }
    var li = layer.msg('正在创建订单...', {icon: 16, shade: 0.4, time: 0});
    $.ajax({
      url: '../pay.php?action=create', type: 'POST',
      data: {amount: val}, dataType: 'json',
      success: function (res) {
        layer.close(li);
        if (res.code !== 0) { layer.msg(res.msg || '下单失败', {icon: 2, offset: '15px'}); return; }
        orderId = res.order_id; Nums = 180;
        $('#qrBox').show();
        $('#orderNo').text(orderId);
        $('#payLink').attr('href', res.url);
        $('#qrcode').empty().qrcode({render: 'canvas', width: 256, height: 256, text: res.url});
        layer.msg('订单已生成，请扫码支付', {icon: 1, time: 1500});
        if (pollTimer) clearInterval(pollTimer);
        pollTimer = setInterval(Query_OrderID, 3000);
        Query_OrderID();
      },
      error: function () { layer.close(li); layer.msg('网络错误，请重试', {icon: 2}); }
    });
  };

  function Query_OrderID() {
    if (!orderId) return;
    Nums = Nums - 1;
    if (Nums < 1) {
      $('#qrBox').hide();
      $('#timeout').html('订单状态：订单超时，请重新下单');
      orderId = ''; clearInterval(pollTimer);
      return;
    }
    $('#timeout').html('请使用支付宝扫码支付，订单剩余 <b>' + Nums + '</b> 秒');
    $.get('../pay.php?action=query&order_id=' + orderId, function (res) {
      if (res.status === 'SUCCESS') {
        layer.msg('充值成功，余额已到账', {icon: 1, time: 2000});
        Nums = 0; orderId = ''; clearInterval(pollTimer);
        $('#timeout').html('订单状态：<span style="color:#5FB878;">支付完成 ✓</span>');
        $('#curBalance').val(res.balance);
        setTimeout(function(){ $('#qrBox').hide(); }, 3000);
        try { top.$('#top-balance').text(res.balance); } catch (e) {}
      }
    }, 'json');
  }
});
</script>
</body>
</html>
