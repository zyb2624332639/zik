<?php
/**
 * 鲨鱼码（SharkMa）平台配置文件
 * ---------------------------------------------------------------
 * 本平台为豪猪码（haozhuma.cn）的 1:1 复刻前台 + 中转后台：
 *  - 前台 UI 1:1 复刻 h5.haozhuma.cn（layuiadmin 原版资源）
 *  - 后台实际中转豪猪码 API（4 个豪猪账号轮询，负载均衡）
 *  - 本站用户体系/余额/充值/返利为鲨鱼码自有，赚中间差价
 *  - 收到验证码才扣本站用户余额；豪猪侧成本由 4 个豪猪账号承担
 * ---------------------------------------------------------------
 */
date_default_timezone_set('Asia/Shanghai');
error_reporting(E_ERROR | E_PARSE);
ini_set('display_errors', '0');

define('SHARK_NAME',    '鲨鱼码');
define('SHARK_SLOGAN',  '鲨鱼码 - 专业短信验证码接收平台');
define('SHARK_VERSION', '1.0.0');

// 路径
define('SHARK_ROOT',    dirname(__DIR__));
define('SHARK_DATA',    SHARK_ROOT . '/data');
define('SHARK_LIB',     SHARK_ROOT . '/lib');

// ======================== 【售价/加价配置】 ========================
// 中间商差价：本站售价 = 豪猪成本价 * SHARK_MARKUP_RATE（向上取整到分）
// 豪猪微信类项目成本 0.120 元 → 本站售价 0.18 元
define('SHARK_MARKUP_RATE', 1.5);
// 余额预扣下限：取号前余额至少要够当前项目售价（不足拒绝取号）
define('SHARK_MIN_BALANCE_PRECHECK', true);
// 最后来码时间预警阈值（秒）：getMessage 返回的 time 与当前北京时间差距
// 超过该值，判定该号大概率不会来码，前端红色提醒用户释放换号
define('SHARK_STALE_WARN_SEC', 1800);   // 30 分钟
// 号码等待超时（秒）：与豪猪原版一致 240 个计数 * 2 秒 = 480 秒
define('SHARK_WAIT_TIMEOUT_SEC', 480);

// ======================== 【邀请返利配置】 ========================
// 通过邀请链接注册并首次在线充值的，邀请人得充值金额 5% 返利
define('SHARK_REBATE_RATE', 0.05);

// ======================== 【豪猪码 API 配置】 ========================
// SMS API 线路（并行竞速，谁先用谁）
define('HZ_API', 'https://api.haozhuma.cn/sms/');
// Web 端（h5）：项目搜索/国家列表/新老号检测需要网页会话 Cookie
define('HZ_WEB', 'https://h5.haozhuma.cn/');

// ======================== 【支付宝支付配置】 ========================
// 直接沿用鲨鱼后台压缩包内的商户账号（用户本人的）
define('ALIPAY_APP_ID', '2021006182666228');
define('ALIPAY_PRIVATE_KEY', 'MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQCL6IP8Xyp3BY6YwHID9P/QGehVAKtgj/P7SO2stFoagYkHHIGduOnQXIaR9qDqXCbWz94CHZQ9/6/iT73SDi3EmOOXLfc8FomRxOKU2rztWFms1G2qUZnOFo8xEcpjZBvCuJvHYWMIonWS9zr6AN2g2LY+Bil1tU0VoWYLzvnUnKE2Gi+xYQ3Oas9Agu77KaUKNP9QQ7jHkeOh/jydqcctH08R8FKLUYX92ajrVFrXGCTXX6ixstyijiifu/quC+E+d8gSJj8MWf8FLdqLsw52oFv4koTdQ7z6g0fhFDexD8ys71E85lHfGYLKz8jFiMZA3gjztVLJfNBzYtP8EZKJAgMBAAECggEABTyhZMWBeaiIgfZhc31Mw6hAmR6YC5p/zlYDEs3tDyUY8QjztL4P6cJuMBGm9swXERSBRxt+fxlDvF5x6LuqohCl+N9EgT2HuIrXKgK2WSek3aeq6NnlPlX7q0wdmFL43gpFHHVW/LhWBc0BamEKFVlJ7bA924p7KuuFE2fpKTiF0qNyQoBtkLjxSuXNgTw7flmOzfzP+zV/K138nPXkfSU9Z8NM0sNuz3O7ATj9EROQkl2oCSOd2+h1Z0VojLF7DARMYAz6F6nN/CVIJ9DupNij7rJiIsH1l1dX4P213CRXlEY28W9ppl0bhn7nLGf67WTfIkY7EeWGk8aA8PglgQKBgQC449O0Y11VrEobekzihOrduipq4ohZxS+UB4qDRwLnxcJwq/l7nc5WG2zHMaKfJK0rNoEK9+/hT0tW1pbC/vfBYr61VpHzwOQ52wSUkYuf1H77V8HD0SGgr0zsRXMBkeuUeBuHpvqGBiow7oVa/i2U4y+Ujs9/6eamL7mR+MuLQQKBgQDBt9BpImhrDr4J19rrTEthzokq+nboEr6YCtRueblx77xDtDhnCA/1e1mE4Jg2pE6b4w+sxBGL5Ne7isariYqL1bQlEnSq0f9eZOnM+NTqNUok0lpOrFby9mtSqLnhs84cBHYV7PQlD/uwangew7a3Fp3v4OGLPEOp7JU97aCdSQKBgFH0WxEowmSJfEf1zELUXC9wqAC87WetakuZlCJgxb7rACdlc68B4kZ03aDmNYmJfmEbRdQQ1vnuZhzV/fntfvDvzk0fVI7Rv9iNZthcM6HjVW4gFjmwZ9GMIvLQTgwyHFSxcLKOp5nk/aq279HHvXizw5F8RCoVCjI8EWvM9pyBAoGAXWn5Syl3duC2DWMUw1CYLUL+bEY5XrHjTMg0Jk32ehXkEDXw2OZPY84mnef8HqVe7tcwsNwfpfklet9x7Dg4IjRcWWAr+E+puGgrQldfvM0TwuvY9oUurJzdpg+NC2S8aFBSbUJFfTXW5fyBjjxMeL+kS4+C07Ss4F0gnqtfP1kCgYEAlQeXztdm7Zy2ICPNOZyOFnlnaMDWnprhyPAW4DMX/+D+WaMY3xZSg/+bERJLcVGIpz7NrTYqXk0TzBePveC7l5d6A0OsBXiX73GMnfTT5e0D1cnA9FTG5zquXkbhX4LGKnziPZ+UNZiJkgIn0hYHAzn8nMFMtSzjM89qvhnqLs4=');
define('ALIPAY_ALIPAY_PUBLIC_KEY', 'MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAjrSHBqqQFTBs1T7qVbiVKiANGZaQrFESfeZglBUnG9ntrPdLj8yzlyW+oSI3B71c0WkYKeCzsU4DeLzmjvXPiyOUxVFkFPXljAXd+dciiqrlcVzms4MpgOMlal5hPavzQWjX4LG+2psdQEhWcTFgl2dnRN9VwHjndquijB/8F2JdU14PwwhBUXigzou0EAegeZRMp3LoNC1XvrcKXo00L7i0mvbK/zEOnCoqG3e2IpwPqmNww01stTfqNdFakjIaBqZnAHPxwMnfwXbWcEJ/dp0GDrsI9PrTys5NYLgr2l1vegFKbWlZGajJqI8CLE6STLcYPOOL1UAh5orTzYleLQIDAQAB');
define('ALIPAY_SANDBOX', false);
// 充值开关：如支付宝回调异常可临时关闭（页面显示维护提示）
define('ALIPAY_ENABLED', true);

// ======================== 【豪猪码 4 账号配置】 ========================
// 与鲨鱼后台 data/hz_accounts.data.php 保持一致，4 账号轮询增强健壮性
// user/pass 为豪猪 API 密钥（hex），token 自动登录获取并缓存
function shark_hz_accounts_seed() {
    return [
        ['id'=>'acc_7b5f412f','label'=>'hhh123456789zyb','user'=>'3c90b5bbff8c74ae706a5414a1e4f5278f35459431b756ebff6f188c934689fe','pass'=>'3c90b5bbff8c74aedbd64ae3309091ecab0a4c3bbdab4caa45a54d783a9d1eaf','author'=>'hhh123456789zyb','enabled'=>true],
        ['id'=>'acc_db11af74','label'=>'z430490384','user'=>'7ff3a384051c09960ad0abfc8b1eaadf214e09d7d71eac8e5921060810d0571c','pass'=>'7ff3a384051c0996e2b5a701c48a99883a58a5d263853da764118624c45ba597','author'=>'z430490384','enabled'=>true],
        ['id'=>'acc_233da97d','label'=>'z2624332639','user'=>'1dd460d52ed86efeec51ac03655ce691bf65c119c97aa1a7be6bbfb4a2fa007a','pass'=>'1dd460d52ed86efedb6cac72f44f27679d1861a663dce6110507e7d413f332a0','author'=>'z2624332639','enabled'=>true],
        ['id'=>'acc_90ef0df6','label'=>'帅哥的(y17822186778)','user'=>'2db1d82a782e985566b115a607ea69ad057235acba6436ef5569eb7244da97f2','pass'=>'0246cf091cdabbdb4e5ddc86f5abff63945aefa6e3554232945c4b48bba43fbb','author'=>'z2624332639','enabled'=>true],
    ];
}

// 豪猪 h5 网页会话（项目搜索/国家列表/新老号检测需要）
// 通过浏览器登录 h5.haozhuma.cn 后抓取 PHPSESSID；失效后需重新抓取
// （点选验证码无法在 PHP 内自动完成，用浏览器自动化登录刷新，详见 progress.php）
function shark_hz_web_session_seed() {
    return [
        'phpsessid' => '8rk3kdj91egm07637r1vvgpvp1',  // 账号 y17822186778 的网页会话
        'captured_ts' => 1788125819,                   // 抓取时间（2026-08-31）
        'note' => '失效后用浏览器登录 h5.haozhuma.cn 抓取新 PHPSESSID 更新此处',
    ];
}

// 工具：站点 URL
function shark_site_url($path = '') {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? '') == 443);
    $scheme = $https ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    // 子目录下的资源路径校正
    return $scheme . '://' . $host . ($dir === '' ? '' : (strpos($path, 'views/') === 0 || strpos($path, 'assets/') === 0 ? $dir : $dir)) . '/' . ltrim($path, '/');
}

// 工具：本站售价（豪猪成本价 → 本站售价）
function shark_sell_price($hzPrice) {
    $p = floatval($hzPrice) * SHARK_MARKUP_RATE;
    return number_format(ceil($p * 100) / 100, 2, '.', '');
}
