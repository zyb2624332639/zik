<?php
/**
 * 鲨鱼码 统一 API 入口
 * ===============================================================
 * 模式一：本站前端 AJAX（cookie 会话鉴权）
 *   action=login/register/logout/userinfo/search/countries/
 *          getphone/getmessage/cancel/cancelall/blacklist/detect/
 *          active_phones/consume_records/recharge_records/
 *          fanli_info/fanli_records
 * 模式二：兼容豪猪码客户端 SMS API（api=xxx，api_token 鉴权）
 *   api=login/getPhone/getMessage/cancelRecv/cancelAllRecv/
 *       addBlacklist/getSummary
 *   —— 豪猪电脑客户端把 API 地址改成 http://本站域名/api.php，
 *      账号填鲨鱼码用户名、密码填 API 配置页的密钥即可直接使用
 * ===============================================================
 */
require_once __DIR__ . '/lib/hz.php';

header('Content-Type: application/json; charset=utf-8');

function jout($d) { echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }

// 记录/更新 sid→成本价 映射
function shark_remember_prices($list) {
    $map = shark_data_load('project_prices', []);
    foreach ($list as $it) {
        if (!empty($it['id'])) {
            $map[(string)$it['id']] = ['mc' => $it['mc'] ?? '', 'dj' => $it['dj'] ?? '0.12', 'ts' => time()];
        }
    }
    shark_data_save('project_prices', $map);
}
function shark_cost_of_sid($sid) {
    $map = shark_data_load('project_prices', []);
    if (isset($map[(string)$sid])) return floatval($map[(string)$sid]['dj']);
    return 0.12; // 豪猪绝大多数项目默认成本价
}

// 取号后的公共处理：建立本站号码会话
function shark_hold_phone($user, $sid, $sidName, $r, $accId) {
    $cost = shark_cost_of_sid($sid);
    $price = shark_sell_price($cost);
    $rec = [
        'uid' => $user['uid'],
        'username' => $user['username'],
        'sid' => (string)$sid,
        'sid_name' => $sidName,
        'phone' => $r['phone'],
        'hz_account_id' => $accId,
        'cost' => number_format($cost, 3, '.', ''),
        'price' => $price,
        'acquired_ts' => time(),
        'last_code_time' => '',
        'status' => 'wait',
        'yzm' => '',
        'sms' => '',
        'billed' => false,
    ];
    shark_phone_add($rec);
    return $rec;
}

// 收码成功扣费（幂等）
function shark_bill_for_code($phoneRec) {
    if (!empty($phoneRec['billed'])) return;
    [$ok, $msg] = shark_balance_change(
        $phoneRec['uid'], -floatval($phoneRec['price']), 'consume',
        '接收验证码 项目:' . ($phoneRec['sid_name'] ?: $phoneRec['sid']) . ' 号码:' . $phoneRec['phone']
    );
    if ($ok) {
        shark_consume_add([
            'uid' => $phoneRec['uid'],
            'username' => $phoneRec['username'],
            'sid' => $phoneRec['sid'],
            'sid_name' => $phoneRec['sid_name'],
            'phone' => $phoneRec['phone'],
            'cost' => $phoneRec['cost'],
            'price' => $phoneRec['price'],
            'yzm' => $phoneRec['yzm'],
            'sms' => mb_substr($phoneRec['sms'], 0, 200),
        ]);
        shark_log("收码扣费: {$phoneRec['username']} 项目={$phoneRec['sid_name']} 号码={$phoneRec['phone']} 验证码={$phoneRec['yzm']} 扣费={$phoneRec['price']}");
    } else {
        shark_log("收码扣费失败(余额不足?): {$phoneRec['username']} 号码={$phoneRec['phone']} msg=$msg");
    }
    shark_phone_update($phoneRec['uid'], $phoneRec['sid'], $phoneRec['phone'], [
        'billed' => true, 'status' => $ok ? 'success' : 'success_nobal',
    ]);
}

// ================================================================
// 模式二：豪猪兼容 SMS API
// ================================================================
$api = $_GET['api'] ?? $_POST['api'] ?? '';
if ($api !== '') {
    // api=login：user=鲨鱼用户名, pass=API密钥
    if ($api === 'login') {
        $u = shark_user_find($_REQUEST['user'] ?? '');
        $pass = $_REQUEST['pass'] ?? '';
        if (!$u || $pass !== $u['api_token']) {
            jout(['code' => -1, 'msg' => '账号或密钥错误（请在鲨鱼码 API配置 页查看）']);
        }
        jout(['msg' => 'success', 'code' => 0, 'token' => $u['api_token']]);
    }
    $token = $_REQUEST['token'] ?? '';
    $u = null;
    foreach (shark_users_load() as $x) { if (hash_equals($x['api_token'], (string)$token)) { $u = $x; break; } }
    if (!$u) jout(['code' => -1, 'msg' => 'Token失效，请重新登录']);

    switch ($api) {
        case 'getSummary':
            jout(['msg' => null, 'code' => 0, 'money' => $u['balance'],
                  'fanli_rs' => 0, 'fanli_je' => '0.00', 'num' => '500', 'zhekou' => '10',
                  'lx' => '鲨鱼码用户', 'ver' => '1.0',
                  'dizhi' => shark_site_url(''), 'log' => '欢迎使用' . SHARK_NAME]);

        case 'getPhone':
            $sid = $_REQUEST['sid'] ?? '';
            if ($sid === '') jout(['code' => -1, 'msg' => '缺少项目ID(sid)']);
            // 余额预检
            $price = shark_sell_price(shark_cost_of_sid($sid));
            if (SHARK_MIN_BALANCE_PRECHECK && floatval($u['balance']) < floatval($price)) {
                jout(['code' => -1, 'msg' => '余额不足（本次约需 ' . $price . ' 元），请先充值']);
            }
            $extra = [];
            foreach (['Province'=>'Province','isp'=>'isp','sp'=>'sp','phone'=>'phone','paragraph'=>'paragraph','exclude'=>'exclude'] as $k=>$k2) {
                if (isset($_REQUEST[$k]) && $_REQUEST[$k] !== '') $extra[$k2] = $_REQUEST[$k];
            }
            [$r, $accId] = hz_get_phone($sid, $extra);
            if ((string)($r['code'] ?? -1) !== '0') jout(['code' => -1, 'msg' => $r['msg'] ?? '取号失败']);
            shark_hold_phone($u, $sid, $sid, $r, $accId);
            jout(['code' => '0', 'msg' => '成功', 'sid' => (string)$sid,
                  'shop_name' => (string)$sid,
                  'country_name' => $r['country_name'] ?? '中国大陆',
                  'country_code' => $r['country_code'] ?? 'cn',
                  'country_qu' => $r['country_qu'] ?? '+86',
                  'phone' => $r['phone'],
                  'sp' => $r['sp'] ?? '',
                  'phone_gsd' => $r['phone_gsd'] ?? '']);

        case 'getMessage': {
            $sid = $_REQUEST['sid'] ?? '';
            $phone = preg_replace('/\D/', '', $_REQUEST['phone'] ?? '');
            $rec = null;
            foreach (shark_phones_load() as $p) {
                if ($p['uid'] === $u['uid'] && (string)$p['sid'] === (string)$sid && $p['phone'] === $phone) { $rec = $p; break; }
            }
            if (!$rec) jout(['code' => -1, 'msg' => '等待']);
            $r = hz_get_message($rec['hz_account_id'], $sid, $phone);
            $code = (string)($r['code'] ?? -1);
            if ($code === '0' && !empty($r['yzm'])) {
                $rec['yzm'] = $r['yzm'];
                $rec['sms'] = $r['sms'] ?? '';
                $rec['status'] = 'success';
                shark_phone_update($u['uid'], $sid, $phone, ['yzm'=>$r['yzm'], 'sms'=>$r['sms'] ?? '', 'status'=>'success']);
                shark_bill_for_code($rec);
                jout(['code' => 0, 'msg' => '成功', 'yzm' => $r['yzm'], 'sms' => $r['sms'] ?? '']);
            }
            if ($code === '-2') jout(['code' => -2, 'msg' => $r['msg'] ?? '获取失败']);
            $fresh = hz_code_freshness($r['time'] ?? '');
            shark_phone_update($u['uid'], $sid, $phone, ['last_code_time' => $r['time'] ?? '']);
            jout(['code' => -1, 'msg' => '等待', 'time' => $r['time'] ?? '',
                  'stale' => $fresh['stale'] ? 1 : 0, 'gap_min' => intval($fresh['gap_sec'] / 60)]);
        }

        case 'cancelRecv': {
            $sid = $_REQUEST['sid'] ?? '';
            $phone = preg_replace('/\D/', '', $_REQUEST['phone'] ?? '');
            $rec = null;
            foreach (shark_phones_load() as $p) {
                if ($p['uid'] === $u['uid'] && (string)$p['sid'] === (string)$sid && $p['phone'] === $phone) { $rec = $p; break; }
            }
            if ($rec) {
                hz_cancel_recv($rec['hz_account_id'], $sid, $phone);
                shark_phone_remove($u['uid'], $sid, $phone);
            }
            jout(['code' => 0, 'data' => null, 'msg' => 'success']);
        }

        case 'addBlacklist': {
            $sid = $_REQUEST['sid'] ?? '';
            $phone = preg_replace('/\D/', '', $_REQUEST['phone'] ?? '');
            $rec = null;
            foreach (shark_phones_load() as $p) {
                if ($p['uid'] === $u['uid'] && (string)$p['sid'] === (string)$sid && $p['phone'] === $phone) { $rec = $p; break; }
            }
            if ($rec) {
                hz_add_blacklist($rec['hz_account_id'], $sid, $phone);
                shark_phone_remove($u['uid'], $sid, $phone);
            }
            jout(['code' => 0, 'data' => null, 'msg' => 'success']);
        }

        case 'cancelAllRecv':
            // 释放本站用户自己的全部号码（绝不触碰同账号下其他用户的号码）
            foreach (shark_phones_load() as $p) {
                if ($p['uid'] === $u['uid']) {
                    hz_cancel_recv($p['hz_account_id'], $p['sid'], $p['phone']);
                    shark_phone_remove($u['uid'], $p['sid'], $p['phone']);
                }
            }
            jout(['code' => 0, 'data' => null, 'msg' => 'success']);

        default:
            jout(['code' => -1, 'msg' => '不支持的API: ' . $api]);
    }
}

// ================================================================
// 模式一：本站前端 AJAX
// ================================================================
$action = $_GET['action'] ?? $_POST['action'] ?? '';

if ($action === 'login') {
    [$ok, $res] = shark_login_check($_POST['username'] ?? '', $_POST['password'] ?? '');
    if (!$ok) jout(['code' => -1, 'msg' => $res]);
    shark_session_start();
    session_regenerate_id(true);
    $_SESSION['uid'] = $res['uid'];
    jout(['code' => 0, 'msg' => '登录成功', 'username' => $res['username'], 'balance' => $res['balance']]);
}

if ($action === 'register') {
    [$ok, $res] = shark_register($_POST['username'] ?? '', $_POST['password'] ?? '', trim($_POST['inviter'] ?? ''));
    if (!$ok) jout(['code' => -1, 'msg' => $res]);
    jout(['code' => 0, 'msg' => '注册成功，请登录']);
}

if ($action === 'logout') {
    shark_session_start();
    $_SESSION = [];
    session_destroy();
    jout(['code' => 0, 'msg' => '已退出']);
}

// 以下均需登录
$user = shark_current_user();
if (!$user) jout(['code' => -1, 'msg' => '请先登录', 'need_login' => 1]);

if ($action === 'userinfo') {
    jout(['code' => 0, 'username' => $user['username'], 'balance' => $user['balance'],
          'invite_url' => shark_site_url('reg.php?action=' . $user['username']),
          'api_token' => $user['api_token'], 'api_url' => shark_site_url('api.php')]);
}

if ($action === 'reset_token') {
    $newToken = bin2hex(random_bytes(16));
    $u2 = shark_user_update($user['uid'], ['api_token' => $newToken]);
    if ($u2) {
        shark_log("用户 {$user['username']} 重置了 API 密钥");
        jout(['code' => 0, 'msg' => '密钥已重置', 'api_token' => $newToken]);
    }
    jout(['code' => -1, 'msg' => '重置失败，请重试']);
}

if ($action === 'search') {
    $kw = trim($_GET['gjc'] ?? $_POST['gjc'] ?? '');
    if ($kw === '') jout(['code' => -1, 'msg' => '请输入关键词']);
    $r = hz_search_projects($kw);
    if (($r['code'] ?? -1) != 200) jout(['code' => -1, 'msg' => $r['msg'] ?? '搜索失败']);
    shark_remember_prices($r['data']);
    // 转换为本站售价
    $data = array_map(function($it) {
        return ['id' => $it['id'], 'mc' => $it['mc'], 'dj' => shark_sell_price($it['dj'])];
    }, $r['data']);
    jout(['code' => 200, 'msg' => $r['degraded'] ? ($r['msg'] ?? '') : '成功',
          'degraded' => $r['degraded'] ? 1 : 0, 'data' => $data]);
}

if ($action === 'countries') {
    jout(['code' => 200, 'data' => hz_countries()]);
}

if ($action === 'getphone') {
    $sid = trim($_POST['sid'] ?? $_GET['sid'] ?? '');
    if ($sid === '') jout(['code' => -1, 'msg' => '请选择要获取的项目']);
    $cost = shark_cost_of_sid($sid);
    $price = shark_sell_price($cost);
    if (SHARK_MIN_BALANCE_PRECHECK && floatval($user['balance']) < floatval($price)) {
        jout(['code' => -1, 'msg' => '余额不足（本项目收码扣费 ' . $price . ' 元），请先充值']);
    }
    $extra = [];
    foreach (['Province','isp','sp','phone','paragraph','exclude','num'] as $k) {
        if (isset($_REQUEST[$k]) && $_REQUEST[$k] !== '') $extra[$k] = $_REQUEST[$k];
    }
    [$r, $accId] = hz_get_phone($sid, $extra);
    if ((string)($r['code'] ?? -1) !== '0') {
        jout(['code' => -1, 'msg' => $r['msg'] ?? '取号失败，请重试']);
    }
    $map = shark_data_load('project_prices', []);
    $sidName = $map[(string)$sid]['mc'] ?? '';
    $rec = shark_hold_phone($user, $sid, $sidName, $r, $accId);
    jout(['code' => 0, 'msg' => '取号成功',
          'sid' => (string)$sid, 'phone' => $r['phone'],
          'country_name' => $r['country_name'] ?? '中国大陆',
          'country_qu' => $r['country_qu'] ?? '+86',
          'sp' => $r['sp'] ?? '', 'phone_gsd' => $r['phone_gsd'] ?? '',
          'price' => $rec['price']]);
}

if ($action === 'getmessage') {
    $sid = $_GET['sid'] ?? '';
    $phone = preg_replace('/\D/', '', $_GET['phone'] ?? '');
    $rec = shark_phone_update($user['uid'], $sid, $phone, []); // 不存在返回 null
    if (!$rec) {
        // 会话可能已被释放
        jout(['code' => -2, 'msg' => '号码会话不存在，请重新取号']);
    }
    $r = hz_get_message($rec['hz_account_id'], $sid, $phone);
    $code = (string)($r['code'] ?? -1);
    if ($code === '0' && !empty($r['yzm'])) {
        $rec['yzm'] = $r['yzm'];
        $rec['sms'] = $r['sms'] ?? '';
        shark_phone_update($user['uid'], $sid, $phone, ['yzm'=>$r['yzm'], 'sms'=>$r['sms'] ?? '', 'status'=>'success', 'last_code_time'=>$r['time'] ?? $rec['last_code_time']]);
        $fresh = hz_code_freshness($r['time'] ?? $rec['last_code_time']);
        shark_bill_for_code($rec);
        $u2 = shark_user_by_id($user['uid']);
        jout(['code' => 0, 'yzm' => $r['yzm'], 'sms' => $r['sms'] ?? '',
              'balance' => $u2['balance'], 'time' => $r['time'] ?? '']);
    }
    if ($code === '-2') {
        shark_phone_update($user['uid'], $sid, $phone, ['status' => 'fail']);
        jout(['code' => -2, 'msg' => $r['msg'] ?? '获取失败']);
    }
    // 等待中：返回最后来码时间 + 陈旧预警
    $lastTime = $r['time'] ?? $rec['last_code_time'] ?? '';
    if ($lastTime) shark_phone_update($user['uid'], $sid, $phone, ['last_code_time' => $lastTime]);
    $fresh = hz_code_freshness($lastTime);
    jout(['code' => -1, 'msg' => '等待', 'time' => $lastTime,
          'stale' => $fresh['stale'] ? 1 : 0,
          'gap_min' => intval($fresh['gap_sec'] / 60),
          'stale_tip' => $fresh['stale'] ? ('该号码最后来码时间为 ' . $lastTime . '，已过去 ' . intval($fresh['gap_sec']/60) . ' 分钟，大概率不会来验证码，建议【释放】后重新取号') : '']);
}

if ($action === 'cancel') {
    $sid = $_POST['sid'] ?? $_GET['sid'] ?? '';
    $phone = preg_replace('/\D/', '', $_POST['phone'] ?? $_GET['phone'] ?? '');
    $rec = null;
    foreach (shark_phones_load() as $p) {
        if ($p['uid'] === $user['uid'] && (string)$p['sid'] === (string)$sid && $p['phone'] === $phone) { $rec = $p; break; }
    }
    if ($rec) {
        hz_cancel_recv($rec['hz_account_id'], $sid, $phone);
        shark_phone_remove($user['uid'], $sid, $phone);
    }
    jout(['code' => 0, 'msg' => '释放成功']);
}

if ($action === 'cancelall') {
    foreach (shark_phones_load() as $p) {
        if ($p['uid'] === $user['uid']) {
            hz_cancel_recv($p['hz_account_id'], $p['sid'], $p['phone']);
            shark_phone_remove($user['uid'], $p['sid'], $p['phone']);
        }
    }
    jout(['code' => 0, 'msg' => '已释放您的全部号码']);
}

if ($action === 'blacklist') {
    $sid = $_POST['sid'] ?? $_GET['sid'] ?? '';
    $phone = preg_replace('/\D/', '', $_POST['phone'] ?? $_GET['phone'] ?? '');
    $rec = null;
    foreach (shark_phones_load() as $p) {
        if ($p['uid'] === $user['uid'] && (string)$p['sid'] === (string)$sid && $p['phone'] === $phone) { $rec = $p; break; }
    }
    if ($rec) {
        hz_add_blacklist($rec['hz_account_id'], $sid, $phone);
        shark_phone_remove($user['uid'], $sid, $phone);
    }
    jout(['code' => 0, 'msg' => '拉黑成功']);
}

if ($action === 'detect') {
    $sid = $_GET['sid'] ?? $_POST['sid'] ?? '';
    $phone = preg_replace('/\D/', '', $_GET['phone'] ?? $_POST['phone'] ?? '');
    $r = hz_detect_phone($sid, $phone);
    jout($r);
}

if ($action === 'active_phones') {
    // 页面刷新后恢复当前用户未完成的号码列表
    $list = [];
    foreach (shark_phones_load() as $p) {
        if ($p['uid'] === $user['uid']) {
            $list[] = [
                'sid' => $p['sid'], 'phone' => $p['phone'],
                'sp' => '', 'phone_gsd' => '',
                'country_qu' => '+86', 'country_name' => '中国大陆',
                'yzm' => $p['yzm'], 'sms' => $p['sms'],
                'time' => $p['last_code_time'], 'status' => $p['status'],
                'price' => $p['price'], 'sid_name' => $p['sid_name'],
                'acquired_ts' => $p['acquired_ts'],
            ];
        }
    }
    jout(['code' => 0, 'data' => $list]);
}

if ($action === 'consume_records') {
    $all = array_reverse(shark_data_load('consume', []));
    $mine = array_values(array_filter($all, function($r) use ($user) { return $r['uid'] === $user['uid']; }));
    jout(['code' => 0, 'data' => array_slice($mine, 0, 200)]);
}

if ($action === 'recharge_records') {
    $orders = array_reverse(shark_orders_load());
    $mine = array_values(array_filter($orders, function($r) use ($user) { return $r['uid'] === $user['uid']; }));
    jout(['code' => 0, 'data' => array_slice($mine, 0, 200)]);
}

if ($action === 'fanli_info') {
    $rebates = array_reverse(shark_data_load('rebate', []));
    $mine = array_filter($rebates, function($r) use ($user) { return $r['uid'] === $user['uid']; });
    $totalPeople = count(array_unique(array_map(function($r){ return $r['from_user']; }, $mine)));
    $totalAmount = number_format(array_sum(array_map(function($r){ return floatval($r['amount']); }, $mine)), 2, '.', '');
    jout(['code' => 0,
          'invite_url' => shark_site_url('reg.php?action=' . $user['username']),
          'total_people' => $totalPeople, 'total_amount' => $totalAmount]);
}

if ($action === 'fanli_records') {
    $rebates = array_reverse(shark_data_load('rebate', []));
    $start = $_GET['startime'] ?? '';
    $end = $_GET['endtime'] ?? '';
    $mine = [];
    foreach ($rebates as $r) {
        if ($r['uid'] !== $user['uid']) continue;
        if ($start && $r['time'] < $start) continue;
        if ($end && $r['time'] > $end) continue;
        $mine[] = ['sm' => $r['sm'] ?? '', 'je' => $r['amount'], 'sj' => $r['time']];
    }
    $totalPeople = count(array_unique(array_map(function($r){ return $r['from_user'] ?? ''; }, array_filter($rebates, function($r) use ($user){ return $r['uid']===$user['uid']; }))));
    $totalAmount = number_format(array_sum(array_map(function($r){ return floatval($r['amount']); }, array_filter($rebates, function($r) use ($user){ return $r['uid']===$user['uid']; }))), 2, '.', '');
    jout(['code' => 200, 'data' => $mine, 'rs' => $totalPeople, 'je' => $totalAmount]);
}

jout(['code' => -1, 'msg' => '未知操作: ' . $action]);
