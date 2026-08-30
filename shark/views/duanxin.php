<?php
/**
 * 鲨鱼码 - 信息接收（接码核心页）
 * 1:1 复刻豪猪码 h5 views/duanxin/index.html
 * 增强：最后来码时间陈旧预警（红色提醒换号）、收码扣费、售价显示
 */
require_once __DIR__ . '/../lib/hz.php';
$user = shark_require_login();
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>信息接收 - 鲨鱼码</title>
<meta name="renderer" content="webkit">
<meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1">
<meta name="viewport" content="width=device-width, initial-scale=1.0, minimum-scale=1.0, maximum-scale=1.0, user-scalable=0">
<link rel="stylesheet" href="../assets/layuiadmin/layui/css/layui.css" media="all">
<script src="../assets/layuiadmin/layui/layui.all.js"></script>
<script src="../assets/layuiadmin/lib/clipboard.min.js"></script>
<style>
.phone-cell{display:inline-flex;align-items:center;gap:8px;}
.detect-btn{color:#1E9FFF;cursor:pointer;user-select:none;white-space:nowrap;}
.detect-btn:hover{text-decoration:underline;}
.detect-text{color:#666;cursor:default;}
.layui-layer-msg{word-break:break-all;}
@media (max-width:768px){.table-wrap{overflow-x:auto;}}
.detect-pill{display:inline-block;padding:2px 8px;margin-left:4px;border-radius:999px;font-size:12px;line-height:1.6;user-select:none;cursor:default;white-space:nowrap;border:1px solid transparent;box-shadow:0 1px 2px rgba(0,0,0,0.15);}
.detect-pill-new{background:#0f5132;color:#d1f2e0;border-color:#145a3a;}
.detect-pill-old{background:#dc3545;color:#ffffff;border-color:#b02a37;}
.copy-able{cursor:pointer;transition:color 0.2s;}
.copy-able:hover{color:#1E9FFF;text-decoration:underline;}
.input-button-group{display:flex;width:100%;gap:8px;align-items:center;}
.input-button-group .layui-input{flex:1;min-width:120px;width:0;}
.input-button-group .layui-btn{flex-shrink:0;white-space:nowrap;min-width:80px;}
@media (max-width:768px){.input-button-group{gap:6px;}.input-button-group .layui-btn{padding:0 12px;font-size:12px;min-width:70px;}.input-button-group .layui-input{min-width:100px;}}
/* 最后来码时间陈旧预警 */
.stale-cell{color:#FF5722!important;font-weight:600;}
.stale-warn{display:inline-block;margin-top:2px;color:#fff;background:#FF5722;border-radius:3px;padding:0 6px;font-size:12px;line-height:20px;white-space:nowrap;}
tr.stale-row td{background:#fff1f0!important;}
.price-tag{color:#FFB800;font-weight:600;}
</style>
</head>
<body>
<div class="layui-form layui-form-pane" lay-filter="layuiadmin-form-useradmin" id="layuiadmin-form-useradmin" style="padding: 20px 0 0 0;">
<div class="layui-col-md11" style="padding: 10px">
<div class="layui-card">
<div class="layui-card-body">
<blockquote class="layui-elem-quote" style="color: red;line-height: 2;">
1：我们仅提供短信接收服务，新号老号请自行检测，如不适合请勿使用！<br>
2：我们不持有号码，号码源自提供商，所以号码随时失效，重要业务切勿绑定<br>
3：部分提供商为了利益最大化会在多个地方上卡，有可能导致账号被盗，请勿绑定重要业务<br>
4：如果您不熟悉或者不会使用，请阅读使用帮助，不会用的情况下不建议使用<br>
5：<b>收到验证码才会扣费</b>，未收到不扣费；释放/拉黑号码不扣费<br>
6：<b>最后来码时间</b>超过 30 分钟未更新的号码大概率不会来码，系统会红色提醒，建议及时释放换号
<div id="timeout"></div>
</blockquote>
<div id="qrcode" text-align="center"></div>
</div>
<div class="layui-card-body">
<div class="layui-form-item">
<label class="layui-form-label">搜索项目</label>
<div class="layui-input-block">
<div class="input-button-group">
<input type="text" name="ggc" lay-verify="required" placeholder="请输入项目名称，如：微信、抖音、快手" autocomplete="off" class="layui-input">
<button type="button" class="layui-btn" onclick="addssXiangmu()">搜索项目</button>
</div>
</div>
</div>
<div class="layui-form-item">
<label class="layui-form-label">选择项目</label>
<div class="layui-input-inline" style="width: 60%;">
<select name="xiangmu" lay-filter="aihao" id="list">
<option value=""></option>
</select>
</div>
</div>
<div class="layui-form-item">
<label class="layui-form-label">运营商</label>
<div class="layui-input-inline" style="width: 50%;">
<select name="isp" lay-verify="required" id="isp" lay-search>
<option value="">不限制</option>
<option value="1">中国移动</option>
<option value="9">中国电信</option>
<option value="5">中国联通</option>
<option value="14">中国广电</option>
<option value="16">虚拟运营商</option>
</select>
</div>
</div>
<div class="layui-form-item">
<label class="layui-form-label">选择省份</label>
<div class="layui-input-inline" style="width: 50%;">
<select name="Province" lay-verify="required" id="Province" lay-search>
<option value="">不限制</option>
<option value="11">北京</option>
<option value="12">天津</option>
<option value="13">河北省</option>
<option value="14">山西省</option>
<option value="15">内蒙古</option>
<option value="21">辽宁省</option>
<option value="22">吉林省</option>
<option value="23">黑龙江省</option>
<option value="31">上海市</option>
<option value="32">江苏省</option>
<option value="33">浙江省</option>
<option value="34">安徽省</option>
<option value="35">福建省</option>
<option value="36">江西省</option>
<option value="37">山东省</option>
<option value="41">河南省</option>
<option value="42">湖北省</option>
<option value="43">湖南省</option>
<option value="44">广东省</option>
<option value="45">广西省</option>
<option value="46">海南省</option>
<option value="50">重庆市</option>
<option value="51">四川省</option>
<option value="52">贵州省</option>
<option value="53">云南省</option>
<option value="54">西藏</option>
<option value="61">陕西省</option>
<option value="62">甘肃省</option>
<option value="63">青海省</option>
<option value="64">宁夏</option>
<option value="65">新疆区</option>
</select>
</div>
</div>
<div class="layui-form-item">
<label class="layui-form-label">提取数量</label>
<div class="layui-input-inline" style="width: 35%;">
<input value="1" type="text" name="num" lay-verify="required" placeholder="请输入提取数量" autocomplete="off" class="layui-input">
</div>
</div>
<div class="layui-form-item">
<label class="layui-form-label">号码类型</label>
<div class="layui-input-block">
<input type="radio" name="type" value="" title="不限" checked>
<input type="radio" name="type" value="2" title="实卡">
<input type="radio" name="type" value="1" title="虚拟卡">
</div>
</div>
<div class="layui-form-item">
<label class="layui-form-label">指定手机</label>
<div class="layui-input-block">
<div class="input-button-group">
<input value="" type="text" name="phone" lay-verify="required" placeholder="请输入需要指定的号码" autocomplete="off" class="layui-input">
<button type="button" class="layui-btn" onclick="duoci()">批量指定</button>
</div>
</div>
</div>
<div class="layui-form-item">
<label class="layui-form-label">指定号段</label>
<div class="layui-input-inline" style="width: 50%;">
<input value="" type="text" name="paragraph" lay-verify="required" placeholder="请输入需要指定的号段" autocomplete="off" class="layui-input">
</div>
</div>
<div class="layui-form-item">
<label class="layui-form-label">排除号段</label>
<div class="layui-input-inline" style="width: 50%;">
<input value="" type="text" name="exclude" lay-verify="required" placeholder="请输入需要排除的号段" autocomplete="off" class="layui-input">
</div>
</div>
<div class="layui-form-item">
<label class="layui-form-label">提示音</label>
<input type="checkbox" name="switch" lay-skin="switch" lay-filter="switchTest" lay-text="ON|OFF">
</div>
<div class="layui-form-item">
<div class="layui-input-block">
<button type="button" class="layui-btn" onclick="getPhone()">获取号码</button>
<button type="button" class="layui-btn layui-btn-danger" onclick="shifangAll()">释放全部</button>
</div>
</div>
<div class="table-wrap">
<table class="layui-table" style="min-width: 960px;">
<thead>
<tr>
<th style="width: 30px">序号</th>
<th style="width: 80px;">项目ID</th>
<th style="width: 70px;">区号</th>
<th style="width: 120px;">运营商</th>
<th style="width: 80px;">归属地</th>
<th style="width: 180px;">号码</th>
<th style="width: 80px;">识别码</th>
<th>完整内容</th>
<th style="width: 190px;">最后来码时间</th>
<th style="width: 150px;">状态</th>
<th style="width: 130px">操作</th>
</tr>
</thead>
<tbody id="tabList"></tbody>
</table>
</div>
</div>
<div class="layui-form-item layui-hide">
<input disabled type="button" lay-submit lay-filter="LAY-user-front-submit" id="LAY-user-front-submit" value="确认">
</div>
</div>
</div>
</div>
<script>
var $, form, layer, listPhone = [], smswav = 'OFF', staleNotified = {};
layui.use(['form', 'layer'], function () {
  $ = layui.$; layer = layui.layer; form = layui.form;

  // 提示音开关（本地记忆）
  smswav = localStorage.getItem('shark_smswav') || 'OFF';
  $('[name="switch"]').prop('checked', smswav === 'ON');
  form.render('checkbox');
  form.on('switch(switchTest)', function (data) {
    smswav = data.elem.checked ? 'ON' : 'OFF';
    localStorage.setItem('shark_smswav', smswav);
  });

  initClipboard();
  restorePhones();

  // 掉线检测
  setInterval(function () {
    $.get('../api.php?action=userinfo', function (res) {
      if (res.need_login) {
        layer.confirm('您已经掉线，请重新登录', {icon: 2, title: '提示', btn: ['重新登录']}, function () {
          top.location.href = '../index.php';
        });
      }
    }, 'json');
  }, 15000);
});

// 到码提示音（WebAudio，无需音频文件）
function playBeep() {
  if (smswav !== 'ON') return;
  try {
    var ctx = new (window.AudioContext || window.webkitAudioContext)();
    var o = ctx.createOscillator(), g = ctx.createGain();
    o.connect(g); g.connect(ctx.destination);
    o.type = 'sine'; o.frequency.value = 880;
    g.gain.setValueAtTime(0.25, ctx.currentTime);
    g.gain.exponentialRampToValueAtTime(0.01, ctx.currentTime + 0.9);
    o.start(); o.stop(ctx.currentTime + 0.9);
    var o2 = ctx.createOscillator(), g2 = ctx.createGain();
    o2.connect(g2); g2.connect(ctx.destination);
    o2.type = 'sine'; o2.frequency.value = 1174;
    g2.gain.setValueAtTime(0.01, ctx.currentTime + 0.15);
    g2.gain.linearRampToValueAtTime(0.25, ctx.currentTime + 0.25);
    g2.gain.exponentialRampToValueAtTime(0.01, ctx.currentTime + 1.1);
    o2.start(ctx.currentTime + 0.15); o2.stop(ctx.currentTime + 1.1);
  } catch (e) {}
}

// 批量指定手机
function duoci() {
  var screenWidth = window.innerWidth;
  var isMobile = screenWidth < 768;
  layer.open({
    type: 1, title: '批量指定手机', area: [isMobile ? '90%' : '50%', isMobile ? '50%' : '70%'],
    content: '<div class="layui-form" style="padding: 20px;">' +
      '<div class="layui-form-item"><textarea id="phones" name="phones" class="layui-textarea" placeholder="每行输入一条手机号"></textarea></div>' +
      '<div class="layui-form-item"><div id="phoneStatus" style="height: 150px; overflow-y: auto; background-color: black; color: white; padding: 5px;" readonly></div></div>' +
      '<div class="layui-form-item" style="text-align: right;"><button type="button" class="layui-btn" onclick="submitPhones()">获取号码</button></div>' +
      '<div style="text-align: left;">这是一个新的指定号码功能,使用期间有问题可联系客服反馈。</div></div>'
  });
}
function submitPhones() {
  var uuid = $('#list').val();
  if (!uuid) { layer.msg('请选择要获取的项目'); return; }
  var phonesText = $('#phones').val().trim();
  if (!phonesText) { layer.msg('请输入手机号'); return; }
  var phonesArray = phonesText.split('\n');
  $.each(phonesArray, function (index, phone) {
    phone = phone.replace(/\D/g, '');
    if (!phone) return;
    $.post('../api.php?action=getphone', {sid: uuid, phone: phone}, function (res) {
      var color = res.code === 0 ? 'cyan' : 'yellow';
      var entry = '<div style="color:' + color + ';">' + phone + '：' + (res.msg || '') + '</div>';
      $('#phoneStatus').prepend(entry);
      if (res.code === 0) { addRow(res); }
    }, 'json').fail(function () {
      $('#phoneStatus').prepend('<div style="color:red;">' + phone + '：网络错误</div>');
    });
  });
}

// 搜索项目
function addssXiangmu() {
  var inputs = $("input[name='ggc']").val();
  if (inputs == '') { layer.msg('请输入关键词', {icon: 2, offset: '15px'}); return; }
  var li = layer.msg('搜索中...', {icon: 16, shade: 0.3, time: 0});
  $.post('../api.php', {action: 'search', gjc: inputs}, function (res) {
    layer.close(li);
    if (res.code != 200) { layer.msg(res.msg || '搜索失败', {icon: 2, offset: '15px'}); return; }
    var html = '';
    for (var i = 0; i < res.data.length; i++) {
      var ls = res.data[i];
      html += '<option value="' + ls.id + '">' + ls.id + '----' + ls.mc + '----售价' + ls.dj + '元</option>';
    }
    $('#list').empty().append(html);
    form.render('select');
    layer.msg('找到 ' + res.data.length + ' 个项目');
    if (res.degraded == 1) {
      layer.alert(res.msg || '豪猪网页会话已失效，当前显示缓存数据，请联系管理员刷新会话', {icon: 0, title: '提示'});
    }
  }, 'json').fail(function () { layer.close(li); layer.msg('网络错误', {icon: 2}); });
}

// 获取号码
function getPhone() {
  var uuid = $('#list').val();
  if (!uuid) { layer.msg('请选择要获取的项目'); return; }
  var num = parseInt($("input[name='num']").val()) || 1;
  var type = $("input[name='type']:checked").val();
  var baseData = {
    sid: uuid,
    Province: $('#Province').val(),
    isp: $('#isp').val()
  };
  if (type) baseData.sp = type;
  var paragraph = $("input[name='paragraph']").val();
  var exclude = $("input[name='exclude']").val();
  var phones = $("input[name='phone']").val();
  if (paragraph) baseData.paragraph = paragraph;
  if (exclude) baseData.exclude = exclude;
  if (phones) { baseData.phone = phones.replace(/\D/g, ''); num = 1; }

  var done = 0, fail = 0;
  for (var i = 0; i < num; i++) {
    (function () {
      var li = layer.msg('正在取号...', {icon: 16, shade: 0.3, time: 0});
      $.post('../api.php?action=getphone', baseData, function (res) {
        layer.close(li);
        if (res.code != 0) { layer.msg(res.msg || '取号失败'); fail++; return; }
        addRow(res);
      }, 'json').fail(function () { layer.close(li); layer.msg('网络错误，请重试'); fail++; });
    })();
  }
}

// 添加一行号码
function addRow(res) {
  var uuid = res.sid, phone = res.phone;
  if ($('#tr' + phone + '-' + uuid).length) return; // 去重
  var xuhao = $('#tabList>tr').length + 1;
  var qu = res.country_qu || '+86';
  var sp = res.sp || '';
  var gsd = res.phone_gsd || '';
  var lshtml = '<p class="djs" data-uuid="' + uuid + '" data-phone="' + phone + '"><span>1</span>/240等待短信</p>';
  var phoneCellHtml = '<span class="phone-cell" id="phonecell_' + phone + '_' + uuid + '">' +
    '<span class="copy-able" data-clipboard-text="' + phone + '" id="phone_' + phone + '">' + phone + '</span>' +
    '<span class="detect-btn" id="detect_' + phone + '_' + uuid + '" onclick="onDetectClick(\'' + phone + '\',\'' + uuid + '\')">[检测]</span>' +
    '</span>';
  var html = '<tr id="tr' + phone + '-' + uuid + '">' +
    '  <td class="xuhao" id="ids_' + phone + '_' + uuid + '">' + xuhao + '</td>' +
    '  <td id="uuid_' + phone + '">' + uuid + '</td>' +
    '  <td id="qu_' + phone + '">' + qu + '</td>' +
    '  <td id="sp_' + phone + '">' + sp + '</td>' +
    '  <td id="gsd_' + phone + '">' + gsd + '</td>' +
    '  <td>' + phoneCellHtml + '</td>' +
    '  <td class="copy-able" data-clipboard-text="" id="code_' + phone + '"></td>' +
    '  <td id="text_' + phone + '-' + uuid + '"></td>' +
    '  <td id="uptime_' + phone + '-' + uuid + '">' + lshtml + '</td>' +
    '  <td id="status_' + phone + '"><span style="color:#1E9FFF;">等待短信</span></td>' +
    '  <td>' +
    '    <button type="button" class="layui-btn layui-btn-sm layui-btn-danger" style="padding: 0 5px;" onclick="shifang(\'' + phone + '\',\'' + uuid + '\')">释放</button> ' +
    '    <button type="button" class="layui-btn layui-btn-sm layui-btn-warm" style="padding: 0 5px;" onclick="lahei(\'' + phone + '\',\'' + uuid + '\')">拉黑</button>' +
    '  </td>' +
    '</tr>';
  $('#tabList').append(html);
  listPhone.push({phone: phone, uuid: uuid, qu: qu, sp: sp, gsd: gsd, price: res.price || ''});
  initClipboard();
}

// 倒计时 1/240，超时自动释放
setInterval(function () {
  $('.djs').each(function () {
    var $p = $(this);
    var $span = $p.children('span').eq(0);
    var nums = parseInt($span.text()) + 1;
    if (nums >= 240) {
      $p.html('超时释放');
      var uuid = $p.data('uuid'), phone = $p.data('phone');
      time_shifang(phone, uuid);
    } else {
      $span.text(nums);
    }
  });
}, 2000);

// 轮询收码
setInterval(CheckSms, 3000);
async function CheckSms() {
  for (var i = 0; i < listPhone.length; i++) {
    var item = listPhone[i];
    if (item.yzm) continue;
    var dxnr = $('#text_' + item.phone + '-' + item.uuid).html();
    $('#ids_' + item.phone + '_' + item.uuid).text(i + 1);
    if (dxnr && dxnr.length > 0) continue;
    try {
      var res = await getCode(item.uuid, item.phone);
      if (res.code == 0 && res.yzm) {
        item.yzm = res.yzm;
        $('#text_' + item.phone + '-' + item.uuid).text(res.sms || res.yzm);
        $('#code_' + item.phone).attr('data-clipboard-text', res.yzm).text(res.yzm).css('color', '#5FB878').css('font-weight', '600');
        $('#status_' + item.phone).html('<span style="color:#5FB878;">获取成功</span>' + (item.price ? ' <span class="price-tag">-'+item.price+'元</span>' : ''));
        $('#uptime_' + item.phone + '-' + item.uuid).html('<span style="color:#5FB878;">已到码</span>');
        $('#tr' + item.phone + '-' + item.uuid).removeClass('stale-row');
        playBeep();
        if (res.balance) refreshParentBalance(res.balance);
      } else if (res.code == -2) {
        $('#status_' + item.phone).html('<span style="color:#FF5722;">获取失败</span>');
      } else if (res.code == -1) {
        // 等待中：更新最后来码时间
        if (res.time) {
          var $cell = $('#uptime_' + item.phone + '-' + item.uuid);
          if (res.stale == 1) {
            // 陈旧预警：红色提醒换号
            $cell.addClass('stale-cell').html(res.time + '<br><span class="stale-warn">⚠ ' + res.gap_min + '分钟未来码，建议释放换号</span>');
            $('#tr' + item.phone + '-' + item.uuid).addClass('stale-row');
            var key = item.phone + '-' + item.uuid;
            if (!staleNotified[key]) {
              staleNotified[key] = true;
              layer.msg('号码 ' + item.phone + ' 最后来码时间已过去 ' + res.gap_min + ' 分钟，大概率不会来码，建议释放换号', {icon: 0, time: 6000});
            }
          } else {
            $cell.removeClass('stale-cell').text(res.time);
          }
        }
      }
    } catch (e) {}
  }
}
function getCode(uuid, phone) {
  return new Promise(function (resolve) {
    $.get('../api.php?action=getmessage&sid=' + encodeURIComponent(uuid) + '&phone=' + encodeURIComponent(phone) + '&tm=' + Date.now(), function (res) {
      resolve(res);
    }, 'json').fail(function () { resolve({code: -1, msg: '网络错误'}); });
  });
}

// 页面刷新后恢复未完成号码
function restorePhones() {
  $.get('../api.php?action=active_phones', function (res) {
    if (res.code != 0 || !res.data) return;
    res.data.forEach(function (it) {
      var row = {
        sid: it.sid, phone: it.phone, country_qu: it.country_qu || '+86',
        sp: it.sp || '', phone_gsd: it.phone_gsd || '', price: it.price || '',
        yzm: it.yzm || ''
      };
      addRow(row);
      if (it.yzm) {
        $('#text_' + it.phone + '-' + it.sid).text(it.sms || it.yzm);
        $('#code_' + it.phone).attr('data-clipboard-text', it.yzm).text(it.yzm).css('color', '#5FB878').css('font-weight', '600');
        $('#status_' + it.phone).html('<span style="color:#5FB878;">获取成功</span> <span class="price-tag">-'+(it.price||'')+'元</span>');
        $('#uptime_' + it.phone + '-' + it.sid).html('<span style="color:#5FB878;">已到码</span>');
        listPhone.forEach(function(x){ if (x.phone === it.phone && x.uuid === it.sid) x.yzm = it.yzm; });
      } else if (it.time) {
        $('#uptime_' + it.phone + '-' + it.sid).removeClass('djs-parent').find('.djs').html(it.time);
      }
      // 根据取号时间校正倒计时
      if (it.acquired_ts && !it.yzm) {
        var elapsed = Math.floor((Date.now() / 1000 - it.acquired_ts) / 2);
        var n = Math.min(239, Math.max(1, elapsed + 1));
        $('#tr' + it.phone + '-' + it.sid).find('.djs span').text(n);
      }
    });
  }, 'json');
}

function refreshParentBalance(bal) {
  try {
    if (top && top.document) {
      var $b = top.$('#top-balance');
      if ($b.length) $b.text(bal);
    }
  } catch (e) {}
}

function shifangAll() {
  layer.confirm('确定释放您名下全部号码吗？', {title: '提示'}, function (idx) {
    layer.close(idx);
    $.post('../api.php?action=cancelall', function (res) {
      if (res.code == 0) {
        $('#tabList').empty(); listPhone = []; staleNotified = {};
        layer.msg('释放成功');
      } else layer.msg(res.msg || '操作失败');
    }, 'json');
  });
}
function delList(phone, uuid) {
  for (var i = 0; i < listPhone.length; i++) {
    if (uuid == listPhone[i].uuid && phone == listPhone[i].phone) { listPhone.splice(i, 1); return; }
  }
}
function time_shifang(phone, uuid) {
  $.post('../api.php?action=cancel', {sid: uuid, phone: phone}, function (res) {
    if (res.code == 0) { layer.msg('超时释放'); delList(phone, uuid); $('#tr' + phone + '-' + uuid).remove(); reindex(); }
  }, 'json');
}
function shifang(phone, uuid) {
  $.post('../api.php?action=cancel', {sid: uuid, phone: phone}, function (res) {
    if (res.code == 0) { layer.msg('释放成功'); delList(phone, uuid); $('#tr' + phone + '-' + uuid).remove(); reindex(); }
    else layer.msg(res.msg || '操作失败');
  }, 'json');
}
function lahei(phone, uuid) {
  layer.confirm('确定拉黑该号码吗？（拉黑后不再分配此号）', {title: '提示'}, function (idx) {
    layer.close(idx);
    $.post('../api.php?action=blacklist', {sid: uuid, phone: phone}, function (res) {
      if (res.code == 0) { layer.msg('拉黑成功'); delList(phone, uuid); $('#tr' + phone + '-' + uuid).remove(); reindex(); }
      else layer.msg(res.msg || '操作失败');
    }, 'json');
  });
}
function reindex() {
  $('#tabList>tr').each(function (i) { $(this).find('.xuhao').text(i + 1); });
}

// 新老号检测
function onDetectClick(phone, sid) {
  var $btn = $('#detect_' + phone + '_' + sid);
  if ($btn.length === 0) return;
  if ($btn.data('loading') === 1) return;
  $btn.data('loading', 1).text('[检测中...]');
  $.get('../api.php?action=detect&sid=' + encodeURIComponent(sid) + '&phone=' + encodeURIComponent(phone), function (data) {
    if (data && data.code === 0) {
      var state = (data.state || '').trim();
      var cls = 'detect-pill ' + (state === '老号' ? 'detect-pill-old' : 'detect-pill-new');
      $btn.replaceWith('<span class="' + cls + '">' + state + '</span>');
    } else {
      layer.msg((data && data.msg) ? data.msg : '检测失败', {icon: 2, offset: '15px'});
      $btn.data('loading', 0).text('[检测]');
    }
  }, 'json').fail(function () { layer.msg('网络错误', {icon: 2}); $btn.data('loading', 0).text('[检测]'); });
}

function initClipboard() {
  if (window._clipInst) { window._clipInst.destroy(); window._clipInst = null; }
  window._clipInst = new ClipboardJS('.copy-able');
  window._clipInst.on('success', function (e) { e.clearSelection(); layer.msg('复制成功'); });
  window._clipInst.on('error', function () { layer.msg('复制失败，请手动复制', {icon: 2}); });
}
</script>
</body>
</html>
