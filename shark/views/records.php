<?php
/**
 * 鲨鱼码 - 充值/消费记录
 */
require_once __DIR__ . '/../lib/hz.php';
$user = shark_require_login();
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>充值/消费记录 - 鲨鱼码</title>
<meta name="renderer" content="webkit">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link rel="stylesheet" href="../assets/layuiadmin/layui/css/layui.css" media="all">
<script src="../assets/layuiadmin/layui/layui.all.js"></script>
</head>
<body>
<div style="padding:15px;">
<div class="layui-card">
  <div class="layui-card-header" style="font-weight:600;">💰 财务记录</div>
  <div class="layui-card-body">
    <div class="layui-tab layui-tab-brief" lay-filter="recTab">
      <ul class="layui-tab-title">
        <li class="layui-this">充值记录</li>
        <li>消费记录</li>
      </ul>
      <div class="layui-tab-content">
        <div class="layui-tab-item layui-show">
          <table class="layui-table">
            <thead><tr>
              <th style="width:60px;">序号</th>
              <th>订单号</th>
              <th style="width:110px;">金额(元)</th>
              <th style="width:130px;">状态</th>
              <th style="width:170px;">创建时间</th>
              <th style="width:170px;">支付时间</th>
            </tr></thead>
            <tbody id="payList"><tr><td colspan="6" style="text-align:center;color:#999;">加载中...</td></tr></tbody>
          </table>
        </div>
        <div class="layui-tab-item">
          <table class="layui-table">
            <thead><tr>
              <th style="width:60px;">序号</th>
              <th style="width:90px;">项目ID</th>
              <th>项目名称</th>
              <th style="width:130px;">号码</th>
              <th style="width:100px;">验证码</th>
              <th style="width:100px;">扣费(元)</th>
              <th style="width:170px;">时间</th>
            </tr></thead>
            <tbody id="consumeList"><tr><td colspan="7" style="text-align:center;color:#999;">加载中...</td></tr></tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</div>
</div>
<script>
layui.use(['element', 'layer'], function () {
  var $ = layui.$;
  function loadPay() {
    $.get('../api.php?action=recharge_records', function (res) {
      if (res.code !== 0) { $('#payList').html('<tr><td colspan="6" style="text-align:center;color:#FF5722;">' + (res.msg || '加载失败') + '</td></tr>'); return; }
      if (!res.data.length) { $('#payList').html('<tr><td colspan="6" style="text-align:center;color:#999;">暂无充值记录</td></tr>'); return; }
      var html = '';
      res.data.forEach(function (o, i) {
        var st = o.status === 'SUCCESS'
          ? '<span style="color:#5FB878;">✓ 已到账</span>'
          : '<span style="color:#FFB800;">等待支付</span>';
        html += '<tr><td>' + (i + 1) + '</td><td>' + o.out_trade_no + '</td>' +
          '<td style="color:#FF5722;font-weight:600;">+' + o.amount + '</td>' +
          '<td>' + st + '</td><td>' + o.created_at + '</td><td>' + (o.pay_time || '-') + '</td></tr>';
      });
      $('#payList').html(html);
    }, 'json');
  }
  function loadConsume() {
    $.get('../api.php?action=consume_records', function (res) {
      if (res.code !== 0) { $('#consumeList').html('<tr><td colspan="7" style="text-align:center;color:#FF5722;">' + (res.msg || '加载失败') + '</td></tr>'); return; }
      if (!res.data.length) { $('#consumeList').html('<tr><td colspan="7" style="text-align:center;color:#999;">暂无消费记录（收到验证码才会扣费）</td></tr>'); return; }
      var html = '';
      res.data.forEach(function (o, i) {
        html += '<tr><td>' + (i + 1) + '</td><td>' + o.sid + '</td>' +
          '<td>' + (o.sid_name || '-') + '</td><td>' + o.phone + '</td>' +
          '<td style="color:#5FB878;font-weight:600;">' + (o.yzm || '-') + '</td>' +
          '<td style="color:#FF5722;">-' + o.price + '</td><td>' + o.time + '</td></tr>';
      });
      $('#consumeList').html(html);
    }, 'json');
  }
  loadPay();
  $('.layui-tab-title li').eq(1).on('click', loadConsume);
});
</script>
</body>
</html>
