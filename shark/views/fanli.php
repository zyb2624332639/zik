<?php
/**
 * 鲨鱼码 - 邀请返利
 * 复刻豪猪码 fanli/index：邀请链接 + 总人数/总金额 + 按时间段查询返利明细
 */
require_once __DIR__ . '/../lib/hz.php';
$user = shark_require_login();
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>邀请返利 - 鲨鱼码</title>
<meta name="renderer" content="webkit">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link rel="stylesheet" href="../assets/layuiadmin/layui/css/layui.css" media="all">
<script src="../assets/layuiadmin/layui/layui.all.js"></script>
<script src="../assets/layuiadmin/lib/clipboard.min.js"></script>
</head>
<body>
<div class="layui-form layui-form-pane" style="padding: 20px 0 0 0;">
<blockquote class="layui-elem-quote" style="color: red;line-height: 2;">
1：通过您的邀请链接注册并且<b>首次在线充值</b>的，您会得到充值金额 <b>5%</b> 的返利<br>
2：返利自动发放到您的鲨鱼码余额，可直接用于接码消费<br>
3：建议把邀请链接发布到社交平台/群聊，邀请越多返利越多<br>
4：返利明细可在下方按时间段查询
</blockquote>
<div class="layui-col-md10" style="padding:10px;">
<div class="layui-card">
  <div class="layui-card-header">
    <span style="color: red;">总推广人数： <span id="totalPeople">0</span> 人，累计返利金额： <span id="totalAmount">0</span> 元</span>
  </div>
  <div class="layui-card-body">
    <div class="layui-form-item">
      <label class="layui-form-label">我的邀请链接</label>
      <div class="layui-input-inline" style="width:55%;">
        <input type="text" class="layui-input" id="inviteUrl" readonly>
      </div>
      <button class="layui-btn" id="copyLink">复制邀请链接</button>
    </div>
    <div class="layui-form-item">
      <label class="layui-form-label">开始时间</label>
      <div class="layui-input-inline">
        <input type="text" class="layui-input" id="startTime" placeholder="请选择开始时间">
      </div>
      <label class="layui-form-label">结束时间</label>
      <div class="layui-input-inline">
        <input type="text" class="layui-input" id="endTime" placeholder="请选择结束时间">
      </div>
      <div class="layui-input-inline">
        <button class="layui-btn" id="queryBtn">查询</button>
      </div>
    </div>
    <table class="layui-table">
      <thead><tr>
        <th style="width:60px;">编号</th>
        <th>说明</th>
        <th style="width:120px;">酬劳(元)</th>
        <th style="width:180px;">时间</th>
      </tr></thead>
      <tbody id="tabList"><tr><td colspan="4" style="text-align:center;color:#999;">加载中...</td></tr></tbody>
    </table>
  </div>
</div>
</div>
</div>
<script>
layui.use(['laydate', 'layer'], function () {
  var $ = layui.$, layer = layui.layer, laydate = layui.laydate;

  $.get('../api.php?action=fanli_info', function (res) {
    if (res.code === 0) {
      $('#inviteUrl').val(res.invite_url);
      $('#totalPeople').text(res.total_people);
      $('#totalAmount').text(res.total_amount);
    }
  }, 'json');

  var today = new Date();
  var cur = today.getFullYear() + '-' + String(today.getMonth() + 1).padStart(2, '0') + '-' + String(today.getDate()).padStart(2, '0');
  laydate.render({elem: '#startTime', type: 'datetime', value: cur + ' 00:00:00'});
  laydate.render({elem: '#endTime', type: 'datetime', value: cur + ' 23:59:59'});

  function query() {
    var startTime = $('#startTime').val(), endTime = $('#endTime').val();
    $.get('../api.php?action=fanli_records&startime=' + encodeURIComponent(startTime) + '&endtime=' + encodeURIComponent(endTime), function (res) {
      if (res.code != 200 && res.code != 0) { layer.msg(res.msg || '查询失败', {icon: 2}); return; }
      $('#totalPeople').text(res.rs || 0);
      $('#totalAmount').text(res.je || '0.00');
      var html = '';
      if (!res.data || !res.data.length) {
        html = '<tr><td colspan="4" style="text-align:center;color:#999;">暂无返利记录</td></tr>';
      } else {
        res.data.forEach(function (ls, i) {
          html += '<tr><td>' + (i + 1) + '</td><td>' + (ls.sm || '-') + '</td>' +
            '<td style="color:#5FB878;font-weight:600;">+' + ls.je + '</td><td>' + ls.sj + '</td></tr>';
        });
      }
      $('#tabList').html(html);
    }, 'json');
  }
  $('#queryBtn').on('click', query);
  query();

  $('#copyLink').on('click', function () {
    var t = $('#inviteUrl').val();
    if (navigator.clipboard) {
      navigator.clipboard.writeText(t).then(function(){ layer.msg('邀请链接已复制，快分享给好友吧'); },
        function(){ layer.msg('复制失败，请手动复制'); });
    } else {
      $('#inviteUrl').select(); document.execCommand('copy'); layer.msg('邀请链接已复制');
    }
  });
});
</script>
</body>
</html>
