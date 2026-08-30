<?php
/**
 * 鲨鱼码 - 豪猪码 API 中转客户端
 * ---------------------------------------------------------------
 * 能力：
 *  1. SMS API（api.haozhuma.cn/com/haozhuyun.com 三线路并行竞速）
 *     login / getPhone / getMessage / cancelRecv / cancelAllRecv /
 *     addBlacklist / getSummary
 *  2. 4 个豪猪账号自动轮询（负载均衡 + 余额不足跳过 + 403 自动重登）
 *  3. 取号轮询选账号；收码/释放/拉黑严格使用同一账号（号码归属）
 *  4. Web 端（h5.haozhuma.cn/api.php）：项目搜索 type=2、国家 type=17、
 *     新老号检测 type=46（需要网页会话 PHPSESSID，失效时项目缓存兜底）
 * ---------------------------------------------------------------
 */
require_once __DIR__ . '/store.php';

// ---------- 三线路并行竞速请求 ----------
function hz_request($params, $retries = 2) {
    $endpoints = [
        HZ_API,
        'https://api.haozhuma.com/sms/',
        'https://api.haozhuyun.com/sms/',
    ];
    for ($round = 0; $round <= $retries; $round++) {
        $mh = curl_multi_init();
        $handles = [];
        foreach ($endpoints as $idx => $ep) {
            $url = $ep . '?' . http_build_query($params);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 6,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 SharkMa/1.0',
                CURLOPT_HTTPHEADER => ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'],
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$idx] = $ch;
        }
        $active = null;
        $start = microtime(true);
        do {
            $st = curl_multi_exec($mh, $active);
            if ($active) {
                if (microtime(true) - $start > 6) break;
                curl_multi_select($mh, 0.3);
            }
        } while ($active && $st == CURLM_OK);

        $got403 = false; $lastErr = ''; $best = null;
        foreach ($handles as $idx => $ch) {
            $r = curl_multi_getcontent($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            if ($err) { $lastErr = "curl: $err"; continue; }
            if ($code === 403) { $got403 = true; $lastErr = 'http 403'; continue; }
            if ($code !== 200) { $lastErr = "http $code"; continue; }
            $d = json_decode($r, true);
            if (is_array($d)) {
                $c = (string)($d['code'] ?? '');
                if ($c === '0' || $c === '200') {
                    curl_multi_close($mh);
                    return $d;
                }
                if (!$best) $best = $d;
            }
        }
        curl_multi_close($mh);
        if ($best) return $best;
        if ($got403) {
            // token 失效：清除对应账号缓存 token
            $used = $params['token'] ?? '';
            if ($used) {
                $accs = shark_hz_accounts_load();
                foreach ($accs as $i => $a) {
                    if (($a['token'] ?? '') === $used) {
                        $accs[$i]['token'] = ''; $accs[$i]['token_ts'] = 0;
                        shark_hz_accounts_save($accs);
                        shark_log("豪猪API 403，已清除账号[{$a['label']}]失效token");
                        break;
                    }
                }
            }
            return ['code' => '-1', 'msg' => '接码平台认证失败，请稍后重试'];
        }
        if ($round < $retries) usleep(200000);
    }
    shark_log("豪猪所有线路失败: $lastErr api=" . ($params['api'] ?? '?'));
    return ['code' => '-1', 'msg' => '接码平台暂时不可用，请稍后重试'];
}

// ---------- 账号 token（登录缓存 30 天） ----------
function hz_account_token($accId, $force = false) {
    $accs = shark_hz_accounts_load();
    foreach ($accs as $i => $a) {
        if ($a['id'] !== $accId) continue;
        if (!$a['enabled']) return [null, null, '账号未启用'];
        if (!$force && !empty($a['token']) && intval($a['token_ts'] ?? 0) > time() - 86400 * 25) {
            return [$a['token'], $a, null];
        }
        $r = hz_request(['api' => 'login', 'user' => $a['user'], 'pass' => $a['pass']]);
        if ((string)($r['code'] ?? '') === '0' && !empty($r['token'])) {
            $accs[$i]['token'] = $r['token'];
            $accs[$i]['token_ts'] = time();
            shark_hz_accounts_save($accs);
            shark_log("豪猪账号[{$a['label']}]登录成功");
            return [$r['token'], $accs[$i], null];
        }
        shark_log("豪猪账号[{$a['label']}]登录失败: " . json_encode($r, JSON_UNESCAPED_UNICODE));
        return [null, $a, '账号登录失败: ' . ($r['msg'] ?? '未知错误')];
    }
    return [null, null, '账号不存在'];
}

// ---------- 轮询选账号（最久未使用 + 有 token 优先） ----------
function hz_pick_account($skipIds = []) {
    $accs = shark_hz_accounts_load();
    $cands = [];
    foreach ($accs as $a) {
        if (!$a['enabled']) continue;
        if (in_array($a['id'], $skipIds)) continue;
        $cands[] = $a;
    }
    usort($cands, function($x, $y) {
        return intval($x['last_used'] ?? 0) <=> intval($y['last_used'] ?? 0);
    });
    return $cands;
}

function hz_mark_account_used($accId) {
    $accs = shark_hz_accounts_load();
    foreach ($accs as $i => $a) {
        if ($a['id'] === $accId) { $accs[$i]['last_used'] = time(); shark_hz_accounts_save($accs); return; }
    }
}

// ---------- 取号（4 账号轮询） ----------
// 返回 [res, accountId]
function hz_get_phone($sid, $extra = []) {
    $skip = [];
    $lastErr = '所有豪猪账号均取号失败';
    for ($attempt = 0; $attempt < 4; $attempt++) {
        $cands = hz_pick_account($skip);
        if (!$cands) break;
        foreach ($cands as $acc) {
            [$token, , $err] = hz_account_token($acc['id']);
            if (!$token) { $skip[] = $acc['id']; $lastErr = $err; continue; }
            $params = array_merge(['api' => 'getPhone', 'token' => $token, 'sid' => $sid], $extra);
            $r = hz_request($params);
            $code = (string)($r['code'] ?? '-1');
            if ($code === '0' && !empty($r['phone'])) {
                hz_mark_account_used($acc['id']);
                return [$r, $acc['id'], $token];
            }
            $msg = $r['msg'] ?? '取号失败';
            // token 失效类：强制重登一次再跳过
            if (strpos($msg, '认证') !== false || strpos($msg, '登录') !== false || strpos($msg, 'Token') !== false) {
                [$token2, , $err2] = hz_account_token($acc['id'], true);
                if ($token2) {
                    $params['token'] = $token2;
                    $r2 = hz_request($params);
                    if ((string)($r2['code'] ?? '-1') === '0' && !empty($r2['phone'])) {
                        hz_mark_account_used($acc['id']);
                        return [$r2, $acc['id'], $token2];
                    }
                }
            }
            $lastErr = $msg;
            $skip[] = $acc['id'];
            shark_log("豪猪取号失败 账号[{$acc['label']}] sid=$sid: $msg");
        }
    }
    return [['code' => '-1', 'msg' => $lastErr], null, null];
}

// ---------- 用指定账号 token 调 SMS API（收码/释放/拉黑严格同账号） ----------
function hz_with_account($accId, callable $fn) {
    [$token, $acc, $err] = hz_account_token($accId);
    if (!$token) return ['code' => '-1', 'msg' => $err];
    $r = $fn($token);
    // 403 类失效：强制重登重试一次
    $msg = $r['msg'] ?? '';
    if ((string)($r['code'] ?? '') === '-1' && (strpos($msg, '认证') !== false || strpos($msg, 'Token') !== false || strpos($msg, '登录') !== false)) {
        [$token2, , $err2] = hz_account_token($accId, true);
        if ($token2) $r = $fn($token2);
    }
    return $r;
}

function hz_get_message($accId, $sid, $phone) {
    return hz_with_account($accId, function($token) use ($sid, $phone) {
        return hz_request(['api' => 'getMessage', 'token' => $token, 'sid' => $sid, 'phone' => $phone, 'tm' => time()]);
    });
}
function hz_cancel_recv($accId, $sid, $phone) {
    return hz_with_account($accId, function($token) use ($sid, $phone) {
        return hz_request(['api' => 'cancelRecv', 'token' => $token, 'sid' => $sid, 'phone' => $phone]);
    });
}
function hz_add_blacklist($accId, $sid, $phone) {
    return hz_with_account($accId, function($token) use ($sid, $phone) {
        return hz_request(['api' => 'addBlacklist', 'token' => $token, 'sid' => $sid, 'phone' => $phone]);
    });
}
function hz_cancel_all($accId) {
    return hz_with_account($accId, function($token) {
        return hz_request(['api' => 'cancelAllRecv', 'token' => $token]);
    });
}
function hz_summary($accId = null) {
    if (!$accId) {
        $cands = hz_pick_account();
        if (!$cands) return ['code' => '-1', 'msg' => '无可用账号'];
        $accId = $cands[0]['id'];
    }
    return hz_with_account($accId, function($token) {
        return hz_request(['api' => 'getSummary', 'token' => $token]);
    });
}

// ---------- Web 端（h5）请求 ----------
// 网页 token：用 PHPSESSID 无参数请求 api.php 获取（与当前登录网页用户绑定）
function hz_web_token($force = false) {
    $s = shark_hz_web_load();
    if (!$force && !empty($s['web_token']) && intval($s['web_token_ts'] ?? 0) > time() - 86400) {
        return $s['web_token'];
    }
    $ch = curl_init(HZ_WEB . 'api.php');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_POST => true,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120 Safari/537.36',
        CURLOPT_HTTPHEADER => ['X-Requested-With: XMLHttpRequest', 'Cookie: PHPSESSID=' . $s['phpsessid']],
        CURLOPT_REFERER => HZ_WEB . 'views/duanxin/index.html',
    ]);
    $r = curl_exec($ch);
    curl_close($ch);
    $d = json_decode($r, true);
    if (is_array($d) && !empty($d['token'])) {
        $s['web_token'] = $d['token'];
        $s['web_token_ts'] = time();
        shark_hz_web_save($s);
        return $d['token'];
    }
    return $s['web_token'] ?? '';
}

function hz_web_request($type, $params = [], $method = 'GET') {
    $s = shark_hz_web_load();
    $token = hz_web_token();
    $base = array_merge(['type' => $type, 'token' => $token], $params);
    $url = HZ_WEB . 'api.php?' . http_build_query($base);
    $ch = curl_init($url);
    $headers = ['X-Requested-With: XMLHttpRequest', 'Cookie: PHPSESSID=' . $s['phpsessid']];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120 Safari/537.36',
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_REFERER => HZ_WEB . 'views/duanxin/index.html',
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        // 参数同时放 query 与 body，兼容豪猪后端取参方式
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($base));
    }
    $r = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $d = json_decode($r, true);
    if (!is_array($d)) return ['code' => -1, 'msg' => 'Web接口响应异常'];
    return $d;
}

// 项目搜索（type=2），失败时走缓存兜底
function hz_search_projects($keyword) {
    $keyword = trim($keyword);
    $d = hz_web_request(2, ['gjc' => $keyword]);
    $ok = (int)($d['code'] ?? -1) === 200 && !empty($d['data']);
    if ($ok) {
        // 缓存成功结果
        shark_projects_cache_set($keyword, $d['data']);
        return ['code' => 200, 'data' => $d['data'], 'degraded' => false];
    }
    // 兜底：本地缓存
    $cache = shark_projects_cache();
    foreach ($cache as $kw => $item) {
        if ($kw === $keyword || (mb_strpos($kw, $keyword) !== false) || ($keyword !== '' && mb_strpos($kw, $keyword) !== false)) {
            return ['code' => 200, 'data' => $item['list'], 'degraded' => true,
                    'msg' => '豪猪网页会话已失效，以下为缓存数据，请联系管理员刷新会话'];
        }
    }
    return ['code' => -1, 'msg' => $d['msg'] ?? '项目搜索失败（豪猪网页会话可能已失效，请联系管理员）', 'degraded' => true];
}

// 国家列表（type=17）
function hz_countries() {
    $d = hz_web_request(17, []);
    if ((int)($d['code'] ?? -1) === 200) return $d['data'];
    // 兜底常用国家
    return [
        ['country_name' => '中国大陆', 'country_code' => 'cn', 'country_qu' => '+86'],
        ['country_name' => '中国香港', 'country_code' => 'hk', 'country_qu' => '+852'],
        ['country_name' => '中国台湾', 'country_code' => 'tw', 'country_qu' => '+886'],
    ];
}

// 新老号检测（type=46，需要网页 token）
function hz_detect_phone($sid, $phone) {
    $d = hz_web_request(46, ['phone' => $phone, 'sid' => $sid], 'POST');
    if (is_array($d) && (int)($d['code'] ?? -1) === 0) {
        return ['code' => 0, 'state' => $d['state'] ?? '未知'];
    }
    // token 失效时强制刷新网页 token 重试一次
    if (is_array($d) && strpos($d['msg'] ?? '', 'token') !== false) {
        hz_web_token(true);
        $d2 = hz_web_request(46, ['phone' => $phone, 'sid' => $sid], 'POST');
        if (is_array($d2) && (int)($d2['code'] ?? -1) === 0) {
            return ['code' => 0, 'state' => $d2['state'] ?? '未知'];
        }
        $d = $d2;
    }
    return ['code' => -1, 'msg' => $d['msg'] ?? '检测服务暂不可用（网页会话可能已失效）'];
}

// ---------- 最后来码时间新鲜度检测 ----------
// 返回 ['stale'=>bool, 'gap_sec'=>int, 'last_time'=>'YYYY-MM-DD HH:MM:SS']
function hz_code_freshness($lastTime) {
    if (!$lastTime) return ['stale' => false, 'gap_sec' => 0, 'last_time' => ''];
    $ts = strtotime($lastTime);
    if (!$ts) return ['stale' => false, 'gap_sec' => 0, 'last_time' => $lastTime];
    $gap = time() - $ts;
    return ['stale' => $gap > SHARK_STALE_WARN_SEC, 'gap_sec' => max(0, $gap), 'last_time' => $lastTime];
}
