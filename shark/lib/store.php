<?php
/**
 * 鲨鱼码 数据存储层
 * 全部数据以 JSON 存放在 data/ 目录，文件头带 <?php exit; ?> 防止直接下载
 * 关键写操作使用 flock 独占锁，支持虚拟主机（无需数据库）
 */
require_once __DIR__ . '/config.php';

// ---------- 底层文件读写（带锁） ----------
function shark_data_path($name) {
    return SHARK_DATA . '/' . $name . '.data.php';
}
function shark_data_load($name, $default = []) {
    $f = shark_data_path($name);
    if (!is_file($f)) return $default;
    $raw = @file_get_contents($f);
    if ($raw === false || $raw === '') return $default;
    // 去掉首行 PHP 退出保护头（exit 标记，防止数据文件被直接下载）
    $raw = preg_replace('/^<\?php\s+exit;?\s*\?>?/i', '', $raw, 1);
    $d = json_decode(trim($raw), true);
    return is_array($d) ? $d : $default;
}
function shark_data_save($name, $data) {
    if (!is_dir(SHARK_DATA)) @mkdir(SHARK_DATA, 0755, true);
    $f = shark_data_path($name);
    $payload = '<?php exit; ?>' . "\n" . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $fp = @fopen($f . '.tmp', 'w');
    if (!$fp) return false;
    flock($fp, LOCK_EX);
    ftruncate($fp, 0);
    fwrite($fp, $payload);
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return @rename($f . '.tmp', $f);
}

// 简易日志（追加写当天日志文件）
function shark_log($msg) {
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n";
    @file_put_contents(SHARK_DATA . '/shark.log', $line, FILE_APPEND | LOCK_EX);
}

// ---------- 豪猪账号（4 账号轮询） ----------
function shark_hz_accounts_load() {
    $accs = shark_data_load('hz_accounts', []);
    if (empty($accs)) {
        $accs = shark_hz_accounts_seed();
        foreach ($accs as &$a) {
            $a['token'] = ''; $a['token_ts'] = 0;
            $a['balance'] = ''; $a['balance_ts'] = 0;
            $a['last_used'] = 0;
        }
        unset($a);
        shark_data_save('hz_accounts', $accs);
    }
    return $accs;
}
function shark_hz_accounts_save($accs) { shark_data_save('hz_accounts', $accs); }

// ---------- 豪猪 h5 网页会话 ----------
function shark_hz_web_load() {
    $s = shark_data_load('hz_web', []);
    if (empty($s) || empty($s['phpsessid'])) {
        $s = shark_hz_web_session_seed();
        shark_data_save('hz_web', $s);
    }
    return $s;
}
function shark_hz_web_save($s) { shark_data_save('hz_web', $s); }

// ---------- 用户体系 ----------
function shark_users_load() { return shark_data_load('users', []); }
function shark_users_save($u) { shark_data_save('users', $u); }

function shark_user_find($username) {
    $username = strtolower(trim($username));
    foreach (shark_users_load() as $u) {
        if (strtolower($u['username']) === $username) return $u;
    }
    return null;
}
function shark_user_by_id($uid) {
    foreach (shark_users_load() as $u) {
        if ($u['uid'] === $uid) return $u;
    }
    return null;
}
function shark_user_update($uid, $changes) {
    $users = shark_users_load();
    foreach ($users as &$u) {
        if ($u['uid'] === $uid) {
            foreach ($changes as $k => $v) $u[$k] = $v;
            shark_users_save($users);
            return $u;
        }
    }
    unset($u);
    return null;
}

function shark_register($username, $password, $inviter = '') {
    $username = trim($username);
    if (!preg_match('/^[a-zA-Z][a-zA-Z0-9]{5,19}$/', $username)) {
        return [false, '账号需以英文字母开头，6-20位字母数字'];
    }
    if (strlen($password) < 6 || strlen($password) > 32) {
        return [false, '密码长度需 6-32 位'];
    }
    $users = shark_users_load();
    foreach ($users as $u) {
        if (strtolower($u['username']) === strtolower($username)) {
            return [false, '该账号已被注册'];
        }
    }
    // 校验邀请人
    $inviterUid = '';
    if ($inviter !== '') {
        $inv = shark_user_find($inviter);
        if ($inv) $inviterUid = $inv['uid'];
    }
    $uid = 'u_' . bin2hex(random_bytes(8));
    $users[] = [
        'uid' => $uid,
        'username' => $username,
        'pass_hash' => password_hash($password, PASSWORD_DEFAULT),
        'balance' => '0.00',
        'api_token' => bin2hex(random_bytes(16)),
        'inviter' => $inviter,             // 邀请人用户名
        'inviter_uid' => $inviterUid,
        'rebate_done' => false,           // 是否已发放过首充返利
        'created_at' => date('Y-m-d H:i:s'),
    ];
    shark_users_save($users);
    shark_log("新用户注册: $username 邀请人: " . ($inviter ?: '无'));
    return [true, $uid];
}

function shark_login_check($username, $password) {
    $u = shark_user_find($username);
    if (!$u || !password_verify($password, $u['pass_hash'])) {
        return [false, '账号或密码错误'];
    }
    return [true, $u];
}

// 余额变动（$amount 正=充值/返利，负=消费）
function shark_balance_change($uid, $amount, $type, $remark = '') {
    $users = shark_users_load();
    foreach ($users as &$u) {
        if ($u['uid'] === $uid) {
            $newBal = round(floatval($u['balance']) + floatval($amount), 3);
            if ($newBal < 0) return [false, '余额不足', floatval($u['balance'])];
            $u['balance'] = number_format($newBal, 2, '.', '');
            shark_users_save($users);
            // 写余额流水
            $ledger = shark_data_load('balance_ledger', []);
            $ledger[] = [
                'id' => 'L' . date('YmdHis') . substr(bin2hex(random_bytes(3)), 0, 5),
                'uid' => $uid, 'username' => $u['username'],
                'amount' => number_format(floatval($amount), 2, '.', ''),
                'balance_after' => $u['balance'],
                'type' => $type, 'remark' => $remark,
                'time' => date('Y-m-d H:i:s'),
            ];
            if (count($ledger) > 3000) $ledger = array_slice($ledger, -3000);
            shark_data_save('balance_ledger', $ledger);
            return [true, 'ok', floatval($u['balance'])];
        }
    }
    unset($u);
    return [false, '用户不存在', 0];
}

// ---------- 充值订单 ----------
function shark_orders_load() { return shark_data_load('orders', []); }
function shark_order_save($order) {
    $orders = shark_orders_load();
    $found = false;
    foreach ($orders as &$o) {
        if ($o['out_trade_no'] === $order['out_trade_no']) { $o = $order; $found = true; break; }
    }
    unset($o);
    if (!$found) $orders[] = $order;
    shark_data_save('orders', $orders);
}
function shark_order_find($no) {
    foreach (shark_orders_load() as $o) {
        if ($o['out_trade_no'] === $no) return $o;
    }
    return null;
}

// ---------- 消费记录（收码扣费） ----------
function shark_consume_add($rec) {
    $c = shark_data_load('consume', []);
    $rec['id'] = 'C' . date('YmdHis') . substr(bin2hex(random_bytes(3)), 0, 5);
    $rec['time'] = date('Y-m-d H:i:s');
    $c[] = $rec;
    if (count($c) > 5000) $c = array_slice($c, -5000);
    shark_data_save('consume', $c);
}

// ---------- 返利记录 ----------
function shark_rebate_add($rec) {
    $r = shark_data_load('rebate', []);
    $rec['id'] = 'R' . date('YmdHis') . substr(bin2hex(random_bytes(3)), 0, 5);
    $rec['time'] = date('Y-m-d H:i:s');
    $r[] = $rec;
    if (count($r) > 2000) $r = array_slice($r, -2000);
    shark_data_save('rebate', $r);
}

// ---------- 取号会话（本站用户持有的号码） ----------
// 每个号码记录：uid, sid, phone, hz_account_id, hz_token(运行时), price(本站售价),
//              cost(豪猪成本), acquired_ts, last_code_time, status(wait/success/fail),
//              yzm, sms, billed(是否已扣费)
function shark_phones_load() { return shark_data_load('phones', []); }
function shark_phones_save($p) { shark_data_save('phones', $p); }
function shark_phone_add($rec) {
    $phones = shark_phones_load();
    $phones[] = $rec;
    shark_phones_save($phones);
}
function shark_phone_update($uid, $sid, $phone, $changes) {
    $phones = shark_phones_load();
    foreach ($phones as &$p) {
        if ($p['uid'] === $uid && (string)$p['sid'] === (string)$sid && $p['phone'] === $phone) {
            foreach ($changes as $k => $v) $p[$k] = $v;
            shark_phones_save($phones);
            return $p;
        }
    }
    unset($p);
    return null;
}
function shark_phone_remove($uid, $sid, $phone) {
    $phones = shark_phones_load();
    $phones = array_values(array_filter($phones, function($p) use ($uid, $sid, $phone) {
        return !($p['uid'] === $uid && (string)$p['sid'] === (string)$sid && $p['phone'] === $phone);
    }));
    shark_phones_save($phones);
}

// ---------- 会话（登录态） ----------
function shark_session_start() {
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params(['httponly' => true, 'path' => '/']);
        session_start();
    }
}
function shark_current_user() {
    shark_session_start();
    if (empty($_SESSION['uid'])) return null;
    return shark_user_by_id($_SESSION['uid']);
}
function shark_require_login() {
    $u = shark_current_user();
    if (!$u) {
        if (basename($_SERVER['SCRIPT_NAME']) !== 'index.php') {
            header('Location: index.php');
            exit;
        }
        return null;
    }
    return $u;
}

// ---------- 项目缓存（web 会话失效时兜底） ----------
function shark_projects_cache() { return shark_data_load('projects_cache', []); }
function shark_projects_cache_set($keyword, $list) {
    $cache = shark_data_load('projects_cache', []);
    $cache[$keyword] = ['time' => time(), 'list' => $list];
    // 只保留 200 条关键词
    if (count($cache) > 200) $cache = array_slice($cache, -200, null, true);
    shark_data_save('projects_cache', $cache);
}
