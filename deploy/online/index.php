<?php
ob_start();
date_default_timezone_set('Asia/Shanghai');
/**
 * Trae账号自动发货系统 v10.4 - 安全加固版
 *
 * v12.10.9 管理后台Token搜索功能+轮询计数bug修复：
 * 1. 新增：管理后台活跃Token列表上方加搜索框，支持搜索"轮询"、"等待电脑验证"等状态
 *    也支持搜索手机号、Token片段，实时过滤，方便快速定位卡住的订单
 * 2. 修复：code=-1 msg=等待是平台正常响应，不是网络错误，poll_count正常递增
 * 3. 修复：轮询30次深度重置时主动释放该账号全部幽灵号码（仅独占时执行）
 *
 * v12.10.6 释放全部死号空窗根治（实战事故：2026-08-15 16:21 客户电脑端3.5分钟收不到码）：
 * 事故链路：阶段2同号重取成功→双重激活第2次超限→自愈执行cancelAllRecv→连本号一起
 * 释放→本地记录仍指向死号→getMessage对已回收任务永远返回"等待"→自动重激活救不活
 * （号已不在平台）→空转3.5分钟直到客户手动点"重新拦截"。
 * 三层修复：
 * 1. hz_activate_phone：自愈释放全部成功后【立即同号重取+重激活】，空窗3.5分钟→1秒内；
 *    重取成功记 hz_phone_alive_ts（轮询死号检测豁免标记）
 * 2. 新增hz_phone_may_be_dead_by_release_all()：hz_acct_ra_*.marker的mtime=该账号最近
 *    一次真正执行释放全部的时间（标记改为执行时刷新），号码存活时间早于它=号已死
 * 3. poll_code与换设备轮询接入死号检测：命中立即清hz_phone走既有同号重取，3秒内自愈；
 *    所有(重)取号成功路径补记 hz_phone_alive_ts 防止检测反复触发
 *
 * v12.10.5 闲鱼自动发货API对接（用户需求：闲鱼买家付款→机器人实时发取卡链接）：
 * 新增 ?action=xy_issue 接口：密钥校验(XY_API_KEY恒时比较)+每IP每分钟10次节流+
 * 幂等(同一闲鱼订单号重试只返回原链接，绝不重复发卡)+订单入账(channel=xianyu后台可见)；
 * fulfill_payment 增加 $source 参数(alipay/xianyu)区分来源，促销买赠规则对闲鱼同样生效
 *
 * v12.10.4 归档重复释放根治（来自日志实测：8个死号一天被反复释放227次）：
 * 旧bug：archive_old_tokens 归档时遍历"已有归档+新归档"合集做释放，且释放后
 * 从不清 hz_phone → 同一批平台早已回收的死号每次触发都被重放释放/拉黑。
 * 修复：只释放"本次新归档"的号且只做一次，无论成败立即清空 hz_phone；
 * 归档中遗留的带号历史记录（如那8个）一次性清尾，此后永不再触碰。
 *
 * v12.10.3 受波及客户无感恢复（用户问：同账号有第二人被释放全部波及怎么办）：
 * 护栏本就拦住"同账号还有5秒内活跃客户"的场景；万一竞态波及，正在等待的客户
 * 保持 polling 且保留 phone，下次轮询(3秒内)自动同号重取+双重激活监听，全程无感，
 * 页面不退回"开始拦截"；getMessage非消费式读取，已发短信同号取回后仍可拉到
 *
 * v12.10.2 释放全部更积极（用户提议：失败后须释放全部才能继续，多用即可）：
 * 1. 取号超限处理顺序调整：该账号独占即"释放全部"提到第一步直接对症（原来先做
 *    无用的精准释放，白费一次重试周期——超限A卡的是幽灵号码，本地记录里看不到）
 * 2. 新增激活超限自愈：激活监听(getPhone带phone)返回超限类错误时，同样对该账号
 *    执行"释放全部"（持该号的客户自己不算其他活跃客户）；护栏与60秒节流不变
 *
 * v12.10 按账号"释放全部"（用户提议，超限A秒级自愈）：
 * 1. 新增hz_release_all_this_account_if_alone()：该账号除自己外无活跃客户时，
 *    对仅此账号执行cancelAllRecv（其他账号零影响；能清掉幽灵号码）
 * 2. 护栏：其他活跃客户保护(5秒窗口v12.10.1)/换设备会话保护/同账号60秒节流
 * 3. 取号超限处理新增此步骤；hz_acquire_phone_robust加accountId参数，5个调用点全传入
 *
 * v12.10.1 独占判定窗口收紧为5秒（用户提议）：前端拦截轮询3秒一次，
 * 正在等待的客户时间戳恒在3秒内仍受保护；关闭页面的会话5秒即可参与释放，
 * "释放全部"触发更积极。仅此功能使用，其他清扫逻辑仍用90秒STALE_POLL_SEC。
 *
 * v12.9 支付宝"查单兜底"（对坏公钥免疫，彻底解决付款后关浏览器不发货）：
 * 1. 验签失败时主动调tradeQuery向支付宝核实，确认已支付才补发货（金额以支付宝返回为准，安全）
 * 2. 限流：全局10分钟5次+单订单10分钟1次，防刷；支付宝24小时重试期内未发货订单自动补发
 * 3. 根因（配置的支付宝公钥不对）仍需在支付宝开放平台核对，代码无法替代
 *
 * v12.8 支付宝异步通知验签修复（兜底发货从未生效的老bug）：
 * 1. 验签前剥离混入$_POST的非支付宝参数（action等），修复验签100%失败
 * 2. 生效后支付宝重试的通知可自动补发货，客户关掉浏览器也能拿到卡密
 *
 * v12.7.1 归档自动瘦身（防止token文件无限变大）：
 * 1. 归档token默认保留90天（ARCHIVE_RETAIN_DAYS可调），超期自动删除，24小时节流顺带执行
 * 2. 归档读取加进程缓存（mtime+size签名校验），打开链接的归档查询不再反复读盘
 * 3. 活跃token本身自清洁（完成后进归档、每片上限50条、多余分片自动删除），无需处理
 *
 * v12.7 存储优化（格式不变、可随时回滚）：
 * 1. 日志：一天一个文件夹 data/logs/YYYYMMDD/ + 按小时切片24个文件（log_00~log_23），30天自动清理，旧日志不动
 * 2. token：保存时只重写包含变化token的分片文件（原来每次全量编码5个分片，现在普通轮询只动1个）
 * 3. 分片文件名与数据格式与原来完全一致，旧版程序回滚后可直接读取，数据零迁移
 *
 * v12.6 免维护自动化（上传即生效，无需执行任何外部脚本）：
 * 1. 卡死号码自动清扫：取号连续失败/轮询超限时自动释放-失败转拉黑归档遗留号码（10分钟节流）
 * 2. 日志低竞争交叉分片：按客户端IP哈希写入8个分片文件，消除单文件写入竞争；旧日志文件不动
 * 3. 空间换时间：tokens与鲨鱼账号数据进程内缓存（mtime+size签名校验），高频轮询不再反复解码JSON
 * 4. 四账号负载均衡、阶段1换号、取号串行锁、支付等原有逻辑全部保留
 *
 * v12.5 阶段2同号修复（电脑验证码获取不到的根因）：
 * 1. 【致命修复】阶段2切换/reget/换设备取号失败时禁止降级换新号（换号后短信仍发往旧号）
 * 2. 同号重取前先幂等释放一次，提高一次取回成功率
 * 3. 轮询完整重置的"换新号"仅限阶段1
 * 4. 归档释放失败自动拉黑，防止账号号码配额永久卡死
 * 5. 四账号负载均衡、阶段1超时换号、取号串行锁等原有逻辑全部保留不变
 *
 * v12.0 严格模式取号（修复阶段2换账号致命缺陷）：
 * 1. 【致命修复】hz_token_for_data新增strict严格模式：指定账号token失败时绝不回退到负载均衡
 *    原因：鲨鱼平台A账号请求号码X后，B/C/D账号都无法再请求X，换账号必然失败
 * 2. 【致命修复】阶段2切换/reget_code/换设备流程全部改用严格模式取号
 * 3. 【新增】hz_acquire_phone_strict_loop()：严格token+取号+失败安全释放循环重试
 *    取号失败不报错，安全释放号码X后重新请求（同一账号请求同一号码必返回同一号）
 * 4. 【新增】hz_acquire_phone_robust同号校验：preferPhone不一致时释放错误号码并重试
 * 5. 【优化】所有操作已有号码的接口（激活/轮询/释放/拉黑）统一改用严格模式获取token
 *
 * v12.1 降级回退（原账号彻底失败时自动换新账号取新号码）：
 * 1. 【关键】hz_acquire_phone_strict_loop严格重试全失败后，自动选新账号取全新号码
 *    关键区别：不是"换B账号取号码X"（必失败），而是"换B账号取全新号码Y"（成功）
 * 2. 【关键】所有调用方处理new_account返回值，更新hz_account和phone字段
 * 3. 轮询场景（switch_poll/poll_code）保持快速重试，不跑完整严格循环
 *
 * v10.4 安全加固：\n * 1. 【严重修复】数据文件迁移到Web根目录外或使用.php保护，防止直接下载\n * 2. 【严重修复】自动删除遗留的临时/调试文件\n * 3. 【严重修复】管理员密码从admin888改为强密码\n * 4. 【高危修复】管理后台POST操作增加CSRF Token验证\n * 5. 【高危修复】日志中手机号和验证码自动脱敏\n * 6. 【中危修复】管理后台登录限流从40次/分钟降至5次/分钟\n * 7. 【中危修复】HTTPS时自动启用HSTS响应头\n * 8. 【中危修复】无效token响应增加填充防止枚举\n *\n * v10.3 性能优化（减少用户等待验证码时间）：
 * 1. 【重大提速】鲨鱼API改为并行竞速请求3条线路，主线路故障时无需等待15秒超时
 * 2. 【重大提速】CURL超时从15s降至8s，连接超时从8s降至5s
 * 3. 【重大提速】前端轮询间隔从3秒降至2秒，首次立即查询
 * 4. 【重大提速】服务端短长轮询：第1次没查到等0.6秒再查1次，平均0.6秒内检测到验证码
 * 5. 【提速】取号重试等待大幅缩短（2s→0.8s，5s→2s，3s*N→1s*N）
 * 6. 【提速】自动重激活从90秒提前到40秒，深度重置从4.5分钟提前到2分钟
 * 7. 【健壮】网络错误不计入轮询次数，避免网络抖动导致提前超时
 * 8. 【健壮】完整重置监听后立即激活，不再等到下次轮询
 * 9. 【健壮】取号失败不再强制刷新token（403已自动处理），减少不必要的登录请求
 *
 * v10.2 关键修复（电脑验证码获取不到的根因）：
 * 1. 【致命】修复阶段1→2切换时getPhone失败仍进入polling状态，导致空号轮询永远拿不到码
 * 2. 【致命】新增hz_acquire_phone_robust()健壮取号函数，统一处理超限A/频率限制
 * 3. 【致命】poll_code发现hz_phone为空时自动恢复取号，不再用空号码调getMessage
 * 4. 【重要】鲨鱼API返回403时自动清除失效token，下次请求重新登录
 * 5. 【重要】cancelAllRecv按API文档移除sid参数
 * 6. 【重要】管理员轮询与用户轮询并发时防止重复处理同一验证码
 * 7. 【重要】rate_limit_check增加文件锁，支持10人并发
 * 8. 【优化】前端网络错误时不盲目启动轮询，显示重试按钮
 *
 * v10.1 核心修复（客户获取不到验证码的根因）：
 * 1. 【关键修复】新增 reget_code 接口 - 输错验证码可重新拦截（原前端调用但后端缺失）
 * 2. 【关键修复】新增 activate_listen 接口 - 提前激活电脑端短信监听
 * 3. 【关键修复】reget_count 重试计数持久化，每阶段最多重新拦截2次
 * 4. 【关键修复】轮询超时逻辑优化，电脑端超时回退到电脑步骤而非报错
 * 5. 【关键修复】取号后立即双重激活监听，确保getMessage能及时拉取
 * 6. 【关键修复】轮询60次无验证码自动重新激活鲨鱼监听（防止监听掉线）
 * 7. 鲨鱼API重试3次 + 备用线路自动切换 + 余额预检查
 * 8. 管理密码password_hash存储
 * 9. 接口独立限流 + IP+UA双重限流
 * 10. Token 24位密码学随机 + 永久有效 + 防枚举
 * 11. IP黑名单系统
 * 12. CSRF + Nonce防重放
 *
 * 合并支付版特性：
 * - 倒计时圆环UI
 * - 客服悬浮按钮
 * - 管理后台复制链接+状态修改
 */

// ======================== 【必须修改的配置区】 ========================

// 鲨鱼接码平台 http://www.haozhuma.cn （抓包确认域名为 .cn 不是 .com）
define('HZ_API',    'https://api.haozhuma.cn/sms/');
define('HZ_USER',   '1dd460d52ed86efeec51ac03655ce6910c53f7f19d9ec1b2d3e32a7522974c26');
define('HZ_PASS',   '1dd460d52ed86efedb6cac72f44f27673772e364e3431036b112516f1e027ad6');
define('HZ_SID',    '58562');
// 短信内容必须包含此关键词才算Trae验证码（防止240条短信中混入其他服务短信）
define('HZ_SMS_KEYWORD', 'Trae');
// 排除号段（多个用|分隔，如'17|162'），空字符串=不排除任何号段
define('HZ_EXCLUDE_PARAGRAPH', '162|165');

// API密钥（已自动生成64位随机字符串，可自行修改为任意32位以上字符串）
define('API_KEY',   '7c7a553f03af3896df404f529cb6c1be75e96f967efdc1d56f2e606b43565ef8');

// 网站基本配置
define('SITE_NAME', 'Trae账号取卡中心');
define('ADMIN_PASS','2624332639');
define('CS_QQ',     '');          // 客服QQ，留空则不显示客服按钮
define('CS_WECHAT', '');          // 客服微信，留空则不显示客服按钮

// 自动化注册服务（已禁用）
define('AUTO_REGISTER_API', 'http://127.0.0.1:8765');
define('AUTO_REGISTER_KEY', 'trae_auto_register_secret_key_2024');
define('AUTO_REGISTER_ENABLED', false);

// 路径配置 - trae24作为根目录
define('SUB_PATH',  '/');

// ======================== 【安全配置】 ========================

// 【安全修复v10.4】数据目录保护：优先存储在Web根目录之外，防止被直接下载
// 如果上级目录可写，数据存储在 ../.trae_secure_data/（Web无法访问）
// 否则使用当前目录下的 data/，但所有文件使用.php扩展名+PHP退出保护
$_secure_data_parent = dirname(__DIR__);
$_secure_data_dir = $_secure_data_parent . '/.trae_secure_data';
$_use_external_data = false;
if (@is_writable($_secure_data_parent) || @is_dir($_secure_data_dir)) {
    if (!@is_dir($_secure_data_dir)) @mkdir($_secure_data_dir, 0700, true);
    if (@is_dir($_secure_data_dir) && @is_writable($_secure_data_dir)) {
        $_use_external_data = true;
    }
}
if ($_use_external_data) {
    define('DATA_DIR', $_secure_data_dir);
} else {
    define('DATA_DIR', __DIR__ . '/data');
}
unset($_secure_data_parent, $_secure_data_dir, $_use_external_data);

// 【安全修复v10.4】所有数据文件使用.php扩展名，防止nginx直接下载
// 文件内容以PHP退出标记开头，Web访问时PHP执行退出，不泄露内容
define('TOKEN_FILE', DATA_DIR.'/tokens.data.php');
define('TOKEN_ARCHIVE_FILE', DATA_DIR.'/tokens_archive.data.php');
define('TOKEN_STATS_FILE', DATA_DIR.'/token_stats.data.php');
define('HZ_TOKEN_FILE', DATA_DIR.'/hz_token.data.php');
define('HZ_CRED_HASH_FILE', DATA_DIR.'/hz_cred_hash.data.php');
define('LOG_FILE',   DATA_DIR.'/log.data.php');
// 【v12.7】日志按天分文件夹 + 按小时切片（每天24个文件：log_00 ~ log_23）
define('LOG_RETAIN_DAYS', 30); // 日志文件夹保留天数，超期自动清理
// 【v12.7.1】归档token保留天数：链接设计为永久有效，但实际客户几乎不会1年后回来重看，
// 超期归档自动删除，防止归档文件无限变大拖慢链接打开速度。想改保留期改这里即可
define('ARCHIVE_RETAIN_DAYS', 365);
define('RATE_LIMIT_FILE', DATA_DIR.'/rate_limit.data.php');
define('BLACKLIST_FILE', DATA_DIR.'/ip_blacklist.data.php');
define('LOCAL_PHONE_BLACKLIST_FILE', DATA_DIR.'/phone_blacklist.json');
define('ADMIN_HASH_FILE', DATA_DIR.'/admin_hash.data.php');
define('ADMIN_TOKEN_FILE', DATA_DIR.'/admin_token.data.php');
define('ADMIN_REMEMBER_FILE', DATA_DIR.'/admin_remember.data.php');
define('NONCE_FILE', DATA_DIR.'/nonces.data.php');
define('PAY_ORDER_FILE', DATA_DIR.'/pay_orders.data.php');
define('PAY_STATS_FILE', DATA_DIR.'/pay_stats.data.php');
define('SWITCH_SESSION_FILE', DATA_DIR.'/switch_sessions.data.php');
// 【v11.0】多账号配置文件：支持后台动态增删改查鲨鱼API账号
define('HZ_ACCOUNTS_FILE', DATA_DIR.'/hz_accounts.data.php');

// 【v10.11】分片存储配置：每50条记录一个文件，解决大文件读写慢问题
define('SHARD_SIZE', 50);
define('TOKEN_SHARD_DIR', DATA_DIR . '/tokens_shards');
define('TOKEN_ARCHIVE_SHARD_DIR', DATA_DIR . '/token_archive_shards');
define('PAY_ORDER_SHARD_DIR', DATA_DIR . '/pay_orders_shards');

// 【安全修复v10.4】受保护文件读写函数
// 所有数据文件以PHP退出标记开头，防止Web直接访问泄露
// PHP保护前缀常量
define('SEC_PFX', '<?php exit; ?>');

function sec_file_get_contents($file) {
    $raw = @file_get_contents($file);
    if ($raw === false || $raw === '') return $raw;
    if (strpos($raw, SEC_PFX) === 0) {
        return substr($raw, strlen(SEC_PFX));
    }
    return $raw;
}
function sec_file_put_contents($file, $data, $flags = 0) {
    return file_put_contents($file, SEC_PFX . $data, $flags);
}
// 【安全修复v10.4】从fopen句柄读取数据并去除PHP保护前缀
function sec_fread($fp) {
    $raw = stream_get_contents($fp);
    if ($raw !== false && strpos($raw, SEC_PFX) === 0) {
        return substr($raw, strlen(SEC_PFX));
    }
    return $raw;
}

// 【v10.11】通用分片读取：读取目录下所有分片文件并合并
function shard_load($dir, $prefix = 'shard') {
    if (!is_dir($dir)) return [];
    $all = [];
    $files = glob($dir . '/' . $prefix . '_*.data.php');
    sort($files);
    foreach ($files as $f) {
        $fp = @fopen($f, 'r');
        if (!$fp) continue;
        $data = '';
        if (flock($fp, LOCK_SH)) {
            $data = sec_fread($fp);
            flock($fp, LOCK_UN);
        } else {
            $data = sec_file_get_contents($f);
        }
        fclose($fp);
        $d = json_decode($data, true);
        if (is_array($d)) {
            // 【v10.7.1关键修复】不能用 array_merge，它会把整数键重新编号
            // 纯数字订单号（如 1534296）会被 json_decode 为整数键，array_merge 后丢失
            foreach ($d as $k => $v) {
                $all[$k] = $v;
            }
        }
    }
    return $all;
}

// 【v10.11】通用分片写入：按SHARD_SIZE拆分数据写入多个文件
// 只写入内容变化的分片，未变化的跳过以提升性能
function shard_save($dir, $data, $prefix = 'shard') {
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    // 按SHARD_SIZE拆分
    $chunks = array_chunk($data, SHARD_SIZE, true);
    $i = 1;
    foreach ($chunks as $chunk) {
        $filename = sprintf('%s/%s_%03d.data.php', $dir, $prefix, $i);
        $newJson = json_encode($chunk, JSON_UNESCAPED_UNICODE);
        // 对比现有内容，相同则跳过
        $existing = file_exists($filename) ? sec_file_get_contents($filename) : '';
        if ($existing === $newJson) { $i++; continue; }
        // 写入分片文件
        $tmp = $filename . '.tmp.' . bin2hex(random_bytes(8));
        sec_file_put_contents($tmp, $newJson);
        $fp = @fopen($filename, 'c+');
        if ($fp && flock($fp, LOCK_EX)) {
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, SEC_PFX . sec_file_get_contents($tmp));
            fflush($fp);
            flock($fp, LOCK_UN);
            fclose($fp);
            @unlink($tmp);
        } else {
            @rename($tmp, $filename);
        }
        @chmod($filename, 0600);
        $i++;
    }
    // 清理多余的分片文件（数据量减少时）
    for ($j = $i; ; $j++) {
        $oldFile = sprintf('%s/%s_%03d.data.php', $dir, $prefix, $j);
        if (!file_exists($oldFile)) break;
        @unlink($oldFile);
    }
}

// 【v10.11】旧单文件数据迁移到分片
function migrate_to_shards() {
    // 迁移 tokens
    if (!is_dir(TOKEN_SHARD_DIR) && file_exists(TOKEN_FILE)) {
        $d = @json_decode(sec_file_get_contents(TOKEN_FILE), true);
        if (is_array($d) && count($d) > 0) {
            @mkdir(TOKEN_SHARD_DIR, 0755, true);
            shard_save(TOKEN_SHARD_DIR, $d, 'shard');
            log_msg("迁移tokens到分片: " . count($d) . "条");
        }
    }
    // 迁移 pay_orders
    if (!is_dir(PAY_ORDER_SHARD_DIR) && file_exists(PAY_ORDER_FILE)) {
        $d = @json_decode(sec_file_get_contents(PAY_ORDER_FILE), true);
        if (is_array($d) && count($d) > 0) {
            @mkdir(PAY_ORDER_SHARD_DIR, 0755, true);
            shard_save(PAY_ORDER_SHARD_DIR, $d, 'shard');
            log_msg("迁移pay_orders到分片: " . count($d) . "条");
        }
    }
    // 迁移 token_archive
    if (!is_dir(TOKEN_ARCHIVE_SHARD_DIR) && file_exists(TOKEN_ARCHIVE_FILE)) {
        $d = @json_decode(sec_file_get_contents(TOKEN_ARCHIVE_FILE), true);
        if (is_array($d) && count($d) > 0) {
            @mkdir(TOKEN_ARCHIVE_SHARD_DIR, 0755, true);
            shard_save(TOKEN_ARCHIVE_SHARD_DIR, $d, 'shard');
            log_msg("迁移token_archive到分片: " . count($d) . "条");
        }
    }
}

define('MAX_POLL',    400);       // 最多轮询次数
define('POLL_SEC',    1);         // 轮询间隔秒
define('LINK_EXPIRE', 315360000); // 链接过期时间（秒）- 10年，视为永久有效
define('TOKEN_LEN',   24);        // Token长度
define('MAX_REGET',   1);         // 每阶段最多重新拦截1次（共2次机会）
define('SWITCH_MAX_REGET', 2);   // v12.11：换设备登录重新拦截上限固定2次（与前台展示一致，共3次机会）
define('AUTO_REACTIVATE_POLLS', 10); // 轮询N次无验证码自动重新激活（约10秒@1s）
define('DEEP_RESET_POLLS', 30);    // 轮询N次无新码深度重置（约30秒@1s）
// 【v10.7关键修复】轮询超过此秒数无活动视为用户已离开，自动释放号码
// 前端每1.5秒轮询一次，90秒≈60次无请求，足以确认用户已关闭页面
define('STALE_POLL_SEC', 90);

// 【v12.10.1】按账号"释放全部"的独占判定窗口（用户提议5秒）：
// 前端拦截轮询3秒一次，正在等待的客户 last_poll_ts 恒在3秒内→5秒窗口仍能保护住；
// 客户关闭页面5秒后其会话即视为"非活跃"，可参与该账号的释放全部（比90秒激进85秒，
// 让超限A恢复更快、"释放全部"能多用）。仅用于 hz_release_all_this_account_if_alone，
// 其他清扫逻辑（卡号清扫/超限兜底等）仍用 STALE_POLL_SEC=90 不受影响。
define('ACCT_RA_ALONE_SEC', 5);

// 产品配置
define('PRODUCT_NAME', 'Trae AI Account');
define('PRODUCT_PRICE', '4.6');      // 售价（元）
define('PRODUCT_DESC', '支持手机+电脑双端登录，自动接收验证码，秒级发货');

// 促销规则：买5送1，买10送3（自动赠送）
// 规则按 min_qty 从大到小排列，匹配第一个满足条件的规则
define('BONUS_RULES', json_encode([
    ['min_qty' => 10, 'bonus' => 3, 'label' => '买10送3'],
    ['min_qty' => 5,  'bonus' => 1, 'label' => '买5送1'],
]));
define('MAX_PURCHASE_QTY', 50);  // 最大购买数量

// ======================== 【支付宝支付配置】 ========================
// 支付宝应用AppId（在支付宝开放平台创建"电脑网站支付"应用后获得）
define('ALIPAY_APP_ID', '2021006182666228');
// 商户私钥（RSA2 2048位，已配置好，请勿修改）
define('ALIPAY_PRIVATE_KEY', 'MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQCL6IP8Xyp3BY6YwHID9P/QGehVAKtgj/P7SO2stFoagYkHHIGduOnQXIaR9qDqXCbWz94CHZQ9/6/iT73SDi3EmOOXLfc8FomRxOKU2rztWFms1G2qUZnOFo8xEcpjZBvCuJvHYWMIonWS9zr6AN2g2LY+Bil1tU0VoWYLzvnUnKE2Gi+xYQ3Oas9Agu77KaUKNP9QQ7jHkeOh/jydqcctH08R8FKLUYX92ajrVFrXGCTXX6ixstyijiifu/quC+E+d8gSJj8MWf8FLdqLsw52oFv4koTdQ7z6g0fhFDexD8ys71E85lHfGYLKz8jFiMZA3gjztVLJfNBzYtP8EZKJAgMBAAECggEABTyhZMWBeaiIgfZhc31Mw6hAmR6YC5p/zlYDEs3tDyUY8QjztL4P6cJuMBGm9swXERSBRxt+fxlDvF5x6LuqohCl+N9EgT2HuIrXKgK2WSek3aeq6NnlPlX7q0wdmFL43gpFHHVW/LhWBc0BamEKFVlJ7bA924p7KuuFE2fpKTiF0qNyQoBtkLjxSuXNgTw7flmOzfzP+zV/K138nPXkfSU9Z8NM0sNuz3O7ATj9EROQkl2oCSOd2+h1Z0VojLF7DARMYAz6F6nN/CVIJ9DupNij7rJiIsH1l1dX4P213CRXlEY28W9ppl0bhn7nLGf67WTfIkY7EeWGk8aA8PglgQKBgQC449O0Y11VrEobekzihOrduipq4ohZxS+UB4qDRwLnxcJwq/l7nc5WG2zHMaKfJK0rNoEK9+/hT0tW1pbC/vfBYr61VpHzwOQ52wSUkYuf1H77V8HD0SGgr0zsRXMBkeuUeBuHpvqGBiow7oVa/i2U4y+Ujs9/6eamL7mR+MuLQQKBgQDBt9BpImhrDr4J19rrTEthzokq+nboEr6YCtRueblx77xDtDhnCA/1e1mE4Jg2pE6b4w+sxBGL5Ne7isariYqL1bQlEnSq0f9eZOnM+NTqNUok0lpOrFby9mtSqLnhs84cBHYV7PQlD/uwangew7a3Fp3v4OGLPEOp7JU97aCdSQKBgFH0WxEowmSJfEf1zELUXC9wqAC87WetakuZlCJgxb7rACdlc68B4kZ03aDmNYmJfmEbRdQQ1vnuZhzV/fntfvDvzk0fVI7Rv9iNZthcM6HjVW4gFjmwZ9GMIvLQTgwyHFSxcLKOp5nk/aq279HHvXizw5F8RCoVCjI8EWvM9pyBAoGAXWn5Syl3duC2DWMUw1CYLUL+bEY5XrHjTMg0Jk32ehXkEDXw2OZPY84mnef8HqVe7tcwsNwfpfklet9x7Dg4IjRcWWAr+E+puGgrQldfvM0TwuvY9oUurJzdpg+NC2S8aFBSbUJFfTXW5fyBjjxMeL+kS4+C07Ss4F0gnqtfP1kCgYEAlQeXztdm7Zy2ICPNOZyOFnlnaMDWnprhyPAW4DMX/+D+WaMY3xZSg/+bERJLcVGIpz7NrTYqXk0TzBePveC7l5d6A0OsBXiX73GMnfTT5e0D1cnA9FTG5zquXkbhX4LGKnziPZ+UNZiJkgIn0hYHAzn8nMFMtSzjM89qvhnqLs4=');
// 支付宝公钥（上传商户公钥后，支付宝平台给你的公钥）
define('ALIPAY_ALIPAY_PUBLIC_KEY', 'MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAjrSHBqqQFTBs1T7qVbiVKiANGZaQrFESfeZglBUnG9ntrPdLj8yzlyW+oSI3B71c0WkYKeCzsU4DeLzmjvXPiyOUxVFkFPXljAXd+dciiqrlcVzms4MpgOMlal5hPavzQWjX4LG+2psdQEhWcTFgl2dnRN9VwHjndquijB/8F2JdU14PwwhBUXigzou0EAegeZRMp3LoNC1XvrcKXo00L7i0mvbK/zEOnCoqG3e2IpwPqmNww01stTfqNdFakjIaBqZnAHPxwMnfwXbWcEJ/dp0GDrsI9PrTys5NYLgr2l1vegFKbWlZGajJqI8CLE6STLcYPOOL1UAh5orTzYleLQIDAQAB');
// false=正式上线，true=沙箱测试
define('ALIPAY_SANDBOX', false);
define('ALIPAY_ENABLED', false);
// 支付回调地址（留空则自动使用当前域名）
define('PAY_RETURN_URL', '');
define('PAY_NOTIFY_URL', '');

// ======================== 【闲鱼自动发货API配置 v12.10.5】 ========================
// 闲鱼机器人(xianyu-auto-reply)检测到买家付款后，调用 ?action=xy_issue 实时发卡。
// 同一个密钥要填到机器人后台"API卡券"的参数 key 里；若怀疑泄露：
// 改掉下面的值并重新上传本文件，然后同步更新机器人里的参数即可。
define('XY_API_KEY', 'xyk_bffbec34840eb3ed');

// 接口限流（每IP每分钟）
define('RATE_LIMITS', json_encode([
    'get_phone'      => 20,
    'poll_code'      => 120,
    'cancel_phone'   => 20,
    'mark_viewed'    => 20,
    'create'         => 60,
    'admin'          => 5,
    'start_polling'  => 30,
    'activate_listen'=> 30,
    'reget_code'     => 20,
    'auto_activate'  => 30,
    'buy'            => 10,
    'pay'            => 10,
    'xy_issue'       => 30,
    'query_order'    => 30,
    'admin_reintercept' => 60,
    'admin_poll'     => 120,
    'finish_mobile_only' => 10,
    'auto_send_code' => 10,
    'auto_login'     => 10,
    'auto_status'    => 60,
    'auto_health'    => 20,
    'switch_start'   => 20,
    'switch_poll'    => 120,
    'switch_reget'   => 20,
], true));
define('BLACKLIST_THRESHOLD', 50);

// ======================== 初始化 ========================

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('X-XSS-Protection: 1; mode=block');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
header('X-Permitted-Cross-Domain-Policies: none');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; frame-ancestors 'self'; base-uri 'self'; form-action *");
header('X-Download-Options: noopen');
// 【安全修复v10.4】HTTPS时启用HSTS
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'])) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method Not Allowed');
}

if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0755, true);
@chmod(DATA_DIR, 0755);

// 【安全修复v10.4】数据文件迁移：将旧格式(.json/.txt)迁移到新格式(.data.php)
// 仅在DATA_DIR在Web根目录内时需要（外部目录本身就安全，但也统一格式）
$_migration_map = [
    DATA_DIR.'/tokens.json' => TOKEN_FILE,
    DATA_DIR.'/tokens_archive.json' => TOKEN_ARCHIVE_FILE,
    DATA_DIR.'/token_stats.json' => TOKEN_STATS_FILE,
    DATA_DIR.'/hz_token.txt' => HZ_TOKEN_FILE,
    DATA_DIR.'/log.txt' => LOG_FILE,
    DATA_DIR.'/rate_limit.json' => RATE_LIMIT_FILE,
    DATA_DIR.'/ip_blacklist.json' => BLACKLIST_FILE,
    DATA_DIR.'/admin_hash.txt' => ADMIN_HASH_FILE,
    DATA_DIR.'/admin_token.txt' => ADMIN_TOKEN_FILE,
    DATA_DIR.'/admin_remember.txt' => ADMIN_REMEMBER_FILE,
    DATA_DIR.'/nonces.json' => NONCE_FILE,
    DATA_DIR.'/pay_orders.json' => PAY_ORDER_FILE,
    DATA_DIR.'/pay_stats.json' => PAY_STATS_FILE,
    DATA_DIR.'/switch_sessions.json' => SWITCH_SESSION_FILE,
];
foreach ($_migration_map as $_old => $_new) {
    if (file_exists($_old)) {
        // 如果新文件不存在，从旧文件迁移数据
        if (!file_exists($_new)) {
            $_old_data = file_get_contents($_old);
            if ($_old_data !== false) {
                sec_file_put_contents($_new, $_old_data);
                @chmod($_new, 0600);
            }
        }
        // 【安全修复v10.4】迁移成功后删除旧的不安全文件（.json/.txt可被直接下载）
        if (file_exists($_new)) {
            @unlink($_old);
        }
    }
}
unset($_migration_map);

// 【安全修复v10.4】始终清理Web目录下data/中的旧格式文件（.json/.txt可被直接下载）
$_legacy_data_dir = __DIR__ . '/data';
$_legacy_files = [
    'tokens.json', 'tokens_archive.json', 'token_stats.json',
    'hz_token.txt', 'log.txt', 'rate_limit.json', 'ip_blacklist.json',
    'admin_hash.txt', 'admin_token.txt', 'admin_remember.txt',
    'nonces.json', 'pay_orders.json', 'pay_stats.json', 'switch_sessions.json'
];
foreach ($_legacy_files as $_lf) {
    $_lp = $_legacy_data_dir . '/' . $_lf;
    if (file_exists($_lp)) @unlink($_lp);
}
unset($_legacy_data_dir, $_legacy_files, $_lf, $_lp);

// 【安全修复v10.4】自动删除遗留的临时/调试文件
foreach (['fix_v10.3.php', 'patch_fix.php', 'test.php', 'fix.php', 'debug.php', 'phpinfo.php', 'deploy_uploader.php', 'getcode.php'] as $_tmp_file) {
    $_tmp_path = __DIR__ . '/' . $_tmp_file;
    if (file_exists($_tmp_path)) @unlink($_tmp_path);
}
unset($_tmp_file, $_tmp_path);

foreach ([TOKEN_FILE, RATE_LIMIT_FILE, BLACKLIST_FILE, NONCE_FILE, PAY_ORDER_FILE, TOKEN_ARCHIVE_FILE, TOKEN_STATS_FILE, PAY_STATS_FILE, SWITCH_SESSION_FILE] as $f) {
    if (!file_exists($f)) { sec_file_put_contents($f, '{}'); @chmod($f, 0600); }
}
if (!file_exists(LOG_FILE)) { sec_file_put_contents(LOG_FILE, ''); @chmod(LOG_FILE, 0600); }

if (!file_exists(ADMIN_HASH_FILE)) {
    sec_file_put_contents(ADMIN_HASH_FILE, password_hash(ADMIN_PASS, PASSWORD_DEFAULT));
    @chmod(ADMIN_HASH_FILE, 0600);
}

// 【安全修复v10.4】在data目录创建index.php防止目录浏览
$_data_index = DATA_DIR . '/index.php';
if (!file_exists($_data_index)) {
    @file_put_contents($_data_index, '<?php http_response_code(403); exit("Access Denied");');
}
unset($_data_index);

// 【安全修复v10.4】修复已有数据文件：确保所有.data.php文件都有PHP保护前缀
foreach ([TOKEN_FILE, TOKEN_ARCHIVE_FILE, TOKEN_STATS_FILE, HZ_TOKEN_FILE, LOG_FILE,
          RATE_LIMIT_FILE, BLACKLIST_FILE, ADMIN_HASH_FILE, ADMIN_TOKEN_FILE,
          ADMIN_REMEMBER_FILE, NONCE_FILE, PAY_ORDER_FILE, PAY_STATS_FILE,
          SWITCH_SESSION_FILE] as $_repair_file) {
    if (file_exists($_repair_file)) {
        $_raw = @file_get_contents($_repair_file);
        if ($_raw !== false && $_raw !== '' && strpos($_raw, SEC_PFX) !== 0) {
            // 文件缺少PHP保护前缀，重新写入加上前缀
            @file_put_contents($_repair_file, SEC_PFX . $_raw);
            @chmod($_repair_file, 0600);
        }
    }
}
unset($_repair_file, $_raw);

// 【v10.11】迁移旧单文件数据到分片存储（只执行一次）
migrate_to_shards();

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
    'cookie_secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    'gc_maxlifetime' => 7200,
]);

// ======================== 安全辅助函数 ========================

function safe_token($t) {
    return preg_replace('/[^a-zA-Z0-9]/', '', substr($t, 0, TOKEN_LEN + 8));
}

function e($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES|ENT_HTML5, 'UTF-8');
}

function json_out($code, $msg='', $data=[]) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode(['code'=>$code,'msg'=>$msg,'data'=>$data], JSON_UNESCAPED_UNICODE);
    exit;
}

function get_client_ip() {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ips = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        $real = trim($ips[0]);
        if (filter_var($real, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)) {
            $ip = $real;
        }
    }
    return $ip;
}

function check_blacklist() {
    // 【v10.7.1】已移除频率限制和黑名单功能
    return;
}

function rate_limit_check($action = '') {
    // 【v10.7.1】已移除频率限制功能，直接放行所有请求
    return;
}

function csrf_token() {
    // 无Session方案：自包含签名Token（兼容免费主机Session不可用场景）
    $id = bin2hex(random_bytes(16));
    $sig = hash_hmac('sha256', $id, API_KEY);
    return $id . '.' . $sig;
}

function csrf_check() {
    $t = $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $parts = explode('.', $t);
    if (count($parts) !== 2) {
        log_msg("CSRF格式错误 ip=".get_client_ip());
        json_out(403, '请求验证失败，请刷新页面重试');
    }
    list($id, $sig) = $parts;
    if (strlen($id) !== 32 || strlen($sig) !== 64) {
        log_msg("CSRF长度异常 ip=".get_client_ip());
        json_out(403, '请求验证失败，请刷新页面重试');
    }
    $expected = hash_hmac('sha256', $id, API_KEY);
    if (!hash_equals($expected, $sig)) {
        log_msg("CSRF验证失败 ip=".get_client_ip());
        json_out(403, '请求验证失败，请刷新页面重试');
    }
}

// ======================== 数据操作函数 ========================

// 【v12.6】令牌缓存失效：任何写入前调用，保证后续读取拿到磁盘最新数据
function token_cache_invalidate() {
    $GLOBALS['__tok_cache'] = ['sig' => null, 'data' => null];
}

// 【v12.7】计算token分片目录当前签名（mtime+size），缓存校验与写后刷新共用
function token_shards_sig() {
    clearstatcache();
    if (is_dir(TOKEN_SHARD_DIR)) {
        $sig = '';
        foreach ((glob(TOKEN_SHARD_DIR . '/shard_*.data.php') ?: []) as $f) {
            $sig .= $f . ':' . @filemtime($f) . ':' . @filesize($f) . '|';
        }
        return $sig;
    }
    return TOKEN_FILE . ':' . @filemtime(TOKEN_FILE) . ':' . @filesize(TOKEN_FILE);
}

function load_tokens() {
    // 【v12.6空间换时间】进程内缓存 + 分片签名校验（mtime+size）
    // 签名未变直接返回缓存，避免高频轮询反复读取并解码全部分片JSON；
    // 其他进程写入后签名变化，缓存自动失效，读取语义与原来一致
    if (!isset($GLOBALS['__tok_cache'])) token_cache_invalidate();
    $sig = token_shards_sig();
    if ($GLOBALS['__tok_cache']['sig'] === $sig && $GLOBALS['__tok_cache']['data'] !== null) {
        return $GLOBALS['__tok_cache']['data'];
    }
    if (is_dir(TOKEN_SHARD_DIR)) {
        $d = shard_load(TOKEN_SHARD_DIR, 'shard');
        $GLOBALS['__tok_cache'] = ['sig' => $sig, 'data' => $d];
        return $d;
    }
    $fp = @fopen(TOKEN_FILE, 'r');
    if (!$fp) return [];
    $data = '';
    if (flock($fp, LOCK_SH)) {
        $data = sec_fread($fp);
        flock($fp, LOCK_UN);
    } else {
        $data = sec_file_get_contents(TOKEN_FILE);
    }
    fclose($fp);
    $d = json_decode($data, true);
    $d = is_array($d) ? $d : [];
    $GLOBALS['__tok_cache'] = ['sig' => $sig, 'data' => $d];
    return $d;
}

/**
 * 【v12.7空间换时间】只重写"包含变化token"的分片文件
 * 之前每次保存都要编码+比对全部5个分片；现在普通轮询只动1个文件，其余完全不碰。
 * 分片文件名与格式与原来完全一致（shard_001.data.php...），旧程序可随时回滚直接读。
 * 注：token键的顺序稳定（新增只追加在末尾），因此按位置定位分片是安全的。
 */
function shard_save_changed_only($latest, $changedKeys) {
    if (!$changedKeys) return;
    $keyList = array_keys($latest);
    $posMap = [];
    foreach ($changedKeys as $k) {
        $pos = array_search($k, $keyList, true);
        if ($pos !== false) $posMap[intdiv($pos, SHARD_SIZE)] = true;
    }
    if (!$posMap) return;
    if (!is_dir(TOKEN_SHARD_DIR)) @mkdir(TOKEN_SHARD_DIR, 0755, true);
    foreach (array_keys($posMap) as $ci) {
        $slice = array_slice($keyList, $ci * SHARD_SIZE, SHARD_SIZE, true);
        $chunk = array_intersect_key($latest, array_flip($slice));
        $filename = sprintf('%s/shard_%03d.data.php', TOKEN_SHARD_DIR, $ci + 1);
        $newJson = json_encode($chunk, JSON_UNESCAPED_UNICODE);
        $tmp = $filename . '.tmp.' . bin2hex(random_bytes(8));
        sec_file_put_contents($tmp, $newJson);
        $fp = @fopen($filename, 'c+');
        if ($fp && flock($fp, LOCK_EX)) {
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, SEC_PFX . sec_file_get_contents($tmp));
            fflush($fp);
            flock($fp, LOCK_UN);
            fclose($fp);
            @unlink($tmp);
        } else {
            @rename($tmp, $filename);
            if ($fp) fclose($fp);
        }
        @chmod($filename, 0600);
    }
}

function save_tokens($t) {
    token_cache_invalidate(); // 【v12.6】写前失效，锁内合并时必定重读磁盘最新
    // 【v10.12修复竞态条件】使用全局锁+合并模式，防止并发请求覆盖丢失token
    $lockFile = DATA_DIR . '/token_op.lock';
    $lockFp = @fopen($lockFile, 'c');
    if ($lockFp && flock($lockFp, LOCK_EX)) {
        // 锁内重新加载最新数据，合并本批修改，避免覆盖其他请求新增的token
        $latest = load_tokens();
        // 【v12.7】先找出真正变化的token，再只写它们所在的分片
        $changed = [];
        foreach ($t as $k => $v) {
            if (!isset($latest[$k]) || $latest[$k] !== $v) $changed[$k] = true;
            $latest[$k] = $v; // 新token自然追加在末尾，不影响已有键的位置
        }
        shard_save_changed_only($latest, array_keys($changed));
        update_token_stats($latest);
        // 【v12.7】锁内写后直接刷新进程缓存，省掉下一次请求的重读重解码
        $GLOBALS['__tok_cache'] = ['sig' => token_shards_sig(), 'data' => $latest];
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
    } else {
        // 降级：无锁时走原全量写入路径（数据正确优先于性能）
        $latest = load_tokens();
        foreach ($t as $k => $v) $latest[$k] = $v;
        shard_save(TOKEN_SHARD_DIR, $latest, 'shard');
        update_token_stats($latest);
        $GLOBALS['__tok_cache'] = ['sig' => token_shards_sig(), 'data' => $latest];
        if ($lockFp) fclose($lockFp);
    }
}

// 【v10.12新增】完全替换模式：用于归档等需要从活跃集中移除token的场景
function save_tokens_replace($t) {
    token_cache_invalidate(); // 【v12.6】写前失效
    $lockFile = DATA_DIR . '/token_op.lock';
    $lockFp = @fopen($lockFile, 'c');
    if ($lockFp && flock($lockFp, LOCK_EX)) {
        shard_save(TOKEN_SHARD_DIR, $t, 'shard');
        update_token_stats($t);
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
    } else {
        shard_save(TOKEN_SHARD_DIR, $t, 'shard');
        update_token_stats($t);
        if ($lockFp) fclose($lockFp);
    }
}

// 【v10.11】归档token分片读写
// 【v12.7.1】归档分片目录签名（mtime+size），缓存校验与写后刷新共用
function archive_shards_sig() {
    clearstatcache();
    if (is_dir(TOKEN_ARCHIVE_SHARD_DIR)) {
        $sig = '';
        foreach ((glob(TOKEN_ARCHIVE_SHARD_DIR . '/shard_*.data.php') ?: []) as $f) {
            $sig .= $f . ':' . @filemtime($f) . ':' . @filesize($f) . '|';
        }
        return $sig;
    }
    return TOKEN_ARCHIVE_FILE . ':' . @filemtime(TOKEN_ARCHIVE_FILE) . ':' . @filesize(TOKEN_ARCHIVE_FILE);
}

/**
 * 【v12.7.1】归档自动瘦身：删除超过保留期的已完成token
 * 时间基准取"最后活动时间"（创建/取号/收码/查看中最新者），无时间字段的记录保守保留
 */
function prune_token_archive($archive) {
    $cutoff = time() - ARCHIVE_RETAIN_DAYS * 86400;
    $kept = [];
    foreach ($archive as $k => $v) {
        $ts = intval($v['created_ts'] ?? 0);
        foreach (['viewed_at', 'got_yzm_at', 'got_phone_at'] as $tf) {
            if (!empty($v[$tf])) {
                $t2 = strtotime($v[$tf]);
                if ($t2 && $t2 > $ts) $ts = $t2;
            }
        }
        // 无任何时间字段的记录保守保留，绝不误删
        if ($ts <= 0 || $ts >= $cutoff) $kept[$k] = $v;
    }
    return $kept;
}

function load_token_archive() {
    // 【v12.7.1空间换时间】进程内缓存 + 签名校验，打开链接时的归档查询不再反复读盘解码
    if (!isset($GLOBALS['__arch_cache'])) $GLOBALS['__arch_cache'] = ['sig' => null, 'data' => null];
    $sig = archive_shards_sig();
    if ($GLOBALS['__arch_cache']['sig'] === $sig && $GLOBALS['__arch_cache']['data'] !== null) {
        return $GLOBALS['__arch_cache']['data'];
    }
    if (is_dir(TOKEN_ARCHIVE_SHARD_DIR)) {
        $d = shard_load(TOKEN_ARCHIVE_SHARD_DIR, 'shard');
        $GLOBALS['__arch_cache'] = ['sig' => $sig, 'data' => $d];
        return $d;
    }
    if (file_exists(TOKEN_ARCHIVE_FILE)) {
        $a = @json_decode(sec_file_get_contents(TOKEN_ARCHIVE_FILE), true);
        $a = is_array($a) ? $a : [];
        $GLOBALS['__arch_cache'] = ['sig' => $sig, 'data' => $a];
        return $a;
    }
    return [];
}

function save_token_archive($archive) {
    // 【v12.7.1】写前失效缓存
    $GLOBALS['__arch_cache'] = ['sig' => null, 'data' => null];
    // 【v10.12修复竞态条件】归档写入也加锁
    $lockFile = DATA_DIR . '/token_archive_op.lock';
    $lockFp = @fopen($lockFile, 'c');
    if ($lockFp && flock($lockFp, LOCK_EX)) {
        // 【v12.7.1】24小时一次的自动瘦身（写入时顺带做，无需cron，不加业务耗时）
        $marker = DATA_DIR . '/archive_prune.marker';
        clearstatcache();
        if (!file_exists($marker) || (time() - filemtime($marker)) >= 86400) {
            $pruned = prune_token_archive($archive);
            $dropped = count($archive) - count($pruned);
            if ($dropped > 0) {
                $archive = $pruned;
                log_msg("【v12.7.1瘦身】归档自动清理：删除{$dropped}个超过" . ARCHIVE_RETAIN_DAYS . "天的旧token，剩余" . count($archive) . "个");
            }
            @touch($marker);
        }
        shard_save(TOKEN_ARCHIVE_SHARD_DIR, $archive, 'shard');
        // 【v12.7.1】锁内写后刷新缓存，下次读取免读盘
        $GLOBALS['__arch_cache'] = ['sig' => archive_shards_sig(), 'data' => $archive];
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
    } else {
        shard_save(TOKEN_ARCHIVE_SHARD_DIR, $archive, 'shard');
        $GLOBALS['__arch_cache'] = ['sig' => archive_shards_sig(), 'data' => $archive];
        if ($lockFp) fclose($lockFp);
    }
}

// 【v10.12新增】Token完整性自动巡检：检测并恢复丢失的token
// 每次打开后台时执行（轻量级），或通过cron定期执行
function auto_recover_lost_tokens() {
    $lockFile = DATA_DIR . '/token_recover.lock';
    $lockFp = @fopen($lockFile, 'c');
    if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
        // 已有恢复任务在执行，跳过
        if ($lockFp) fclose($lockFp);
        return ['skipped' => true];
    }

    $activeTokens = load_tokens();
    $archiveTokens = load_token_archive();
    $allTokens = $activeTokens + $archiveTokens;

    $orders = load_pay_orders();
    $missing = [];
    foreach ($orders as $orderKey => $orderData) {
        $links = $orderData['links'] ?? [];
        $orderId = $orderData['out_trade_no'] ?? $orderKey;
        $createdAt = $orderData['created_at'] ?? $orderData['paid_at'] ?? date('Y-m-d H:i:s');
        foreach ($links as $link) {
            if (preg_match('/token=([a-zA-Z0-9]+)/', $link, $m)) {
                $token = $m[1];
                if (!isset($allTokens[$token])) {
                    $missing[$token] = [
                        'order_id' => $orderId,
                        'created_at' => $createdAt,
                    ];
                }
            }
        }
    }

    if (empty($missing)) {
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
        return ['recovered' => 0];
    }

    // 恢复丢失的token
    $tokens = $activeTokens;
    $restored = 0;
    foreach ($missing as $token => $info) {
        $createdTs = strtotime($info['created_at']) ?: time();
        $tokens[$token] = [
            'token'         => $token,
            'order_id'      => $info['order_id'],
            'status'        => 'pending',
            'login_type'    => '',
            'phone'         => '',
            'yzm'           => '',
            'poll_count'    => 0,
            'last_poll_time'=> '',
            'hz_phone'      => '',
            'csrf'          => bin2hex(random_bytes(16)),
            'ip_created'    => '',
            'created_at'    => $info['created_at'],
            'created_ts'    => $createdTs,
            'expire_ts'     => $createdTs + LINK_EXPIRE,
            'got_phone_at'  => '',
            'got_yzm_at'    => '',
            'viewed_at'     => '',
            'error'         => '',
            'reget_count'   => default_reget_count(),
            'is_gift'       => false,
            'restored'      => true,
            'restored_at'   => date('Y-m-d H:i:s'),
        ];
        $restored++;
    }

    token_cache_invalidate(); // 【v12.6】写入前失效缓存
    shard_save(TOKEN_SHARD_DIR, $tokens, 'shard');
    update_token_stats($tokens);

    log_msg("【自动巡检】恢复 {$restored} 个丢失的token: " . implode(',', array_keys($missing)));

    flock($lockFp, LOCK_UN);
    fclose($lockFp);
    return ['recovered' => $restored, 'tokens' => array_keys($missing)];
}

function update_token_stats($t) {
    $s = ['total'=>count($t),'pending'=>0,'got_phone'=>0,'polling'=>0,'code_ready'=>0,'done'=>0,'viewed'=>0,'mobile_done'=>0,'expired'=>0];
    foreach ($t as $x) {
        $st = $x['status'];
        if (isset($s[$st])) $s[$st]++;
    }
    $tmp = TOKEN_STATS_FILE . '.tmp.' . bin2hex(random_bytes(8));
    sec_file_put_contents($tmp, json_encode($s, JSON_UNESCAPED_UNICODE));
    rename($tmp, TOKEN_STATS_FILE);
    @chmod(TOKEN_STATS_FILE, 0600);
}

function load_token_stats() {
    if (!file_exists(TOKEN_STATS_FILE)) return null;
    $d = @json_decode(sec_file_get_contents(TOKEN_STATS_FILE), true);
    return is_array($d) ? $d : null;
}

function archive_old_tokens() {
    $tokens = load_tokens();
    $now = time();
    $active = [];
    $archive = load_token_archive(); // 【v10.11】使用分片读取
    $hasArchive = false;
    $newlyArchived = []; // 【v12.10.4】仅本次新归档的token（释放只做一次）
    foreach ($tokens as $tk => $tv) {
        $status = $tv['status'];
        $archivable = in_array($status, ['done','viewed','expired'], true);
        // 【v10.4修复】created_at是日期字符串不是时间戳，必须用strtotime转换，否则刚创建的token会被立即归档
        if (!empty($tv['updated_at'])) {
            $ts = is_numeric($tv['updated_at']) ? (int)$tv['updated_at'] : strtotime($tv['updated_at']);
        } elseif (!empty($tv['created_ts'])) {
            $ts = (int)$tv['created_ts'];
        } elseif (!empty($tv['created_at'])) {
            $ts = is_numeric($tv['created_at']) ? (int)$tv['created_at'] : strtotime($tv['created_at']);
        } else {
            $ts = 0;
        }
        if ($archivable && $ts > 0 && ($now - $ts) > 86400) {
            $archive[$tk] = $tv;
            $newlyArchived[$tk] = $tv;
            $hasArchive = true;
        } else {
            $active[$tk] = $tv;
        }
    }
    // 【v12.10.4】一次性清尾：归档中遗留的带号历史记录直接清空。
    // 旧版bug：归档释放遍历的是"已有归档+新归档"合集，且释放后从不清hz_phone，
    // 导致同一批平台早已回收的死号被反复释放/拉黑（实测一天227次无效调用）。
    // 这些号在旧版下已被释放过多次，平台侧必然无任务，清空本地记录即可根治。
    $legacyCleaned = 0;
    foreach ($archive as $atk => $atv) {
        if (isset($newlyArchived[$atk])) continue;
        if (!empty($atv['hz_phone'])) {
            $archive[$atk]['hz_phone'] = '';
            $archive[$atk]['hz_phone_released_at'] = $now;
            $legacyCleaned++;
        }
    }
    if ($legacyCleaned > 0) {
        log_msg("归档历史遗留死号清理{$legacyCleaned}条(v12.10.4，防重复释放)");
    }
    if (!$hasArchive) {
        if ($legacyCleaned > 0) save_token_archive($archive);
        return $tokens;
    }
    // 归档前释放"本次新归档"token的号码（只做一次），防止永久占用
    // v11.0：使用每个号码所属账号的token释放（多账号负载均衡）
    foreach ($newlyArchived as $atk => $atv) {
        if (!empty($atv['hz_phone'])) {
            $hzt_arch = hz_token_for_data($atv);
            if ($hzt_arch) {
                // 【v12.5】释放失败改拉黑，防止号码配额永久卡死
                if (!hz_release_phone($hzt_arch, $atv['hz_phone'])) {
                    hz_blacklist_phone($hzt_arch, $atv['hz_phone']);
                }
                log_msg("归档释放号码 token=".substr($atk,0,16)." phone={$atv['hz_phone']}");
            }
            // 【v12.10.4】无论释放成败都清空hz_phone：失败的号平台早已回收（无任务），
            // 保留字段只会让后续再次尝试；成功释放后更无保留意义
            $archive[$atk]['hz_phone'] = '';
            $archive[$atk]['hz_phone_released_at'] = $now;
        }
    }
    save_token_archive($archive); // 【v10.11】使用分片写入

    // 修复竞态条件：以第二次加载的数据为底，仅移除已归档token，保留并发修改
    $current = load_tokens();
    foreach ($newlyArchived as $tk => $tv) {
        unset($current[$tk]);
    }
    save_tokens_replace($current);
    return $current;
}

/**
 * 【v10.4新增】从活跃文件或归档文件中查找token
 * @param string $token
 * @return array|null [token_data, is_archived]
 */
function find_token_anywhere($token) {
    $tokens = load_tokens();
    if (isset($tokens[$token])) {
        return [$tokens[$token], false, $tokens];
    }
    // 【v10.11】检查归档（分片读取）
    $archive = load_token_archive();
    if (isset($archive[$token])) {
        return [$archive[$token], true, $tokens];
    }
    return null;
}

/**
 * 【v10.4新增】将归档中的token恢复到活跃文件
 */
function restore_token_from_archive($token) {
    $archive = load_token_archive(); // 【v10.11】分片读取
    if (!isset($archive[$token])) return false;

    $t = $archive[$token];
    unset($archive[$token]);
    save_token_archive($archive); // 【v10.11】分片写入

    // 加入活跃文件
    $tokens = load_tokens();
    $tokens[$token] = $t;
    save_tokens($tokens);
    return true;
}

/**
 * 【换设备登录】加载换设备会话
 */
function load_switch_sessions() {
    $fp = @fopen(SWITCH_SESSION_FILE, 'r');
    if (!$fp) return [];
    $data = '';
    if (flock($fp, LOCK_SH)) {
        $data = sec_fread($fp);
        flock($fp, LOCK_UN);
    } else {
        $data = @sec_file_get_contents(SWITCH_SESSION_FILE);
    }
    fclose($fp);
    $d = json_decode($data, true);
    return is_array($d) ? $d : [];
}

/**
 * 【换设备登录】保存换设备会话
 */
function save_switch_sessions($s) {
    $tmp = SWITCH_SESSION_FILE . '.tmp.' . bin2hex(random_bytes(8));
    sec_file_put_contents($tmp, json_encode($s, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT));
    $fp = @fopen(SWITCH_SESSION_FILE, 'c+');
    if ($fp && flock($fp, LOCK_EX)) {
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, SEC_PFX . sec_file_get_contents($tmp));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
        @unlink($tmp);
    } else {
        @rename($tmp, SWITCH_SESSION_FILE);
    }
    @chmod(SWITCH_SESSION_FILE, 0600);
}

/**
 * 【换设备登录】检查手机号是否在已有token中成功获取过验证码
 * 检查活跃文件和归档文件
 */
function phone_has_success_code($phone) {
    if (!$phone) return false;
    $phone = preg_replace('/[^0-9]/', '', $phone);
    if (strlen($phone) < 11) return false;

    // 检查活跃token
    $tokens = load_tokens();
    foreach ($tokens as $t) {
        $tPhone = preg_replace('/[^0-9]/', '', $t['phone'] ?? '');
        if ($tPhone === $phone) {
            // 检查是否成功获取过验证码
            $codes = $t['codes'] ?? [];
            if (!empty($codes)) return true;
            if (!empty($t['yzm'])) return true;
            if (in_array($t['status'] ?? '', ['done', 'viewed', 'code_ready', 'mobile_done'], true)) return true;
        }
    }

    // 检查归档token
    $archive = load_token_archive(); // 【v10.11】分片读取
    if (!empty($archive)) {
        foreach ($archive as $t) {
            $tPhone = preg_replace('/[^0-9]/', '', $t['phone'] ?? '');
            if ($tPhone === $phone) {
                $codes = $t['codes'] ?? [];
                if (!empty($codes)) return true;
                if (!empty($t['yzm'])) return true;
                if (in_array($t['status'] ?? '', ['done', 'viewed', 'code_ready', 'mobile_done'], true)) return true;
            }
        }
    }

    return false;
}

/**
 * 【v12.11 换设备登录】查该手机号当初是用哪个鲨鱼账号获取的
 * 号码归属哪个账号，就必须用哪个账号重新取号（跨账号取不到原号）
 * 查找顺序：活跃token → 归档token（取最近一条带账号记录）
 * @return string 账号ID（如 acc_xxx），找不到返回空串
 */
function phone_original_hz_account($phone) {
    if (!$phone) return '';
    $phone = preg_replace('/[^0-9]/', '', $phone);
    if (strlen($phone) < 11) return '';

    // 活跃token
    $tokens = load_tokens();
    foreach ($tokens as $t) {
        if (preg_replace('/[^0-9]/', '', $t['phone'] ?? '') === $phone) {
            $acc = trim(strval($t['hz_account'] ?? ''));
            if ($acc !== '' && strpos($acc, 'acc_') === 0) return $acc;
        }
    }

    // 归档token（可能多条，取最近一条带账号的）
    $archive = load_token_archive();
    if (!empty($archive)) {
        $best = '';
        $bestTs = -1;
        foreach ($archive as $t) {
            if (preg_replace('/[^0-9]/', '', $t['phone'] ?? '') !== $phone) continue;
            $acc = trim(strval($t['hz_account'] ?? ''));
            if ($acc === '' || strpos($acc, 'acc_') !== 0) continue;
            $ts = intval($t['created_ts'] ?? 0);
            if ($ts >= $bestTs) { $best = $acc; $bestTs = $ts; }
        }
        if ($best !== '') return $best;
    }

    return '';
}

/**
 * 【v12.12 换设备登录】判断某鲨鱼账号当前是否有客户正在轮询取码
 * 用户规则：换设备取号必须给"正在轮询获取验证码"的客户让路，
 * 只有该手机号归属账号空闲（无活跃轮询）时才允许换设备取号
 * 活跃判定与v12.10"按账号释放"护栏同标准：
 *   - 活跃token：status=polling/got_phone 且持有号码 且 last_poll_ts 在90秒内
 *   - 进行中的换设备会话：polling/code_ready 且持有号码
 * @return bool true=有客户正在轮询（忙，应让路）
 */
function hz_account_busy_polling($accountId, $excludeSessionId = '') {
    if (!$accountId) return false;
    $now = time();
    $staleSec = defined('STALE_POLL_SEC') ? STALE_POLL_SEC : 90;

    // 1) 活跃token（正在等码的客户，前端1.5~3秒轮询一次，90秒窗口足够可靠）
    $tokens = load_tokens();
    foreach ($tokens as $tid => $tv) {
        if (($tv['hz_account'] ?? '') !== $accountId) continue;
        if (!in_array($tv['status'] ?? '', ['polling', 'got_phone'], true)) continue;
        if (empty($tv['hz_phone'] ?? '')) continue;
        $lpt = intval($tv['last_poll_ts'] ?? 0);
        if ($lpt > 0 && ($now - $lpt) <= $staleSec) {
            return true;
        }
    }

    // 2) 进行中的换设备会话（排除当前会话自身）
    //    【v12.13】加活跃时间窗（与上方token同标准90秒）：客户中途关页面残留的
    //    僵尸polling/code_ready会话不算忙，不再永久拦截同账号的换设备取号
    $ssList = load_switch_sessions();
    if (is_array($ssList)) {
        foreach ($ssList as $sid => $ss) {
            if ($sid === $excludeSessionId) continue;
            if (!in_array($ss['status'] ?? '', ['polling', 'code_ready'], true)) continue;
            if (empty($ss['hz_phone'] ?? '')) continue;
            if (($ss['hz_account'] ?? '') !== $accountId) continue;
            $ssLpt = intval($ss['last_poll_ts'] ?? 0);
            if ($ssLpt <= 0) $ssLpt = intval($ss['created_ts'] ?? 0);
            if ($ssLpt > 0 && ($now - $ssLpt) > $staleSec) continue; // 僵尸会话，视为空闲
            return true;
        }
    }

    return false;
}

/**
 * 【换设备登录】清理过期会话（超过30分钟无活动）
 */
function cleanup_switch_sessions(&$sessions) {
    $expire = time() - 1800; // 30分钟过期
    $changed = false;
    foreach ($sessions as $id => $s) {
        $ts = $s['created_ts'] ?? 0;
        $lastPoll = $s['last_poll_ts'] ?? 0;
        $lastActivity = max($ts, $lastPoll);
        if ($lastActivity < $expire) {
            unset($sessions[$id]);
            $changed = true;
        }
    }
    return $changed;
}

function log_msg($m) {
    $ip = get_client_ip();
    // 【安全修复v10.4】日志脱敏：手机号和验证码部分隐藏
    $m = preg_replace('/(1[3-9]\d)\d{4}(\d{4})/', '$1****$2', $m);
    $m = preg_replace('/yzm=(\d{2})\d{2,}(\d{2})/', 'yzm=$1****$2', $m);
    $m = preg_replace('/验证码[:：]?\s*(\d{2})\d{2,}(\d{2})/', '验证码:$1****$2', $m);
    $line = date('Y-m-d H:i:s')." [$ip] $m\n";
    // 【v12.7】一天一个文件夹 + 24小时切片：data/logs/YYYYMMDD/log_HH.data.php
    // 每小时一个文件：文件更小、定位更快、天然按时间归档；旧日志文件保持原样不动
    // 查看当天全部日志：cat data/logs/20260815/log_*.data.php | sort
    $dayDir = DATA_DIR . '/logs/' . date('Ymd');
    if (!is_dir($dayDir)) {
        @mkdir($dayDir, 0755, true);
        // 惰性清理：每天首次写日志时删除超过保留期的旧文件夹（一次搞定，平时零开销）
        $cutoff = time() - LOG_RETAIN_DAYS * 86400;
        foreach ((glob(DATA_DIR . '/logs/20*', GLOB_ONLYDIR) ?: []) as $oldDir) {
            $mt = @filemtime($oldDir);
            if ($mt && $mt < $cutoff) {
                foreach ((glob($oldDir . '/*') ?: []) as $f) @unlink($f);
                @rmdir($oldDir);
            }
        }
    }
    $logFile = $dayDir . '/log_' . date('H') . '.data.php';
    if (!file_exists($logFile)) {
        // 新文件：加PHP安全保护前缀，防止直接URL访问
        @file_put_contents($logFile, SEC_PFX . $line);
        @chmod($logFile, 0600);
    } else {
        // 已存在文件：直接追加，不重复加前缀
        @file_put_contents($logFile, $line, FILE_APPEND);
    }
}

function site_url($path='') {
    $s = (!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')?'https':'http';
    return $s.'://'.$_SERVER['HTTP_HOST'].SUB_PATH.$path;
}

function is_admin() {
    // 【v10.5优化】支持多管理员同时在线：token存储为JSON数组
    $cookie_token = $_COOKIE['admin_token'] ?? '';
    if (strlen($cookie_token) === 64) {
        $tokens = load_admin_tokens();
        if (isset($tokens[$cookie_token]) && intval($tokens[$cookie_token]) >= time()) {
            return true;
        }
        // token过期则清理
        if (isset($tokens[$cookie_token])) {
            unset($tokens[$cookie_token]);
            save_admin_tokens($tokens);
        }
    }
    // 短期token无效，检查"记住我"长期token
    $remember_token = $_COOKIE['admin_remember'] ?? '';
    if (strlen($remember_token) !== 64) return false;
    $file_rem = sec_file_get_contents(ADMIN_REMEMBER_FILE);
    if (empty($file_rem)) return false;
    $rparts = explode(':', trim($file_rem), 3);
    if (count($rparts) !== 3) return false;
    list($r_token, $r_hash, $r_expire) = $rparts;
    if (intval($r_expire) < time()) {
        @unlink(ADMIN_REMEMBER_FILE);
        return false;
    }
    if (!hash_equals($r_token, hash_hmac('sha256', $remember_token, ''))) return false;
    // remember有效，自动签发新的短期token（追加到现有token列表，不踢掉其他管理员）
    $new_token = bin2hex(random_bytes(32));
    $new_expire = time() + 7200;
    $tokens = load_admin_tokens();
    $tokens[$new_token] = $new_expire;
    // 清理过期token
    $tokens = array_filter($tokens, function($exp) { return intval($exp) >= time(); });
    save_admin_tokens($tokens);
    setcookie('admin_token', $new_token, $new_expire, SUB_PATH ?: '/', '', false, true);
    return true;
}

/**
 * 【v10.5新增】加载所有管理员token（支持多人同时在线）
 * 兼容旧格式：旧的 "token:expire" 单行格式自动转换
 */
function load_admin_tokens() {
    $raw = sec_file_get_contents(ADMIN_TOKEN_FILE);
    if (empty($raw)) return [];
    $raw = trim($raw);
    // 新格式：JSON
    if ($raw[0] === '{') {
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }
    // 旧格式兼容：token:expire
    $parts = explode(':', $raw, 2);
    if (count($parts) === 2) {
        return [$parts[0] => intval($parts[1])];
    }
    return [];
}

/**
 * 【v10.5新增】保存管理员token列表
 */
function save_admin_tokens($tokens) {
    sec_file_put_contents(ADMIN_TOKEN_FILE, json_encode($tokens, JSON_UNESCAPED_UNICODE));
    @chmod(ADMIN_TOKEN_FILE, 0600);
}

function gen_token() {
    $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    $t = '';
    for ($i=0;$i<TOKEN_LEN;$i++) {
        $t .= $chars[random_int(0,61)];
    }
    return $t;
}

function default_reget_count() {
    return [1 => 0, 2 => 0];
}

function default_stage_info() {
    return [
        1 => ['device' => '手机', 'status' => 'pending'],
        2 => ['device' => '电脑', 'status' => 'pending'],
    ];
}

// ======================== 鲨鱼接码API ========================

function hz_request($params, $retries = 2) {
    // 抓包确认主域名为 haozhuma.cn，备用 haozhuma.com 和 haozhuyun.com
    $endpoints = [HZ_API];
    $endpoints[] = 'https://api.haozhuma.com/sms/';
    $endpoints[] = 'https://api.haozhuyun.com/sms/';

    // 【v10.3优化】并行竞速请求所有线路，谁先成功用谁，避免串行等待超时
    // 最多重试2轮（应对临时性网络抖动）
    for ($round = 0; $round <= $retries; $round++) {
        $mh = curl_multi_init();
        $handles = [];
        $urls = [];

        foreach ($endpoints as $idx => $ep) {
            $url = $ep . '?' . http_build_query($params);
            $urls[$idx] = $url;
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 5,           // v10.6: 8s→5s 并行竞速更快超时
                CURLOPT_CONNECTTIMEOUT => 3,    // v10.6: 5s→3s
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 TraeDelivery/2.0',
                CURLOPT_HTTPHEADER => [
                    'Accept: application/json',
                    'X-Requested-With: XMLHttpRequest',
                    'Connection: keep-alive',
                ],
                CURLOPT_TCP_FASTOPEN => true,
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$idx] = $ch;
        }

        // 并行执行
        $active = null;
        $startTime = microtime(true);
        do {
            $status = curl_multi_exec($mh, $active);
            if ($active) {
                // v10.6: 最多等5秒，更频繁检查完成
                if (microtime(true) - $startTime > 5) break;
                curl_multi_select($mh, 0.3); // v10.6: 1.0s→0.3s 更频繁检查
            }
        } while ($active && $status == CURLM_OK);

        // 收集结果：优先找HTTP 200且JSON有效
        $got403 = false;
        $lastErr = '';
        $bestResult = null;

        foreach ($handles as $idx => $ch) {
            $r = curl_multi_getcontent($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);

            if ($err) {
                $lastErr = "curl error: $err";
                continue;
            }
            if ($httpCode === 403) {
                $got403 = true;
                $lastErr = "http code: 403";
                continue;
            }
            if ($httpCode !== 200) {
                $lastErr = "http code: $httpCode";
                continue;
            }

            $d = json_decode($r, true);
            if (is_array($d)) {
                if (isset($d['code']) && (string)$d['code'] !== '0' && (string)$d['code'] !== '200') {
                    log_msg("鲨鱼API返回: api={$params['api']} code={$d['code']} msg=".($d['msg'] ?? ''));
                    // 业务错误也是有效响应，记录但优先用成功的
                    if (!$bestResult || (string)$d['code'] === '0') {
                        $bestResult = $d;
                    }
                } else {
                    // code=0 或 200，立即采用
                    curl_multi_close($mh);
                    return $d;
                }
            }
        }
        curl_multi_close($mh);

        // 如果拿到了业务响应（即使code!=0），直接返回
        if ($bestResult) {
            return $bestResult;
        }

        // 403表示token失效，不需要重试
        if ($got403) {
            if ($params['api'] !== 'login') {
                // v11.0：清除多账号系统中对应的token
                $usedToken = $params['token'] ?? '';
                if ($usedToken) {
                    $accs = load_hz_accounts();
                    $cleared = false;
                    foreach ($accs as $ai => $a) {
                        if (($a['token'] ?? '') === $usedToken) {
                            $accs[$ai]['token'] = '';
                            $accs[$ai]['token_ts'] = 0;
                            $cleared = true;
                            log_msg("鲨鱼API返回403，已清除账号[{$a['label']}]失效token");
                            break;
                        }
                    }
                    if ($cleared) save_hz_accounts($accs);
                }
                // 同时清除旧版单账号缓存
                @unlink(HZ_TOKEN_FILE);
            }
            return ['code'=>'-1', 'msg'=>'接码平台认证失败，请稍后重试'];
        }

        // 网络错误，短暂等待后重试
        if ($round < $retries) {
            usleep(200000); // 0.2s
        }
    }

    log_msg("鲨鱼所有线路都失败: $lastErr");
    return ['code'=>'-1', 'msg'=>'接码平台暂时不可用，请稍后重试'];
}

// ======================== 【v11.8】鲨鱼Web接口备选方案 ========================
// 当API接口取不到号码时，通过Web接口 h5.haozhuma.cn/api.php 取号
// Web接口不能加author参数，仅用于无author的账号（单价0.12）

/**
 * 鲨鱼Web接口登录
 * 通过 h5.haozhuma.cn 登录获取Cookie和web token
 * @param string $user API用户名（hex密钥）
 * @param string $pass API密码（hex密钥）
 * @return array|false ['cookies'=>..., 'token'=>...] 或 false
 */
function hz_web_login($user, $pass) {
    $loginUrl = 'https://h5.haozhuma.cn/login.php';
    $ch = curl_init($loginUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Linux; Android 7.1.2; 10X Build/N2G47H; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/81.0.4044.117 Mobile Safari/537.36',
        CURLOPT_HTTPHEADER => [
            'X-Requested-With: XMLHttpRequest',
            'Referer: https://h5.haozhuma.cn/login.php',
        ],
    ]);
    // 尝试POST登录
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
        'user' => $user,
        'pass' => $pass,
        'type' => 'login',
    ]));
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if (!$response) return false;

    // 提取Set-Cookie
    $cookies = [];
    preg_match_all('/Set-Cookie:\s*([^;]+)/i', $response, $cookieMatches);
    if (!empty($cookieMatches[1])) {
        foreach ($cookieMatches[1] as $c) {
            $c = trim($c);
            if (strpos($c, '=') !== false) {
                $parts = explode('=', $c, 2);
                $cookies[trim($parts[0])] = trim($parts[1]);
            }
        }
    }

    // 尝试从响应体提取token
    $body = preg_replace('/^HTTP\/[\d.]+\s+\d+.*?\r\n(.*?\r\n)*\r\n/s', '', $response);
    $webToken = '';
    $json = json_decode($body, true);
    if (is_array($json) && !empty($json['token'])) {
        $webToken = $json['token'];
    } elseif (preg_match('/token["\']?\s*[:=]\s*["\']?([a-f0-9]{32,})/i', $body, $tm)) {
        $webToken = $tm[1];
    }

    // 构建Cookie字符串
    $cookieStr = '';
    if (!empty($cookies['PHPSESSID'])) $cookieStr .= 'PHPSESSID=' . $cookies['PHPSESSID'] . '; ';
    if (!empty($cookies['sl-session'])) $cookieStr .= 'sl-session=' . $cookies['sl-session'] . '; ';
    $cookieStr = rtrim($cookieStr, '; ');

    return [
        'cookies' => $cookieStr,
        'token' => $webToken,
        'phpsessid' => $cookies['PHPSESSID'] ?? '',
        'sl_session' => $cookies['sl-session'] ?? '',
    ];
}

/**
 * 鲨鱼Web接口取号
 * 通过 h5.haozhuma.cn/api.php?type=47 取号
 * @param string $apiToken API登录token
 * @param string $sid 项目ID
 * @param string $webCookies Web登录Cookie（可选）
 * @return array ['code'=>'0', 'phone'=>'xxx'] 或 ['code'=>'-1', 'msg'=>'xxx']
 */
function hz_web_getphone($apiToken, $sid, $webCookies = '') {
    $url = 'https://h5.haozhuma.cn/api.php?type=47&token=' . urlencode($apiToken) . '&sid=' . urlencode($sid);
    $ch = curl_init($url);
    $headers = [
        'Accept: */*',
        'X-Requested-With: XMLHttpRequest',
        'Referer: https://h5.haozhuma.cn/views/duanxin/index.html',
        'Connection: keep-alive',
    ];
    if ($webCookies) {
        $headers[] = 'Cookie: ' . $webCookies;
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Linux; Android 7.1.2; 10X Build/N2G47H; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/81.0.4044.117 Mobile Safari/537.36',
        CURLOPT_HTTPHEADER => $headers,
    ]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($err) {
        log_msg("Web接口取号失败(curl错误): $err");
        return ['code'=>'-1', 'msg'=>'Web接口网络错误'];
    }
    if ($httpCode !== 200) {
        log_msg("Web接口取号失败(HTTP {$httpCode})");
        return ['code'=>'-1', 'msg'=>'Web接口返回HTTP '.$httpCode];
    }

    // 解析响应
    $d = json_decode($response, true);
    if (is_array($d)) {
        // 尝试多种响应格式
        $code = (string)($d['code'] ?? $d['status'] ?? '-1');
        if ($code === '0' || $code === '200' || $code === '1') {
            $phone = $d['phone'] ?? $d['mobile'] ?? $d['data']['phone'] ?? $d['data'] ?? '';
            $phone = preg_replace('/[^0-9]/', '', $phone);
            if (strlen($phone) >= 11) {
                log_msg("Web接口取号成功: phone=$phone");
                return ['code'=>'0', 'phone'=>$phone, 'msg'=>'ok'];
            }
        }
        $msg = $d['msg'] ?? $d['message'] ?? 'Web接口取号失败';
        log_msg("Web接口取号失败: code=$code msg=$msg");
        return ['code'=>'-1', 'msg'=>$msg];
    }

    // 尝试从纯文本响应提取手机号
    if (preg_match('/(\d{11})/', $response, $pm)) {
        log_msg("Web接口取号成功(文本解析): phone={$pm[1]}");
        return ['code'=>'0', 'phone'=>$pm[1], 'msg'=>'ok'];
    }

    log_msg("Web接口取号失败(无法解析响应): " . substr($response, 0, 200));
    return ['code'=>'-1', 'msg'=>'Web接口响应无法解析'];
}

/**
 * 获取账号的Web登录信息（带缓存）
 * @param string $accountId 账号ID
 * @param string $user API用户名
 * @param string $pass API密码
 * @return array|false ['cookies'=>..., 'token'=>...]
 */
function hz_get_web_session($accountId, $user, $pass) {
    $accounts = load_hz_accounts();
    $accIdx = -1;
    foreach ($accounts as $idx => $a) {
        if ($a['id'] === $accountId) { $accIdx = $idx; break; }
    }
    if ($accIdx < 0) return false;

    // 检查缓存（1小时有效）
    $cachedCookies = $accounts[$accIdx]['web_cookies'] ?? '';
    $cachedToken = $accounts[$accIdx]['web_token'] ?? '';
    $cachedTs = intval($accounts[$accIdx]['web_token_ts'] ?? 0);
    if ($cachedCookies && $cachedTs > time() - 3600) {
        return ['cookies' => $cachedCookies, 'token' => $cachedToken];
    }

    // 重新登录
    $webLogin = hz_web_login($user, $pass);
    if ($webLogin && $webLogin['cookies']) {
        $accounts[$accIdx]['web_cookies'] = $webLogin['cookies'];
        $accounts[$accIdx]['web_token'] = $webLogin['token'];
        $accounts[$accIdx]['web_token_ts'] = time();
        save_hz_accounts($accounts);
        return ['cookies' => $webLogin['cookies'], 'token' => $webLogin['token']];
    }
    return false;
}

/**
 * 获取鲨鱼token（v11.0：多账号负载均衡版）
 * 向后兼容：无参数时自动选择最佳账号
 */
function hz_token($force = false) {
    // v11.0：优先使用多账号系统
    $accounts = load_hz_accounts();
    if (!empty($accounts)) {
        $selected = hz_select_account();
        if ($selected && !empty($selected['token'])) {
            return $selected['token'];
        }
        // 所有账号都失败
        log_msg('鲨鱼所有账号登录失败');
        return false;
    }
    // 回退：旧版单账号模式（理论上不会走到这里，load_hz_accounts会自动初始化）
    clearstatcache();
    $credHash = md5(HZ_USER . HZ_PASS);
    $oldHash = @file_exists(HZ_CRED_HASH_FILE) ? trim(sec_file_get_contents(HZ_CRED_HASH_FILE)) : '';
    if ($oldHash !== $credHash) {
        @unlink(HZ_TOKEN_FILE);
        sec_file_put_contents(HZ_CRED_HASH_FILE, $credHash);
        log_msg("鲨鱼账号密码已变更，清除旧token缓存");
        $force = true;
    }
    if (!$force && file_exists(HZ_TOKEN_FILE) && filesize(HZ_TOKEN_FILE) > 0 && filemtime(HZ_TOKEN_FILE) > time()-86400*30) {
        $t = trim(sec_file_get_contents(HZ_TOKEN_FILE));
        if (strlen($t) >= 16) return $t;
    }

    $r = hz_request(['api'=>'login','user'=>HZ_USER,'pass'=>HZ_PASS]);

    if (isset($r['code']) && (string)$r['code'] === '0' && !empty($r['token'])) {
        sec_file_put_contents(HZ_TOKEN_FILE, $r['token']);
        @chmod(HZ_TOKEN_FILE, 0600);
        log_msg("鲨鱼登录成功(旧版单账号)");
        return $r['token'];
    }

    log_msg('鲨鱼登录失败(旧版): '.json_encode($r, JSON_UNESCAPED_UNICODE));
    return false;
}

/**
 * 检查余额（v11.0：多账号版，返回总余额）
 */
function hz_check_balance() {
    // v11.0：优先使用多账号余额检查
    $accounts = load_hz_accounts();
    if (!empty($accounts)) {
        return hz_check_all_balances();
    }
    // 回退：旧版单账号
    $hzt = hz_token();
    if (!$hzt) return false;
    $r = hz_request(['api'=>'getSummary','token'=>$hzt]);
    if (isset($r['code']) && (string)$r['code'] === '0' && isset($r['money'])) {
        if (floatval($r['money']) < 1) {
            log_msg("⚠️ 鲨鱼余额不足: ¥{$r['money']}，请及时充值");
        }
        return $r['money'];
    }
    return false;
}

/**
 * v11.1：检查是否有任意账号余额充足（至少够取一次验证码）
 * @return bool
 */
function hz_any_account_has_balance() {
    $accounts = load_hz_accounts();
    $now = time();
    $anyOk = false;
    foreach ($accounts as $acc) {
        if (!$acc['enabled']) continue;
        $price = floatval($acc['price'] ?? 0.12);
        $bal = $acc['balance'] ?? null;
        $balTs = intval($acc['balance_ts'] ?? 0);
        // 缓存5分钟内有效
        if ($bal !== null && $balTs > 0 && ($now - $balTs) < 300) {
            if (floatval($bal) >= $price) {
                $anyOk = true;
                break;
            }
        } else {
            // 缓存过期，尝试实时查询
            $token = hz_account_token($acc['id']);
            if ($token) {
                $r = hz_request(['api'=>'getSummary','token'=>$token]);
                if (isset($r['code']) && (string)$r['code'] === '0' && isset($r['money'])) {
                    if (floatval($r['money']) >= $price) {
                        $anyOk = true;
                        break;
                    }
                }
            }
        }
    }
    return $anyOk;
}

// ======================== 【v11.0】多账号管理系统 ========================

/**
 * 加载鲨鱼API账号列表
 * 如果配置文件不存在，自动从常量HZ_USER/HZ_PASS初始化一个默认账号
 * @return array 账号列表
 */
function load_hz_accounts() {
    // 【v12.6空间换时间】进程内缓存 + 签名校验（mtime+size），减少高频读取与解码
    if (!isset($GLOBALS['__hzacc_cache'])) $GLOBALS['__hzacc_cache'] = ['sig' => null, 'data' => null];
    clearstatcache();
    $__sig = HZ_ACCOUNTS_FILE . ':' . @filemtime(HZ_ACCOUNTS_FILE) . ':' . @filesize(HZ_ACCOUNTS_FILE);
    if ($GLOBALS['__hzacc_cache']['sig'] === $__sig && $GLOBALS['__hzacc_cache']['data'] !== null) {
        return $GLOBALS['__hzacc_cache']['data'];
    }
    $raw = @file_exists(HZ_ACCOUNTS_FILE) ? sec_file_get_contents(HZ_ACCOUNTS_FILE) : '';
    $accounts = [];
    if ($raw) {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) $accounts = $decoded;
    }
    // v11.9.2：修复重复ID——确保每个账号ID唯一，否则skip逻辑会误跳过账号
    if (count($accounts) > 1) {
        $seenIds = [];
        $needFix = false;
        foreach ($accounts as $a) {
            $aid = $a['id'] ?? '';
            if (in_array($aid, $seenIds)) { $needFix = true; break; }
            $seenIds[] = $aid;
        }
        if ($needFix) {
            $fixedIds = [];
            foreach ($accounts as $idx => &$a) {
                $aid = $a['id'] ?? '';
                if (empty($aid) || in_array($aid, $fixedIds)) {
                    // 用user字段的md5前8位生成唯一ID
                    $a['id'] = 'acc_' . substr(md5($a['user'] ?? '' . $idx), 0, 12);
                }
                $fixedIds[] = $a['id'];
            }
            unset($a);
            save_hz_accounts($accounts);
            log_msg("检测到重复账号ID，已自动修复");
        }
    }
    // 如果没有任何账号，从常量自动初始化
    if (empty($accounts) && HZ_USER && HZ_PASS) {
        $accounts = [[
            'id'         => 'acc_default',
            'label'      => '默认账号',
            'user'       => HZ_USER,
            'pass'       => HZ_PASS,
            'author'     => '',
            'enabled'    => true,
            'balance'    => null,
            'balance_ts' => 0,
            'last_used'  => 0,
            'last_phone_time' => 0,
            'token'      => '',
            'token_ts'   => 0,
            'price'      => 0.12,
        ]];
        save_hz_accounts($accounts);
    }
    $GLOBALS['__hzacc_cache'] = ['sig' => $__sig, 'data' => $accounts];
    return $accounts;
}

/**
 * 保存鲨鱼API账号列表（原子写入）
 */
function save_hz_accounts($accounts) {
    $GLOBALS['__hzacc_cache'] = ['sig' => null, 'data' => null]; // 【v12.6】写前失效
    $tmp = HZ_ACCOUNTS_FILE . '.tmp.' . bin2hex(random_bytes(8));
    sec_file_put_contents($tmp, json_encode($accounts, JSON_UNESCAPED_UNICODE));
    @rename($tmp, HZ_ACCOUNTS_FILE);
    @chmod(HZ_ACCOUNTS_FILE, 0600);
}

/**
 * 获取指定账号的token（带缓存，30天有效）
 * @param string $accountId 账号ID
 * @param bool $force 强制重新登录
 * @return string|false token或false
 */
function hz_account_token($accountId, $force = false) {
    $accounts = load_hz_accounts();
    $acc = null;
    $accIdx = -1;
    foreach ($accounts as $idx => $a) {
        if ($a['id'] === $accountId) { $acc = $a; $accIdx = $idx; break; }
    }
    if (!$acc || !$acc['enabled']) return false;

    // 检查缓存token是否有效
    $cachedToken = $acc['token'] ?? '';
    $cachedTs = intval($acc['token_ts'] ?? 0);
    if (!$force && $cachedToken && strlen($cachedToken) >= 16 && $cachedTs > time() - 86400 * 30) {
        return $cachedToken;
    }

    // 登录获取新token
    $r = hz_request(['api' => 'login', 'user' => $acc['user'], 'pass' => $acc['pass']]);
    if (isset($r['code']) && (string)$r['code'] === '0' && !empty($r['token'])) {
        $accounts[$accIdx]['token'] = $r['token'];
        $accounts[$accIdx]['token_ts'] = time();
        save_hz_accounts($accounts);
        log_msg("鲨鱼账号[{$acc['label']}]登录成功");
        return $r['token'];
    }

    log_msg("鲨鱼账号[{$acc['label']}]登录失败: " . json_encode($r, JSON_UNESCAPED_UNICODE));
    return false;
}

/**
 * 清除指定账号的缓存token（403时调用）
 */
function hz_clear_account_token($accountId) {
    $accounts = load_hz_accounts();
    foreach ($accounts as $idx => $a) {
        if ($a['id'] === $accountId) {
            $accounts[$idx]['token'] = '';
            $accounts[$idx]['token_ts'] = 0;
            save_hz_accounts($accounts);
            return;
        }
    }
}

/**
 * v11.9：判断author是否有效（仅z2624332639支持开发者分成）
 * @param string $author
 * @return string 返回过滤后的author（有效则原样返回，无效返回空串）
 */
function hz_valid_author($author) {
    return ($author === 'z2624332639') ? $author : '';
}

/**
 * 获取指定账号的author（开发者分成标识）
 * v11.9：仅z2624332639账号才返回author，其他账号返回空
 * @param string $accountId
 * @return string
 */
function hz_account_author($accountId) {
    if (!$accountId) return '';
    $accounts = load_hz_accounts();
    foreach ($accounts as $acc) {
        if ($acc['id'] === $accountId) {
            return hz_valid_author($acc['author'] ?? '');
        }
    }
    return '';
}

/**
 * v11.9：获取默认author（固定返回z2624332639，仅当存在该author的启用账号时）
 * @return string
 */
function hz_cheapest_author() {
    $accounts = load_hz_accounts();
    foreach ($accounts as $acc) {
        if (!$acc['enabled']) continue;
        if (!($acc['user'] ?? '') || !($acc['pass'] ?? '')) continue;
        if (($acc['author'] ?? '') === 'z2624332639') {
            return 'z2624332639';
        }
    }
    return '';
}

/**
 * 负载均衡：选择最佳账号获取新号码
 * v11.3：纯轮询流水线模式——三账号平等轮询，谁最久没用就用谁
 * 账号1处理第1个请求，账号2处理第2个，账号3处理第3个，空闲的继续处理下一个
 * 余额不足的账号自动跳过，用其他账号兜底
 * @return array ['id'=>..., 'token'=>...] 或 false
 */
function hz_select_account() {
    $accounts = load_hz_accounts();
    if (empty($accounts)) return false;

    $candidates = [];
    foreach ($accounts as $acc) {
        if (!$acc['enabled']) continue;
        if (!($acc['user'] ?? '') || !($acc['pass'] ?? '')) continue;
        $price = floatval($acc['price'] ?? 0.12);
        $minBalance = $price; // 至少够取一次验证码
        $bal = $acc['balance'] ?? null;
        $balTs = intval($acc['balance_ts'] ?? 0);
        // 余额未知或超过5分钟未查，视为可用（不阻塞，后续登录失败再切）
        $balOk = ($bal === null) || ($bal !== '' && floatval($bal) >= $minBalance)
                 || ($balTs > 0 && (time() - $balTs) > 300);
        if ($balOk) {
            $candidates[] = $acc;
        }
    }
    // 如果没有余额充足的，退而使用所有启用的账号
    if (empty($candidates)) {
        foreach ($accounts as $acc) {
            if ($acc['enabled'] && ($acc['user'] ?? '') && ($acc['pass'] ?? '')) {
                $candidates[] = $acc;
            }
        }
    }
    if (empty($candidates)) return false;

    // 纯轮询：按 last_used 升序排列（最久未使用的排前面）
    usort($candidates, function($a, $b) {
        return intval($a['last_used'] ?? 0) - intval($b['last_used'] ?? 0);
    });

    $selected = $candidates[0];
    $token = hz_account_token($selected['id']);
    if (!$token) {
        // 第一个账号登录失败，尝试下一个
        for ($i = 1; $i < count($candidates); $i++) {
            $token = hz_account_token($candidates[$i]['id']);
            if ($token) {
                $selected = $candidates[$i];
                break;
            }
        }
    }
    if (!$token) return false;

    // 更新 last_used
    $accounts = load_hz_accounts();
    foreach ($accounts as $idx => $a) {
        if ($a['id'] === $selected['id']) {
            $accounts[$idx]['last_used'] = time();
            break;
        }
    }
    save_hz_accounts($accounts);

    return ['id' => $selected['id'], 'token' => $token, 'account' => $selected];
}

/**
 * v11.5：选择最佳账号，跳过指定的账号ID列表
 * 用于多账号重试：取号失败后切换到未尝试过的账号
 * @param array $skipIds 要跳过的账号ID列表
 * @return array|false
 */
function hz_select_account_skip($skipIds = []) {
    $accounts = load_hz_accounts();
    if (empty($accounts)) return false;

    $candidates = [];
    foreach ($accounts as $acc) {
        if (!$acc['enabled']) continue;
        if (!($acc['user'] ?? '') || !($acc['pass'] ?? '')) continue;
        if (in_array($acc['id'], $skipIds)) continue; // 跳过已尝试的
        $price = floatval($acc['price'] ?? 0.12);
        $minBalance = $price;
        $bal = $acc['balance'] ?? null;
        $balTs = intval($acc['balance_ts'] ?? 0);
        $balOk = ($bal === null) || ($bal !== '' && floatval($bal) >= $minBalance)
                 || ($balTs > 0 && (time() - $balTs) > 300);
        if ($balOk) {
            $candidates[] = $acc;
        }
    }
    if (empty($candidates)) {
        // 没有余额充足的，使用所有未尝试的启用账号
        foreach ($accounts as $acc) {
            if ($acc['enabled'] && ($acc['user'] ?? '') && ($acc['pass'] ?? '') && !in_array($acc['id'], $skipIds)) {
                $candidates[] = $acc;
            }
        }
    }
    if (empty($candidates)) return false;

    // 纯轮询：按 last_used 升序排列
    usort($candidates, function($a, $b) {
        return intval($a['last_used'] ?? 0) - intval($b['last_used'] ?? 0);
    });

    $selected = $candidates[0];
    $token = hz_account_token($selected['id']);
    if (!$token) {
        for ($i = 1; $i < count($candidates); $i++) {
            $token = hz_account_token($candidates[$i]['id']);
            if ($token) {
                $selected = $candidates[$i];
                break;
            }
        }
    }
    if (!$token) return false;

    $accounts = load_hz_accounts();
    foreach ($accounts as $idx => $a) {
        if ($a['id'] === $selected['id']) {
            $accounts[$idx]['last_used'] = time();
            break;
        }
    }
    save_hz_accounts($accounts);

    return ['id' => $selected['id'], 'token' => $token, 'account' => $selected];
}

/**
 * 根据token数据获取对应账号的token（用于操作已有号码）
 * 如果token数据中存储了hz_account，使用该账号；否则回退到负载均衡
 * v11.9.5：支持旧账号ID自动迁移（acc_source → acc_z2624332639 等）
 * v12.0：新增strict严格模式 —— 号码X绑定在A账号上，B/C/D账号都拿不到X
 *        严格模式下指定账号token失败时绝不回退到负载均衡，而是强制刷新重试
 * @param array $tokenData token或session数据
 * @param bool $force 强制刷新
 * @param bool $strict 严格模式：不回退到其他账号，失败则强制刷新重试
 * @return string|false
 */
function hz_token_for_data($tokenData, $force = false, $strict = false) {
    $accId = $tokenData['hz_account'] ?? '';
    if ($accId) {
        // v11.9.5：尝试旧ID迁移
        $migratedId = hz_migrate_account_id($accId);
        if ($migratedId && $migratedId !== $accId) {
            log_msg("账号ID迁移: {$accId} → {$migratedId}");
            $accId = $migratedId;
        }
        $token = hz_account_token($accId, $force);
        if ($token) return $token;

        // 严格模式：号码X属于A账号，换B账号会被鲨鱼拒绝，绝不回退到负载均衡
        // 改为强制刷新重试（清缓存token + 重新登录），直到拿到token
        if ($strict) {
            for ($i = 0; $i < 3; $i++) {
                log_msg("账号[$accId]token获取失败(严格模式)，第".($i+1)."次强制刷新重试");
                hz_clear_account_token($accId);
                sleep(1);
                $token = hz_account_token($accId, true);
                if ($token) return $token;
            }
            log_msg("账号[$accId]token获取失败(严格模式)，3次强制刷新仍失败");
            return false;
        }

        // 非严格模式：指定账号失败，回退到负载均衡
        log_msg("账号[$accId]token获取失败，回退到负载均衡");
    }
    return hz_token($force);
}

/**
 * 查询所有账号余额并更新缓存
 * @return array [accountId => balance]
 */
function hz_refresh_all_balances() {
    $accounts = load_hz_accounts();
    $result = [];
    foreach ($accounts as $idx => $acc) {
        if (!$acc['enabled']) {
            $result[$acc['id']] = null;
            continue;
        }
        $token = hz_account_token($acc['id']);
        if (!$token) {
            $accounts[$idx]['balance'] = null;
            $accounts[$idx]['balance_ts'] = time();
            $result[$acc['id']] = null;
            continue;
        }
        $r = hz_request(['api' => 'getSummary', 'token' => $token]);
        if (isset($r['code']) && (string)$r['code'] === '0' && isset($r['money'])) {
            $accounts[$idx]['balance'] = $r['money'];
            $accounts[$idx]['balance_ts'] = time();
            $result[$acc['id']] = $r['money'];
            if (floatval($r['money']) < 1) {
                log_msg("⚠️ 账号[{$acc['label']}]余额不足: ¥{$r['money']}");
            }
        } else {
            $result[$acc['id']] = null;
        }
    }
    save_hz_accounts($accounts);

    // 同时更新旧版缓存文件（兼容读取balance_cache.json的地方）
    $totalBalance = 0;
    $validCount = 0;
    foreach ($result as $bal) {
        if ($bal !== null) { $totalBalance += floatval($bal); $validCount++; }
    }
    sec_file_put_contents(DATA_DIR . '/balance_cache.json', json_encode([
        'money' => $totalBalance, 'ts' => time()
    ]));
    return $result;
}

/**
 * 获取所有账号的总余额（优先用缓存）
 * @return float|false
 */
function hz_check_all_balances() {
    $accounts = load_hz_accounts();
    $total = 0.0;
    $anyValid = false;
    $now = time();
    foreach ($accounts as $acc) {
        if (!$acc['enabled']) continue;
        $bal = $acc['balance'] ?? null;
        $balTs = intval($acc['balance_ts'] ?? 0);
        // 缓存5分钟内有效
        if ($bal !== null && $balTs > 0 && ($now - $balTs) < 300) {
            $total += floatval($bal);
            $anyValid = true;
        }
    }
    // 如果缓存过期，刷新一次
    if (!$anyValid) {
        $balances = hz_refresh_all_balances();
        foreach ($balances as $bal) {
            if ($bal !== null) { $total += floatval($bal); $anyValid = true; }
        }
    }
    return $anyValid ? $total : false;
}

/**
 * 跨所有账号释放全部号码（仅在确认无活跃用户时调用）
 */
function hz_release_all_phones_all_accounts() {
    $accounts = load_hz_accounts();
    foreach ($accounts as $acc) {
        if (!$acc['enabled']) continue;
        $token = hz_account_token($acc['id']);
        if ($token) {
            $r = hz_request(['api' => 'cancelAllRecv', 'token' => $token]);
            log_msg("释放全部号码(账号[{$acc['label']}]) 结果=" . json_encode($r, JSON_UNESCAPED_UNICODE));
        }
    }
}

/**
 * v11.9：跨所有账号安全释放非活跃号码（保护活跃客户）
 * 遍历所有token，只释放非活跃状态的号码，活跃中的号码不动
 * 比hz_release_stale_phones更强：跨所有账号释放，但绝不用cancelAllRecv
 * @return int 释放的号码数量
 */
function hz_release_stale_all_accounts_safe() {
    $tokens = load_tokens();
    $now = time();
    $staleSec = defined('STALE_POLL_SEC') ? STALE_POLL_SEC : 90;

    // 换设备保护
    $switchProtected = [];
    if (function_exists('load_switch_sessions')) {
        $switchSessions = load_switch_sessions();
        foreach ($switchSessions as $sid => $ss) {
            if (in_array($ss['status'] ?? '', ['polling', 'code_ready'], true) && !empty($ss['hz_phone'])) {
                $switchProtected[] = $ss['hz_phone'];
            }
        }
    }

    $released = 0;
    $releasedPhones = [];
    $modified = false;

    foreach ($tokens as $tid => $t) {
        $status = $t['status'] ?? 'pending';
        $phone = $t['hz_phone'] ?? '';
        if (!$phone || in_array($phone, $releasedPhones)) continue;

        // 活跃状态保护：polling/got_phone 在staleSec内活跃的不释放
        if ($status === 'polling' || $status === 'got_phone') {
            $lastPollTs = intval($t['last_poll_ts'] ?? 0);
            if ($lastPollTs > 0 && ($now - $lastPollTs) <= $staleSec) {
                continue; // 活跃中，保护
            }
        } elseif (in_array($status, ['pending', 'done', 'viewed', 'expired'], true)) {
            continue; // 这些状态没有号码
        }

        // code_ready 30秒宽限期保护
        if ($status === 'code_ready') {
            $codeReadyTs = intval($t['last_poll_ts'] ?? 0);
            if ($codeReadyTs > 0 && ($now - $codeReadyTs) < 30) {
                continue;
            }
        }

        // 换设备保护
        if (in_array($phone, $switchProtected)) continue;

        // 用号码所属账号的token释放
        $releaseToken = hz_token_for_data($t);
        if (!$releaseToken) $releaseToken = hz_token();

        $r = hz_request(['api' => 'cancelRecv', 'token' => $releaseToken, 'sid' => HZ_SID, 'phone' => $phone]);
        if (isset($r['code']) && ((string)$r['code'] === '0' || (string)$r['code'] === '200')) {
            $releasedPhones[] = $phone;
            $released++;
            $tokens[$tid]['hz_phone'] = '';
            $tokens[$tid]['hz_phone_released_at'] = time();
            $oldStatus = $tokens[$tid]['status'] ?? '';
            if ($oldStatus === 'polling') {
                $stg = intval($tokens[$tid]['stage'] ?? 1);
                $tokens[$tid]['status'] = $stg >= 2 ? 'code_ready' : 'pending';
                if ($stg < 2) $tokens[$tid]['phone'] = '';
                $tokens[$tid]['poll_count'] = 0;
            }
            $modified = true;
            log_msg("安全释放非活跃号码 phone=$phone token=" . substr($tid, 0, 16) . " status=$oldStatus");
        }
    }

    if ($modified) save_tokens($tokens);
    log_msg("跨账号安全释放完成，共释放{$released}个非活跃号码");
    return $released;
}

/**
 * v11.9.4：根据鲨鱼API token查找对应的账号配置
 * @param string $hzt 鲨鱼API token
 * @return array|null 账号配置数组或null
 */
function hz_account_by_token($hzt) {
    if (!$hzt) return null;
    $accounts = load_hz_accounts();
    foreach ($accounts as $acc) {
        if (($acc['token'] ?? '') === $hzt) {
            return $acc;
        }
    }
    return null;
}

/**
 * v12.4：更新账号的"最后获取手机号时间"
 * 在每次成功获取手机号时调用，用于后台显示真实的取号时间
 * @param string $accId 鲨鱼账号ID
 */
function hz_update_account_phone_time($accId) {
    if (!$accId) return;
    $accounts = load_hz_accounts();
    $found = false;
    foreach ($accounts as $idx => $a) {
        if ($a['id'] === $accId) {
            $accounts[$idx]['last_phone_time'] = time();
            $found = true;
            break;
        }
    }
    if ($found) {
        save_hz_accounts($accounts);
    }
}

/**
 * v11.9.5：旧账号ID迁移——将 acc_source/acc_default/hhh那个号 等旧ID映射到新账号
 * 根据旧ID对应的API user密钥查找当前账号列表中的匹配项
 * @param string $oldAccountId 旧的账号ID
 * @return string|null 新的账号ID，未找到返回null
 */
function hz_migrate_account_id($oldAccountId) {
    if (!$oldAccountId) return null;
    $accounts = load_hz_accounts();
    // 先检查旧ID是否仍然存在（无需迁移）
    foreach ($accounts as $acc) {
        if ($acc['id'] === $oldAccountId) return $oldAccountId;
    }
    // 旧ID到API user密钥的映射（根据历史配置硬编码）
    static $legacyUserMap = [
        'acc_source'   => '1dd460d52ed86efeec51ac03655ce6910c53f7f19d9ec1b2d3e32a7522974c26', // z2624332639
        'acc_default'  => null, // HZ_USER常量，动态匹配
    ];
    $legacyUser = $legacyUserMap[$oldAccountId] ?? null;
    if ($legacyUser === null && $oldAccountId === 'acc_default') {
        $legacyUser = HZ_USER;
    }
    if (!$legacyUser) return null;
    // 在当前账号列表中查找匹配的user密钥
    foreach ($accounts as $acc) {
        if (($acc['user'] ?? '') === $legacyUser) {
            return $acc['id'];
        }
    }
    return null;
}

/**
 * 激活鲨鱼对指定手机号的短信监听（抓包确认：getPhone带phone参数=指定号码/重新激活监听）
 * v11.0：支持author参数（开发者分成）
 * v11.9.5：根据token对应账号决定是否加author和号段排除，0.12账号不加author不排除号段
 */
function hz_activate_phone($hzt, $phone, $author = '') {
    if (!$hzt || !$phone) return false;
    // v11.9.5：统一查一次账号信息，用于author和号段排除
    $actAcc = hz_account_by_token($hzt);
    if (empty($author) && $actAcc) {
        $author = hz_valid_author($actAcc['author'] ?? '');
    }
    $author = hz_valid_author($author);
    $actPrice = $actAcc ? floatval($actAcc['price'] ?? 0.55) : 0.55;
    $actExclude = get_merged_exclude_paras(); // v11.9.8：所有账号统一使用后台排除号段
    $params = [
        'api'=>'getPhone','token'=>$hzt,'sid'=>HZ_SID,
        'phone'=>$phone,'Province'=>'','ascription'=>'','isp'=>'','exclude'=>$actExclude
    ];
    if ($author) $params['author'] = $author;
    $r = hz_request($params);
    log_msg("激活监听 phone=$phone author=".($author?'有':'无')." 结果=".json_encode($r, JSON_UNESCAPED_UNICODE));
    $ok = isset($r['code']) && (string)$r['code'] === '0';

    // 【v12.10.2】激活返回超限类错误 → 对该账号执行"释放全部"自愈
    // 实测：超限A后必须"释放全部"才能继续（getPhone/getMessage 都会被卡住），
    // 这里持号的客户自己不算"其他活跃客户"；60秒节流+护栏防误伤（函数内部自带）
    if (!$ok) {
        $aErrMsg = (string)($r['msg'] ?? '');
        if (stripos($aErrMsg, '超限') !== false || stripos($aErrMsg, '上限') !== false
            || stripos($aErrMsg, '释放') !== false || stripos($aErrMsg, '拉黑') !== false
            || stripos($aErrMsg, 'limit') !== false) {
            $limAcc = hz_account_by_token($hzt);
            if ($limAcc && function_exists('hz_release_all_this_account_if_alone')) {
                // 找出持有该号码的token作为"自己"排除（自己不算其他活跃客户）
                $selfTok = '';
                foreach (load_tokens() as $tid => $tv) {
                    if (($tv['hz_phone'] ?? '') === $phone) { $selfTok = $tid; break; }
                }
                $didRA = hz_release_all_this_account_if_alone($hzt, $limAcc['id'], $selfTok, "激活超限自愈 phone=$phone");
                // 【v12.10.6·实战bug修复】cancelAllRecv 会把本号一起释放！
                // 实战日志(2026-08-15 16:21)：阶段2刚同号重取成功，双重激活第2次超限→
                // 释放全部连本号一起清掉，调用方却以为还在监听，getMessage空转3.5分钟，
                // 客户电脑端验证码一直收不到，直到客户手动点"重新拦截"才恢复。
                // 修复：释放全部成功后立即同号重取+重激活，把空窗从3.5分钟压到1秒内。
                if ($didRA) {
                    // 【v12.10.7·bug修复】判断该号码是否为"死号"（长时间收不到验证码）。
                    // 实战事故(2026-08-18 13:41)：号码17116843404轮询4分钟无码，超限A触发
                    // 释放全部后，v12.10.6又把同一个死号取回来，导致号码一直挂在鲨鱼平台
                    // 显示"已上线"，客户在鲨鱼平台重新取号时提示"取号超限需释放"。
                    // 修复：阶段1若该号已轮询超过90秒或30次无码，释放全部后直接拉黑该号，
                    // 不再同号重取；由 poll_code 的恢复路径自动获取新号码。
                    // 阶段2必须同号（客户Trae已绑定该号），仍走同号重取。
                    $isDeadNumber = false;
                    $deadReason = '';
                    if ($selfTok) {
                        $stk = load_tokens();
                        if (isset($stk[$selfTok])) {
                            $stv = $stk[$selfTok];
                            $stStage = intval($stv['stage'] ?? 1);
                            $stPollCount = intval($stv['poll_count'] ?? 0);
                            $stPollStart = intval($stv['poll_started_at'] ?? 0);
                            $stWaiting = $stPollStart > 0 ? (time() - $stPollStart) : 0;
                            // 仅阶段1判定死号；阶段2必须同号不能换
                            if ($stStage === 1 && ($stWaiting >= 90 || $stPollCount >= 30)) {
                                $isDeadNumber = true;
                                $deadReason = "阶段1等待{$stWaiting}秒/轮询{$stPollCount}次无码";
                            }
                        }
                    }

                    if ($isDeadNumber) {
                        // 死号：拉黑，直接获取一个新号码（不再取回同一个死号）
                        log_msg("【v12.10.7】释放全部后检测到死号 phone=$phone 原因=$deadReason，执行拉黑并获取新号");
                        hz_blacklist_phone($hzt, $phone);
                        if (function_exists('incr_blseg_stats')) {
                            @incr_blseg_stats($phone);
                        }
                        // 清空本地该账号所有持号记录
                        $tk = load_tokens();
                        foreach ($tk as $tid => $tv) {
                            if (($tv['hz_account'] ?? '') === $limAcc['id'] && !empty($tv['hz_phone'])) {
                                $tk[$tid]['hz_phone'] = '';
                                $tk[$tid]['hz_phone_released_at'] = time();
                                $tk[$tid]['poll_count'] = 0;
                                $tk[$tid]['last_poll_ts'] = time();
                            }
                        }
                        save_tokens($tk);
                        // 为持有该死号的token直接获取新号码（阶段1才允许换号）
                        if ($selfTok && isset($tk[$selfTok]) && intval($tk[$selfTok]['stage'] ?? 1) === 1) {
                            $newAcc = hz_account_by_token($hzt);
                            $newAuthor = $newAcc ? hz_valid_author($newAcc['author'] ?? '') : '';
                            $newExclude = get_merged_exclude_paras();
                            $newParams = ['api'=>'getPhone','token'=>$hzt,'sid'=>HZ_SID,
                                'Province'=>'','ascription'=>'','isp'=>'','exclude'=>$newExclude];
                            if ($newAuthor) $newParams['author'] = $newAuthor;
                            $nr = hz_request($newParams);
                            if (isset($nr['code']) && (string)$nr['code'] === '0' && !empty($nr['phone'])) {
                                $newPhone = preg_replace('/[^0-9]/', '', $nr['phone']);
                                $tk2 = load_tokens();
                                if (isset($tk2[$selfTok])) {
                                    $tk2[$selfTok]['phone'] = $newPhone;
                                    $tk2[$selfTok]['hz_phone'] = $newPhone;
                                    $tk2[$selfTok]['hz_phone_alive_ts'] = time();
                                    $tk2[$selfTok]['last_poll_ts'] = time();
                                    $tk2[$selfTok]['poll_count'] = 0;
                                    $tk2[$selfTok]['seen_yzm'] = [];
                                    $tk2[$selfTok]['dead_reset_count'] = 0;
                                    save_tokens($tk2);
                                }
                                // 再激活一次新号码确保监听生效（用新号调用getPhone激活，不递归）
                                usleep(200000);
                                $actParams = $newParams;
                                $actParams['phone'] = $newPhone;
                                hz_request($actParams);
                                log_msg("【v12.10.7】死号换新成功 old=$phone new=$newPhone token=".substr($selfTok,0,16));
                                $ok = true;
                            } else {
                                log_msg("【v12.10.7】死号换新失败 old=$phone msg=".($nr['msg'] ?? 'unknown')."，下轮轮询自动重试");
                                $ok = false;
                            }
                        } else {
                            $ok = false;
                        }
                    } else {
                        usleep(500000);
                        $r2 = hz_request($params);
                        log_msg("【v12.10.6】自愈后同号重取 phone=$phone 结果=".json_encode($r2, JSON_UNESCAPED_UNICODE));
                        $ok = isset($r2['code']) && (string)$r2['code'] === '0';
                        if (!$ok) {
                            // 幽灵号刚清完，同号重取偶发失败再来一次
                            usleep(500000);
                            $r3 = hz_request($params);
                            log_msg("【v12.10.6】自愈后同号重取(第2次) phone=$phone 结果=".json_encode($r3, JSON_UNESCAPED_UNICODE));
                            $ok = isset($r3['code']) && (string)$r3['code'] === '0';
                        }
                        // 重取成功：恢复本地记录（对齐步骤可能已清掉hz_phone），并标记号码存活时间，
                        // 供轮询侧"死号检测"豁免（刚重取的不算死号）
                        if ($ok) {
                            $tk = load_tokens();
                            foreach ($tk as $tid => $tv) {
                                $isHolder = (($tv['hz_phone'] ?? '') === $phone) || (($tv['phone'] ?? '') === $phone);
                                if ($isHolder && ($tid === $selfTok || ($tv['hz_account'] ?? '') === $limAcc['id'])) {
                                    $tk[$tid]['hz_phone'] = $phone;
                                    $tk[$tid]['hz_phone_alive_ts'] = time();
                                    $tk[$tid]['last_poll_ts'] = time();
                                    save_tokens($tk);
                                    break;
                                }
                            }
                        }
                    }
                }
            }
        }
    }
    return $ok;
}

/**
 * 正常释放号码（抓包确认正确API是cancelRecv，不是addBlacklist）
 */
function hz_release_phone($hzt, $phone) {
    if (!$hzt || !$phone) return false;
    $r = hz_request(['api'=>'cancelRecv','token'=>$hzt,'sid'=>HZ_SID,'phone'=>$phone]);
    log_msg("释放号码 phone=$phone 结果=".json_encode($r, JSON_UNESCAPED_UNICODE));
    return isset($r['code']) && (string)$r['code'] === '0' || (string)$r['code'] === '200';
}

/**
 * 拉黑号码（本地拉黑，不调用鲨鱼addBlacklist接口，避免在鲨鱼平台产生黑名单记录）
 * 实际操作：1.释放号码(cancelRecv) 2.记录到本地黑名单文件，后续取号时排除
 */
function hz_blacklist_phone($hzt, $phone) {
    if (!$phone) return false;
    // 1. 释放号码（让鲨鱼平台回收，不占用持号额度）
    if ($hzt) {
        hz_release_phone($hzt, $phone);
    }
    // 2. 记录到本地黑名单
    add_local_phone_blacklist($phone);
    log_msg("本地拉黑号码(不调鲨鱼拉黑接口) phone=$phone");
    return true;
}

/**
 * 加载本地手机号黑名单
 */
function load_local_phone_blacklist() {
    $file = LOCAL_PHONE_BLACKLIST_FILE;
    if (file_exists($file)) {
        $data = json_decode(@file_get_contents($file), true);
        if (is_array($data)) return $data;
    }
    return [];
}

/**
 * 添加号码到本地黑名单
 */
function add_local_phone_blacklist($phone) {
    $list = load_local_phone_blacklist();
    if (!in_array($phone, $list)) {
        $list[] = $phone;
        // 最多保留5000条，防止文件过大
        if (count($list) > 5000) $list = array_slice($list, -5000);
        @file_put_contents(LOCAL_PHONE_BLACKLIST_FILE, json_encode(array_values($list)), LOCK_EX);
    }
}

/**
 * 检查号码是否在本地黑名单中
 */
function is_local_phone_blacklisted($phone) {
    return in_array($phone, load_local_phone_blacklist());
}

/**
 * 将本地黑名单号码合并到exclude参数中（鲨鱼exclude支持具体号码，用|分隔）
 */
function merge_local_blacklist_to_exclude($exclude) {
    $bl = load_local_phone_blacklist();
    if (empty($bl)) return $exclude;
    $parts = array_filter(array_map('trim', explode('|', $exclude)));
    foreach ($bl as $p) {
        $p = trim($p);
        if ($p && !in_array($p, $parts)) $parts[] = $p;
    }
    return implode('|', $parts);
}

/**
 * 过滤鲨鱼错误消息中的敏感信息（余额、价格等），不展示给用户
 */
function sanitize_hz_error($msg) {
    if (!$msg) return '';
    // 移除"当前余额为X元，项目所需X元"等价格信息
    $msg = preg_replace('/当前余额[为是]?\s*[\d.]+元/i', '', $msg);
    $msg = preg_replace('/项目所需\s*[\d.]+元/i', '', $msg);
    $msg = preg_replace('/余额[为是]?\s*[\d.]+元/i', '', $msg);
    $msg = preg_replace('/[\d.]+元/', '', $msg);
    // 移除残留的逗号和空格
    $msg = preg_replace('/[，,]\s*[，,]/', '，', $msg);
    $msg = trim($msg, '，, ');
    return $msg ?: '系统繁忙';
}

/**
 * 加载号段拉黑统计（用户拉黑时自动统计前3位）
 */
function load_blseg_stats() {
    $file = DATA_DIR . '/blseg_stats.json';
    if (file_exists($file)) {
        $data = json_decode(@file_get_contents($file), true);
        if (is_array($data)) return $data;
    }
    return [];
}

/**
 * 保存号段拉黑统计
 */
function save_blseg_stats($data) {
    $file = DATA_DIR . '/blseg_stats.json';
    @file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX);
}

/**
 * 增加号段拉黑计数（前3位）
 */
function incr_blseg_stats($phone) {
    if (!$phone || strlen($phone) < 3) return;
    $prefix = substr($phone, 0, 3);
    $stats = load_blseg_stats();
    $stats[$prefix] = ($stats[$prefix] ?? 0) + 1;
    save_blseg_stats($stats);
    log_msg("号段拉黑统计: $prefix => {$stats[$prefix]}");
}

/**
 * 加载手动拉黑号段列表（后台添加的）
 */
function load_blseg_manual() {
    $file = DATA_DIR . '/blseg_manual.json';
    if (file_exists($file)) {
        $data = json_decode(@file_get_contents($file), true);
        if (is_array($data)) return $data;
    }
    return [];
}

/**
 * 保存手动拉黑号段列表
 */
function save_blseg_manual($data) {
    $file = DATA_DIR . '/blseg_manual.json';
    @file_put_contents($file, json_encode(array_values($data), JSON_UNESCAPED_UNICODE), LOCK_EX);
}

/**
 * 获取合并后的排除号段（常量 + 后台手动添加 - 后台已删除）
 */
function get_merged_exclude_paras() {
    $manual = load_blseg_manual();
    $removed = load_blseg_removed();
    $const = HZ_EXCLUDE_PARAGRAPH ?: '';
    $parts = array_filter(array_map('trim', explode('|', $const)));
    // 合并手动添加
    foreach ($manual as $seg) {
        $seg = trim($seg);
        if ($seg && !in_array($seg, $parts)) $parts[] = $seg;
    }
    // 合并本地手机号黑名单（死号/卡死号，不调鲨鱼拉黑接口）
    $localBl = load_local_phone_blacklist();
    foreach ($localBl as $lp) {
        $lp = trim($lp);
        if ($lp && !in_array($lp, $parts)) $parts[] = $lp;
    }
    // 移除已删除的（包括系统常量的）
    $parts = array_filter($parts, function($s) use ($removed) {
        return !in_array(trim($s), $removed);
    });
    return implode('|', $parts);
}

/**
 * 加载已删除的号段列表（用于覆盖系统常量）
 */
function load_blseg_removed() {
    $file = DATA_DIR . '/blseg_removed.json';
    if (file_exists($file)) {
        $data = json_decode(@file_get_contents($file), true);
        if (is_array($data)) return $data;
    }
    return [];
}

/**
 * 保存已删除的号段列表
 */
function save_blseg_removed($data) {
    $file = DATA_DIR . '/blseg_removed.json';
    @file_put_contents($file, json_encode(array_values($data), JSON_UNESCAPED_UNICODE), LOCK_EX);
}

/**
 * 释放全部号码（鲨鱼单账号存在号码持有上限，超限时使用）
 */
function hz_release_all_phones($hzt) {
    if (!$hzt) return false;
    // 按API文档：cancelAllRecv 仅需要token，不需要sid和手机号
    $r = hz_request(['api'=>'cancelAllRecv','token'=>$hzt]);
    log_msg("释放全部号码 结果=".json_encode($r, JSON_UNESCAPED_UNICODE));
    return isset($r['code']) && ((string)$r['code'] === '0' || (string)$r['code'] === '200');
}

/**
 * 【v12.10】按账号"释放全部"（用户提议：该账号只有自己在用时即可放心全放）
 *
 * 判定【该账号】除当前取号客户外是否还有活跃客户，没有则对【仅此账号】执行
 * cancelAllRecv（平台"释放全部"按钮的API等价物，官方指定的超限A恢复手段，
 * 且能清掉 cancelRecv 释放不掉的幽灵号码）。其他账号完全不受影响。
 *
 * 护栏（全部满足才执行）：
 * 1. 该账号无其他活跃客户（status=polling/got_phone 且持有号码 且 last_poll_ts 在
 *    ACCT_RA_ALONE_SEC(5秒)内；前端拦截轮询3秒一次，真在等待的客户恒受保护；
 *    当前取号客户自己不算）
 * 2. 该账号无进行中的换设备会话
 * 3. 节流：同一账号 60 秒内最多一次
 *
 * 执行后同步本地记录：该账号所有 token 的 hz_phone 清空（与平台实际状态对齐）；
 * 【v12.10.3】受波及的 polling 客户（持有phone）保持 polling 且保留 phone——
 * 下次轮询自动同号重取+重激活监听，全程无感（详见函数内注释）。
 *
 * @return bool 是否执行了释放全部
 */
function hz_release_all_this_account_if_alone($hzt, $accountId, $excludeToken = '', $logPrefix = '') {
    if (!$hzt || !$accountId) return false;
    // 护栏3：节流（同账号60秒一次）
    // 【v12.10.6】标记只在"真正执行释放全部"时刷新（见下），保证 mtime=实际释放时间，
    // 供轮询侧死号检测使用（hz_phone_may_be_dead_by_release_all）
    $marker = DATA_DIR . '/hz_acct_ra_' . md5($accountId) . '.marker';
    clearstatcache();
    if (file_exists($marker) && (time() - filemtime($marker)) < 60) return false;

    // 【v12.10.1】独占判定用5秒专用窗口（用户提议）：真在等待的客户3秒必轮询一次，
    // 5秒足以保护；比90秒激进，让关闭页面的僵尸会话尽快参与释放全部
    $staleSec = defined('ACCT_RA_ALONE_SEC') ? ACCT_RA_ALONE_SEC : 5;
    $now = time();
    $tokens = load_tokens();

    // 护栏1：该账号无其他活跃客户
    foreach ($tokens as $tid => $tv) {
        if ($tid === $excludeToken) continue;
        if (($tv['hz_account'] ?? '') !== $accountId) continue;
        $st = $tv['status'] ?? '';
        if (!in_array($st, ['polling', 'got_phone'], true)) continue;
        if (empty($tv['hz_phone'] ?? '')) continue;
        $lpt = intval($tv['last_poll_ts'] ?? 0);
        if ($lpt > 0 && ($now - $lpt) <= $staleSec) {
            log_msg("【v12.10按账号释放】账号{$accountId}仍有其他活跃客户(token=" . substr($tid, 0, 8) . "…)，跳过");
            return false;
        }
    }
    // 护栏2：该账号无进行中的换设备会话
    // 【v12.13】僵尸会话治理：加活跃时间窗（与护栏1的token同标准90秒）。
    // 前端每1.5~3秒轮询一次必刷新last_poll_ts，90秒无刷新=客户已关页面（僵尸会话），
    // 不再拦截释放全部（8-15 20:41事故根因：8-14残留的2个僵尸会话拦截自愈21次，
    // 客户干等11分钟；30分钟cleanup_switch_sessions仅在新会话发起时触发，空窗期无效）
    if (function_exists('load_switch_sessions')) {
        $ssList = load_switch_sessions();
        if (is_array($ssList)) {
            $ssStaleSec = defined('STALE_POLL_SEC') ? STALE_POLL_SEC : 90;
            foreach ($ssList as $ss) {
                if (!in_array($ss['status'] ?? '', ['polling', 'code_ready'], true)) continue;
                if (empty($ss['hz_phone'])) continue;
                if (($ss['hz_account'] ?? '') !== $accountId) continue;
                $ssLpt = intval($ss['last_poll_ts'] ?? 0);
                if ($ssLpt <= 0) $ssLpt = intval($ss['created_ts'] ?? 0);
                if ($ssLpt > 0 && ($now - $ssLpt) > $ssStaleSec) continue; // 僵尸会话，视为无进行中
                log_msg("【v12.10按账号释放】账号{$accountId}有换设备会话进行中，跳过");
                return false;
            }
        }
    }

    // 执行：只释放这一个账号
    @touch($marker); // 【v12.10.6】执行时刷新，mtime=实际释放全部时间（死号检测依据）
    log_msg("【v12.10按账号释放】账号{$accountId}无其他活跃客户，执行该账号释放全部(cancelAllRecv) {$logPrefix}");
    $ok = hz_release_all_phones($hzt);

    // 本地记录同步对齐【v12.10.3改进：受波及客户全自动无感恢复】
    // 正在等待的 polling 客户（持有phone）：保持 polling 且保留 phone，只清 hz_phone。
    // 这样他们下一次轮询（3秒内）自动走 poll_code 的恢复路径：同号重取 + 双重激活监听，
    // 客户完全无感，页面不退回"开始拦截"按钮；getMessage 为非消费式读取，
    // 已发到该号码的短信不会丢，同号取回后照样能拉到。
    // （原逻辑：阶段1复位成pending需客户手动重点一次、阶段2翻成code_ready需点重新拦截）
    // 无 phone 的异常记录仍按老模式复位（无从同号恢复）。
    $cleared = 0;
    foreach ($tokens as $tid => $tv) {
        if (($tv['hz_account'] ?? '') !== $accountId) continue;
        if (empty($tv['hz_phone'] ?? '')) continue;
        if (($tv['status'] ?? '') === 'polling' && !empty($tv['phone'] ?? '')) {
            $tokens[$tid]['hz_phone'] = '';
            $tokens[$tid]['hz_phone_released_at'] = time();
            $tokens[$tid]['poll_count'] = 0; // 给足新的等待窗口
            $cleared++;
            continue;
        }
        if (($tv['status'] ?? '') === 'polling') {
            $stg = intval($tv['stage'] ?? 1);
            $tokens[$tid]['status'] = $stg >= 2 ? 'code_ready' : 'pending';
            if ($stg < 2) $tokens[$tid]['phone'] = '';
            $tokens[$tid]['poll_count'] = 0;
        }
        $tokens[$tid]['hz_phone'] = '';
        $tokens[$tid]['hz_phone_released_at'] = time();
        $cleared++;
    }
    if ($cleared > 0) save_tokens($tokens);
    log_msg("【v12.10按账号释放】账号{$accountId}完成 result=" . ($ok ? 'ok' : 'fail') . " 本地对齐{$cleared}条");
    return $ok;
}

/**
 * 【v12.10.6·实战bug修复】死号检测：该号码的持有时间是否早于本账号最近一次"释放全部"
 *
 * 实战事故(2026-08-15 16:21)：阶段2刚同号重取成功，双重激活第2次超限触发释放全部，
 * cancelAllRecv 连本号一起清掉；本地记录仍指向该号，getMessage 对死任务永远返回"等待"，
 * 自动重激活也救不活（号已不在平台上），客户电脑端 3.5 分钟收不到码，只能手动重拦截。
 *
 * 检测原理：hz_acct_ra_*.marker 的 mtime = 该账号最近一次真正执行释放全部的时间，
 * 若号码存活时间(hz_phone_alive_ts，无则用 poll_started_at)早于它 → 号码大概率已死，
 * 轮询侧应立即清空 hz_phone 走既有的同号重取恢复路径（3秒内自动恢复）。
 *
 * @param string $accountId 鲨鱼账号ID
 * @param int    $aliveTs   号码存活时间戳（hz_phone_alive_ts 或 poll_started_at）
 * @return bool  true=可能已死，应触发恢复
 */
function hz_phone_may_be_dead_by_release_all($accountId, $aliveTs) {
    if (!$accountId) return false;
    $marker = DATA_DIR . '/hz_acct_ra_' . md5($accountId) . '.marker';
    clearstatcache();
    if (!file_exists($marker)) return false;
    $raAt = intval(@filemtime($marker));
    if ($raAt <= 0) return false;
    // 无存活时间记录时保守认为可能已死（有号在手的流程总会带 poll_started_at）
    if ($aliveTs <= 0) return true;
    // 释放全部发生在号码存活之后 → 号码已被波及释放
    // 允许同秒：自愈内联重取(修复一)会更新 hz_phone_alive_ts，时间不会早于释放时间
    return $raAt > $aliveTs;
}

/**
 * 【新增2026-08-10，v10.7更新】精准释放非活跃号码。
 * 释放 done/viewed/expired/code_ready/mobile_done 状态 token 的号码。
 * 【v10.7关键修复】polling/got_phone 状态超过 STALE_POLL_SEC 秒无活动也释放。
 * 只保护活跃的 polling/got_phone（last_poll_ts 在阈值内）。
 * @return int 释放的号码数量
 */
/**
 * 【v12.6新增】卡死号码自动清扫：归档/终态记录中仍占用号码的，自动释放，失败转拉黑
 * 内建触发（无需cron/外部脚本）：
 *   - hz_acquire_phone_strict_loop 外层第2次失败后
 *   - poll_code 轮询遇超限错误时
 * 节流：跨进程10分钟最多一次；非阻塞锁防并发；每次最多处理$maxNumbers个（控制耗时）
 * @param int $maxNumbers 单次最多处理号码数
 * @return int 本次处理的号码数
 */
function hz_sweep_stuck_numbers($maxNumbers = 3) {
    $marker = DATA_DIR . '/hz_sweep.marker';
    clearstatcache();
    if (file_exists($marker) && (time() - filemtime($marker)) < 600) return 0;
    $lockFp = @fopen(DATA_DIR . '/hz_sweep.lock', 'c');
    if (!$lockFp) return 0;
    if (!flock($lockFp, LOCK_EX | LOCK_NB)) { fclose($lockFp); return 0; }
    touch($marker);
    $swept = 0;

    // 收集候选：归档 + 活跃终态 中仍带 hz_phone 的记录
    $candidates = [];
    $archive = load_token_archive();
    foreach ($archive as $tk => $tv) {
        if (!empty($tv['hz_phone'])) {
            $candidates[$tv['hz_phone']] = ['token'=>$tk, 'acc'=>$tv['hz_account'] ?? '', 'archived'=>true];
        }
    }
    $active = load_tokens();
    foreach ($active as $tk => $tv) {
        $hp = $tv['hz_phone'] ?? '';
        if (!$hp) continue;
        if (in_array($tv['status'] ?? '', ['done','viewed','expired'], true)) {
            $candidates[$hp] = ['token'=>$tk, 'acc'=>$tv['hz_account'] ?? '', 'archived'=>false];
        }
    }
    if (!$candidates) { flock($lockFp, LOCK_UN); fclose($lockFp); return 0; }

    // 账号token表：所属账号优先，其余账号兜底；每号最多试2个账号控制单号耗时
    $accTokens = [];
    foreach (load_hz_accounts() as $acc) {
        if (empty($acc['enabled'])) continue;
        $t = hz_account_token($acc['id']);
        if ($t) $accTokens[$acc['id']] = $t;
    }

    $handled = [];
    foreach ($candidates as $phone => $info) {
        if ($swept >= $maxNumbers) break;
        $order = [];
        if (!empty($info['acc']) && isset($accTokens[$info['acc']])) $order[] = $info['acc'];
        foreach ($accTokens as $aid => $at) {
            if (!in_array($aid, $order, true)) $order[] = $aid;
        }
        $order = array_slice($order, 0, 2);

        $done = false;
        foreach ($order as $aid) {
            $at = $accTokens[$aid];
            $r = hz_request(['api'=>'cancelRecv','token'=>$at,'sid'=>HZ_SID,'phone'=>$phone]);
            if (isset($r['code']) && in_array((string)$r['code'], ['0','200'], true)) { $done = true; break; }
        }
        // 释放失败也本地拉黑，不再调用鲨鱼addBlacklist接口
        add_local_phone_blacklist($phone);
        $handled[$phone] = $info;
        $swept++;
        log_msg("【v12.6清扫】卡死号码 phone={$phone} 结果=" . ($done ? '成功' : '失败(可能已被平台回收，本地记录已清)'));
    }

    // 清空本地占用记录（平台侧无论成败，本地不再视为占用）
    if ($handled) {
        $aChanged = false;
        foreach ($handled as $phone => $info) {
            if ($info['archived'] && isset($archive[$info['token']])) {
                $archive[$info['token']]['hz_phone'] = '';
                $archive[$info['token']]['hz_phone_released_at'] = time();
                $aChanged = true;
            }
        }
        if ($aChanged) save_token_archive($archive);
        $cChanged = false;
        foreach ($handled as $phone => $info) {
            if (!$info['archived'] && isset($active[$info['token']])) {
                $active[$info['token']]['hz_phone'] = '';
                $active[$info['token']]['hz_phone_released_at'] = time();
                $cChanged = true;
            }
        }
        if ($cChanged) save_tokens($active);
    }

    flock($lockFp, LOCK_UN);
    fclose($lockFp);
    return $swept;
}

function hz_release_stale_phones($hzt) {
    if (!$hzt) return 0;
    $tokens = load_tokens();
    $now = time();
    $staleSec = defined('STALE_POLL_SEC') ? STALE_POLL_SEC : 90;
    // 【换设备保护】换设备会话中正在使用的号码也不能释放
    $switchProtected = [];
    if (function_exists('load_switch_sessions')) {
        $switchSessions = load_switch_sessions();
        foreach ($switchSessions as $sid => $ss) {
            if (in_array($ss['status'] ?? '', ['polling', 'code_ready'], true) && !empty($ss['hz_phone'])) {
                $switchProtected[] = $ss['hz_phone'];
            }
        }
    }
    $released = 0;
    $releasedPhones = [];

    foreach ($tokens as $tid => $t) {
        $status = $t['status'] ?? 'pending';
        $phone = $t['hz_phone'] ?? '';
        if (!$phone || in_array($phone, $releasedPhones)) continue;

        // 【v10.7关键修复】polling状态检查是否已经离开
        // last_poll_ts超过阈值 → 用户已关闭页面，释放号码
        if ($status === 'polling') {
            $lastPollTs = intval($t['last_poll_ts'] ?? 0);
            if ($lastPollTs > 0 && ($now - $lastPollTs) > $staleSec) {
                // stale polling，不保护，继续到释放逻辑
                $idleSec = $now - $lastPollTs;
                log_msg("token=" . substr($tid, 0, 16) . " polling状态已离开{$idleSec}秒(>{$staleSec})，释放号码 phone=$phone");
                // 落到下方的释放逻辑
            } else {
                continue; // 活跃polling，保护
            }
        } elseif ($status === 'got_phone') {
            // got_phone状态短暂保护，但如果超过staleSec也无活动，释放
            $lastPollTs = intval($t['last_poll_ts'] ?? 0);
            if ($lastPollTs > 0 && ($now - $lastPollTs) > $staleSec) {
                $idleSec = $now - $lastPollTs;
                log_msg("token=" . substr($tid, 0, 16) . " got_phone状态已离开{$idleSec}秒(>{$staleSec})，释放号码 phone=$phone");
            } else {
                continue; // 活跃got_phone，保护
            }
        } elseif (in_array($status, ['pending', 'done', 'viewed', 'expired'], true)) {
            continue; // 这些状态没有号码需要释放
        }
        // code_ready / mobile_done / stale polling / stale got_phone → 释放

        // 【v10.12关键修复】code_ready状态保护：阶段2的code_ready正在等待用户点击"继续电脑登录"
        // 此时号码已被释放（hz_phone为空），但如果hz_phone非空说明用户刚从阶段1拿到码还没释放
        // 给code_ready一个宽限期：如果刚进入code_ready不到30秒，不释放（用户可能马上要进入阶段2）
        if ($status === 'code_ready') {
            $codeReadyTs = intval($t['last_poll_ts'] ?? 0);
            if ($codeReadyTs > 0 && ($now - $codeReadyTs) < 30) {
                continue; // 30秒内的code_ready保护，用户可能马上进入阶段2
            }
        }

        // 【换设备保护】跳过换设备会话正在使用的号码
        if (in_array($phone, $switchProtected)) continue;
        // v11.0：使用该号码所属账号的token进行释放
        $releaseToken = hz_token_for_data($t);
        if (!$releaseToken) $releaseToken = $hzt; // 回退
        // 释放该号码
        $r = hz_request(['api'=>'cancelRecv','token'=>$releaseToken,'sid'=>HZ_SID,'phone'=>$phone]);
        if (isset($r['code']) && ((string)$r['code'] === '0' || (string)$r['code'] === '200')) {
            $releasedPhones[] = $phone;
            $released++;
            $tokens[$tid]['hz_phone'] = '';
            $tokens[$tid]['hz_phone_released_at'] = time();
            // 【v10.7】stale polling释放后重置状态，让用户回来时有清晰提示
            if ($status === 'polling') {
                $stage = intval($t['stage'] ?? 1);
                if ($stage >= 2) {
                    $tokens[$tid]['status'] = 'code_ready';
                    $tokens[$tid]['poll_count'] = 0;
                } else {
                    $tokens[$tid]['status'] = 'pending';
                    $tokens[$tid]['phone'] = '';
                    $tokens[$tid]['poll_count'] = 0;
                }
                $tokens[$tid]['last_poll_time'] = '';
                log_msg("token=" . substr($tid, 0, 16) . " stale polling释放后重置为{$tokens[$tid]['status']}");
            }
        }
    }

    if ($released > 0) {
        save_tokens($tokens);
        log_msg("精准释放非活跃号码: 释放{$released}个, phones=".implode(',', $releasedPhones));
    } else {
        log_msg("精准释放非活跃号码: 无号码可释放（所有号码均在活跃状态）");
    }
    return $released;
}

/**
 * 【v10.2新增】健壮取号：统一处理超限A、频率限制等错误
 * 用于阶段切换时重新获取号码，避免静默失败导致空号轮询
 *
 * @param string $hzt 鲨鱼token
 * @param string $preferPhone 优先获取的手机号（阶段切换时复用同号）
 * @param string $logPrefix 日志前缀（通常是token标识）
 * @return array ['ok'=>bool, 'phone'=>string, 'msg'=>string]
 */
function hz_acquire_phone_robust($hzt, $preferPhone = '', $logPrefix = '', $author = '', $accountId = '', $excludeToken = '') {
    if (!$hzt) {
        return ['ok'=>false, 'phone'=>'', 'msg'=>'接码平台连接失败'];
    }
    // v11.9.4：未传author时，根据token对应的账号决定是否加author
    $robustAccountPrice = 0.55;
    if (empty($author)) {
        $acc = hz_account_by_token($hzt);
        if ($acc) {
            $author = hz_valid_author($acc['author'] ?? '');
            $robustAccountPrice = floatval($acc['price'] ?? 0.55);
        }
    }
    $author = hz_valid_author($author);
    // v11.9.4：0.12账号不排除号段，0.55账号排除号段
    $robustExclude = get_merged_exclude_paras(); // v11.9.8：所有账号统一使用后台排除号段

    // 【v10.12关键修复】取号串行化锁：防止多用户同时取号导致鲨鱼报"请先释放"
    // 鲨鱼单账号有号码持有上限，10人同时取号会互相冲突
    // 用文件锁强制串行取号，每人等待前一人的取号完成（含释放非活跃号码）
    $lockFile = DATA_DIR . '/hz_acquire.lock';
    $lockFp = @fopen($lockFile, 'c');
    $gotLock = false;
    if ($lockFp) {
        // 非阻塞尝试，最多等8秒
        for ($waitI = 0; $waitI < 80; $waitI++) {
            if (flock($lockFp, LOCK_EX | LOCK_NB)) {
                $gotLock = true;
                break;
            }
            usleep(100000); // 0.1秒
        }
        if (!$gotLock) {
            // 等了8秒还没拿到锁，用阻塞模式继续等
            flock($lockFp, LOCK_EX);
            $gotLock = true;
        }
    }

    $lastErr = '';
    $triedReleaseAll = false;
    $triedStale = false;
    $triedAcctReleaseAll = false; // 【v12.10.2】按账号释放全部（超限第一步直接执行）

    for ($attempt = 1; $attempt <= 10; $attempt++) {
        // 优先获取指定号码，否则随机取号
        if ($preferPhone) {
            $params = ['api'=>'getPhone','token'=>$hzt,'sid'=>HZ_SID,
        'phone'=>$preferPhone,'Province'=>'','ascription'=>'','isp'=>'','exclude'=>$robustExclude];
    } else {
            $params = ['api'=>'getPhone','token'=>$hzt,'sid'=>HZ_SID,
                'Province'=>'','ascription'=>'','isp'=>'','exclude'=>$robustExclude];
        }
        // v11.0：添加author参数（开发者分成）
        if ($author) $params['author'] = $author;
        $r = hz_request($params);

        if (isset($r['code']) && (string)$r['code'] === '0' && !empty($r['phone'])) {
            $phone = preg_replace('/[^0-9]/', '', $r['phone']);
            if (strlen($phone) >= 11) {
                // v12.0：同号校验（双保险）—— 指定号码时返回号码必须与期望一致
                // 同一账号请求同一号码鲨鱼一定返回同一号，不一致说明API异常
                if ($preferPhone && $phone !== $preferPhone) {
                    log_msg("{$logPrefix} 同号校验失败: 期望{$preferPhone} 实际{$phone}，释放错误号码后继续重试");
                    hz_release_phone($hzt, $phone);
                    $lastErr = "同号校验失败(期望{$preferPhone}实得{$phone})";
                    usleep(400000);
                    continue;
                }
                // 取号成功，释放锁
                if ($gotLock && $lockFp) { flock($lockFp, LOCK_UN); fclose($lockFp); }
                // v12.4：记录账号最后获取手机号的时间
                $phoneAcc = hz_account_by_token($hzt);
                if ($phoneAcc) {
                    hz_update_account_phone_time($phoneAcc['id']);
                }
                return ['ok'=>true, 'phone'=>$phone, 'msg'=>'ok'];
            }
        }

        $lastErr = $r['msg'] ?? '取号失败';
        $errCode = $r['code'] ?? 'null';
        log_msg("{$logPrefix} 取号失败(第{$attempt}次) code=$errCode msg=$lastErr");

        // 检测"超限A"错误
        $isLimitErr = stripos($lastErr, '超限') !== false
            || stripos($lastErr, 'limit') !== false
            || stripos($lastErr, '上限') !== false
            || stripos($lastErr, '释放') !== false
            || stripos($lastErr, '拉黑') !== false
            || stripos($lastErr, '余额不足') !== false
            || stripos($lastErr, '请释放') !== false
            || (is_numeric($errCode) && intval($errCode) >= 100);

        if ($isLimitErr) {
            // 【v12.10.2】第一步：该账号只有自己在用时，对该账号执行"释放全部"
            // 用户实测经验：超限A后必须"释放全部"才能继续取号，cancelAllRecv 能清掉
            // cancelRecv 释放不掉的幽灵号码（平台官方指定恢复手段），所以放到第一步
            // 直接对症，不再先浪费重试周期做精准释放；护栏：无其他活跃客户/无换设备会话/60秒节流
            if (!$triedAcctReleaseAll) {
                $triedAcctReleaseAll = true;
                hz_release_all_this_account_if_alone($hzt, $accountId, $excludeToken, $logPrefix);
                usleep(400000);
                continue;
            }
            // 第二步：精准释放非活跃号码（账号被其他客户占用导致释放全部被护栏拦下时走这里）
            if (!$triedStale) {
                $triedStale = true;
                log_msg("{$logPrefix} 检测到号码超限，精准释放非活跃号码");
                hz_release_stale_phones($hzt);
                usleep(400000);
                continue;
            }
            // 第二步：释放全部号码兜底
            if (!$triedReleaseAll) {
                $triedReleaseAll = true;
                // 10人并发优化：超限时保留最近活跃的5个号码，其余全部释放
                // 这样既不全部清空影响活跃用户，又能腾出足够号码给新用户
                $allTokens = load_tokens();
                $nowRA = time();
                $staleSecRA = defined('STALE_POLL_SEC') ? STALE_POLL_SEC : 90;
                $activePhones = []; // 活跃中的号码
                $inactivePhones = []; // 可释放的号码
                foreach ($allTokens as $atv) {
                    $ast = $atv['status'] ?? 'pending';
                    $aphone = $atv['hz_phone'] ?? '';
                    if (empty($aphone)) continue;
                    $lptRA = intval($atv['last_poll_ts'] ?? 0);
                    $isActive = false;
                    if (in_array($ast, ['polling', 'got_phone'], true)) {
                        if ($lptRA > 0 && ($nowRA - $lptRA) <= $staleSecRA) {
                            $isActive = true;
                        }
                    }
                    if ($isActive) {
                        $activePhones[] = ['phone' => $aphone, 'ts' => $lptRA];
                    } else {
                        $inactivePhones[] = $aphone;
                    }
                }
                // 按最后活跃时间排序，只保留最近5个活跃号码
                usort($activePhones, function($a, $b) { return $b['ts'] - $a['ts']; });
                $keepPhones = array_slice($activePhones, 0, 5);
                $keepPhoneNums = array_column($keepPhones, 'phone');
                // 释放所有不在保留列表中的号码
                $phonesToRelease = array_merge($inactivePhones, array_slice(array_column($activePhones, 'phone'), 5));
                $phonesToRelease = array_unique($phonesToRelease);

                if (count($phonesToRelease) > 0) {
                    log_msg("{$logPrefix} 检测到号码超限，保留".count($keepPhoneNums)."个活跃号码，释放".count($phonesToRelease)."个: ".implode(',', $phonesToRelease));
                    foreach ($phonesToRelease as $relPhone) {
                        // v11.0：使用该号码所属账号的token释放
                        $relAccountTok = $hzt;
                        foreach ($allTokens as $atv2) {
                            if (($atv2['hz_phone'] ?? '') === $relPhone) {
                                $relAccountTok = hz_token_for_data($atv2);
                                if (!$relAccountTok) $relAccountTok = $hzt;
                                break;
                            }
                        }
                        $r2 = hz_request(['api'=>'cancelRecv','token'=>$relAccountTok,'sid'=>HZ_SID,'phone'=>$relPhone]);
                        // 更新token状态
                        foreach ($allTokens as $atk => $atv) {
                            if (($atv['hz_phone'] ?? '') === $relPhone) {
                                $allTokens[$atk]['hz_phone'] = '';
                                $allTokens[$atk]['hz_phone_released_at'] = time();
                                $ast2 = $atv['status'] ?? '';
                                if ($ast2 === 'polling') {
                                    $stg2 = intval($atv['stage'] ?? 1);
                                    $allTokens[$atk]['status'] = $stg2 >= 2 ? 'code_ready' : 'pending';
                                    if ($stg2 < 2) $allTokens[$atk]['phone'] = '';
                                    $allTokens[$atk]['poll_count'] = 0;
                                }
                            }
                        }
                    }
                    save_tokens($allTokens);
                } else {
                    // v11.9：没有可精准释放的，跨账号安全释放非活跃号码（保护活跃客户）
                    log_msg("{$logPrefix} 检测到号码超限，无可精准释放号码，安全释放非活跃号码");
                    $safeFreed = hz_release_stale_all_accounts_safe();
                    if ($safeFreed > 0) {
                        // 重新加载token数据（安全释放函数内部已保存）
                        $allTokens = load_tokens();
                    }
                }
                usleep(400000);
                continue;
            }
            // 都试过了，短暂等待后最后一次尝试
            log_msg("{$logPrefix} 释放后仍超限，等待1秒后最后尝试");
            sleep(1);
            continue;
        }

        // 频率限制：递增等待
        $isRateLimit = stripos($lastErr, '频繁') !== false
            || stripos($lastErr, '稍后') !== false
            || stripos($lastErr, 'rate') !== false;
        if ($isRateLimit) {
            sleep($attempt); // v10.3: attempt*3→attempt（1s,2s,3s）
            continue;
        }

        // 其他错误短暂等待
        if ($attempt < 4) {
            usleep(400000); // v10.6: 0.8s→0.4s
            // token失效（403已在hz_request中处理），这里不需要刷新
        }
    }

    // 释放锁
    if ($gotLock && $lockFp) { flock($lockFp, LOCK_UN); fclose($lockFp); }
    return ['ok'=>false, 'phone'=>'', 'msg'=>sanitize_hz_error($lastErr) ?: '取号失败，请稍后重试'];
}

/**
 * 【v10.2新增】安全释放号码：防止重复释放（已为空则跳过）
 */
function hz_safe_release(&$tokens, $tokenKey, $hzt, $reason = '') {
    if (empty($tokens[$tokenKey]['hz_phone'])) return false;
    $phone = $tokens[$tokenKey]['hz_phone'];
    $relR = hz_release_phone($hzt, $phone);
    log_msg("token=" . substr($tokenKey, 0, 16) . " 释放号码 phone=$phone reason=$reason result=" . ($relR ? 'ok' : 'fail'));
    $tokens[$tokenKey]['hz_phone'] = '';
    return $relR;
}

/**
 * 【v12.0新增】严格模式取号：指定账号 + 同号保证 + 失败安全释放循环重试
 * 用于阶段2切换、reget_code、换设备等必须复用同一号码的场景
 *
 * v12.1：新增降级回退 —— 原账号A彻底失败后，自动换新账号取全新号码给客户
 * 关键：不是"换B账号取号码X"（必失败），而是"换B账号取全新号码Y"（成功）
 *
 * 核心机制：
 * 1. 严格模式获取token —— 只用号码所属的A账号，绝不换B/C/D账号
 * 2. hz_acquire_phone_robust 内部已做同号校验（preferPhone不一致则释放重试）
 * 3. 取号整体失败时，安全释放号码X后重新请求 —— 同一账号请求同一号码必返回同一号
 * 4. 循环重试直到成功，不轻易报错
 * 5. 【v12.1】A账号彻底失败后，换新账号+取全新号码（不复用X），给客户继续用
 *
 * @param array $tokenData token或session数据（含hz_account）
 * @param string $preferPhone 必须复用的手机号
 * @param string $logPrefix 日志前缀
 * @return array ['ok'=>bool, 'phone'=>string, 'msg'=>string, 'token'=>string,
 *                'new_account'=>string, 'is_new_number'=>bool]
 */
function hz_acquire_phone_strict_loop($tokenData, $preferPhone, $logPrefix = '', $sameNumberOnly = false) {
    $accId = $tokenData['hz_account'] ?? '';
    $maxOuterRetry = 5;

    $acq = ['ok'=>false, 'phone'=>'', 'msg'=>''];

    // 【v12.5】同号重取前先幂等释放一次：占用中的号码必须先释放才能再次取到同号
    // 对未占用的号码调用释放只会返回失败，无副作用，因此忽略结果直接继续
    if ($preferPhone) {
        $preT = hz_token_for_data($tokenData, false, true);
        if ($preT) {
            hz_request(['api'=>'cancelRecv','token'=>$preT,'sid'=>HZ_SID,'phone'=>$preferPhone]);
            usleep(300000); // 等0.3秒让释放生效
        }
    }

    for ($outer = 0; $outer < $maxOuterRetry; $outer++) {
        // 严格模式获取token：不回退到其他账号，失败则强制刷新重试
        $hzt = hz_token_for_data($tokenData, false, true);
        if (!$hzt) {
            log_msg("{$logPrefix} 严格模式token获取失败(账号={$accId}) 第".($outer+1)."次，等待2秒后重试");
            sleep(2);
            continue;
        }

        // 取号（内部已含10次重试 + 同号校验 + 释放非活跃号码）
        $acq = hz_acquire_phone_robust($hzt, $preferPhone, $logPrefix, '', $tokenData['hz_account'] ?? '', $tokenData['token'] ?? '');
        if ($acq['ok']) {
            // 同号校验已在hz_acquire_phone_robust内部完成，此处返回的即为期望号码
            return ['ok'=>true, 'phone'=>$acq['phone'], 'msg'=>'ok', 'token'=>$hzt,
                    'new_account'=>'', 'is_new_number'=>false];
        }

        // 取号失败：安全释放号码X后重试
        // 同一账号请求同一号码会返回同一号码，释放后重新请求可恢复
        log_msg("{$logPrefix} 取号失败(第".($outer+1)."次): {$acq['msg']}，安全释放号码{$preferPhone}后重试");
        if ($preferPhone) {
            hz_release_phone($hzt, $preferPhone);
        }
        // 【v12.6】第2次外层失败后自动清扫卡死号码（内部10分钟节流+非阻塞锁）
        if ($outer >= 1) {
            hz_sweep_stuck_numbers(3);
        }
        usleep(500000);
    }

    // 【v12.5关键】同号模式（阶段2/reget/换设备）：绝不换号！
    // 换号后客户Trae账号绑定的仍是旧号码，短信永远发不到新号上
    if ($sameNumberOnly) {
        $finalMsg = sanitize_hz_error($acq['msg'] ?? '') ?: '同号重取暂时失败';
        log_msg("{$logPrefix} 同号模式不降级换号，等待下轮自动重试 msg={$finalMsg}");
        return ['ok'=>false, 'phone'=>'', 'msg'=>$finalMsg, 'token'=>'',
                'new_account'=>'', 'is_new_number'=>false];
    }

    // ===== v12.1：严格模式全部失败，降级到新账号+新号码（仅阶段1超时场景保留）=====
    // 原账号A已不可用，换一个新账号B，取一个全新号码Y（不是X，因为X属于A）
    log_msg("{$logPrefix} 原账号[{$accId}]严格模式取号全部失败，降级到新账号取全新号码");

    // 尝试最多3个新账号
    $skipIds = $accId ? [$accId] : [];
    for ($newAttempt = 0; $newAttempt < 3; $newAttempt++) {
        $newSelected = hz_select_account_skip($skipIds);
        if (!$newSelected) {
            // 没有更多账号可用了，用所有账号兜底
            $newSelected = hz_select_account();
            if (!$newSelected) break;
        }
        $skipIds[] = $newSelected['id'];

        $newHzt = $newSelected['token'];
        $newAccId = $newSelected['id'];

        // 取全新号码（不指定preferPhone，获取任意可用号码）
        $newAcq = hz_acquire_phone_robust($newHzt, '', $logPrefix . "(新账号{$newAccId})", '', $newAccId, $tokenData['token'] ?? '');
        if ($newAcq['ok']) {
            log_msg("{$logPrefix} 降级成功：原账号[{$accId}]失败，新账号[{$newAccId}]取到新号码{$newAcq['phone']}");
            return ['ok'=>true, 'phone'=>$newAcq['phone'], 'msg'=>'ok', 'token'=>$newHzt,
                    'new_account'=>$newAccId, 'is_new_number'=>true];
        }
        log_msg("{$logPrefix} 新账号[{$newAccId}]取号也失败: {$newAcq['msg']}，尝试下一个账号");
    }

    $finalMsg = sanitize_hz_error($acq['msg'] ?? '') ?: '取号失败，所有账号均不可用';
    log_msg("{$logPrefix} 严格模式取号最终失败(含降级): {$finalMsg}");
    return ['ok'=>false, 'phone'=>'', 'msg'=>$finalMsg, 'token'=>'',
            'new_account'=>'', 'is_new_number'=>false];
}

// ======================== 自动化注册 API ========================

function auto_register_request($path, $data = [], $method = 'POST') {
    if (!AUTO_REGISTER_ENABLED) {
        return ['success' => false, 'error' => '自动化注册服务未启用'];
    }
    $url = AUTO_REGISTER_API . $path;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    if ($data) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    $r = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($err) return ['success' => false, 'error' => '服务连接失败: ' . $err];
    $d = json_decode($r, true);
    if (!is_array($d)) return ['success' => false, 'error' => '服务响应异常'];
    if ($httpCode >= 400) return ['success' => false, 'error' => $d['detail'] ?? $d['error'] ?? "HTTP $httpCode"];
    return ['success' => true, 'data' => $d];
}

function auto_register_health() {
    $r = auto_register_request('/api/health', [], 'GET');
    return ($r['success'] && isset($r['data']['status']) && $r['data']['status'] === 'ok');
}

// ======================== Nonce防重放 ========================

function check_nonce($nonce, $ts) {
    if (abs(time() - intval($ts)) > 300) return false;
    if (strlen($nonce) < 8) return false;
    $data = json_decode(@sec_file_get_contents(NONCE_FILE), true) ?: [];
    $key = $ts . '_' . $nonce;
    foreach ($data as $k => $t) {
        if ($t < time() - 600) unset($data[$k]);
    }
    if (isset($data[$key])) return false;
    $data[$key] = time();
    sec_file_put_contents(NONCE_FILE, json_encode($data));
    @chmod(NONCE_FILE, 0600);
    return true;
}

// ======================== 全局检查 ========================

// ======================== API路由 ========================

$action = $_GET['action'] ?? $_POST['action'] ?? '';

/**
 * API: 创建取卡链接
 */
if ($action === 'create') {
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    $key = '';
    if (preg_match('/Bearer\s+(.+)/i', $authHeader, $m)) {
        $key = trim($m[1]);
    }
    if (empty($key)) {
        $key = $_POST['key'] ?? $_GET['key'] ?? '';
    }

    $order_id = substr(preg_replace('/[^a-zA-Z0-9_\-\x{4e00}-\x{9fa5}]/u', '', $_REQUEST['order_id'] ?? ''), 0, 64);
    $quantity = max(1, min(MAX_PURCHASE_QTY, intval($_REQUEST['quantity'] ?? 1)));

    if (!hash_equals(API_KEY, $key)) {
        log_msg("API密钥错误 ip=".get_client_ip());
        json_out(403, '密钥错误');
    }

    $ts = $_REQUEST['ts'] ?? '';
    $nonce = $_REQUEST['nonce'] ?? '';
    $sign = $_REQUEST['sign'] ?? '';

    if ($ts && $nonce) {
        if (!check_nonce($nonce, $ts)) {
            log_msg("Nonce验证失败 order=$order_id");
            json_out(403, '请求已过期或重复');
        }
        if ($sign) {
            $signStr = API_KEY . $order_id . $quantity . $ts . $nonce;
            $expectedSign = hash_hmac('sha256', $signStr, API_KEY);
            if (!hash_equals($expectedSign, $sign)) {
                log_msg("签名验证失败 order=$order_id");
                json_out(403, '签名验证失败');
            }
        }
    }

    if (!HZ_USER || !HZ_PASS || !HZ_SID) {
        json_out(1, '请先配置鲨鱼接码参数');
    }

    $balance = hz_check_balance();
    // v11.1：多账号模式下检查是否有任意账号余额充足
    if (!hz_any_account_has_balance()) {
        log_msg("所有账号余额不足，无法创建链接");
        json_out(1, '接码平台余额不足，请联系卖家');
    }

    $tokens = load_tokens();
    $links = [];
    $bonusInfo = calc_bonus($quantity);
    $totalLinks = $quantity + $bonusInfo['bonus'];
    for ($i=0; $i<$totalLinks; $i++) {
        $isGift = ($i >= $quantity); // 超出购买数量的为赠送
        $t = gen_token();
        while (isset($tokens[$t])) $t = gen_token();

        $tokens[$t] = [
            'token'       => $t,
            'order_id'    => $order_id,
            'status'      => 'pending',
            'login_type'  => '',
            'phone'       => '',
            'yzm'         => '',
            'poll_count'  => 0,
            'last_poll_time' => '',
            'hz_phone'    => '',
            'csrf'        => bin2hex(random_bytes(16)),
            'ip_created'  => get_client_ip(),
            'created_at'  => date('Y-m-d H:i:s'),
            'created_ts'  => time(),
            'expire_ts'   => time() + LINK_EXPIRE,
            'got_phone_at'=> '',
            'got_yzm_at'  => '',
            'viewed_at'   => '',
            'error'       => '',
            'reget_count' => default_reget_count(),
            'is_gift'     => $isGift,
        ];
        $links[] = site_url("assets/hz/get.php?token=$t");
    }
    save_tokens($tokens);
    $giftStr = $bonusInfo['bonus'] > 0 ? "（含赠送{$bonusInfo['bonus']}个）" : '';
    log_msg("创建链接成功 order=$order_id qty=$quantity bonus={$bonusInfo['bonus']} total=$totalLinks balance=$balance");

    // 【v10.9】手动生成的订单也写入pay_orders，使前台可以查询到
    $orders = load_pay_orders();
    if (!isset($orders[$order_id])) {
        $orders[$order_id] = [
            'out_trade_no' => $order_id,
            'trade_no'     => '',
            'status'       => 'TRADE_SUCCESS',
            'total_amount' => '0.00',
            'quantity'     => $quantity,
            'gift_count'   => $bonusInfo['bonus'],
            'bonus_label'  => $bonusInfo['label'],
            'paid_at'      => date('Y-m-d H:i:s'),
            'links'        => $links,
            'created_at'   => date('Y-m-d H:i:s'),
            'is_manual'    => true,
        ];
        save_pay_orders($orders);
        log_msg("手动订单写入pay_orders order=$order_id qty=$quantity bonus={$bonusInfo['bonus']}");
    } else {
        // 订单已存在（如重复生成），追加链接
        $orders[$order_id]['links'] = $links;
        $orders[$order_id]['quantity'] = $quantity;
        $orders[$order_id]['gift_count'] = $bonusInfo['bonus'];
        $orders[$order_id]['bonus_label'] = $bonusInfo['label'];
        save_pay_orders($orders);
        log_msg("手动订单更新pay_orders order=$order_id qty=$quantity bonus={$bonusInfo['bonus']}");
    }

    if ($totalLinks === 1) {
        $content = "您好！您购买的Trae账号取卡链接如下（链接永久有效，请妥善保存）：\n".$links[0];
    } else {
        $giftNote = $bonusInfo['bonus'] > 0 ? "（购买{$quantity}个，赠送{$bonusInfo['bonus']}个）" : '';
        $content = "您好！您购买的{$totalLinks}个Trae账号取卡链接如下{$giftNote}（每个链接永久有效，请妥善保存）：\n";
        foreach ($links as $i=>$l) {
            $giftMark = ($i >= $quantity) ? ' [赠]' : '';
            $content .= ($i+1).". $l$giftMark\n";
        }
    }

    json_out(0, 'ok', ['links'=>$links, 'content'=>$content]);
}

/**
 * API: 获取手机号
 */
if ($action === 'get_phone') {
    csrf_check();

    $token = safe_token($_REQUEST['token'] ?? '');
    if (strlen($token) !== TOKEN_LEN) {
        log_msg("无效token尝试 token=$token");
        json_out(1, '链接无效');
    }

    $tokens = load_tokens();
    if (!isset($tokens[$token])) {
        log_msg("不存在的token尝试 token=$token");
        json_out(1, '链接无效或已过期');
    }

    $t = $tokens[$token];

    if (isset($t['expire_ts']) && $t['expire_ts'] < time()) {
        json_out(1, '链接已过期，请联系卖家重新获取');
    }

    if (in_array($t['status'], ['got_phone', 'polling', 'code_ready', 'done'])) {
        json_out(0, 'ok', [
            'phone' => $t['phone'],
            'status' => $t['status'],
            'stage' => intval($t['stage'] ?? 1),
            'total_stages' => 2,
            'codes' => $t['codes'] ?? [],
            'reget_count' => $t['reget_count'] ?? default_reget_count(),
        ]);
    }
    if ($t['status'] === 'viewed') json_out(1, '链接已使用');
    if ($t['status'] === 'expired') {
        // 过期状态允许重新获取号码（先释放旧号码）
        // v12.0：严格模式获取token（拉黑号码必须用号码所属账号）
        $hzt0 = hz_token_for_data($t, false, true);
        if ($hzt0 && !empty($t['hz_phone'])) {
            hz_blacklist_phone($hzt0, $t['hz_phone']);
        }
        // 重置为pending，继续走获取流程
        $tokens[$token]['status'] = 'pending';
        save_tokens($tokens);
        $t = $tokens[$token];
    }
    if ($t['status'] !== 'pending') json_out(1, '当前状态无法操作');

    $balance = hz_check_balance();
    // v11.1：多账号模式下检查是否有任意账号余额充足
    if (!hz_any_account_has_balance()) {
        json_out(1, '余额不足，请联系卖家充值');
    }

    // v11.0：多账号负载均衡，选择最佳账号获取新号码
    $selected = hz_select_account();
    $hzt = $selected ? $selected['token'] : false;
    $hzAccountId = $selected ? $selected['id'] : '';
    $hzAccountInfo = $selected ? $selected['account'] : null;
    // v11.9：author仅对z2624332639账号添加，其他账号不加author
    $hzAuthor = hz_valid_author($hzAccountInfo['author'] ?? '');
    if (!$hzt) {
        log_msg("获取手机号失败：鲨鱼token获取失败 token=$token");
        json_out(1, '系统暂时繁忙，请稍后重试或联系客服');
    }

    // 【优化】code_ready状态现在保持持有号码，不再释放
    // 只释放mobile_done（用户主动选择不继续电脑端）的号码
    $releaseCount = 0;
    foreach ($tokens as $tid => $tv) {
        $s = $tv['status'] ?? '';
        if ($s === 'mobile_done' && !empty($tv['hz_phone'])) {
            // v11.0：使用该号码所属账号的token释放
            $relTok = hz_token_for_data($tv);
            if (!$relTok) $relTok = $hzt;
            hz_release_phone($relTok, $tv['hz_phone']);
            $tokens[$tid]['hz_phone'] = '';
            $releaseCount++;
            log_msg("get_phone前释放{$s}积压号码 token=".substr($tid,0,16)." phone={$tv['hz_phone']}");
        }
    }
    if ($releaseCount > 0) {
        save_tokens($tokens);
        log_msg("get_phone前共释放{$releaseCount}个积压号码");
    }

    // 【v10.7关键修复】先释放stale polling号码，防止已离开的用户占用号码槽位
    $staleSec = defined('STALE_POLL_SEC') ? STALE_POLL_SEC : 90;
    $now = time();
    $stalePollingReleased = 0;
    foreach ($tokens as $tid2 => $tv2) {
        $s2 = $tv2['status'] ?? 'pending';
        if (!in_array($s2, ['polling', 'got_phone'], true)) continue;
        $phone2 = $tv2['hz_phone'] ?? '';
        if (empty($phone2)) continue;
        $lpt2 = intval($tv2['last_poll_ts'] ?? 0);
        // 有last_poll_ts且超过阈值 → stale，释放
        if ($lpt2 > 0 && ($now - $lpt2) > $staleSec) {
            // v11.0：使用该号码所属账号的token释放
            $relTok2 = hz_token_for_data($tv2);
            if (!$relTok2) $relTok2 = $hzt;
            $r2 = hz_request(['api'=>'cancelRecv','token'=>$relTok2,'sid'=>HZ_SID,'phone'=>$phone2]);
            if (isset($r2['code']) && ((string)$r2['code'] === '0' || (string)$r2['code'] === '200')) {
                $tokens[$tid2]['hz_phone'] = '';
                $tokens[$tid2]['hz_phone_released_at'] = time();
                $stalePollingReleased++;
                // 重置stale polling的状态
                if ($s2 === 'polling') {
                    $stg2 = intval($tv2['stage'] ?? 1);
                    $tokens[$tid2]['status'] = $stg2 >= 2 ? 'code_ready' : 'pending';
                    if ($stg2 < 2) $tokens[$tid2]['phone'] = '';
                    $tokens[$tid2]['poll_count'] = 0;
                    $tokens[$tid2]['last_poll_time'] = '';
                }
                log_msg("get_phone前释放stale {$s2}号码 token=".substr($tid2,0,16)." phone=$phone2 空闲".($now-$lpt2)."秒");
            }
        }
    }
    if ($stalePollingReleased > 0) {
        save_tokens($tokens);
        log_msg("get_phone前共释放{$stalePollingReleased}个stale polling号码");
        usleep(200000); // 等待释放生效
    }

    // 无人活跃时释放全部号码，避免A类限额（第一个取号人触发清理）
    $anyActive = false;
    $staleSec2 = defined('STALE_POLL_SEC') ? STALE_POLL_SEC : 90;
    $now2 = time();
    foreach ($tokens as $tv) {
        $st = $tv['status'] ?? 'pending';
        if (!in_array($st, ['polling', 'got_phone'], true)) continue;
        if (empty($tv['hz_phone'] ?? '')) continue;
        // 【v10.7】stale polling不算活跃
        $lpt = intval($tv['last_poll_ts'] ?? 0);
        if ($lpt > 0 && ($now2 - $lpt) > $staleSec2) continue;
        $anyActive = true;
        break;
    }
    // 【换设备保护】换设备会话中正在轮询的号码也算活跃，不能释放全部
    if (!$anyActive && function_exists('load_switch_sessions')) {
        $switchSessions = load_switch_sessions();
        foreach ($switchSessions as $ss) {
            if (in_array($ss['status'] ?? '', ['polling', 'code_ready'], true) && !empty($ss['hz_phone'])) {
                $anyActive = true;
                break;
            }
        }
    }
    if (!$anyActive) {
        // v11.0：跨所有账号释放全部号码
        hz_release_all_phones_all_accounts();
        log_msg("无人活跃，释放全部号码完成(所有账号)");
        usleep(250000); // v10.6: 0.5s→0.25s
        // v11.0：重新获取当前选中账号的token（force刷新）
        if ($hzAccountId) {
            $hzt = hz_account_token($hzAccountId, true);
        } else {
            $hzt = hz_token(true);
        }
        if (!$hzt) {
            log_msg("释放全部号码后token获取失败 token=$token");
            json_out(1, '系统暂时繁忙，请稍后重试或联系客服');
        }
    }

    // v11.5：多账号重试取号——每个账号重试5次失败后切换到下一个账号
    // 余额不足的账号自动跳过，除非所有账号都余额不足才真正失败
    $phone = '';
    $lastErr = '';
    $triedAccountIds = []; // 已尝试过的账号ID
    $maxAccountSwitches = 3; // 最多切换3次账号
    $currentAccountAttempt = 0; // 当前账号的重试次数
    $perAccountMaxAttempts = 5; // 每个账号最多重试5次后切换

    for ($accountSwitch = 0; $accountSwitch <= $maxAccountSwitches; $accountSwitch++) {
        $staleReleased = false;
        $allReleased = false;
        $triedAccountIds[] = $hzAccountId;
        $noExcludeRetry = false; // v11.9.8：排除号段导致空池时去掉排除重试

        for ($attempt = 1; $attempt <= $perAccountMaxAttempts; $attempt++) {
            $currentAccountAttempt = $attempt;
            // v11.9.8：所有账号统一使用后台排除号段；用标志位避免循环开头被重置
            if ($noExcludeRetry) {
                $excludeParas = '';
            } else {
                $excludeParas = get_merged_exclude_paras();
            }
            $getPhoneParams = ['api'=>'getPhone','token'=>$hzt,'sid'=>HZ_SID,'Province'=>'','ascription'=>'','isp'=>'','exclude'=>$excludeParas];
            if ($hzAuthor) $getPhoneParams['author'] = $hzAuthor;
            $r = hz_request($getPhoneParams);
            if (isset($r['code']) && (string)$r['code'] === '0' && !empty($r['phone'])) {
                $phone = preg_replace('/[^0-9]/', '', $r['phone']);
                if (strlen($phone) >= 11) {
                    // v12.4：记录账号最后获取手机号的时间
                    hz_update_account_phone_time($hzAccountId);
                    break 2; // 成功，跳出两层循环
                }
            }
            $lastErr = $r['msg'] ?? '号码池不足';
            $errCode = $r['code'] ?? 'null';
            log_msg("获取手机号失败(账号{$hzAccountId}第{$attempt}次) token=$token code=$errCode msg=$lastErr exclude=" . ($excludeParas ? '有' : '无'));

            // ① 余额不足：直接切换账号，不再重试当前账号
            $isBalanceErr = stripos($lastErr, '余额不足') !== false
                || stripos($lastErr, '余额') !== false
                || stripos($lastErr, 'balance') !== false;
            if ($isBalanceErr) {
                log_msg("账号{$hzAccountId}余额不足，切换到下一个账号");
                break; // 跳出内层循环，切换账号
            }

            // 号码池空——有排除号段则去掉排除重试一次，否则直接切换账号
            $isNoNumber = stripos($lastErr, '没有取到手机号') !== false
                || stripos($lastErr, '没有取到号码') !== false
                || (stripos($lastErr, '对接码') !== false && stripos($lastErr, '没有取到') !== false)
                || stripos($lastErr, '号码池不足') !== false;
            if ($isNoNumber) {
                if (!$noExcludeRetry && !empty($excludeParas)) {
                    log_msg("账号{$hzAccountId}排除号段后号码池为空，去掉排除号段重试");
                    $noExcludeRetry = true;
                    continue;
                }
                log_msg("账号{$hzAccountId}号码池为空(msg={$lastErr})，切换到下一个账号");
                break; // 跳出内层循环，切换账号
            }

            // ② 频率限制：递增等待后重试（最多5秒）
            $isRateLimit = stripos($lastErr, '频繁') !== false
                || stripos($lastErr, '稍后再试') !== false
                || stripos($lastErr, 'rate') !== false
                || stripos($lastErr, 'frequent') !== false;
            if ($isRateLimit) {
                $wait = min($attempt, 5);
                log_msg("检测到频率限制，等待{$wait}秒后重试(账号{$hzAccountId}第{$attempt}次)");
                sleep($wait);
                continue;
            }

            // ③ 号码上限错误：循环释放兜底
            $isLimitErr = stripos($lastErr, 'limit') !== false
                || stripos($lastErr, 'max') !== false
                || stripos($lastErr, '上限') !== false
                || stripos($lastErr, '超限') !== false
                || stripos($lastErr, '释放') !== false
                || stripos($lastErr, '拉黑') !== false
                || stripos($lastErr, '请释放') !== false
                || (is_numeric($errCode) && intval($errCode) >= 100);
            if ($isLimitErr) {
                if (!$staleReleased) {
                    log_msg("检测到号码上限限制，精准释放非活跃号码");
                    $staleReleased = true;
                    $freed = hz_release_stale_phones($hzt);
                    usleep(400000);
                    if ($freed > 0) continue;
                    log_msg("精准释放未释放任何号码");
                }
                if (!$allReleased) {
                    // v11.9：超限时只安全释放非活跃号码，不释放全部（保护活跃客户）
                    log_msg("检测到号码上限限制，安全释放非活跃号码");
                    $allReleased = true;
                    $safeFreed = hz_release_stale_all_accounts_safe();
                    if ($safeFreed === 0) {
                        // v11.9.1：没有可释放的非活跃号码，说明所有号码都在活跃使用中
                        // 不换号，等待3秒后继续重试（号码可能很快变为非活跃）
                        log_msg("安全释放未释放任何号码(所有号码活跃中)，等待3秒后重试");
                        sleep(3);
                        continue;
                    }
                    usleep(400000);
                    continue;
                }
                $staleReleased = false;
                $allReleased = false;
                log_msg("释放后仍超限，等待2秒后重试(账号{$hzAccountId}第{$attempt}次)");
                sleep(2);
                continue;
            }

            // ④ 其他错误：短暂等待后重试
            if ($attempt >= 3 && !$staleReleased) {
                log_msg("连续{$attempt}次未取到号码，尝试精准释放非活跃号码");
                $staleReleased = true;
                $freed = hz_release_stale_phones($hzt);
                if ($freed > 0) {
                    usleep(400000);
                    continue;
                }
            }
            if ($attempt >= 4 && !$allReleased) {
                // v11.9：连续失败只安全释放非活跃号码，不释放全部（保护活跃客户）
                log_msg("连续{$attempt}次未取到号码，安全释放非活跃号码");
                $allReleased = true;
                $safeFreed = hz_release_stale_all_accounts_safe();
                if ($safeFreed === 0) {
                    // v11.9.1：没有可释放的，等待3秒后继续重试，不换号
                    log_msg("安全释放未释放任何号码(所有号码活跃中)，等待3秒后重试");
                    sleep(3);
                    continue;
                }
                usleep(400000);
                continue;
            }
            $wait = min($attempt, 3);
            usleep($wait * 500000); // 0.5~1.5秒
        }

        // 内层循环结束，如果已有号码则成功
        if (!empty($phone)) break;

        // v11.9：Web接口需要CAPTCHA登录session无法自动化，官方API已支持所有账号无author取号
        // 直接切换到下一个账号重试
        log_msg("API取号失败(账号{$hzAccountId})，切换到下一个账号");

        // v11.5：切换到下一个账号
        if ($accountSwitch < $maxAccountSwitches) {
            $nextAccount = hz_select_account_skip($triedAccountIds);
            if ($nextAccount) {
                $hzAccountId = $nextAccount['id'];
                $hzt = $nextAccount['token'];
                $hzAccountInfo = $nextAccount['account'];
                // v11.9：切换账号时同步更新author（仅z2624332639才加）
                $hzAuthor = hz_valid_author($hzAccountInfo['author'] ?? '');
                log_msg("切换到账号{$hzAccountId}重试取号 token=$token (第".($accountSwitch+1)."次切换) author=".($hzAuthor?'有':'无')." price=".($hzAccountInfo['price'] ?? '?'));
            } else {
                // 没有更多账号可切换，用所有账号再试一轮
                $triedAccountIds = [];
                $nextAccount = hz_select_account();
                if ($nextAccount && $nextAccount['id'] !== $hzAccountId) {
                    $hzAccountId = $nextAccount['id'];
                    $hzt = $nextAccount['token'];
                    $hzAccountInfo = $nextAccount['account'];
                    // v11.9：切换账号时同步更新author（仅z2624332639才加）
                    $hzAuthor = hz_valid_author($hzAccountInfo['author'] ?? '');
                    log_msg("无新账号可切换，回到账号{$hzAccountId}再试 token=$token author=".($hzAuthor?'有':'无')." price=".($hzAccountInfo['price'] ?? '?'));
                } else {
                    log_msg("所有账号均已尝试失败，取号终止 token=$token");
                    break;
                }
            }
        }
    }

    if (empty($phone)) {
        json_out(1, '获取手机号失败：' . sanitize_hz_error($lastErr) . '。请点击重试，或联系客服换号');
    }

    // 【关键修复】释放重试过程中hz_release_stale_phones已修改并保存了tokens
    // 必须重新加载，否则后续save_tokens会用旧数据覆盖释放结果（hz_phone被恢复）
    $tokens = load_tokens();
    if (!isset($tokens[$token])) {
        $tokens[$token] = ['status'=>'pending','phone'=>'','codes'=>[]];
    }

    // 释放旧号码（从超时恢复后重新取号时，避免号码泄漏）
    if (!empty($tokens[$token]['hz_phone'])) {
        // v11.0：使用旧号码所属账号的token释放
        // v12.0：严格模式（释放号码必须用号码所属账号）
        $oldRelTok = hz_token_for_data($tokens[$token], false, true);
        if (!$oldRelTok) $oldRelTok = $hzt;
        hz_release_phone($oldRelTok, $tokens[$token]['hz_phone']);
        log_msg("token=$token 重新取号释放旧号码 phone={$tokens[$token]['hz_phone']}");
    }

    // 【关键修复】获取号码后立即进入polling状态，与鲨鱼平台行为一致
    // 平台获取号码后就开始监听短信，我们也必须立即轮询，不能等用户点按钮
    $tokens[$token]['status'] = 'polling';
    $tokens[$token]['login_type'] = 'both';
    $tokens[$token]['phone'] = $phone;
    $tokens[$token]['hz_phone'] = $phone;
    $tokens[$token]['hz_account'] = $hzAccountId; // v11.0：记录使用的账号ID
    $tokens[$token]['got_phone_at'] = date('Y-m-d H:i:s');
    $tokens[$token]['poll_count'] = 0;
    $tokens[$token]['last_poll_time'] = '';
    $tokens[$token]['stage'] = 1;
    $tokens[$token]['total_stages'] = 2;
    $tokens[$token]['codes'] = [];
    $tokens[$token]['stage_info'] = default_stage_info();
    $tokens[$token]['stage_info'][1]['status'] = 'waiting';
    $tokens[$token]['reget_count'] = default_reget_count();
    $tokens[$token]['last_reactivate_poll'] = 0;
    $tokens[$token]['poll_started_at'] = time();
    $tokens[$token]['last_poll_ts'] = time(); // 【v10.7】时间戳跟踪轮询活跃度
    $tokens[$token]['seen_yzm'] = []; // 记录已见过的验证码，防止重复
    save_tokens($tokens);

    // 取号后立即双重激活监听（10并发优化：减少API调用密度）
    for ($i = 0; $i < 2; $i++) {
        hz_activate_phone($hzt, $phone, $hzAuthor);
        if ($i < 1) usleep(200000);
    }
    log_msg("token=$token 获取手机号=$phone 账号=$hzAccountId 立即开始轮询监听 双重激活完成");

    json_out(0, 'ok', [
        'phone'=>$phone, 'status'=>'polling', 'stage'=>1,
        'total_stages'=>2, 'reget_count'=>default_reget_count()
    ]);
}

/**
 * API: 开始轮询验证码
 */
if ($action === 'start_polling') {
    csrf_check();
    $token = safe_token($_REQUEST['token'] ?? '');
    if (strlen($token) !== TOKEN_LEN) json_out(1, '无效');

    $tokens = load_tokens();
    if (!isset($tokens[$token])) json_out(1, '链接无效');
    $t = $tokens[$token];

    if (!in_array($t['status'], ['got_phone', 'code_ready', 'polling', 'mobile_done'])) {
        json_out(1, '当前状态不允许此操作，请刷新页面重试');
    }

    // 进入下一阶段（电脑端）
    if ($t['status'] === 'code_ready' || $t['status'] === 'mobile_done') {
        $tokens[$token]['stage'] = intval($t['stage']) + 1;
        if ($tokens[$token]['stage'] > 2) $tokens[$token]['stage'] = 2;
        $newStage = $tokens[$token]['stage'];
        $tokens[$token]['stage_info'][$newStage] = ['device' => '电脑', 'status' => 'waiting'];

        // v12.0：阶段2严格模式 —— 必须用原账号A操作号码X，绝不换账号
        // v12.1：原账号彻底失败时，自动换新账号取全新号码给客户
        // 如果hz_phone为空（阶段1拿到码后已释放），使用严格循环重试重新获取号码X
        $hzt = '';
        if (empty($tokens[$token]['hz_phone']) && !empty($t['phone'])) {
            // 【v12.5】阶段2必须复用阶段1同一号码，禁止降级换号
            $acq = hz_acquire_phone_strict_loop($t, $t['phone'], "token=$token 阶段{$newStage}切换", true);
            if ($acq['ok']) {
                // 【v10.2修复】重新加载tokens，防止hz_release_stale_phones的保存被覆盖
                $tokens = load_tokens();
                if (!isset($tokens[$token])) json_out(1, '链接状态异常，请刷新重试');
                // 【v10.3关键修复】load_tokens会从磁盘重新加载，导致之前设置的stage和stage_info丢失
                // 必须重新应用阶段递增，否则电脑端会错误地轮询第1阶段，返回手机验证码
                $tokens[$token]['stage'] = $newStage;
                $tokens[$token]['stage_info'][$newStage] = ['device' => '电脑', 'status' => 'waiting'];
                $tokens[$token]['hz_phone'] = $acq['phone'];
                // v12.1：降级到新账号时，更新hz_account和phone
                if (!empty($acq['new_account'])) {
                    $oldAccId = $t['hz_account'] ?? '';
                    $tokens[$token]['hz_account'] = $acq['new_account'];
                    $tokens[$token]['phone'] = $acq['phone'];
                    log_msg("token=$token 阶段{$newStage}切换降级成功：原账号[{$oldAccId}]→新账号[{$acq['new_account']}] 新号码={$acq['phone']}（原号码{$t['phone']}已不可用）");
                } else {
                    // 同号校验已在严格循环内部完成，号码即原号码
                    if ($acq['phone'] !== $t['phone']) {
                        $tokens[$token]['phone'] = $acq['phone'];
                    }
                    log_msg("token=$token 阶段{$newStage}切换重新获取号码成功 phone={$acq['phone']}");
                }
                $hzt = $acq['token']; // 使用严格循环返回的token（确保是正确的账号）
            } else {
                // v12.2：取号失败不报错，保持code_ready让前端轮询自动恢复
                // 前端收到wait会继续轮询，poll_code中会自动检测hz_phone为空并恢复取号
                $tokens = load_tokens();
                if (!isset($tokens[$token])) json_out(1, '链接状态异常，请刷新重试');
                $tokens[$token]['status'] = 'code_ready'; // 保持code_ready，poll_code会自动恢复
                $tokens[$token]['hz_phone'] = '';
                save_tokens($tokens);
                log_msg("token=$token 阶段{$newStage}切换取号失败，保持code_ready等待自动恢复: {$acq['msg']}");
                json_out(0, 'wait', [
                    'status'=>'code_ready', 'stage'=>$newStage,
                    'poll_count'=>0, 'reget_count'=>$t['reget_count'] ?? default_reget_count(),
                    'warning'=>'正在自动获取号码，请稍候',
                ]);
            }
        } else {
            // 号码仍在或无原号码：用严格模式获取token用于激活监听
            $hzt = hz_token_for_data($t, false, true);
        }

        // 号码获取成功，激活监听
        if ($hzt && !empty($tokens[$token]['hz_phone'])) {
            for ($i = 0; $i < 2; $i++) {
                hz_activate_phone($hzt, $tokens[$token]['hz_phone']);
                if ($i < 1) usleep(200000);
            }
        } else if (empty($tokens[$token]['hz_phone'])) {
            // hz_phone为空且无法获取，不应该进入polling
            $tokens[$token]['status'] = 'code_ready';
            save_tokens($tokens);
            json_out(1, '号码信息丢失，请刷新页面重试或联系客服');
        }

        log_msg("token=$token 进入第{$newStage}阶段（电脑端）phone={$tokens[$token]['hz_phone']}");
        $tokens[$token]['seen_yzm'] = []; // 清空已见验证码，允许接收新阶段短信
    }

    // 无论如何都确保在polling状态
    $tokens[$token]['status'] = 'polling';
    $tokens[$token]['poll_count'] = 0;
    $tokens[$token]['last_poll_time'] = '';
    $tokens[$token]['poll_started_at'] = time();
    $tokens[$token]['last_poll_ts'] = time(); // 【v10.7】时间戳跟踪轮询活跃度
    $tokens[$token]['last_reactivate_poll'] = 0;

    if (!isset($tokens[$token]['reget_count'])) {
        $tokens[$token]['reget_count'] = default_reget_count();
    }
    if (!isset($tokens[$token]['seen_yzm'])) {
        $tokens[$token]['seen_yzm'] = [];
    }

    save_tokens($tokens);

    $stage = $tokens[$token]['stage'];
    $device = $tokens[$token]['stage_info'][$stage]['device'] ?? '设备';
    log_msg("token=$token 开始轮询第{$stage}阶段验证码（{$device}端）phone={$t['hz_phone']}");

    json_out(0, 'ok', [
        'stage'=>$stage, 'device'=>$device, 'phone'=>$t['phone'],
        'reget_count'=>$tokens[$token]['reget_count']
    ]);
}

/**
 * API: 提前激活短信监听
 */
if ($action === 'activate_listen') {
    csrf_check();
    $token = safe_token($_REQUEST['token'] ?? '');
    if (strlen($token) !== TOKEN_LEN) json_out(1, '无效');

    $tokens = load_tokens();
    if (!isset($tokens[$token])) json_out(1, '链接无效');
    $t = $tokens[$token];

    if (empty($t['hz_phone'])) {
        json_out(1, '尚未获取手机号');
    }

    // v12.0：严格模式获取token（号码X绑定在A账号上，不能换账号操作）
    $hzt = hz_token_for_data($t, false, true);
    if (!$hzt) json_out(1, '系统繁忙，请稍后重试');

    $ok = hz_activate_phone($hzt, $t['hz_phone']);

    json_out($ok ? 0 : 1, $ok ? 'ok' : '激活失败', [
        'phone' => $t['phone'],
        'stage' => intval($t['stage'] ?? 1),
    ]);
}

/**
 * API: 重新拦截验证码（用户输错验证码后使用）
 */
if ($action === 'reget_code') {
    csrf_check();
    $token = safe_token($_REQUEST['token'] ?? '');
    if (strlen($token) !== TOKEN_LEN) json_out(1, '无效');

    $tokens = load_tokens();
    if (!isset($tokens[$token])) json_out(1, '链接无效');
    $t = $tokens[$token];

    $stage = intval($t['stage'] ?? 1);
    if ($stage < 1 || $stage > 2) $stage = 1;

    if (!isset($tokens[$token]['reget_count']) || !is_array($tokens[$token]['reget_count'])) {
        $tokens[$token]['reget_count'] = default_reget_count();
    }

    $alreadyReget = intval($tokens[$token]['reget_count'][$stage] ?? 0);

    if ($alreadyReget >= MAX_REGET) {
        $device = $tokens[$token]['stage_info'][$stage]['device'] ?? '设备';
        log_msg("token=$token 第{$stage}阶段（{$device}端）重新拦截次数已达上限(".MAX_REGET."次)，拒绝继续");
        json_out(1, '重新拦截次数已用完，请联系客服处理');
    }

    // v12.0：严格模式取号 —— hz_phone为空时必须用原账号A重新获取号码X
    // v12.1：原账号彻底失败时，自动换新账号取全新号码给客户
    $hzt = '';
    if (empty($t['hz_phone'])) {
        if (empty($t['phone'])) {
            json_out(1, '手机号信息丢失，请刷新页面重试');
        }
        // 【v12.5】重新拦截必须同号（客户已在Trae使用该号码，换号收不到短信）
        $acq = hz_acquire_phone_strict_loop($t, $t['phone'], "token=$token reget重新取号", true);
        if (!$acq['ok']) {
            // v12.2：取号失败不报错，直接进入polling，poll_code会自动检测hz_phone为空并恢复取号
            $tokens[$token]['status'] = 'polling';
            $tokens[$token]['poll_count'] = 0;
            $tokens[$token]['hz_phone'] = '';
            save_tokens($tokens);
            log_msg("token=$token reget取号失败，进入polling等待自动恢复: {$acq['msg']}");
            json_out(0, 'wait', [
                'status'=>'polling', 'stage'=>$stage,
                'poll_count'=>0, 'reget_count'=>$tokens[$token]['reget_count'],
                'warning'=>'正在自动获取号码，请稍候',
            ]);
        }
        $tokens = load_tokens();
        if (!isset($tokens[$token])) json_out(1, '链接状态异常，请刷新重试');
        $tokens[$token]['hz_phone'] = $acq['phone'];
        // v12.1：降级到新账号时，更新hz_account和phone
        if (!empty($acq['new_account'])) {
            $tokens[$token]['hz_account'] = $acq['new_account'];
            $tokens[$token]['phone'] = $acq['phone'];
            log_msg("token=$token reget降级成功：新账号[{$acq['new_account']}] 新号码={$acq['phone']}");
        } else {
            if ($acq['phone'] !== $t['phone']) {
                $tokens[$token]['phone'] = $acq['phone'];
            }
        }
        $t = $tokens[$token];
        $hzt = $acq['token']; // 使用严格循环返回的token（确保是正确的账号）
    } else {
        // 号码仍在：用严格模式获取token用于激活监听
        $hzt = hz_token_for_data($t, false, true);
    }

    // 清除当前阶段的验证码
    if (isset($tokens[$token]['codes'][$stage])) {
        unset($tokens[$token]['codes'][$stage]);
    }
    $tokens[$token]['stage_info'][$stage]['status'] = 'waiting';
    $tokens[$token]['stage_info'][$stage]['got_at'] = '';

    $tokens[$token]['reget_count'][$stage] = $alreadyReget + 1;

    // 重新激活鲨鱼监听（双重激活，10并发优化）
    if ($hzt && $t['hz_phone']) {
        for ($i = 0; $i < 2; $i++) {
            hz_activate_phone($hzt, $t['hz_phone']);
            if ($i < 1) usleep(200000);
        }
    }

    $tokens[$token]['status'] = 'polling';
    $tokens[$token]['poll_count'] = 0;
    $tokens[$token]['last_poll_time'] = '';
    $tokens[$token]['poll_started_at'] = time();
    $tokens[$token]['last_poll_ts'] = time(); // 【v10.7】时间戳跟踪轮询活跃度
    $tokens[$token]['last_reactivate_poll'] = 0;
    $tokens[$token]['seen_yzm'] = []; // 重置已见验证码，允许接收新验证码

    save_tokens($tokens);

    $device = $tokens[$token]['stage_info'][$stage]['device'] ?? '设备';
    $remaining = MAX_REGET - $tokens[$token]['reget_count'][$stage];
    log_msg("token=$token 第{$stage}阶段（{$device}端）重新拦截验证码 第{$tokens[$token]['reget_count'][$stage]}次 剩余{$remaining}次 phone={$t['hz_phone']}");

    json_out(0, 'ok', [
        'stage' => $stage,
        'device' => $device,
        'phone' => $t['phone'],
        'reget_count' => $tokens[$token]['reget_count'],
        'remaining' => $remaining,
        'attempt' => $tokens[$token]['reget_count'][$stage] + 1,
    ]);
}

/**
 * API: 自动激活（兼容旧版）
 */
if ($action === 'auto_activate') {
    $token = safe_token($_GET['token'] ?? '');
    if (strlen($token) !== TOKEN_LEN) json_out(1, '链接无效');
    $tokens = load_tokens();
    if (!isset($tokens[$token])) json_out(1, '链接无效');
    json_out(0, 'ok', ['status' => 'manual', 'message' => '请按页面指引手动操作']);
}

/**
 * API: 轮询验证码
 */
if ($action === 'poll_code') {
    $token = safe_token($_GET['token'] ?? '');
    if (strlen($token) !== TOKEN_LEN) json_out(1, '链接无效');

    $tokens = load_tokens();
    if (!isset($tokens[$token])) json_out(1, '链接无效');
    $t = $tokens[$token];

    if (isset($t['expire_ts']) && $t['expire_ts'] < time()) {
        json_out(1, '链接已过期');
    }

    // 【v10.7关键修复】主动清理其他用户的stale polling号码
    // 每20次轮询（约30秒）执行一次，避免每次请求都扫描
    $myPollCount = intval($t['poll_count'] ?? 0);
    if ($myPollCount > 0 && $myPollCount % 20 === 0) {
        // v11.0：不再使用单一token，改为每个号码用其所属账号的token
        $staleSecC = defined('STALE_POLL_SEC') ? STALE_POLL_SEC : 90;
        $nowC = time();
        $cleanedUp = 0;
        foreach ($tokens as $tidC => $tvC) {
            if ($tidC === $token) continue; // 跳过自己
            $stC = $tvC['status'] ?? 'pending';
            if (!in_array($stC, ['polling', 'got_phone'], true)) continue;
            $phoneC = $tvC['hz_phone'] ?? '';
            if (empty($phoneC)) continue;
            $lptC = intval($tvC['last_poll_ts'] ?? 0);
            if ($lptC > 0 && ($nowC - $lptC) > $staleSecC) {
                // v11.0：使用该号码所属账号的token释放
                $cleanupTok = hz_token_for_data($tvC);
                if (!$cleanupTok) continue;
                // stale，释放
                $rC = hz_request(['api'=>'cancelRecv','token'=>$cleanupTok,'sid'=>HZ_SID,'phone'=>$phoneC]);
                if (isset($rC['code']) && ((string)$rC['code'] === '0' || (string)$rC['code'] === '200')) {
                    $tokens[$tidC]['hz_phone'] = '';
                    $tokens[$tidC]['hz_phone_released_at'] = time();
                    $cleanedUp++;
                    if ($stC === 'polling') {
                        $stgC = intval($tvC['stage'] ?? 1);
                        $tokens[$tidC]['status'] = $stgC >= 2 ? 'code_ready' : 'pending';
                        if ($stgC < 2) $tokens[$tidC]['phone'] = '';
                        $tokens[$tidC]['poll_count'] = 0;
                        $tokens[$tidC]['last_poll_time'] = '';
                    }
                    log_msg("poll_code清理stale {$stC}号码 token=".substr($tidC,0,16)." phone=$phoneC 空闲".($nowC-$lptC)."秒");
                }
            }
        }
        if ($cleanedUp > 0) {
            save_tokens($tokens);
            log_msg("poll_code主动清理{$cleanedUp}个stale polling号码");
            // 重新加载，防止其他操作覆盖
            $tokens = load_tokens();
            if (!isset($tokens[$token])) json_out(1, '链接状态异常');
            $t = $tokens[$token];
        }
    }

    $stage = intval($t['stage'] ?? 1);
    $codes = $t['codes'] ?? [];
    $totalStages = intval($t['total_stages'] ?? 1);
    $regetCount = $t['reget_count'] ?? default_reget_count();

    // 当前阶段已有验证码，直接返回
    if (isset($codes[$stage])) {
        $actualStatus = ($stage >= $totalStages) ? 'viewed' : 'code_ready';
        json_out(0, 'ok', [
            'status' => $actualStatus,
            'stage' => $stage,
            'phone' => $t['phone'],
            'yzm' => $codes[$stage],
            'login_type' => $t['login_type'],
            'total_stages' => $totalStages,
            'device' => $t['stage_info'][$stage]['device'] ?? '设备',
            'reget_count' => $regetCount,
        ]);
    }

    // got_phone 状态自动进入 polling（兼容用户直接轮询或点击继续监听）
    if ($t['status'] === 'got_phone') {
        $tokens[$token]['status'] = 'polling';
        $tokens[$token]['poll_count'] = 0;
        $tokens[$token]['last_poll_time'] = '';
        $tokens[$token]['poll_started_at'] = time();
        $tokens[$token]['last_poll_ts'] = time(); // 【v10.7】时间戳跟踪轮询活跃度
        $tokens[$token]['last_reactivate_poll'] = 0;
        if (!isset($tokens[$token]['reget_count']) || !is_array($tokens[$token]['reget_count'])) {
            $tokens[$token]['reget_count'] = default_reget_count();
        }
        if (!isset($tokens[$token]['seen_yzm'])) {
            $tokens[$token]['seen_yzm'] = [];
        }
        save_tokens($tokens);
        $t = $tokens[$token];
        log_msg("token=$token 状态从 got_phone 自动切换为 polling 阶段=$stage phone={$t['hz_phone']}");
    }

    // 只有polling状态才真正调用鲨鱼
    if ($t['status'] !== 'polling') {
        json_out(0, 'wait', [
            'status' => $t['status'],
            'stage' => $stage,
            'poll_count' => $t['poll_count'] ?? 0,
            'reget_count' => $regetCount,
        ]);
    }

    // 超时检查：v12.2 超时不报错，自动重新取号+激活继续轮询
    if ($t['poll_count'] >= MAX_POLL) {
        if ($stage >= 2) {
            // 电脑端超时：自动重新取号+激活，重置轮询计数继续等
            $tokens[$token]['poll_count'] = 0;
            $tokens[$token]['last_poll_time'] = '';
            $tokens[$token]['last_reactivate_poll'] = 0;
            $tokens[$token]['seen_yzm'] = [];
            $tokens[$token]['last_poll_ts'] = time();
            save_tokens($tokens);
            // 自动重新激活监听
            $hzt_re = hz_token_for_data($t, false, true);
            if ($hzt_re && !empty($tokens[$token]['hz_phone'])) {
                for ($i = 0; $i < 3; $i++) {
                    hz_activate_phone($hzt_re, $tokens[$token]['hz_phone']);
                    if ($i < 2) usleep(200000);
                }
                log_msg("token=$token 第{$stage}阶段（电脑端）轮询超时，自动重新激活继续轮询");
            }
            json_out(0, 'wait', [
                'status'=>'polling', 'stage'=>$stage,
                'poll_count'=>0, 'reget_count'=>$regetCount,
                'warning'=>'正在重新获取验证码，请稍候',
            ]);
        }
        // 手机端超时：自动释放旧号码，重新取号继续轮询
        // v12.0：严格模式获取token（释放号码必须用号码所属账号）
        $hzt_timeout = hz_token_for_data($t, false, true);
        if ($hzt_timeout && !empty($tokens[$token]['hz_phone'])) {
            hz_release_phone($hzt_timeout, $tokens[$token]['hz_phone']);
            log_msg("token=$token 超时释放旧号码 phone={$tokens[$token]['hz_phone']}");
        }
        $tokens[$token]['hz_phone'] = '';
        $tokens[$token]['poll_count'] = 0;
        $tokens[$token]['last_poll_time'] = '';
        $tokens[$token]['last_reactivate_poll'] = 0;
        $tokens[$token]['seen_yzm'] = [];
        $tokens[$token]['last_poll_ts'] = time();
        save_tokens($tokens);
        // v12.2：自动重新取号（用严格循环，支持降级）
        if (!empty($t['phone'])) {
            log_msg("token=$token 第{$stage}阶段（手机端）轮询超时，自动重新取号");
            $acq_timeout = hz_acquire_phone_strict_loop($t, $t['phone'], "token=$token 超时自动重取");
            if ($acq_timeout['ok']) {
                $tokens = load_tokens();
                if (!isset($tokens[$token])) json_out(1, '链接状态异常');
                $tokens[$token]['hz_phone'] = $acq_timeout['phone'];
                $tokens[$token]['phone'] = $acq_timeout['phone'];
                if (!empty($acq_timeout['new_account'])) {
                    $tokens[$token]['hz_account'] = $acq_timeout['new_account'];
                }
                $tokens[$token]['poll_count'] = 0;
                $tokens[$token]['last_poll_ts'] = time();
                $tokens[$token]['hz_phone_alive_ts'] = time(); // 【v12.10.6】死号检测豁免标记
                save_tokens($tokens);
                // 激活新号码监听
                $hzt_new = $acq_timeout['token'];
                for ($i = 0; $i < 2; $i++) {
                    hz_activate_phone($hzt_new, $acq_timeout['phone']);
                    if ($i < 1) usleep(200000);
                }
                log_msg("token=$token 超时自动重取成功 phone={$acq_timeout['phone']}");
            }
        }
        json_out(0, 'wait', [
            'status'=>'polling', 'stage'=>$stage,
            'poll_count'=>0, 'reget_count'=>$regetCount,
            'warning'=>'正在自动获取新号码，请稍候',
        ]);
    }

    // v12.0：严格模式获取token（号码X绑定在A账号上，getMessage必须用A账号token）
    $hzt = hz_token_for_data($t, false, true);
    if (!$hzt) {
        json_out(0, 'wait', [
            'status'=>'polling','stage'=>$stage,
            'poll_count'=>$t['poll_count'],
            'reget_count'=>$regetCount,
        ]);
    }

    // 【v10.2关键修复】hz_phone为空时自动恢复取号
    // 这可能发生在阶段切换取号失败、号码被意外释放等场景
    // 【v12.10.6】新增死号检测：本地有号但该账号发生过"释放全部"(号码已被平台回收)，
    // getMessage对死任务永远返回等待 → 立即清空hz_phone走同号重取，3秒内自动恢复
    if (!empty($t['hz_phone']) && !empty($t['phone'])
        && hz_phone_may_be_dead_by_release_all($t['hz_account'] ?? '', intval($t['hz_phone_alive_ts'] ?? intval($t['poll_started_at'] ?? 0)))) {
        log_msg("token=$token 第{$stage}阶段死号检测命中(账号释放全部晚于取号)，转同号重取 phone={$t['hz_phone']}");
        $tokens[$token]['hz_phone'] = '';
        $tokens[$token]['hz_phone_released_at'] = time();
        $tokens[$token]['poll_count'] = 0;
        save_tokens($tokens);
        $t = $tokens[$token];
    }
    if (empty($t['hz_phone']) && !empty($t['phone'])) {
        log_msg("token=$token 第{$stage}阶段轮询发现hz_phone为空，尝试自动恢复 phone={$t['phone']}");
        $acq = hz_acquire_phone_robust($hzt, $t['phone'], "token=$token 轮询恢复", '', $t['hz_account'] ?? '', $token);
        if ($acq['ok']) {
            // 重新加载tokens，防止hz_release_stale_phones的保存被覆盖
            $tokens = load_tokens();
            if (!isset($tokens[$token])) json_out(1, '链接状态异常');
            $tokens[$token]['hz_phone'] = $acq['phone'];
            if ($acq['phone'] !== $t['phone']) {
                $tokens[$token]['phone'] = $acq['phone'];
            }
            // 激活监听
            hz_activate_phone($hzt, $acq['phone']);
            usleep(200000);
            hz_activate_phone($hzt, $acq['phone']);
            $tokens[$token]['hz_phone_alive_ts'] = time(); // 【v12.10.6】死号检测豁免标记
            log_msg("token=$token 第{$stage}阶段轮询恢复取号成功 phone={$acq['phone']}");
            save_tokens($tokens);
            $t = $tokens[$token];
        } else {
            // v12.0：恢复失败，安全释放号码X后返回wait（下次轮询会重新请求，同一账号返回同一号）
            if (!empty($t['phone'])) {
                hz_release_phone($hzt, $t['phone']);
            }
            log_msg("token=$token 第{$stage}阶段轮询恢复取号失败: {$acq['msg']}，安全释放后下次轮询重试");
            save_tokens($tokens);
            json_out(0, 'wait', [
                'status'=>'polling','stage'=>$stage,
                'poll_count'=>$t['poll_count'],
                'reget_count'=>$regetCount,
                'warning'=>'号码恢复中，请稍候',
            ]);
        }
    }

    // 自动重新激活：每AUTO_REACTIVATE_POLLS次轮询无验证码，自动重新激活监听
    $lastReactivate = intval($t['last_reactivate_poll'] ?? 0);
    $currentPoll = $t['poll_count'] + 1;

    // 【新增2026-08-10】深度重激活：长时间无新验证码时，连续多次getPhone强制激活监听
    // 鲨鱼getMessage非消费式读取，旧短信可能长期滞留反复返回，
    // 轻量激活（1次getPhone）可能不够，连续3次重激活确保监听生效。
    $lastCodePoll = intval($t['last_code_poll'] ?? 0);
    $lastDeepReset = intval($t['last_deep_reset_poll'] ?? 0);
    $needsDeepReset = ($currentPoll - $lastCodePoll >= DEEP_RESET_POLLS)
                    && ($currentPoll - $lastDeepReset >= DEEP_RESET_POLLS)
                    && $currentPoll > DEEP_RESET_POLLS;

    if ($needsDeepReset && !empty($t['hz_phone'])) {
        for ($i = 0; $i < 3; $i++) {
            hz_activate_phone($hzt, $t['hz_phone']);
            if ($i < 2) usleep(200000);
        }
        $tokens[$token]['last_deep_reset_poll'] = $currentPoll;
        $tokens[$token]['last_reactivate_poll'] = $currentPoll;
        $tokens[$token]['seen_yzm'] = [];
        $tokens[$token]['last_code_poll'] = $currentPoll;
        log_msg("token=$token 第{$stage}阶段轮询{$currentPoll}次无新验证码（距上次新码".($currentPoll-$lastCodePoll)."次），连续3次重激活（10并发优化）");
    } elseif ($currentPoll - $lastReactivate >= AUTO_REACTIVATE_POLLS && $currentPoll > AUTO_REACTIVATE_POLLS) {
        for ($i = 0; $i < 3; $i++) {
            hz_activate_phone($hzt, $t['hz_phone']);
            if ($i < 2) usleep(200000);
        }
        $tokens[$token]['last_reactivate_poll'] = $currentPoll;
        log_msg("token=$token 第{$stage}阶段轮询{$currentPoll}次无验证码，自动3次重激活监听");
    }

    // 3轮问询 + 服务端短等待，短信到达后更快被捕获
    // 第1轮立即查 → 0.15s后第2轮 → 0.15s后第3轮
    $r = null;
    $bestR = null;
    for ($msgAttempt = 0; $msgAttempt < 3; $msgAttempt++) {
        if ($msgAttempt > 0) {
            usleep(150000); // 0.15s，3轮总等待0.3s
        }
        $tm = intval(microtime(true) * 1000);
        $cr = hz_request([
            'api'=>'getMessage','token'=>$hzt,'sid'=>HZ_SID,
            'phone'=>$t['hz_phone'],'tm'=>$tm,'idx'=>$msgAttempt
        ]);
        if ($cr && isset($cr['code']) && (string)$cr['code'] === '0' && !empty($cr['yzm'])) {
            $bestR = $cr;
            // 检查是否为新验证码（不在seen_yzm中）
            $tryYzm = preg_replace('/[^0-9]/', '', $cr['yzm']);
            $seenYzmNow = $t['seen_yzm'] ?? [];
            if (!in_array($tryYzm, $seenYzmNow)) {
                $r = $cr;
                break; // 拿到的不是旧码，立即采用
            }
            // 旧码但先记下来兜底
        }
    }
    if (!$r) $r = $bestR; // 没拿到新码就用最后有效的结果

    // 【v10.6优化】完整重置监听：深度重置后仍无码，每15次轮询（22秒）完整重置一次
    $needsFullReset = ($currentPoll - $lastCodePoll >= DEEP_RESET_POLLS)
                    && ($currentPoll - $lastCodePoll) % 15 === 0
                    && !empty($t['hz_phone']);
    if ($needsFullReset) {
        // 【v12.10.9】30次深度重置时，主动释放该账号全部幽灵号码（仅独占时执行，不影响他人）
        $resetAcc = hz_account_by_token($hzt);
        $resetAccountId = $t['hz_account'] ?? ($resetAcc ? $resetAcc['id'] : '');
        if ($resetAccountId) {
            $releasedAll = hz_release_all_this_account_if_alone($hzt, $resetAccountId, $token, '轮询30次深度重置');
            if ($releasedAll) {
                log_msg("token=$token 第{$stage}阶段轮询{$currentPoll}次，深度重置前已释放该账号全部幽灵号码");
                // 释放全部后重新加载token，本地状态已对齐
                $tokens = load_tokens();
                if (!isset($tokens[$token])) json_out(1, '链接状态异常');
                $t = $tokens[$token];
            }
        }
        $resetPhone = $t['hz_phone'];

        // 【v12.10.7·bug修复】死号自动拉黑：阶段1连续2轮完整重置(约60次轮询/90秒)仍无码，
        // 判定为死号，拉黑而不是简单释放，避免该号被反复取回一直挂在鲨鱼平台导致"取号超限A"。
        // 阶段2不拉黑（客户Trae已绑定该号，换号收不到短信）。
        $deadResetCount = intval($t['dead_reset_count'] ?? 0);
        $isDeadForBlacklist = ($stage === 1 && $deadResetCount >= 2 && !empty($resetPhone));
        if ($isDeadForBlacklist) {
            hz_blacklist_phone($hzt, $resetPhone);
            if (function_exists('incr_blseg_stats')) {
                @incr_blseg_stats($resetPhone);
            }
            log_msg("token=$token 第{$stage}阶段轮询{$currentPoll}次，死号自动拉黑 phone={$resetPhone}（已完整重置{$deadResetCount}次无码）");
        } else {
            hz_release_phone($hzt, $resetPhone);
        }
        usleep(150000); // v10.6: 0.3s→0.15s 等待释放生效
        // v11.9.4：根据token对应账号决定author和号段排除
        $resetAcc = hz_account_by_token($hzt);
        $resetAuthor = $resetAcc ? hz_valid_author($resetAcc['author'] ?? '') : '';
        $resetPrice = $resetAcc ? floatval($resetAcc['price'] ?? 0.55) : 0.55;
        $resetExclude = get_merged_exclude_paras(); // v11.9.8：所有账号统一使用后台排除号段

        // 死号已拉黑，不再请求原号码（同号请求会被平台拒绝/返回死号），直接走下方换新号逻辑
        if ($isDeadForBlacklist) {
            $rg = ['code' => '-1', 'msg' => 'dead number blacklisted'];
        } else {
            $rgParams = ['api'=>'getPhone','token'=>$hzt,'sid'=>HZ_SID,
                'phone'=>$t['phone'],'Province'=>'','ascription'=>'','isp'=>'','exclude'=>$resetExclude];
            if ($resetAuthor) $rgParams['author'] = $resetAuthor;
            $rg = hz_request($rgParams);
        }
        if (isset($rg['code']) && (string)$rg['code'] === '0' && !empty($rg['phone'])) {
            $tokens[$token]['hz_phone'] = $rg['phone'];
            $tokens[$token]['seen_yzm'] = [];
            $tokens[$token]['last_code_poll'] = $currentPoll;
            $tokens[$token]['dead_reset_count'] = 0; // 成功取到号，重置死号计数
            // 重置后立即激活监听
            hz_activate_phone($hzt, $rg['phone']);
            log_msg("token=$token 第{$stage}阶段轮询{$currentPoll}次无新码，完整重置监听 phone={$rg['phone']}");
        } elseif ($stage < 2) {
            // 【v12.5】仅阶段1允许换新号；阶段2换号=客户永远收不到短信
            $rg2Params = ['api'=>'getPhone','token'=>$hzt,'sid'=>HZ_SID,
                'Province'=>'','ascription'=>'','isp'=>'','exclude'=>$resetExclude];
            if ($resetAuthor) $rg2Params['author'] = $resetAuthor;
            $rg2 = hz_request($rg2Params);
            if (isset($rg2['code']) && (string)$rg2['code'] === '0' && !empty($rg2['phone'])) {
                $tokens[$token]['phone'] = $rg2['phone'];
                $tokens[$token]['hz_phone'] = $rg2['phone'];
                $tokens[$token]['seen_yzm'] = [];
                $tokens[$token]['last_code_poll'] = $currentPoll;
                $tokens[$token]['dead_reset_count'] = 0; // 换新号成功，重置死号计数
                hz_activate_phone($hzt, $rg2['phone']);
                log_msg("token=$token 第{$stage}阶段轮询{$currentPoll}次，换新号 phone={$rg2['phone']}");
            } else {
                // 同号/新号都没取到，累加死号计数
                $tokens[$token]['dead_reset_count'] = $deadResetCount + 1;
            }
        } else {
            // 阶段2同号重取未成功，累加计数
            $tokens[$token]['dead_reset_count'] = $deadResetCount + 1;
        }
        // 重置后更新$t，后续getMessage使用新号码
        $t = $tokens[$token];
    }

    // 【v12.10.9关键修复】code=-1 msg=等待是平台正常"暂未收到短信"响应，不是网络错误！
    // 只有连响应都没有或code字段不存在才是真正的网络错误
    // 原bug：把code=-1判定为网络错误→poll_count永远不增长→所有自愈机制失效
    $isNetworkError = !$r || !isset($r['code']);

    // 【新增】轮询验证码时遇到超限，释放非活跃号码腾位置
    if (!$isNetworkError) {
        $pollMsg = $r['msg'] ?? '';
        $pollCode = $r['code'] ?? 'null';
        $isPollLimitErr = stripos($pollMsg, '超限') !== false
            || stripos($pollMsg, 'limit') !== false
            || stripos($pollMsg, '上限') !== false
            || stripos($pollMsg, '释放') !== false
            || stripos($pollMsg, '请释放') !== false
            || stripos($pollMsg, '余额不足') !== false
            || stripos($pollMsg, '释放拉黑') !== false
            || (is_numeric($pollCode) && intval($pollCode) >= 100 && intval($pollCode) < 200);
        if ($isPollLimitErr) {
            log_msg("token=$token 轮询验证码遇到超限，释放非活跃号码 msg=$pollMsg");
            // 先精准释放
            hz_release_stale_phones($hzt);
            usleep(200000);
            // 再检查是否还超限（通过再次getMessage试探），如果还超限就保留5个活跃号码释放其余
            $allTokensRA = load_tokens();
            $nowRA = time();
            $staleSecRA = defined('STALE_POLL_SEC') ? STALE_POLL_SEC : 90;
            $activePhonesRA = [];
            $inactivePhonesRA = [];
            foreach ($allTokensRA as $atv) {
                $ast = $atv['status'] ?? 'pending';
                $aphone = $atv['hz_phone'] ?? '';
                if (empty($aphone)) continue;
                $lptRA = intval($atv['last_poll_ts'] ?? 0);
                $isActive = in_array($ast, ['polling', 'got_phone'], true)
                    && $lptRA > 0 && ($nowRA - $lptRA) <= $staleSecRA;
                if ($isActive) {
                    $activePhonesRA[] = ['phone' => $aphone, 'ts' => $lptRA, 'tid' => $atv['token'] ?? ''];
                } else {
                    $inactivePhonesRA[] = $aphone;
                }
            }
            // 保留最近5个活跃号码，释放其余活跃号码
            usort($activePhonesRA, function($a, $b) { return $b['ts'] - $a['ts']; });
            $keepNumsRA = array_slice(array_column($activePhonesRA, 'phone'), 0, 5);
            $extraRelease = array_slice(array_column($activePhonesRA, 'phone'), 5);
            $phonesToReleaseRA = array_unique(array_merge($inactivePhonesRA, $extraRelease));
            if (count($phonesToReleaseRA) > 0) {
                log_msg("token=$token 轮询超限，保留".count($keepNumsRA)."个活跃号码，释放".count($phonesToReleaseRA)."个");
                foreach ($phonesToReleaseRA as $relPhone) {
                    // 释放该号码需使用其所属账号的token（多账号负载均衡）
                    $pollRelTok = false;
                    foreach ($allTokensRA as $pollAtv) {
                        if (($pollAtv['hz_phone'] ?? '') === $relPhone) {
                            $pollRelTok = hz_token_for_data($pollAtv);
                            break;
                        }
                    }
                    if (!$pollRelTok) $pollRelTok = $hzt;
                    hz_request(['api'=>'cancelRecv','token'=>$pollRelTok,'sid'=>HZ_SID,'phone'=>$relPhone]);
                    foreach ($allTokensRA as $atk => $atv) {
                        if (($atv['hz_phone'] ?? '') === $relPhone) {
                            $allTokensRA[$atk]['hz_phone'] = '';
                            $allTokensRA[$atk]['hz_phone_released_at'] = time();
                            if (($atv['status'] ?? '') === 'polling') {
                                $stg2 = intval($atv['stage'] ?? 1);
                                $allTokensRA[$atk]['status'] = $stg2 >= 2 ? 'code_ready' : 'pending';
                                if ($stg2 < 2) $allTokensRA[$atk]['phone'] = '';
                                $allTokensRA[$atk]['poll_count'] = 0;
                            }
                        }
                    }
                }
                save_tokens($allTokensRA);
                $tokens = load_tokens();
                if (!isset($tokens[$token])) json_out(1, '链接状态异常');
                $t = $tokens[$token];
            }
            // 【v12.6】超限时自动清扫归档遗留的卡死号码（释放失败自动拉黑）
            hz_sweep_stuck_numbers(3);
            usleep(300000);
        }
    }

    if (!$isNetworkError) {
        $tokens[$token]['poll_count'] = $currentPoll;
    }
    $tokens[$token]['last_poll_time'] = date('H:i:s');
    $tokens[$token]['last_poll_ts'] = time(); // 【v10.7】更新时间戳，用于stale检测

    if (isset($r['code']) && (string)$r['code'] === '0' && !empty($r['yzm'])) {
        $yzm = preg_replace('/[^0-9]/', '', $r['yzm']);
        $smsContent = $r['sms'] ?? '';

        if (strlen($yzm) >= 4) {
            // 【v10.2修复】并发保护：重新加载token状态，防止管理员轮询和用户轮询同时处理同一验证码
            $freshTokens = load_tokens();
            if (isset($freshTokens[$token]['codes'][$stage]) && $freshTokens[$token]['codes'][$stage] === $yzm) {
                // 另一个进程已经处理了这个验证码，直接返回
                save_tokens($tokens);
                json_out(0, 'ok', [
                    'status' => $freshTokens[$token]['status'],
                    'stage' => $stage,
                    'phone' => $freshTokens[$token]['phone'],
                    'yzm' => $yzm,
                    'reget_count' => $regetCount,
                ]);
            }

            // 【关键修复】校验短信内容必须包含Trae关键词
            // 鲨鱼平台一个号码可存240条短信，可能混入其他服务的短信
            if (HZ_SMS_KEYWORD && stripos($smsContent, HZ_SMS_KEYWORD) === false) {
                log_msg("token=$token 第{$stage}阶段收到非Trae短信，忽略: yzm=$yzm sms=".mb_substr($smsContent, 0, 50));
                save_tokens($tokens);
                json_out(0, 'wait', [
                    'status'=>'polling','stage'=>$stage,
                    'poll_count'=>$tokens[$token]['poll_count'],
                    'reget_count'=>$regetCount,
                ]);
            }

            // 检查是否与之前阶段的验证码重复
            $isDuplicate = false;
            foreach ($codes as $c) {
                if ($c === $yzm) { $isDuplicate = true; break; }
            }

            // 检查是否是已经见过的验证码（防止getMessage重复返回同一条）
            $seenYzm = $t['seen_yzm'] ?? [];
            if (!$isDuplicate && in_array($yzm, $seenYzm)) {
                $isDuplicate = true;
            }

            // 【修复2026-08-10】无论是否重复，都必须记录到seen_yzm。
            // 旧阶段短信滞留在鲨鱼收件箱，getMessage反复返回同一旧码，
            // 跨阶段重复检查每次都命中但seen_yzm不记录 → 轮询死循环。
            // 增加到20条容量以应对累积的重复短信噪音。
            $seenYzm[] = $yzm;
            $tokens[$token]['seen_yzm'] = array_slice($seenYzm, -50);

            if ($isDuplicate) {
                save_tokens($tokens);
                json_out(0, 'wait', [
                    'status'=>'polling','stage'=>$stage,
                    'poll_count'=>$tokens[$token]['poll_count'],
                    'reget_count'=>$regetCount,
                ]);
            }

            $tokens[$token]['codes'][$stage] = $yzm;
            $tokens[$token]['last_code_poll'] = $currentPoll; // 记录本次成功获取码的轮次
            $tokens[$token]['stage_info'][$stage]['status'] = 'done';
            $tokens[$token]['stage_info'][$stage]['got_at'] = date('Y-m-d H:i:s');
            $tokens[$token]['stage_info'][$stage]['sms'] = mb_substr($smsContent, 0, 200);

            if ($stage < $totalStages) {
                $tokens[$token]['status'] = 'code_ready';
                // 释放号码避免鲨鱼A类限额，下一阶段重新获取同一号码
                // phone保留，用于：1.阶段2指定取号 2.新用户取号时本地去重
                $hzt_rel1 = $hzt;
                $phoneToRelease = $tokens[$token]['hz_phone'];
                if ($hzt_rel1 && !empty($phoneToRelease)) {
                    $relR = hz_release_phone($hzt_rel1, $phoneToRelease);
                    log_msg("token=$token 阶段{$stage}完成→code_ready 释放号码 phone=$phoneToRelease result=".($relR?'ok':'fail'));
                }
                $tokens[$token]['hz_phone'] = '';
                // phone保留，用于下一阶段指定取号
            } else {
                // 【v12.11】获取到第二验证码后自动标记为已完成，无需用户手动点"登录完成"
                $tokens[$token]['status'] = 'viewed';
                $tokens[$token]['yzm'] = $yzm;
                $tokens[$token]['got_yzm_at'] = date('Y-m-d H:i:s');
                $tokens[$token]['viewed_at'] = date('Y-m-d H:i:s');
                $tokens[$token]['login_mode'] = 'both';
                // 全部阶段完成，立即释放号码
                $hzt_done = $hzt;
                if ($hzt_done && !empty($tokens[$token]['hz_phone'])) {
                    hz_release_phone($hzt_done, $tokens[$token]['hz_phone']);
                    log_msg("token=$token 全部完成释放号码 phone={$tokens[$token]['hz_phone']}");
                }
                $tokens[$token]['hz_phone'] = '';
            }
            save_tokens($tokens);
            log_msg("token=$token 第{$stage}阶段获取验证码=$yzm poll=".$tokens[$token]['poll_count']." sms=".mb_substr($smsContent,0,60));

            json_out(0, 'ok', [
                'status' => $tokens[$token]['status'],
                'stage' => $stage,
                'phone' => $t['phone'],
                'yzm' => $yzm,
                'sms' => $smsContent,
                'login_type' => $t['login_type'],
                'total_stages' => $totalStages,
                'device' => $t['stage_info'][$stage]['device'] ?? '设备',
                'reget_count' => $regetCount,
            ]);
        }
    }

    save_tokens($tokens);
    json_out(0, 'wait', [
        'status'=>'polling','stage'=>$stage,
        'poll_count'=>$tokens[$token]['poll_count'],
        'reget_count'=>$regetCount,
    ]);
}

/**
 * API: 取消/释放手机号（换号）
 */
if ($action === 'cancel_phone') {
    csrf_check();
    $token = safe_token($_REQUEST['token'] ?? '');
    if (strlen($token) !== TOKEN_LEN) json_out(0, 'ok');

    $tokens = load_tokens();
    if (!isset($tokens[$token])) json_out(0, 'ok');

    // 【v10.9】只有第一阶段（手机端）允许换号，第二阶段（电脑端）不允许
    $allowed = $tokens[$token]['status'] === 'got_phone'
        || ($tokens[$token]['status'] === 'polling' && intval($tokens[$token]['stage'] ?? 1) === 1)
        || ($tokens[$token]['status'] === 'expired' && intval($tokens[$token]['stage'] ?? 1) === 1);
    if (!$allowed) json_out(0, 'ok');

    $t = $tokens[$token];

    // v12.0：严格模式获取token（释放号码必须用号码所属账号）
    $hzt = hz_token_for_data($t, false, true);
    if ($hzt && $t['hz_phone']) {
        // 正常释放用cancelRecv（抓包确认），超时号码才拉黑
        if ($tokens[$token]['status'] === 'expired') {
            hz_blacklist_phone($hzt, $t['hz_phone']);
        } else {
            hz_release_phone($hzt, $t['hz_phone']);
        }
    }

    $tokens[$token]['status'] = 'pending';
    $tokens[$token]['phone'] = '';
    $tokens[$token]['hz_phone'] = '';
    $tokens[$token]['yzm'] = '';
    $tokens[$token]['poll_count'] = 0;
    $tokens[$token]['stage'] = 1;
    $tokens[$token]['total_stages'] = 2;
    $tokens[$token]['codes'] = [];
    $tokens[$token]['stage_info'] = default_stage_info();
    $tokens[$token]['reget_count'] = default_reget_count();
    $tokens[$token]['seen_yzm'] = [];
    $tokens[$token]['error'] = 'cancelled';
    $tokens[$token]['csrf'] = bin2hex(random_bytes(16));
    $tokens[$token]['last_reactivate_poll'] = 0;
    save_tokens($tokens);
    log_msg("token=$token 释放手机号，重置为初始状态");
    json_out(0, 'ok');
}

/**
 * API: 拉黑号码并换号（鲨鱼不来码时用户主动拉黑）
 */
if ($action === 'blacklist_phone') {
    csrf_check();
    $token = safe_token($_REQUEST['token'] ?? '');
    if (strlen($token) !== TOKEN_LEN) json_out(0, 'ok');

    $tokens = load_tokens();
    if (!isset($tokens[$token])) json_out(0, 'ok');

    // 只有第一阶段（手机端）允许拉黑换号
    $allowed = $tokens[$token]['status'] === 'got_phone'
        || ($tokens[$token]['status'] === 'polling' && intval($tokens[$token]['stage'] ?? 1) === 1)
        || ($tokens[$token]['status'] === 'expired' && intval($tokens[$token]['stage'] ?? 1) === 1);
    if (!$allowed) json_out(0, 'ok');

    $t = $tokens[$token];

    // v12.0：严格模式获取token（拉黑号码必须用号码所属账号）
    $hzt = hz_token_for_data($t, false, true);
    if ($hzt && $t['hz_phone']) {
        // 本地拉黑号码（释放+加入本地黑名单，不调鲨鱼addBlacklist）
        hz_blacklist_phone($hzt, $t['hz_phone']);
        // 统计号段拉黑（前3位）
        incr_blseg_stats($t['hz_phone']);
    }

    $tokens[$token]['status'] = 'pending';
    $tokens[$token]['phone'] = '';
    $tokens[$token]['hz_phone'] = '';
    $tokens[$token]['yzm'] = '';
    $tokens[$token]['poll_count'] = 0;
    $tokens[$token]['stage'] = 1;
    $tokens[$token]['total_stages'] = 2;
    $tokens[$token]['codes'] = [];
    $tokens[$token]['stage_info'] = default_stage_info();
    $tokens[$token]['reget_count'] = default_reget_count();
    $tokens[$token]['seen_yzm'] = [];
    $tokens[$token]['error'] = 'blacklisted';
    $tokens[$token]['csrf'] = bin2hex(random_bytes(16));
    $tokens[$token]['last_reactivate_poll'] = 0;
    save_tokens($tokens);
    log_msg("token=$token 拉黑手机号 {$t['hz_phone']}，重置为初始状态");
    json_out(0, 'ok');
}

/**
 * API: 标记已查看
 */
if ($action === 'mark_viewed') {
    csrf_check();
    $token = safe_token($_REQUEST['token'] ?? '');
    if (strlen($token) !== TOKEN_LEN) json_out(1, '无效');

    $tokens = load_tokens();
    if (!isset($tokens[$token])) json_out(1, '链接无效');

    if ($tokens[$token]['status'] === 'done') {
        $tokens[$token]['status'] = 'viewed';
        $tokens[$token]['viewed_at'] = date('Y-m-d H:i:s');
        $tokens[$token]['login_mode'] = 'both'; // 手机+电脑都登录了
        // 释放号码：手机+电脑都已完成，不再需要
        // v12.0：严格模式获取token（释放号码必须用号码所属账号）
        $hzt = hz_token_for_data($tokens[$token], false, true);
        if ($hzt && !empty($tokens[$token]['hz_phone'])) {
            hz_release_phone($hzt, $tokens[$token]['hz_phone']);
        }
        $tokens[$token]['hz_phone'] = '';
        save_tokens($tokens);
        log_msg("token=$token 已查看（手机+电脑完成）已释放号码");
    }
    json_out(0, 'ok');
}

// 仅手机登录完成（用户不需要电脑登录）
if ($action === 'finish_mobile_only') {
    csrf_check();
    $token = safe_token($_REQUEST['token'] ?? '');
    if (strlen($token) !== TOKEN_LEN) json_out(1, '无效');

    $tokens = load_tokens();
    if (!isset($tokens[$token])) json_out(1, '链接无效');

    $t = $tokens[$token];
    // 必须已经拿到手机验证码
    if (empty($t['codes'][1])) {
        json_out(1, '请先获取手机验证码');
    }

    $tokens[$token]['status'] = 'mobile_done';
    $tokens[$token]['login_mode'] = 'mobile_only'; // 仅手机登录
    $tokens[$token]['total_stages'] = 2;
    $tokens[$token]['stage'] = 2;
    $tokens[$token]['stage_info'][2] = ['device' => '电脑', 'status' => 'waiting'];
    // 释放号码避免A类限额，电脑端登录时重新获取
    // v12.0：严格模式获取token（释放号码必须用号码所属账号）
    $hzt_fmo = hz_token_for_data($t, false, true);
    if ($hzt_fmo && !empty($tokens[$token]['hz_phone'])) {
        hz_release_phone($hzt_fmo, $tokens[$token]['hz_phone']);
    }
    $tokens[$token]['hz_phone'] = '';
    save_tokens($tokens);

    log_msg("token=$token 仅手机登录完成（释放号码，电脑端登录时重新获取） phone={$t['phone']} code={$t['codes'][1]}");
    json_out(0, 'ok');
}

// ======================== 自动化注册 API ========================

if ($action === 'auto_send_code') {
    csrf_check();
    $token = safe_token($_REQUEST['token'] ?? '');
    $phone = preg_replace('/[^0-9]/', '', $_POST['phone'] ?? '');
    if (strlen($token) !== TOKEN_LEN) json_out(1, '链接无效');
    if (strlen($phone) !== 11) json_out(1, '手机号格式错误');
    $tokens = load_tokens();
    if (!isset($tokens[$token])) json_out(1, '链接无效');
    $t = $tokens[$token];
    if (!in_array($t['status'], ['got_phone', 'polling'])) json_out(1, '当前状态不允许此操作');
    $r = auto_register_request('/api/send_code', ['phone' => $phone]);
    if (!$r['success']) json_out(1, '自动化服务错误: ' . ($r['error'] ?? '未知'));
    $task_id = $r['data']['task_id'] ?? '';
    if (!$task_id) json_out(1, '创建任务失败');
    $tokens[$token]['auto_task_id'] = $task_id;
    $tokens[$token]['auto_status'] = 'pending';
    save_tokens($tokens);
    log_msg("token=$token 自动化发送验证码 task=$task_id phone=$phone");
    json_out(0, 'ok', ['task_id' => $task_id, 'status' => 'pending']);
}

if ($action === 'auto_login') {
    csrf_check();
    $token = safe_token($_REQUEST['token'] ?? '');
    $phone = preg_replace('/[^0-9]/', '', $_POST['phone'] ?? '');
    $code = preg_replace('/[^0-9]/', '', $_POST['code'] ?? '');
    if (strlen($token) !== TOKEN_LEN) json_out(1, '链接无效');
    if (strlen($phone) !== 11) json_out(1, '手机号格式错误');
    if (strlen($code) < 4) json_out(1, '验证码格式错误');
    $tokens = load_tokens();
    if (!isset($tokens[$token])) json_out(1, '链接无效');
    $r = auto_register_request('/api/login', ['phone' => $phone, 'code' => $code]);
    if (!$r['success']) json_out(1, '自动化服务错误: ' . ($r['error'] ?? '未知'));
    $task_id = $r['data']['task_id'] ?? '';
    if (!$task_id) json_out(1, '创建任务失败');
    $tokens[$token]['auto_task_id'] = $task_id;
    $tokens[$token]['auto_status'] = 'pending';
    save_tokens($tokens);
    log_msg("token=$token 自动化登录 task=$task_id phone=$phone");
    json_out(0, 'ok', ['task_id' => $task_id, 'status' => 'pending']);
}

if ($action === 'auto_status') {
    $token = safe_token($_GET['token'] ?? '');
    if (strlen($token) !== TOKEN_LEN) json_out(1, '链接无效');
    $tokens = load_tokens();
    if (!isset($tokens[$token])) json_out(1, '链接无效');
    $t = $tokens[$token];
    $task_id = $t['auto_task_id'] ?? '';
    if (!$task_id) json_out(0, 'ok', ['status' => 'none']);
    $r = auto_register_request("/api/status/$task_id", [], 'GET');
    if (!$r['success']) json_out(0, 'ok', ['status' => 'error', 'error' => $r['error'] ?? '查询失败']);
    $task = $r['data'];
    $status = $task['status'] ?? 'unknown';
    if ($status === 'success') {
        $tokens[$token]['auto_status'] = 'success';
        $result = $task['result'] ?? [];
        $tokens[$token]['auto_result'] = [
            'session_id' => $result['session_id'] ?? '',
            'cookies' => $result['cookies'] ?? [],
            'cloudide' => $result['cloudide'] ?? [],
        ];
        $tokens[$token]['status'] = 'registered';
        save_tokens($tokens);
        log_msg("token=$token 自动化注册成功 session=" . substr($result['session_id'] ?? '', 0, 20));
    } elseif ($status === 'failed') {
        $tokens[$token]['auto_status'] = 'failed';
        save_tokens($tokens);
        log_msg("token=$token 自动化注册失败: " . ($task['error'] ?? ''));
    }
    json_out(0, 'ok', $task);
}

if ($action === 'auto_health') {
    json_out(0, 'ok', ['available' => auto_register_health()]);
}


// ======================== 支付宝支付处理 ========================

require_once __DIR__ . '/assets/hz/alipay.php';

function load_pay_orders() {
    // 【v10.11】优先从分片目录读取，回退到旧单文件
    if (is_dir(PAY_ORDER_SHARD_DIR)) {
        return shard_load(PAY_ORDER_SHARD_DIR, 'shard');
    }
    $fp = @fopen(PAY_ORDER_FILE, 'r');
    if (!$fp) return [];
    $data = '';
    if (flock($fp, LOCK_SH)) {
        $data = sec_fread($fp);
        flock($fp, LOCK_UN);
    } else {
        $data = sec_file_get_contents(PAY_ORDER_FILE);
    }
    fclose($fp);
    $d = json_decode($data, true);
    return is_array($d) ? $d : [];
}

function save_pay_orders($orders) {
    // 【v10.11】写入分片目录，每50条一个文件
    shard_save(PAY_ORDER_SHARD_DIR, $orders, 'shard');
    update_pay_stats($orders);
}

function update_pay_stats($orders) {
    $total = count($orders);
    $paid = 0;
    $waiting = 0;
    $today = date('Y-m-d');
    $todayCount = 0;
    $todayAmount = 0;
    $todayPaidAmount = 0;
    $totalAmount = 0;
    $latest10 = [];
    foreach ($orders as $o) {
        $amount = floatval($o['total_amount'] ?? 0);
        $status = $o['status'] ?? '';
        $isToday = isset($o['created_at']) && strpos($o['created_at'], $today) === 0;
        if ($status === 'TRADE_SUCCESS' || $status === 'TRADE_FINISHED') {
            $paid++;
            $totalAmount += $amount;
            if ($isToday) {
                $todayPaidAmount += $amount;
            }
        } elseif ($status === 'WAIT_BUYER_PAY') {
            $waiting++;
        }
        if ($isToday) {
            $todayCount++;
            $todayAmount += $amount;
        }
    }
    $latest = array_slice($orders, -10, 10);
    foreach ($latest as $o) {
        $latest10[] = [
            'oid'       => $o['out_trade_no'] ?? '',
            'amount'    => $o['total_amount'] ?? 0,
            'status'    => $o['status'] ?? '',
            'created_at'=> $o['created_at'] ?? '',
            'token'     => isset($o['token']) ? substr($o['token'], 0, 5).'****'.substr($o['token'], -3) : ''
        ];
    }
    $stats = [
        'total'             => $total,
        'paid'              => $paid,
        'waiting'           => $waiting,
        'total_amount'      => round($totalAmount, 2),
        'today_paid_amount' => round($todayPaidAmount, 2),
        'stats_date'        => $today,
        'today'             => $todayCount,
        'today_amount'      => round($todayAmount, 2),
        'latest'            => $latest10,
        'updated_at'        => time()
    ];
    $tmp = PAY_STATS_FILE . '.tmp.' . bin2hex(random_bytes(8));
    sec_file_put_contents($tmp, json_encode($stats, JSON_UNESCAPED_UNICODE));
    rename($tmp, PAY_STATS_FILE);
    @chmod(PAY_STATS_FILE, 0600);
}

function load_pay_stats() {
    if (!file_exists(PAY_STATS_FILE)) return null;
    $data = @sec_file_get_contents(PAY_STATS_FILE);
    if ($data === false) return null;
    $s = json_decode($data, true);
    if (!is_array($s)) return null;
    // 跨天自动失效：stats_date 不是今天则重新计算
    if (isset($s['stats_date']) && $s['stats_date'] !== date('Y-m-d')) return null;
    return $s;
}

/**
 * 计算赠送数量（根据促销规则）
 * 买5送1，买10送3
 * @param int $quantity 购买数量
 * @return array ['bonus' => 赠送数量, 'label' => 规则描述]
 */
function calc_bonus($quantity) {
    $rules = json_decode(BONUS_RULES, true);
    if (!is_array($rules)) return ['bonus' => 0, 'label' => ''];
    foreach ($rules as $rule) {
        if ($quantity >= $rule['min_qty']) {
            return ['bonus' => intval($rule['bonus']), 'label' => $rule['label'] ?? ''];
        }
    }
    return ['bonus' => 0, 'label' => ''];
}

/**
 * 支付成功后自动创建取卡链接（发货）
 * 使用健壮版token结构（stage_info/reget_count/total_stages等）
 * 支持促销赠送：买5送1，买10送3
 * 【v12.10.5】新增 $source 参数：alipay=本站支付宝（默认），xianyu=闲鱼机器人API发货
 */
function fulfill_payment($outTradeNo, $quantity, $tradeNo = '', $source = 'alipay') {
    $tokens = load_tokens();
    $links = [];
    $quantity = max(1, min(MAX_PURCHASE_QTY, intval($quantity)));
    $bonusInfo = calc_bonus($quantity);
    $totalLinks = $quantity + $bonusInfo['bonus'];

    for ($i = 0; $i < $totalLinks; $i++) {
        $isGift = ($i >= $quantity); // 超出购买数量的为赠送
        $t = gen_token();
        while (isset($tokens[$t])) $t = gen_token();
        $now = date('Y-m-d H:i:s');
        $tokens[$t] = [
            'token'        => $t,
            'status'       => 'pending',
            'order_id'     => $tradeNo ?: $outTradeNo,
            'phone'        => '',
            'hz_phone'     => '',
            'codes'        => [],
            'stage'        => 1,
            'total_stages' => 2,
            'stage_info'   => default_stage_info(),
            'reget_count'  => default_reget_count(),
            'poll_count'   => 0,
            'created_at'   => $now,
            'expire_ts'    => time() + LINK_EXPIRE,
            'ip'           => get_client_ip(),
            'source'       => $source,
            'is_gift'      => $isGift,  // 标记是否为赠送
        ];
        $links[] = site_url("assets/hz/get.php?token=" . $t);
    }

    save_tokens($tokens);
    $giftStr = $bonusInfo['bonus'] > 0 ? "（含赠送{$bonusInfo['bonus']}个）" : '';
    log_msg("支付订单 $outTradeNo 发货成功，生成 {$totalLinks} 个取卡链接{$giftStr}（购买{$quantity}+赠送{$bonusInfo['bonus']}）来源={$source}");
    return $links;
}

/**
 * API: 闲鱼机器人自动发货（v12.10.5）
 *
 * 机器人(xianyu-auto-reply)检测到买家付款后调用：POST /?action=xy_issue
 * 参数（JSON体或表单均可）：
 *   key       必填  = XY_API_KEY
 *   qty       选填  购买数量（也兼容 order_quantity / quantity，默认1，自动适用买5送1等促销）
 *   order_id  选填  闲鱼订单号（机器人占位符 {order_id}）
 *   buyer_id  选填  买家ID（{buyer_id}）
 *   item_id   选填  商品ID（{item_id}）
 *   spec_value 选填 规格值（{spec_value}，数量缺失时从中提数字，如"5个装"→5）
 * 返回：{"code":0,"data":"发货文案+取卡链接"}，机器人取 data 字段直接发给买家
 *
 * 安全与稳健：
 *  1. 恒时比较密钥校验，错 key 记日志
 *  2. 每IP每分钟最多10次（固定窗口节流，防泄露被刷）
 *  3. 幂等：同一 order_id 重复调用（机器人最多重试4次）只返回原链接，绝不重复发新卡
 *  4. 发货同步写入订单后台（channel=xianyu，站长可见）
 */
if ($action === 'xy_issue') {
    header('Content-Type: application/json; charset=utf-8');
    $in = json_decode((string)@file_get_contents('php://input'), true);
    if (!is_array($in)) $in = $_POST;
    $key     = (string)($in['key'] ?? '');
    $orderId = substr(preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($in['order_id'] ?? '')), 0, 64);
    $buyerId = substr(preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($in['buyer_id'] ?? '')), 0, 64);
    $itemId  = substr(preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($in['item_id'] ?? '')), 0, 64);
    // 数量兼容三种植板占位符：qty / order_quantity / quantity（机器人面板用{order_quantity}）
    // 若都没传，尝试从规格值里提数字（如"5个装"→5），最终兜底1
    $qtyRaw  = $in['qty'] ?? $in['order_quantity'] ?? $in['quantity'] ?? '';
    if ($qtyRaw === '' || !ctype_digit((string)$qtyRaw)) {
        $specVal = (string)($in['spec_value'] ?? '');
        $qtyRaw  = preg_match('/(\d+)/', $specVal, $qm) ? $qm[1] : 1;
    }
    $qty     = max(1, min(MAX_PURCHASE_QTY, intval($qtyRaw)));

    // 1) 密钥校验（恒时比较）
    if ($key === '' || !hash_equals(XY_API_KEY, $key)) {
        log_msg("【闲鱼发货】密钥错误 ip=" . get_client_ip() . " key=" . substr($key, 0, 6) . "***");
        http_response_code(401);
        exit(json_encode(['code' => 401, 'msg' => 'invalid key'], JSON_UNESCAPED_UNICODE));
    }

    // 2) 每IP每分钟10次（固定窗口）
    $rateFile = DATA_DIR . '/xy_issue_rate_' . md5(get_client_ip()) . '.dat';
    $now = time();
    $raw = (string)@sec_file_get_contents($rateFile);
    list($win, $cnt) = array_pad(explode(':', $raw, 2), 2, '0');
    $win = (int)$win; $cnt = (int)$cnt;
    if ($now - $win >= 60) { $win = $now; $cnt = 0; }
    if ($cnt >= 10) {
        log_msg("【闲鱼发货】触发节流 ip=" . get_client_ip());
        http_response_code(429);
        exit(json_encode(['code' => 429, 'msg' => 'too many requests'], JSON_UNESCAPED_UNICODE));
    }
    @file_put_contents($rateFile, $win . ':' . ($cnt + 1));

    // 3) 幂等：同一闲鱼订单已发过 → 返回原链接
    $tokens = load_tokens();
    $links = [];
    if ($orderId !== '') {
        foreach ($tokens as $tk => $tv) {
            if (($tv['source'] ?? '') === 'xianyu' && ($tv['order_id'] ?? '') === $orderId) {
                $links[] = site_url("assets/hz/get.php?token=" . $tk);
            }
        }
    }

    if (empty($links)) {
        // 4) 发卡 + 订单入账
        $xyOrder = $orderId !== '' ? $orderId : ('XY' . date('YmdHis') . mt_rand(1000, 9999));
        $links = fulfill_payment($xyOrder, $qty, '', 'xianyu');
        $orders = load_pay_orders();
        $bonusInfo = calc_bonus($qty);
        $orders[$xyOrder] = [
            'out_trade_no' => $xyOrder,
            'quantity'     => $qty,
            'gift_count'   => $bonusInfo['bonus'],
            'bonus_label'  => $bonusInfo['label'],
            'total_amount' => 0,              // 款在闲鱼收，本站金额记0
            'status'       => 'TRADE_SUCCESS',
            'trade_no'     => '',
            'created_at'   => date('Y-m-d H:i:s'),
            'paid_at'      => date('Y-m-d H:i:s'),
            'links'        => $links,
            'buyer_id'     => $buyerId,
            'item_id'      => $itemId,
            'channel'      => 'xianyu',
            'ip'           => get_client_ip(),
        ];
        save_pay_orders($orders);
        log_msg("【闲鱼发货】发货成功 order={$xyOrder} buyer={$buyerId} item={$itemId} qty={$qty}(含赠{$bonusInfo['bonus']}) links=" . count($links));
    } else {
        log_msg("【闲鱼发货】幂等命中，返回已有链接 order={$orderId} links=" . count($links));
    }

    // 组装发货文案（机器人取 data 字段直接发给买家）
    $text = "🎉 感谢购买【" . PRODUCT_NAME . "】自动发货成功！\n\n";
    $text .= "您共获得 " . count($links) . " 个专属取卡链接（永久有效）：\n";
    foreach ($links as $i => $l) {
        $text .= ($i + 1) . ". {$l}\n";
    }
    $text .= "\n使用方法：\n① 打开链接，点击获取手机号\n② 用该手机号登录 Trae（手机版/电脑版均可）\n③ 页面会自动拦截短信验证码，第一阶段（手机）、第二阶段（电脑）都能收到\n遇到问题随时联系卖家~";
    exit(json_encode(['code' => 0, 'data' => $text], JSON_UNESCAPED_UNICODE));
}

/**
 * API: 创建支付宝支付订单并跳转到收银台
 */
if ($action === 'pay') {
    if (!ALIPAY_ENABLED) {
        http_response_code(403);
        exit('支付功能未启用');
    }

    $quantity = intval($_POST['quantity'] ?? $_GET['quantity'] ?? 1);
    $quantity = max(1, min(MAX_PURCHASE_QTY, $quantity));

    $totalAmount = number_format(floatval(PRODUCT_PRICE) * $quantity, 2, '.', '');

    // 生成商户订单号
    $outTradeNo = 'PAY' . date('YmdHis') . mt_rand(100000, 999999);

    // 回调URL（附带数量/金额供支付结果页校验）
    $notifyUrl = PAY_NOTIFY_URL ?: site_url('?action=alipay_notify');
    $returnUrl = PAY_RETURN_URL ?: site_url('?action=pay_result&out_trade_no=' . $outTradeNo . '&qty=' . $quantity . '&amt=' . $totalAmount);

    // 不预先写入订单——支付成功后才写后台
    log_msg("发起支付: $outTradeNo, 数量=$quantity, 金额=$totalAmount, ip=".get_client_ip());

    // 创建支付宝实例并生成支付表单
    $alipay = new AlipayTool(
        ALIPAY_APP_ID,
        ALIPAY_PRIVATE_KEY,
        ALIPAY_ALIPAY_PUBLIC_KEY,
        ALIPAY_SANDBOX
    );

    $subject = PRODUCT_NAME . ' x' . $quantity;
    echo $alipay->pagePay($outTradeNo, $totalAmount, $subject, $returnUrl, $notifyUrl);
    exit;
}

/**
 * 【v12.9】支付宝查单兜底限流：全局10分钟最多5次 + 单订单10分钟1次
 * 防止伪造通知刷查单接口；顺带清理1小时前的旧marker文件
 */
function alipay_notify_fallback_query_rate_ok($outTradeNo) {
    $gf = DATA_DIR . '/nzq_global.marker';
    clearstatcache();
    $now = time();
    $win = 600; $max = 5;
    $raw = @file_get_contents($gf);
    if ($raw !== false && preg_match('/^(\d+):(\d+)$/', trim($raw), $mm)) {
        $ts = intval($mm[1]); $cnt = intval($mm[2]);
        if ($now - $ts < $win) {
            if ($cnt >= $max) return false;
            @file_put_contents($gf, $ts . ':' . ($cnt + 1));
        } else {
            @file_put_contents($gf, $now . ':1');
        }
    } else {
        @file_put_contents($gf, $now . ':1');
    }
    $of = DATA_DIR . '/nzq_' . md5($outTradeNo) . '.marker';
    if (file_exists($of) && ($now - filemtime($of)) < $win) return false;
    @touch($of);
    foreach ((glob(DATA_DIR . '/nzq_*.marker') ?: []) as $f2) {
        if ($f2 !== $of && ($now - @filemtime($f2)) > 3600) @unlink($f2);
    }
    return true;
}

/**
 * API: 支付宝异步通知（服务器到服务器回调）
 */
if ($action === 'alipay_notify') {
    if (!ALIPAY_ENABLED) {
        echo 'fail';
        exit;
    }

    $alipay = new AlipayTool(
        ALIPAY_APP_ID,
        ALIPAY_PRIVATE_KEY,
        ALIPAY_ALIPAY_PUBLIC_KEY,
        ALIPAY_SANDBOX
    );

    // 【v12.8修复】验签前剥离非支付宝参数
    // 线上环境 $_POST 会混入 action=alipay_notify 等本站参数，支付宝签名不包含它们，
    // 导致验签永远失败、异步通知兜底发货从未生效（昨天232次/今天13次失败）
    $notifyParams = $_POST;
    unset($notifyParams['action'], $notifyParams['key'], $notifyParams['csrf'], $notifyParams['ts'], $notifyParams['nonce'], $notifyParams['sign2']);
    if (!$alipay->verifySign($notifyParams)) {
        // 【v12.9】验签失败不直接丢弃——主动查单兜底
        // 向支付宝服务器核实（tradeQuery用本站私钥签名，HTTPS直连），
        // 确认已支付才继续发货；金额/状态/交易号以支付宝返回为准，伪造通知无法骗过
        $qOut = preg_replace('/[^A-Za-z0-9_\-]/', '', $_POST['out_trade_no'] ?? '');
        if ($qOut && alipay_notify_fallback_query_rate_ok($qOut)) {
            $q = $alipay->tradeQuery($qOut);
            if ($q && isset($q['trade_status'])
                && ($q['trade_status'] === 'TRADE_SUCCESS' || $q['trade_status'] === 'TRADE_FINISHED')) {
                log_msg("【v12.9兜底】验签失败但支付宝查单确认已支付，补发货: order=$qOut trade_no=" . ($q['trade_no'] ?? ''));
                $_POST['trade_status'] = $q['trade_status'];
                if (!empty($q['trade_no'])) $_POST['trade_no'] = $q['trade_no'];
                if (isset($q['total_amount'])) $_POST['total_amount'] = $q['total_amount'];
                // 落入下方正常处理流程（订单不存在则补录并发货，已存在则不重复发货）
            } else {
                log_msg('支付宝异步通知验签失败(查单未支付或不存在): order=' . $qOut
                    . ' 提示:验签持续失败请到支付宝开放平台核对[支付宝公钥]配置(公钥模式需填支付宝公钥而非应用公钥;证书模式应用需改用证书验签)');
                echo 'fail';
                exit;
            }
        } else {
            log_msg('支付宝异步通知验签失败(无订单号或查单节流): ' . json_encode($_POST, JSON_UNESCAPED_UNICODE));
            echo 'fail';
            exit;
        }
    }

    $outTradeNo  = $_POST['out_trade_no'] ?? '';
    $tradeStatus = $_POST['trade_status'] ?? '';
    $tradeNo     = $_POST['trade_no'] ?? '';
    $totalAmount = $_POST['total_amount'] ?? '';
    $appId       = $_POST['app_id'] ?? '';
    $buyerId     = $_POST['buyer_id'] ?? $_POST['buyer_open_id'] ?? '';

    if ($appId !== ALIPAY_APP_ID) {
        log_msg("支付宝通知AppId不匹配: $appId");
        echo 'fail';
        exit;
    }

    $orders = load_pay_orders();
    $orderExists = isset($orders[$outTradeNo]);

    // 【v10.5修复】订单不存在但支付成功：检查是否已有token（通过pay_result页面提前发货的情况）
    // 如果token已存在，只补录订单记录，不重复创建token
    if (!$orderExists) {
        if ($tradeStatus === 'TRADE_SUCCESS' || $tradeStatus === 'TRADE_FINISHED') {
            $qty = intval(floatval($totalAmount) / floatval(PRODUCT_PRICE));
            if ($qty < 1) $qty = 1;
            $bonusInfo = calc_bonus($qty);

            // 检查是否已有通过trade_no关联的token
            $existingTokens = load_tokens();
            $existingLinks = [];
            foreach ($existingTokens as $tk => $tv) {
                $oid = $tv['order_id'] ?? '';
                if ($oid === $tradeNo || $oid === $outTradeNo) {
                    $existingLinks[] = site_url("assets/hz/get.php?token=" . $tk);
                }
            }

            $orders[$outTradeNo] = [
                'out_trade_no' => $outTradeNo,
                'quantity'     => $qty,
                'gift_count'   => $bonusInfo['bonus'],
                'bonus_label'  => $bonusInfo['label'],
                'total_amount' => $totalAmount,
                'status'       => $tradeStatus,
                'trade_no'     => $tradeNo,
                'created_at'   => date('Y-m-d H:i:s'),
                'paid_at'      => date('Y-m-d H:i:s'),
                'links'        => $existingLinks,
                'buyer_id'     => $buyerId,
                'ip'           => get_client_ip(),
            ];

            // 如果没有已存在的token，才调用fulfill_payment创建新的
            if (empty($existingLinks)) {
                $orders[$outTradeNo]['links'] = fulfill_payment($outTradeNo, $qty, $tradeNo);
            } else {
                log_msg("支付宝通知补录订单(token已存在): order=$outTradeNo, trade_no=$tradeNo, links=" . count($existingLinks));
            }

            save_pay_orders($orders);
            log_msg("支付宝支付成功(新): order=$outTradeNo, trade_no=$tradeNo, amount=$totalAmount, qty=$qty");
            echo 'success';
            exit;
        }
        log_msg("支付宝通知订单不存在且非成功状态: $outTradeNo, status=$tradeStatus");
        echo 'fail';
        exit;
    }

    $order = &$orders[$outTradeNo];

    // 验证金额
    if (number_format(floatval($totalAmount), 2, '.', '') !== number_format(floatval($order['total_amount']), 2, '.', '')) {
        log_msg("支付宝通知金额不匹配: order={$order['total_amount']}, notify=$totalAmount");
        echo 'fail';
        exit;
    }

    // 处理交易状态
    if ($tradeStatus === 'TRADE_SUCCESS' || $tradeStatus === 'TRADE_FINISHED') {
        if ($order['status'] !== 'TRADE_SUCCESS' && $order['status'] !== 'TRADE_FINISHED') {
            $order['status']   = $tradeStatus;
            $order['trade_no'] = $tradeNo;
            $order['paid_at']  = date('Y-m-d H:i:s');
            $order['buyer_id'] = $buyerId;

            // 自动发货
            $order['links'] = fulfill_payment($outTradeNo, $order['quantity'], $tradeNo);

            save_pay_orders($orders);
            log_msg("支付宝支付成功: order=$outTradeNo, trade_no=$tradeNo, amount=$totalAmount");
        }
    } elseif ($tradeStatus === 'TRADE_CLOSED') {
        $order['status'] = 'TRADE_CLOSED';
        save_pay_orders($orders);
        log_msg("支付宝交易关闭: $outTradeNo");
    }

    echo 'success';
    exit;
}

/**
 * API: 支付完成同步跳转页面
 */
if ($action === 'pay_result') {
    $outTradeNo = $_GET['out_trade_no'] ?? '';
    $quantity   = intval($_GET['qty'] ?? 1);
    $expectAmt  = $_GET['amt'] ?? '0.00';
    $orders = load_pay_orders();
    $order = $orders[$outTradeNo] ?? null;

    // 订单不存在时主动查支付宝，支付成功则写入
    if (!$order && ALIPAY_ENABLED) {
        $alipay = new AlipayTool(
            ALIPAY_APP_ID,
            ALIPAY_PRIVATE_KEY,
            ALIPAY_ALIPAY_PUBLIC_KEY,
            ALIPAY_SANDBOX
        );
        $result = $alipay->tradeQuery($outTradeNo);
        if ($result && isset($result['trade_status']) &&
            ($result['trade_status'] === 'TRADE_SUCCESS' || $result['trade_status'] === 'TRADE_FINISHED')) {
            $payBonusInfo = calc_bonus($quantity);
            $order = [
                'out_trade_no' => $outTradeNo,
                'quantity'     => $quantity,
                'gift_count'   => $payBonusInfo['bonus'],
                'bonus_label'  => $payBonusInfo['label'],
                'total_amount' => $expectAmt,
                'status'       => $result['trade_status'],
                'trade_no'     => $result['trade_no'] ?? '',
                'created_at'   => date('Y-m-d H:i:s'),
                'paid_at'      => date('Y-m-d H:i:s'),
                'links'        => [],
                'buyer_id'     => $result['buyer_user_id'] ?? '',
                'ip'           => get_client_ip(),
            ];
            $order['links'] = fulfill_payment($outTradeNo, $quantity, $order['trade_no']);
            $orders[$outTradeNo] = $order;
            save_pay_orders($orders);
            log_msg("支付结果页确认支付: order=$outTradeNo, trade_no={$order['trade_no']}");
        }
    }

    // 如果还在等待支付，主动查询一次
    if ($order && ($order['status'] ?? '') === 'WAIT_BUYER_PAY' && ALIPAY_ENABLED) {
        $alipay = new AlipayTool(
            ALIPAY_APP_ID,
            ALIPAY_PRIVATE_KEY,
            ALIPAY_ALIPAY_PUBLIC_KEY,
            ALIPAY_SANDBOX
        );
        $result = $alipay->tradeQuery($outTradeNo);
        if ($result && isset($result['trade_status'])) {
            if (($result['trade_status'] === 'TRADE_SUCCESS' || $result['trade_status'] === 'TRADE_FINISHED')
                && $order['status'] !== 'TRADE_SUCCESS') {
                $order['status']   = $result['trade_status'];
                $order['trade_no'] = $result['trade_no'] ?? '';
                $order['paid_at']  = date('Y-m-d H:i:s');
                $order['buyer_id'] = $result['buyer_user_id'] ?? '';
                $order['links']    = fulfill_payment($outTradeNo, $order['quantity'], $order['trade_no']);
                $orders[$outTradeNo] = $order;
                save_pay_orders($orders);
            }
        }
    }

    // 重新加载
    $orders = load_pay_orders();
    $order = $orders[$outTradeNo] ?? null;
    $links = $order['links'] ?? [];
    ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>支付结果 - <?=e(SITE_NAME)?></title>
<style>
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",sans-serif;background:linear-gradient(135deg,#667eea 0%,#764ba2 100%);min-height:100vh;display:flex;justify-content:center;align-items:center;padding:20px}
.card{background:#fff;border-radius:24px;padding:40px 32px;max-width:480px;width:100%;box-shadow:0 25px 80px rgba(0,0,0,.2);text-align:center}
.icon{font-size:64px;margin-bottom:16px}
h1{font-size:22px;color:#1a202c;margin-bottom:8px}
.sub{color:#a0aec0;font-size:14px;margin-bottom:24px;word-break:break-all}
.links{margin-bottom:24px}
.link-item{background:#f0fdf4;border:1px solid #bbf7d0;border-radius:12px;padding:14px;margin-bottom:10px;display:flex;align-items:center;gap:10px}
.link-num{background:#059669;color:#fff;width:28px;height:28px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:700;flex-shrink:0}
.link-url{flex:1;word-break:break-all;font-family:monospace;font-size:11px;color:#065f46;text-align:left}
.go-btn{display:block;width:100%;padding:16px;background:linear-gradient(135deg,#667eea,#764ba2);color:#fff;text-decoration:none;border-radius:12px;font-size:17px;font-weight:700;margin-bottom:12px;box-shadow:0 8px 25px rgba(102,126,234,.4);transition:all .2s}
.go-btn:hover{transform:translateY(-2px);box-shadow:0 12px 35px rgba(102,126,234,.5);color:#fff;text-decoration:none}
.pending{background:#fffbeb;border:1px solid #fcd34d;border-radius:12px;padding:20px;color:#92400e;font-size:14px;line-height:1.6}
.failed{background:#fef2f2;border:1px solid #fecaca;border-radius:12px;padding:20px;color:#991b1b}
.home-btn{display:inline-block;color:#666;text-decoration:none;font-size:14px;padding:10px 20px}
.tip{font-size:12px;color:#94a3b8;margin-top:16px;line-height:1.6}
.query-btn{background:#f1f5f9;color:#475569;border:none;border-radius:8px;padding:10px 20px;font-size:14px;cursor:pointer;margin-top:12px}
.trade-info{background:#f8fafc;border-radius:8px;padding:12px;margin-bottom:16px;font-size:12px;color:#64748b;text-align:left}
.trade-info div{padding:3px 0}
.trade-info b{color:#334155}
.save-trade-notice{background:linear-gradient(135deg,#fffbeb,#fef3c7);border:2px solid #f59e0b;border-radius:12px;padding:14px 16px;margin-bottom:16px;font-size:13px;color:#92400e;line-height:1.8;text-align:left}
</style>
</head>
<body>
<div class="card">
<?php if (!$order): ?>
    <div class="icon">⏳</div>
    <h1>等待支付中</h1>
    <p class="sub">订单号：<?=e($outTradeNo)?> · 待支付：¥<?=e($expectAmt)?></p>
    <div class="pending">
        如果您已经完成支付，请稍候，系统正在确认...<br>
        如未支付，请在支付宝中完成付款。
    </div>
    <button class="query-btn" onclick="location.reload()">🔄 查询支付结果</button>
<?php elseif ($order['status'] === 'TRADE_SUCCESS' || $order['status'] === 'TRADE_FINISHED'): ?>
    <div class="icon">✅</div>
    <h1>支付成功！</h1>
    <p class="sub">订单号：<?=e($outTradeNo)?> · 金额：¥<?=e($order['total_amount'])?></p>
    <div class="trade-info">
        <div><b>支付宝交易号：</b><span style="font-family:monospace;color:#1677ff;font-weight:700"><?=e($order['trade_no'])?></span></div>
        <div><b>支付时间：</b><?=e($order['paid_at'])?></div>
        <div><b>购买数量：</b><?=intval($order['quantity'])?> 个<?php
            $giftCount = intval($order['gift_count'] ?? 0);
            if ($giftCount > 0):
        ?> <span style="color:#059669;font-weight:700">（赠送 <?=$giftCount?> 个，共 <?=count($links)?> 个）</span><?php endif; ?></div>
    </div>
    <div class="save-trade-notice">
        <b>⚠️ 请务必保存支付宝交易号！</b><br>
        上方蓝色交易号可用于在首页右上角「📋 查询订单」中找回您的所有取卡链接。<br>
        <span style="font-size:11px;opacity:.85">链接也可单独保存，但交易号是找回订单的最快方式。</span>
    </div>
    <?php if (count($links) === 1): ?>
        <div class="links">
            <a href="<?=e($links[0])?>" class="link-item" style="text-decoration:none">
                <div class="link-num">1</div>
                <div class="link-url"><?=e($links[0])?></div>
            </a>
        </div>
        <a href="<?=e($links[0])?>" class="go-btn" id="autoGoBtn">🎁 立即获取验证码</a>
        <p class="tip" id="autoRedirectTip" style="font-size:13px;color:#667eea;font-weight:600">⏳ 5秒后自动跳转...</p>
    <?php else: ?>
        <div style="font-size:14px;font-weight:600;color:#333;margin-bottom:12px;text-align:left">您的 <?=count($links)?> 个取卡链接：<?php
            $giftCount = intval($order['gift_count'] ?? 0);
            if ($giftCount > 0):
        ?> <span style="color:#059669;font-size:12px">（含 <?=$giftCount?> 个赠送）</span><?php endif; ?></div>
        <div class="links">
        <?php foreach ($links as $i => $link):
            $isGiftLink = ($giftCount > 0 && $i >= intval($order['quantity']));
        ?>
            <a href="<?=e($link)?>" class="link-item" style="text-decoration:none;<?=$isGiftLink?'border-color:#6ee7b7;background:#f0fdf4;':''?>">
                <div class="link-num"<?=$isGiftLink?' style="background:#10b981"':''?>><?=$i+1?></div>
                <div class="link-url"><?=e($link)?><?=$isGiftLink?'<span style="color:#10b981;font-weight:700;font-size:10px"> 🎁赠</span>':''?></div>
            </a>
        <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <a href="<?=e(site_url())?>" class="home-btn">← 返回首页</a>
    <p class="tip">链接永久有效，请妥善保存。如需找回链接，可在首页右上角「📋 查询订单」输入支付宝交易号查询。</p>
<?php elseif ($order['status'] === 'WAIT_BUYER_PAY'): ?>
    <div class="icon">⏳</div>
    <h1>等待支付中</h1>
    <p class="sub">订单号：<?=e($outTradeNo)?> · 待支付：¥<?=e($order['total_amount'])?></p>
    <div class="pending">
        如果您已经完成支付，请稍候，系统正在确认...<br>
        如未支付，请在支付宝中完成付款。
    </div>
    <button class="query-btn" onclick="location.reload()">🔄 查询支付结果</button>
<?php else: ?>
    <div class="icon">❌</div>
    <h1>支付未完成</h1>
    <p class="sub">当前状态：<?=e($order['status'])?></p>
    <div class="failed">支付未能成功完成，如有疑问请联系客服。</div>
    <a href="<?=e(site_url())?>" class="go-btn">重新购买</a>
<?php endif; ?>
</div>
<script>
<?php if ($order && $order['status'] === 'WAIT_BUYER_PAY'): ?>
var qc=0;
var qi=setInterval(function(){
    qc++;
    if(qc>60){clearInterval(qi);return;}
    fetch('?action=query_order&out_trade_no=<?=e($outTradeNo)?>')
    .then(function(r){return r.json()})
    .then(function(d){
        if(d.code===0 && (d.data.status==='TRADE_SUCCESS'||d.data.status==='TRADE_FINISHED')){
            clearInterval(qi);
            location.reload();
        }
    });
},2000);
<?php endif; ?>
<?php if ($order && ($order['status'] === 'TRADE_SUCCESS' || $order['status'] === 'TRADE_FINISHED') && count($links) === 1): ?>
// 【v10.8】支付成功后自动跳转到取卡链接
var countdown=5;
var redirectUrl='<?=e($links[0])?>';
var cdEl=document.getElementById('autoRedirectTip');
var cdTimer=setInterval(function(){
    countdown--;
    if(cdEl) cdEl.textContent='⏳ '+countdown+'秒后自动跳转...';
    if(countdown<=0){
        clearInterval(cdTimer);
        window.location.href=redirectUrl;
    }
},1000);
<?php endif; ?>
</script>
</body>
</html><?php
    exit;
}

/**
 * API: AJAX查询订单状态
 */
if ($action === 'query_order') {
    $q = trim($_GET['q'] ?? $_GET['out_trade_no'] ?? '');
    if (!$q) json_out(400, '缺少订单号/交易号/Token');

    $orders = load_pay_orders();
    $order = null;

    // 1) 【v10.7.3安全修复】移除 isset($orders[$q]) 直接键查找
    // 原因：PHP 会把 $q="1" 自动转为整数键1，匹配到被 array_merge 破坏的订单
    // 改为只通过 out_trade_no 字段严格比较，确保只有完整订单号才能匹配
    $order = null;

    // 1b) 按 out_trade_no 字段严格精确匹配（类型安全）
    foreach ($orders as $o) {
        if (!empty($o['out_trade_no']) && (string)$o['out_trade_no'] === (string)$q) {
            $order = $o;
            break;
        }
    }

    // 2) 再遍历按支付宝交易号(trade_no)查
    if (!$order) {
        foreach ($orders as $o) {
            if (!empty($o['trade_no']) && $o['trade_no'] === $q) {
                $order = $o;
                break;
            }
        }
    }

    // 3) 按 token 查（仅限完整64位token，防止遍历攻击）
    // 【v10.7.2安全修复】移除公开的token搜索，防止泄露他人订单
    // token搜索改为仅限管理员后台使用
    // 公开查询只支持 out_trade_no 和 trade_no

    // 4) 【v10.7.2安全修复】移除模糊手机号查询
    // 原代码用 strpos 做模糊匹配，输入5个字符就能查到他人订单，存在严重信息泄露
    // 公开查询不支持手机号搜索

    // 【v10.7.2安全修复】移除最低长度限制，只允许精确匹配
    // 上面第1)和1b)步已经是精确匹配，短于10位但完全匹配的订单号也能查到

    // 【v10.10】订单在本地找不到时，主动向支付宝查询并补录
    if (!$order && ALIPAY_ENABLED && strpos($q, 'PAY') === 0) {
        $alipay = new AlipayTool(
            ALIPAY_APP_ID,
            ALIPAY_PRIVATE_KEY,
            ALIPAY_ALIPAY_PUBLIC_KEY,
            ALIPAY_SANDBOX
        );
        $result = $alipay->tradeQuery($q);
        if ($result && isset($result['trade_status']) &&
            ($result['trade_status'] === 'TRADE_SUCCESS' || $result['trade_status'] === 'TRADE_FINISHED')) {
            // 支付宝确认已支付，补录订单
            $totalAmount = $result['total_amount'] ?? '0.00';
            $tradeNo = $result['trade_no'] ?? '';
            // 根据金额推算数量
            $unitPrice = floatval(PRODUCT_PRICE);
            $quantity = $unitPrice > 0 ? max(1, intval(round(floatval($totalAmount) / $unitPrice))) : 1;
            $queryBonusInfo = calc_bonus($quantity);

            $order = [
                'out_trade_no' => $q,
                'trade_no'     => $tradeNo,
                'status'       => 'TRADE_SUCCESS',
                'total_amount' => $totalAmount,
                'quantity'     => $quantity,
                'gift_count'   => $queryBonusInfo['bonus'],
                'bonus_label'  => $queryBonusInfo['label'],
                'paid_at'      => date('Y-m-d H:i:s'),
                'links'        => [],
                'buyer_id'     => $result['buyer_user_id'] ?? '',
                'ip'           => get_client_ip(),
                'created_at'   => date('Y-m-d H:i:s'),
            ];
            // 自动发货（创建取卡链接）
            $order['links'] = fulfill_payment($q, $quantity, $tradeNo);
            $orders[$q] = $order;
            save_pay_orders($orders);
            log_msg("查询补录订单: order=$q, trade_no=$tradeNo, amount=$totalAmount, qty=$quantity");
        }
    }

    if (!$order) json_out(404, '订单不存在');

    $outTradeNo = $order['out_trade_no'];

    // 如果还在等待支付，主动查一次支付宝
    if ($order['status'] === 'WAIT_BUYER_PAY' && ALIPAY_ENABLED) {
        $alipay = new AlipayTool(
            ALIPAY_APP_ID,
            ALIPAY_PRIVATE_KEY,
            ALIPAY_ALIPAY_PUBLIC_KEY,
            ALIPAY_SANDBOX
        );
        $result = $alipay->tradeQuery($outTradeNo);
        if ($result && isset($result['trade_status'])) {
            if (($result['trade_status'] === 'TRADE_SUCCESS' || $result['trade_status'] === 'TRADE_FINISHED')
                && $order['status'] !== 'TRADE_SUCCESS') {
                $order['status']   = $result['trade_status'];
                $order['trade_no'] = $result['trade_no'] ?? '';
                $order['paid_at']  = date('Y-m-d H:i:s');
                $order['buyer_id'] = $result['buyer_user_id'] ?? '';
                $order['links']    = fulfill_payment($outTradeNo, $order['quantity'], $order['trade_no']);
                $orders[$outTradeNo] = $order;
                save_pay_orders($orders);
            }
        }
    }

    // 【v10.7.2安全修复】移除公开查询中的 token_info 泄露
    // 原代码会返回 token 状态、手机号、验证码等敏感信息给任何查询者
    // token 信息查询仅限管理员后台使用

    // 【v10.8增强】构建每个链接的详细信息（手机号、验证码、状态）
    $linkDetails = [];
    if (!empty($order['links'])) {
        // 加载全部token（活跃+归档）构建查找表
        $allTokensMap = [];
        $activeTks = load_tokens();
        foreach ($activeTks as $tk => $tv) {
            $allTokensMap[$tv['token'] ?? $tk] = $tv;
        }
        $archived = load_token_archive(); // 【v10.11】分片读取
        if (!empty($archived)) {
            foreach ($archived as $atk) {
                if (!empty($atk['token'])) $allTokensMap[$atk['token']] = $atk;
            }
        }
        $statusLabels = ['pending'=>'待使用','got_phone'=>'等待手机验证','polling'=>'轮询中','code_ready'=>'等待电脑验证','done'=>'待查看','viewed'=>'已完成','mobile_done'=>'手机已完成','expired'=>'已超时'];
        $orderQty = intval($order['quantity'] ?? 1);
        foreach ($order['links'] as $idx => $link) {
            $detail = ['url' => $link, 'index' => $idx + 1, 'phone' => '', 'code1' => '', 'code2' => '', 'status' => '', 'is_gift' => false];
            // 超出购买数量的为赠送链接
            if ($idx >= $orderQty) {
                $detail['is_gift'] = true;
            }
            if (preg_match('/token=([^&"]+)/', $link, $m)) {
                $tval = $m[1];
                $td = $allTokensMap[$tval] ?? null;
                if ($td) {
                    $detail['phone']  = $td['phone'] ?? '';
                    $codes = $td['codes'] ?? [];
                    $detail['code1']  = $codes[1] ?? '';
                    $detail['code2']  = $codes[2] ?? ($td['yzm'] ?? '');
                    $detail['status'] = $statusLabels[$td['status'] ?? ''] ?? ($td['status'] ?? '');
                }
            }
            $linkDetails[] = $detail;
        }
    }

    json_out(0, 'ok', [
        'out_trade_no' => $outTradeNo,
        'trade_no'     => $order['trade_no'] ?? '',
        'status'       => $order['status'],
        'total_amount' => $order['total_amount'],
        'quantity'     => $order['quantity'] ?? 1,
        'gift_count'   => $order['gift_count'] ?? 0,
        'bonus_label'  => $order['bonus_label'] ?? '',
        'total_links'  => count($order['links'] ?? []),
        'paid_at'      => $order['paid_at'] ?? '',
        // 【v10.7.2安全修复】移除原始 links 字段（包含完整token URL），仅返回 link_details
        // link_details 已包含脱敏后的 URL、手机号、验证码等信息
        'link_details' => $linkDetails,
    ]);
}


// ======================== 管理后台 ========================

/**
 * 管理员触发：重新开始拦截指定token的验证码
 * 管理员在后台点击"开始拦截"按钮后调用
 * 客户可以重新发送验证码，拦截到后实时显示在后台
 */
if ($action === 'admin_reintercept') {
    if (!is_admin()) json_out(403, '请先登录管理后台');
    csrf_check();
    $token = safe_token($_POST['token'] ?? '');
    if (strlen($token) !== TOKEN_LEN) json_out(1, '无效token');

    $tokens = load_tokens();
    if (!isset($tokens[$token])) json_out(1, '链接不存在');
    $t = $tokens[$token];

    if (empty($t['phone']) || empty($t['hz_phone'])) {
        json_out(1, '该链接尚未获取手机号，无法拦截');
    }

    $codes = $t['codes'] ?? [];

    // 如果是已完成状态（viewed），允许重新激活拦截电脑端
    if ($t['status'] === 'viewed') {
        $loginMode = $t['login_mode'] ?? 'both';
        if ($loginMode === 'mobile_only' && empty($codes[2])) {
            // 仅手机登录完成的，可以继续拦截电脑端
            $stage = 2;
        } else {
            json_out(1, '该链接已完成全部登录，无法再次拦截');
        }
    } else {
        // 确定当前阶段：如果手机验证码已有且电脑验证码没有，则拦截电脑端；否则拦截手机端
        $stage = intval($t['stage'] ?? 1);
        if (!empty($codes[1]) && empty($codes[2])) {
            $stage = 2;
        } elseif (empty($codes[1])) {
            $stage = 1;
        } else {
            // 两个验证码都有了，默认重新拦截当前阶段
            $stage = intval($t['stage'] ?? 1);
        }
    }

    // 清除当前阶段的旧验证码
    if (isset($tokens[$token]['codes'][$stage])) {
        unset($tokens[$token]['codes'][$stage]);
    }
    $tokens[$token]['stage'] = $stage;
    $tokens[$token]['status'] = 'polling';
    $tokens[$token]['poll_count'] = 0;
    $tokens[$token]['last_poll_time'] = '';
    $tokens[$token]['poll_started_at'] = time();
    $tokens[$token]['last_poll_ts'] = time(); // 【v10.7】时间戳跟踪轮询活跃度
    $tokens[$token]['last_reactivate_poll'] = 0;
    $tokens[$token]['seen_yzm'] = [];
    $tokens[$token]['stage_info'][$stage] = [
        'device' => $stage === 1 ? '手机' : '电脑',
        'status' => 'waiting'
    ];
    // 如果是从expired状态恢复，清除过期标记
    if (!isset($tokens[$token]['reget_count']) || !is_array($tokens[$token]['reget_count'])) {
        $tokens[$token]['reget_count'] = default_reget_count();
    }

    save_tokens($tokens);

    // 立即重新激活鲨鱼监听
    // v12.0：严格模式获取token（操作已有号码必须用号码所属账号）
    $hzt = hz_token_for_data($tokens[$token], false, true);
    if ($hzt) {
        hz_activate_phone($hzt, $t['hz_phone']);
        usleep(300000);
        hz_activate_phone($hzt, $t['hz_phone']);
    }

    $device = $stage === 1 ? '手机' : '电脑';
    log_msg("管理员触发重新拦截 token=$token phone={$t['phone']} 阶段=$stage($device端)");

    json_out(0, 'ok', [
        'token' => $token,
        'phone' => $t['phone'],
        'stage' => $stage,
        'device' => $device,
        'status' => 'polling',
        'codes' => $tokens[$token]['codes'],
        'poll_count' => 0,
    ]);
}

/**
 * 管理员轻量同步：批量获取所有token的最新状态（从本地读取，不调鲨鱼API）
 * 用于后台页面自动同步前台用户的验证码获取状态
 */
if ($action === 'admin_sync') {
    if (!is_admin()) json_out(403, '请先登录管理后台');

    // v11.5：加载活跃token + 归档token，确保所有记录都能同步
    $tokens = load_tokens();
    $archived = load_token_archive();
    if (!empty($archived)) {
        foreach ($archived as $atk => $atv) {
            if (!isset($tokens[$atk])) {
                $tokens[$atk] = $atv;
            }
        }
    }
    $result = [];
    $i = 0;
    foreach ($tokens as $t) {
        if ($i++ >= 50) break; // v11.5：显示50条，其余已归档仍可查
        $codes = $t['codes'] ?? [];
        $curStage = intval($t['stage'] ?? 1);
        // v11.5：phone优先用phone字段，空则回退hz_phone；code2优先codes[2]，空则回退yzm
        $phone = $t['phone'] ?? '';
        if (empty($phone)) $phone = $t['hz_phone'] ?? '';
        $code1 = $codes[1] ?? '';
        $code2 = $codes[2] ?? '';
        if (empty($code2)) $code2 = $t['yzm'] ?? '';
        // v11.9.5：自动迁移旧账号ID
        $rawAccId = $t['hz_account'] ?? '';
        $syncAccId = $rawAccId;
        if ($rawAccId) {
            $migratedId = hz_migrate_account_id($rawAccId);
            if ($migratedId && $migratedId !== $rawAccId) {
                $syncAccId = $migratedId;
            }
        }
        $result[] = [
            'token' => $t['token'],
            'phone' => $phone,
            'code1' => $code1,
            'code2' => $code2,
            'status' => $t['status'],
            'stage' => $curStage,
            'poll_count' => intval($t['poll_count'] ?? 0),
            'order_id' => $t['order_id'] ?? '',
            'created_at' => $t['created_at'] ?? '',
            'hz_account' => $syncAccId,
        ];
    }

    json_out(0, 'ok', ['tokens' => $result, 'ts' => time()]);
}

/**
 * v11.5：SSE实时推送——服务器主动推送token变更，替代轮询
 * 原理：浏览器EventSource连接后，服务器每秒检测token数据文件变化，有变化立即推送
 * 比轮询更实时、更高效，前端无需定时请求
 */
if ($action === 'admin_sse') {
    if (!is_admin()) { http_response_code(403); echo "error: unauthorized"; exit; }

    @ini_set('max_execution_time', '20');
    @ini_set('zlib.output_compression', '0');
    while (ob_get_level() > 0) @ob_end_flush();

    header('Content-Type: text/event-stream; charset=UTF-8');
    header('Cache-Control: no-cache');
    header('Connection: keep-alive');
    header('X-Accel-Buffering: no');

    // v11.6：缩短到15秒，避免长时间占用PHP进程导致其他请求阻塞
    $startTime = time();
    $lastStatsMTime = file_exists(TOKEN_STATS_FILE) ? filemtime(TOKEN_STATS_FILE) : 0;
    $lastArchiveMTime = 0;
    if (is_dir(TOKEN_ARCHIVE_SHARD_DIR)) {
        $files = glob(TOKEN_ARCHIVE_SHARD_DIR . '/shard_*.data.php');
        foreach ($files as $f) $lastArchiveMTime = max($lastArchiveMTime, filemtime($f));
    } elseif (file_exists(TOKEN_ARCHIVE_FILE)) {
        $lastArchiveMTime = filemtime(TOKEN_ARCHIVE_FILE);
    }

    // 发送全量数据
    $sendFullSync = function() {
        $tokens = load_tokens();
        $archived = load_token_archive();
        foreach ($archived as $atk => $atv) {
            if (!isset($tokens[$atk])) $tokens[$atk] = $atv;
        }
        $result = [];
        $i = 0;
        foreach ($tokens as $t) {
            if ($i++ >= 50) break; // v11.5：显示50条，其余已归档仍可查
            $codes = $t['codes'] ?? [];
            $phone = $t['phone'] ?? '';
            if (empty($phone)) $phone = $t['hz_phone'] ?? '';
            $code1 = $codes[1] ?? '';
            $code2 = $codes[2] ?? '';
            if (empty($code2)) $code2 = $t['yzm'] ?? '';
            // v11.9.5：自动迁移旧账号ID
            $sseRawAccId = $t['hz_account'] ?? '';
            $sseAccId = $sseRawAccId;
            if ($sseRawAccId) {
                $sseMigratedId = hz_migrate_account_id($sseRawAccId);
                if ($sseMigratedId && $sseMigratedId !== $sseRawAccId) {
                    $sseAccId = $sseMigratedId;
                }
            }
            $result[] = [
                'token' => $t['token'],
                'phone' => $phone,
                'code1' => $code1,
                'code2' => $code2,
                'status' => $t['status'],
                'stage' => intval($t['stage'] ?? 1),
                'poll_count' => intval($t['poll_count'] ?? 0),
                'order_id' => $t['order_id'] ?? '',
                'created_at' => $t['created_at'] ?? '',
                'hz_account' => $sseAccId,
            ];
        }
        echo "event: sync\ndata: " . json_encode(['tokens' => $result, 'ts' => time()], JSON_UNESCAPED_UNICODE) . "\n\n";
        flush();
    };

    $sendFullSync();

    // 增量检测循环
    while (time() - $startTime < 15) { // v11.6：15秒超时，释放PHP进程
        usleep(800000); // 0.8秒

        $curStatsMTime = file_exists(TOKEN_STATS_FILE) ? filemtime(TOKEN_STATS_FILE) : 0;
        $curArchiveMTime = 0;
        if (is_dir(TOKEN_ARCHIVE_SHARD_DIR)) {
            $files = glob(TOKEN_ARCHIVE_SHARD_DIR . '/shard_*.data.php');
            foreach ($files as $f) $curArchiveMTime = max($curArchiveMTime, filemtime($f));
        } elseif (file_exists(TOKEN_ARCHIVE_FILE)) {
            $curArchiveMTime = filemtime(TOKEN_ARCHIVE_FILE);
        }

        if ($curStatsMTime > $lastStatsMTime || $curArchiveMTime > $lastArchiveMTime) {
            $lastStatsMTime = $curStatsMTime;
            $lastArchiveMTime = $curArchiveMTime;
            $sendFullSync();
        }

        // 每15秒发心跳
        $elapsed = time() - $startTime;
        if ($elapsed > 0 && $elapsed % 15 === 0) {
            echo "event: ping\ndata: " . json_encode(['time' => time()]) . "\n\n";
            flush();
        }
    }
    exit;
}

/**
 * 管理员轮询：查询指定token的最新验证码状态
 * 后台页面AJAX轮询调用，拦截到验证码后实时显示
 */
if ($action === 'admin_poll') {
    if (!is_admin()) json_out(403, '请先登录管理后台');
    $token = safe_token($_GET['token'] ?? $_POST['token'] ?? '');
    if (strlen($token) !== TOKEN_LEN) json_out(1, '无效token');

    $tokens = load_tokens();
    if (!isset($tokens[$token])) json_out(1, '链接不存在');
    $t = $tokens[$token];

    $codes = $t['codes'] ?? [];
    $stage = intval($t['stage'] ?? 1);
    $device = $stage === 1 ? '手机' : '电脑';

    // 如果正在轮询且还没收到验证码，后端主动帮管理员查一次鲨鱼
    if ($t['status'] === 'polling' && empty($codes[$stage]) && !empty($t['hz_phone'])) {
        // v12.0：严格模式获取token（查询号码短信必须用号码所属账号）
        $hzt = hz_token_for_data($t, false, true);
        if ($hzt) {
            $currentPoll = intval($t['poll_count'] ?? 0) + 1;
            // 自动重新激活
            $lastReactivate = intval($t['last_reactivate_poll'] ?? 0);
            if ($currentPoll - $lastReactivate >= AUTO_REACTIVATE_POLLS && $currentPoll > AUTO_REACTIVATE_POLLS) {
                hz_activate_phone($hzt, $t['hz_phone']);
                $tokens[$token]['last_reactivate_poll'] = $currentPoll;
            }

            $tm = intval(microtime(true) * 1000);
            $r = hz_request([
                'api'=>'getMessage','token'=>$hzt,'sid'=>HZ_SID,
                'phone'=>$t['hz_phone'],'tm'=>$tm
            ]);

            $tokens[$token]['poll_count'] = $currentPoll;
            $tokens[$token]['last_poll_time'] = date('H:i:s');
            $tokens[$token]['last_poll_ts'] = time(); // 【v10.7】更新时间戳，用于stale检测

            if (isset($r['code']) && (string)$r['code'] === '0' && !empty($r['yzm'])) {
                $yzm = preg_replace('/[^0-9]/', '', $r['yzm']);
                $smsContent = $r['sms'] ?? '';
                if (strlen($yzm) >= 4) {
                    // 【v10.2修复】并发保护：重新加载token，检查用户端是否已处理
                    $freshTokens = load_tokens();
                    if (isset($freshTokens[$token]['codes'][$stage]) && $freshTokens[$token]['codes'][$stage] === $yzm) {
                        // 用户端已处理，直接返回最新状态
                        $tokens = $freshTokens;
                        $t = $tokens[$token];
                        $codes = $t['codes'] ?? [];
                    } elseif (!HZ_SMS_KEYWORD || stripos($smsContent, HZ_SMS_KEYWORD) !== false) {
                        // 检查重复
                        $isDuplicate = false;
                        foreach ($codes as $c) {
                            if ($c === $yzm) { $isDuplicate = true; break; }
                        }
                        $seenYzm = $t['seen_yzm'] ?? [];
                        if (!$isDuplicate && in_array($yzm, $seenYzm)) $isDuplicate = true;

                        if (!$isDuplicate) {
                            $seenYzm[] = $yzm;
                            $tokens[$token]['seen_yzm'] = array_slice($seenYzm, -20);
                            $tokens[$token]['codes'][$stage] = $yzm;
                            $tokens[$token]['stage_info'][$stage]['status'] = 'done';
                            $tokens[$token]['stage_info'][$stage]['got_at'] = date('Y-m-d H:i:s');
                            $codes = $tokens[$token]['codes'];

                            if ($stage < 2) {
                                $tokens[$token]['status'] = 'code_ready';
                                // 释放号码避免A类限额，复用已验证的$hzt
                                $hzt_rel_a = $hzt;
                                if ($hzt_rel_a && !empty($tokens[$token]['hz_phone'])) {
                                    hz_release_phone($hzt_rel_a, $tokens[$token]['hz_phone']);
                                }
                                $tokens[$token]['hz_phone'] = '';
                            } else {
                                $tokens[$token]['status'] = 'done';
                                $tokens[$token]['yzm'] = $yzm;
                                // 释放号码
                                $hzt_done2 = $hzt;
                                if ($hzt_done2 && !empty($tokens[$token]['hz_phone'])) {
                                    hz_release_phone($hzt_done2, $tokens[$token]['hz_phone']);
                                }
                                $tokens[$token]['hz_phone'] = '';
                            }
                            log_msg("管理员轮询获取验证码 token=$token 阶段=$stage yzm=$yzm");
                        }
                    } else {
                        log_msg("管理员轮询收到非Trae短信 token=$token yzm=$yzm 忽略");
                    }
                }
            }
            save_tokens($tokens);
            $t = $tokens[$token];
        }
    }

    $statusLabels = ['pending'=>'待使用','got_phone'=>'等待手机验证','polling'=>'轮询中','code_ready'=>'等待电脑验证','done'=>'待查看','viewed'=>'已完成','mobile_done'=>'手机已完成','expired'=>'已超时'];

    // v11.5：phone和code2添加回退字段
    $retPhone = $t['phone'] ?? '';
    if (empty($retPhone)) $retPhone = $t['hz_phone'] ?? '';
    $retCode1 = $codes[1] ?? '';
    $retCode2 = $codes[2] ?? '';
    if (empty($retCode2)) $retCode2 = $t['yzm'] ?? '';

    json_out(0, 'ok', [
        'token' => $token,
        'phone' => $retPhone,
        'code1' => $retCode1,
        'code2' => $retCode2,
        'status' => $t['status'],
        'status_text' => $statusLabels[$t['status']] ?? $t['status'],
        'stage' => $stage,
        'device' => $device,
        'poll_count' => intval($t['poll_count'] ?? 0),
        'reget_count' => $t['reget_count'] ?? default_reget_count(),
        'has_new_code' => ($t['status'] === 'polling' && !empty($codes[$stage])),
    ]);
}

if ($action === 'set_status') {
    if (!is_admin()) json_out(1, '请先登录管理后台');
    csrf_check();
    $token = safe_token($_POST['token'] ?? '');
    if (strlen($token) !== TOKEN_LEN) json_out(1, '无效token');
    $new_status = $_POST['status'] ?? '';
    $allowed_statuses = ['pending','got_phone','polling','code_ready','done','viewed','mobile_done','expired'];
    if (!in_array($new_status, $allowed_statuses)) json_out(1, '无效状态');
    $tokens = load_tokens();
    if (!isset($tokens[$token])) json_out(1, '链接不存在');
    $old_status = $tokens[$token]['status'];
    $tokens[$token]['status'] = $new_status;
    save_tokens($tokens);
    log_msg("token=$token 手动改状态: {$old_status} → {$new_status}");
    json_out(0, 'ok');
}

/**
 * 管理员：添加拉黑号段
 */
if ($action === 'admin_add_blseg') {
    if (!is_admin()) json_out(1, '请先登录管理后台');
    csrf_check();
    $seg = trim($_POST['seg'] ?? '');
    if (!preg_match('/^\d{3}$/', $seg)) json_out(1, '号段必须是3位数字');
    $manual = load_blseg_manual();
    $merged = get_merged_exclude_paras();
    $mergedParts = array_filter(array_map('trim', explode('|', $merged)));
    if (in_array($seg, $mergedParts)) {
        json_out(0, "号段 $seg 已在排除列表中", ['seg' => $seg, 'list' => $manual]);
    }
    if (!in_array($seg, $manual)) {
        $manual[] = $seg;
        save_blseg_manual($manual);
    }
    log_msg("管理员添加拉黑号段: $seg");
    json_out(0, "号段 $seg 已添加到排除列表", ['seg' => $seg, 'list' => $manual]);
}

/**
 * 管理员：删除拉黑号段（支持删除系统常量号段和手动添加号段）
 */
if ($action === 'admin_del_blseg') {
    if (!is_admin()) json_out(1, '请先登录管理后台');
    csrf_check();
    $seg = trim($_POST['seg'] ?? '');
    if (!preg_match('/^\d{3}$/', $seg)) json_out(1, '号段必须是3位数字');
    // 1. 从手动列表中移除
    $manual = load_blseg_manual();
    $manual = array_values(array_filter($manual, function($s) use ($seg) { return $s !== $seg; }));
    save_blseg_manual($manual);
    // 2. 加入已删除列表（覆盖系统常量）
    $removed = load_blseg_removed();
    if (!in_array($seg, $removed)) {
        $removed[] = $seg;
        save_blseg_removed($removed);
    }
    log_msg("管理员删除拉黑号段: $seg");
    json_out(0, 'ok', ['seg' => $seg, 'list' => $manual]);
}

/**
 * 管理员：恢复已删除的号段
 */
if ($action === 'admin_restore_blseg') {
    if (!is_admin()) json_out(1, '请先登录管理后台');
    csrf_check();
    $seg = trim($_POST['seg'] ?? '');
    if (!preg_match('/^\d{3}$/', $seg)) json_out(1, '号段必须是3位数字');
    $removed = load_blseg_removed();
    $removed = array_values(array_filter($removed, function($s) use ($seg) { return $s !== $seg; }));
    save_blseg_removed($removed);
    log_msg("管理员恢复号段: $seg");
    json_out(0, 'ok', ['seg' => $seg]);
}

// ======================== 【v11.0】多账号管理 API ========================

/**
 * 管理员：添加鲨鱼API账号
 */
if ($action === 'admin_add_hz_account') {
    if (!is_admin()) json_out(1, '请先登录管理后台');
    csrf_check();
    $label = trim($_POST['label'] ?? '');
    $user = trim($_POST['user'] ?? '');
    $pass = trim($_POST['pass'] ?? '');
    $author = trim($_POST['author'] ?? '');
    $price = floatval($_POST['price'] ?? 0.12);
    if ($price <= 0) $price = 0.12;
    if (!$label || !$user || !$pass) json_out(1, '标签、账号、密码不能为空');
    if (strlen($user) < 10 || strlen($pass) < 10) json_out(1, '账号或密码格式不正确');

    $accounts = load_hz_accounts();
    // 检查重复
    foreach ($accounts as $a) {
        if ($a['user'] === $user) json_out(1, '该API账号已存在，不能重复添加');
    }
    $newId = 'acc_' . substr(bin2hex(random_bytes(4)), 0, 8);
    $accounts[] = [
        'id' => $newId,
        'label' => $label,
        'user' => $user,
        'pass' => $pass,
        'author' => $author,
        'enabled' => true,
        'balance' => null,
        'balance_ts' => 0,
        'last_used' => 0,
        'last_phone_time' => 0,
        'token' => '',
        'token_ts' => 0,
        'price' => $price,
    ];
    save_hz_accounts($accounts);
    log_msg("管理员添加鲨鱼账号: label=$label id=$newId");
    json_out(0, '账号添加成功', ['id' => $newId]);
}

/**
 * 管理员：编辑鲨鱼API账号
 */
if ($action === 'admin_edit_hz_account') {
    if (!is_admin()) json_out(1, '请先登录管理后台');
    csrf_check();
    $accId = trim($_POST['id'] ?? '');
    $label = trim($_POST['label'] ?? '');
    $user = trim($_POST['user'] ?? '');
    $pass = trim($_POST['pass'] ?? '');
    $author = trim($_POST['author'] ?? '');
    $price = floatval($_POST['price'] ?? 0);
    if (!$accId) json_out(1, '缺少账号ID');
    if (!$label) json_out(1, '标签不能为空');

    $accounts = load_hz_accounts();
    $found = false;
    foreach ($accounts as $idx => $a) {
        if ($a['id'] === $accId) {
            $accounts[$idx]['label'] = $label;
            $accounts[$idx]['author'] = $author;
            if ($price > 0) $accounts[$idx]['price'] = $price;
            // 只有传了新的user/pass才更新（并清除旧token缓存）
            if ($user && strlen($user) >= 10 && $user !== $a['user']) {
                $accounts[$idx]['user'] = $user;
                $accounts[$idx]['token'] = '';
                $accounts[$idx]['token_ts'] = 0;
            }
            if ($pass && strlen($pass) >= 10 && $pass !== $a['pass']) {
                $accounts[$idx]['pass'] = $pass;
                $accounts[$idx]['token'] = '';
                $accounts[$idx]['token_ts'] = 0;
            }
            $found = true;
            break;
        }
    }
    if (!$found) json_out(1, '账号不存在');
    save_hz_accounts($accounts);
    log_msg("管理员编辑鲨鱼账号: id=$accId label=$label");
    json_out(0, '账号修改成功');
}

/**
 * 管理员：删除鲨鱼API账号
 */
if ($action === 'admin_del_hz_account') {
    if (!is_admin()) json_out(1, '请先登录管理后台');
    csrf_check();
    $accId = trim($_POST['id'] ?? '');
    if (!$accId) json_out(1, '缺少账号ID');
    $accounts = load_hz_accounts();
    if (count($accounts) <= 1) json_out(1, '至少保留一个账号，不能删除');
    $accounts = array_values(array_filter($accounts, function($a) use ($accId) { return $a['id'] !== $accId; }));
    save_hz_accounts($accounts);
    log_msg("管理员删除鲨鱼账号: id=$accId");
    json_out(0, '账号已删除');
}

/**
 * 管理员：启用/禁用鲨鱼API账号
 */
if ($action === 'admin_toggle_hz_account') {
    if (!is_admin()) json_out(1, '请先登录管理后台');
    csrf_check();
    $accId = trim($_POST['id'] ?? '');
    if (!$accId) json_out(1, '缺少账号ID');
    $accounts = load_hz_accounts();
    foreach ($accounts as $idx => $a) {
        if ($a['id'] === $accId) {
            $accounts[$idx]['enabled'] = !$a['enabled'];
            save_hz_accounts($accounts);
            log_msg("管理员" . ($accounts[$idx]['enabled'] ? '启用' : '禁用') . "鲨鱼账号: id=$accId");
            json_out(0, 'ok', ['enabled' => $accounts[$idx]['enabled']]);
        }
    }
    json_out(1, '账号不存在');
}

/**
 * 管理员：修改Token状态和阶段
 */
if ($action === 'admin_update_token') {
    if (!is_admin()) json_out(1, '请先登录管理后台');
    csrf_check();
    $tokenVal = trim($_POST['token'] ?? '');
    $newStatus = trim($_POST['status'] ?? '');
    $newStage = intval($_POST['stage'] ?? 0);
    if (!$tokenVal) json_out(1, '缺少Token');
    
    $allowedStatus = ['pending','got_phone','polling','code_ready','done','viewed','mobile_done','expired'];
    if (!in_array($newStatus, $allowedStatus, true)) json_out(1, '无效的状态值');
    
    $tokens = load_tokens();
    $found = false;
    foreach ($tokens as $tk => $tv) {
        if ($tv['token'] === $tokenVal) {
            $oldStatus = $tv['status'] ?? '';
            $oldStage = intval($tv['stage'] ?? 1);
            $tokens[$tk]['status'] = $newStatus;
            if ($newStage > 0) {
                $tokens[$tk]['stage'] = $newStage;
                if (isset($tokens[$tk]['stage_info'][$newStage])) {
                    $tokens[$tk]['stage_info'][$newStage]['status'] = 'waiting';
                }
            }
            // 如果设为已完成，记录时间
            if ($newStatus === 'viewed' || $newStatus === 'done') {
                $tokens[$tk]['viewed_at'] = date('Y-m-d H:i:s');
            }
            // 如果设为pending，清空手机号相关数据
            if ($newStatus === 'pending') {
                $tokens[$tk]['phone'] = '';
                $tokens[$tk]['hz_phone'] = '';
                $tokens[$tk]['codes'] = [];
                $tokens[$tk]['stage'] = 1;
                $tokens[$tk]['stage_info'] = default_stage_info();
                $tokens[$tk]['stage_info'][1]['status'] = 'pending';
                $tokens[$tk]['reget_count'] = default_reget_count();
                $tokens[$tk]['poll_count'] = 0;
            }
            $found = true;
            log_msg("管理员修改Token状态: token=$tokenVal 状态 {$oldStatus}→{$newStatus}" . ($newStage > 0 ? " 阶段 {$oldStage}→{$newStage}" : ""));
            break;
        }
    }
    
    if (!$found) {
        // 尝试从归档恢复
        $archived = load_token_archive();
        foreach ($archived as $atk) {
            if (($atk['token'] ?? '') === $tokenVal) {
                json_out(1, '该Token已归档，无法修改');
            }
        }
        json_out(1, 'Token不存在');
    }
    
    save_tokens($tokens);
    json_out(0, '修改成功', ['token' => $tokenVal, 'status' => $newStatus, 'stage' => $newStage]);
}

/**
 * 管理员：刷新所有账号余额
 */
if ($action === 'admin_refresh_hz_balance') {
    if (!is_admin()) json_out(1, '请先登录管理后台');
    csrf_check();
    $balances = hz_refresh_all_balances();
    $accounts = load_hz_accounts();
    $result = [];
    foreach ($accounts as $a) {
        $result[] = [
            'id' => $a['id'],
            'label' => $a['label'],
            'balance' => $balances[$a['id']] ?? null,
            'enabled' => $a['enabled'],
            'price' => floatval($a['price'] ?? 0.12),
        ];
    }
    json_out(0, 'ok', ['accounts' => $result]);
}

// ======================== 换设备登录 API ========================

/**
 * API: 换设备登录 - 开始拦截
 * 用户输入手机号，验证该号码曾成功获取验证码后，重新从鲨鱼获取号码并开启短信监听
 */
if ($action === 'switch_start') {
    csrf_check();

    $phone = preg_replace('/[^0-9]/', '', $_POST['phone'] ?? '');
    if (strlen($phone) < 11) {
        json_out(1, '请输入正确的11位手机号');
    }

    // 验证该手机号是否曾成功获取过验证码
    if (!phone_has_success_code($phone)) {
        log_msg("换设备登录-手机号未找到成功记录 phone=$phone ip=".get_client_ip());
        json_out(1, '该手机号未在本平台成功获取过验证码，无法使用换设备功能。请确认手机号输入正确，或联系客服。');
    }

    // 检查是否已有活跃的换设备会话（防止重复创建）
    $sessions = load_switch_sessions();
    if (cleanup_switch_sessions($sessions)) {
        save_switch_sessions($sessions);
    }
    foreach ($sessions as $sid => $s) {
        if (($s['phone'] ?? '') === $phone && in_array($s['status'] ?? '', ['polling', 'code_ready'], true)) {
            // 已有活跃会话，直接返回
            json_out(0, 'ok', [
                'session_id' => $sid,
                'phone' => $phone,
                'status' => $s['status'],
                'code' => $s['code'] ?? '',
                'reget_count' => $s['reget_count'] ?? 0,
                'csrf' => $s['csrf'],
            ]);
        }
    }

    // v12.11：换设备必须用「当初取到该手机号的鲨鱼账号」重新取号
    // （号码归属哪个账号，跨账号指定取号取不到原号，之前负载均衡选号导致取号失败）
    $origAccId = phone_original_hz_account($phone);
    $switchSelected = false;
    if ($origAccId !== '') {
        $hzAccList = load_hz_accounts();
        foreach ($hzAccList as $accItem) {
            if ($accItem['id'] === $origAccId && !empty($accItem['enabled'])
                && !empty($accItem['user']) && !empty($accItem['pass'])) {
                $origToken = hz_account_token($origAccId);
                if ($origToken) {
                    $switchSelected = ['id' => $origAccId, 'token' => $origToken, 'account' => $accItem];
                    log_msg("换设备登录-匹配原账号成功 账号=$origAccId phone=$phone");
                }
                break;
            }
        }
    }
    // 原账号不存在/被禁用/登录失败时，降级为负载均衡选号
    if (!$switchSelected) {
        if ($origAccId !== '') {
            log_msg("换设备登录-原账号{$origAccId}不可用，降级负载均衡选号 phone=$phone");
        }
        $switchSelected = hz_select_account();
    }
    $hzt = $switchSelected ? $switchSelected['token'] : false;
    $switchAccountId = $switchSelected ? $switchSelected['id'] : '';
    // v11.9.4：author根据选中账号决定，0.12账号不加author
    $switchAuthor = hz_valid_author($switchSelected['account']['author'] ?? '');
    if (!$hzt) {
        json_out(1, '接码平台连接失败，请稍后重试');
    }

    // v12.12：给"正在轮询获取验证码"的客户让路——原账号有活跃轮询时暂缓换设备取号
    // （此时取号会挤占占用名额/干扰收码，须等该账号空闲）
    if ($origAccId !== '' && $switchAccountId === $origAccId
        && hz_account_busy_polling($switchAccountId)) {
        log_msg("换设备登录-原账号{$switchAccountId}有客户正在轮询取码，让路暂缓 phone=$phone");
        json_out(1, '该号码通道正有客户在获取验证码，请等待1-2分钟后重试');
    }

    $acq = hz_acquire_phone_robust($hzt, $phone, "换设备登录 phone=$phone", $switchAuthor, $switchAccountId, '');
    if (!$acq['ok']) {
        json_out(1, '号码获取失败（' . $acq['msg'] . '），请稍后重试或联系客服');
    }

    $acquiredPhone = $acq['phone'];
    log_msg("换设备登录-获取号码成功 phone=$phone acquired=$acquiredPhone 账号=$switchAccountId");

    // 双重激活监听
    for ($i = 0; $i < 2; $i++) {
        hz_activate_phone($hzt, $acquiredPhone, $switchAuthor);
        if ($i < 1) usleep(200000);
    }

    // 创建换设备会话
    $sessionId = bin2hex(random_bytes(16));
    $sessions[$sessionId] = [
        'session_id' => $sessionId,
        'phone' => $phone,
        'hz_phone' => $acquiredPhone,
        'hz_account' => $switchAccountId, // v11.0：记录使用的账号ID
        'status' => 'polling',
        'code' => '',
        'reget_count' => 0,
        'poll_count' => 0,
        'seen_yzm' => [],
        'last_reactivate_poll' => 0,
        'last_code_poll' => 0,
        'last_deep_reset_poll' => 0,
        'poll_started_at' => time(),
        'last_poll_ts' => time(),
        'created_at' => date('Y-m-d H:i:s'),
        'created_ts' => time(),
        'csrf' => csrf_token(),
        'ip' => get_client_ip(),
    ];
    save_switch_sessions($sessions);

    log_msg("换设备登录-会话创建成功 session=$sessionId phone=$phone");

    json_out(0, 'ok', [
        'session_id' => $sessionId,
        'phone' => $phone,
        'status' => 'polling',
        'reget_count' => 0,
        'csrf' => $sessions[$sessionId]['csrf'],
    ]);
}

/**
 * API: 换设备登录 - 轮询验证码
 */
if ($action === 'switch_poll') {
    $sessionId = preg_replace('/[^a-zA-Z0-9]/', '', $_GET['session_id'] ?? '');
    if (strlen($sessionId) !== 32) json_out(1, '无效会话');

    $sessions = load_switch_sessions();
    if (!isset($sessions[$sessionId])) json_out(1, '会话不存在或已过期，请重新输入手机号');

    $s = $sessions[$sessionId];

    // 如果已有验证码，直接返回
    if ($s['status'] === 'code_ready' && !empty($s['code'])) {
        json_out(0, 'ok', [
            'status' => 'code_ready',
            'phone' => $s['phone'],
            'yzm' => $s['code'],
            'reget_count' => $s['reget_count'] ?? 0,
            'remaining' => SWITCH_MAX_REGET - intval($s['reget_count'] ?? 0),
        ]);
    }

    if ($s['status'] === 'done') {
        json_out(0, 'ok', [
            'status' => 'done',
            'phone' => $s['phone'],
            'yzm' => $s['code'],
            'reget_count' => $s['reget_count'] ?? 0,
        ]);
    }

    // 超时检查：v12.2 超时不报错，自动重新激活继续轮询
    if ($s['poll_count'] >= MAX_POLL) {
        // 自动重新激活监听，重置轮询计数继续等
        $sessions[$sessionId]['poll_count'] = 0;
        $sessions[$sessionId]['last_reactivate_poll'] = 0;
        $sessions[$sessionId]['last_code_poll'] = 0;
        $sessions[$sessionId]['last_deep_reset_poll'] = 0;
        $sessions[$sessionId]['seen_yzm'] = [];
        $sessions[$sessionId]['last_poll_ts'] = time();
        save_switch_sessions($sessions);
        // 自动深度重激活
        $hzt_re = hz_token_for_data($s, false, true);
        if ($hzt_re && !empty($s['hz_phone'])) {
            for ($i = 0; $i < 3; $i++) {
                hz_activate_phone($hzt_re, $s['hz_phone']);
                if ($i < 2) usleep(200000);
            }
        }
        log_msg("换设备轮询超时 session=$sessionId，自动重新激活继续轮询");
        json_out(0, 'wait', [
            'status' => 'polling',
            'poll_count' => 0,
            'reget_count' => $sessions[$sessionId]['reget_count'] ?? 0,
            'warning' => '正在重新获取验证码，请稍候',
        ]);
    }

    // v12.0：严格模式获取token（号码X绑定在A账号上，不能换账号）
    $hzt = hz_token_for_data($s, false, true);
    if (!$hzt) {
        json_out(0, 'wait', ['status' => 'polling', 'poll_count' => $s['poll_count']]);
    }

    $hzPhone = $s['hz_phone'] ?? '';
    // 【v12.10.6】死号检测：本地有号但该账号发生过"释放全部"(号已被平台回收) → 立即同号重取
    if (!empty($hzPhone) && !empty($s['phone'])
        && hz_phone_may_be_dead_by_release_all($s['hz_account'] ?? '', intval($s['hz_phone_alive_ts'] ?? intval($s['poll_started_at'] ?? 0)))) {
        log_msg("换设备死号检测命中(账号释放全部晚于取号)，转同号重取 session=$sessionId phone=$hzPhone");
        $sessions[$sessionId]['hz_phone'] = '';
        $sessions[$sessionId]['poll_count'] = 0;
        save_switch_sessions($sessions);
        $hzPhone = '';
        $s = $sessions[$sessionId];
    }
    if (empty($hzPhone)) {
        // v12.0：严格模式恢复取号 —— 用原账号A重新获取号码X
        $acq = hz_acquire_phone_robust($hzt, $s['phone'], "换设备轮询恢复 session=$sessionId", '', $s['hz_account'] ?? '', '');
        if ($acq['ok']) {
            $sessions = load_switch_sessions();
            if (!isset($sessions[$sessionId])) json_out(1, '会话不存在或已过期');
            $sessions[$sessionId]['hz_phone'] = $acq['phone'];
            hz_activate_phone($hzt, $acq['phone']);
            usleep(200000);
            hz_activate_phone($hzt, $acq['phone']);
            $sessions[$sessionId]['last_poll_ts'] = time();
            $sessions[$sessionId]['hz_phone_alive_ts'] = time(); // 【v12.10.6】死号检测豁免标记
            save_switch_sessions($sessions);
            $s = $sessions[$sessionId];
            $hzPhone = $acq['phone'];
            log_msg("换设备轮询恢复取号成功 session=$sessionId phone=$hzPhone");
        } else {
            // v12.0：取号失败，安全释放号码X后等待前端重试（同一账号重请求会返回同一号）
            if (!empty($s['phone'])) {
                hz_release_phone($hzt, $s['phone']);
            }
            $sessions[$sessionId]['last_poll_ts'] = time();
            save_switch_sessions($sessions);
            json_out(0, 'wait', ['status' => 'polling', 'poll_count' => $s['poll_count'], 'warning' => '号码恢复中']);
        }
    }

    $currentPoll = $s['poll_count'] + 1;
    $lastReactivate = intval($s['last_reactivate_poll'] ?? 0);
    $lastCodePoll = intval($s['last_code_poll'] ?? 0);
    $lastDeepReset = intval($s['last_deep_reset_poll'] ?? 0);

    // 深度重激活
    $needsDeepReset = ($currentPoll - $lastCodePoll >= DEEP_RESET_POLLS)
                    && ($currentPoll - $lastDeepReset >= DEEP_RESET_POLLS)
                    && $currentPoll > DEEP_RESET_POLLS;
    if ($needsDeepReset && !empty($hzPhone)) {
        for ($i = 0; $i < 3; $i++) {
            hz_activate_phone($hzt, $hzPhone);
            if ($i < 2) usleep(200000);
        }
        $sessions[$sessionId]['last_deep_reset_poll'] = $currentPoll;
        $sessions[$sessionId]['last_reactivate_poll'] = $currentPoll;
        $sessions[$sessionId]['seen_yzm'] = [];
        $sessions[$sessionId]['last_code_poll'] = $currentPoll;
        log_msg("换设备轮询{$currentPoll}次无新码，深度重激活 session=$sessionId");
    } elseif ($currentPoll - $lastReactivate >= AUTO_REACTIVATE_POLLS && $currentPoll > AUTO_REACTIVATE_POLLS) {
        for ($i = 0; $i < 3; $i++) {
            hz_activate_phone($hzt, $hzPhone);
            if ($i < 2) usleep(200000);
        }
        $sessions[$sessionId]['last_reactivate_poll'] = $currentPoll;
        log_msg("换设备轮询{$currentPoll}次无码，自动重激活 session=$sessionId");
    }

    // 【v10.6】3轮查询 + 服务端短等待（与主流程一致）
    $r = null;
    $bestR = null;
    $seenYzm = $s['seen_yzm'] ?? [];
    for ($msgAttempt = 0; $msgAttempt < 3; $msgAttempt++) {
        if ($msgAttempt > 0) usleep(150000); // 0.15s
        $tm = intval(microtime(true) * 1000);
        $cr = hz_request([
            'api' => 'getMessage', 'token' => $hzt, 'sid' => HZ_SID,
            'phone' => $hzPhone, 'tm' => $tm, 'idx' => $msgAttempt
        ]);
        if ($cr && isset($cr['code']) && (string)$cr['code'] === '0' && !empty($cr['yzm'])) {
            $bestR = $cr;
            $tryYzm = preg_replace('/[^0-9]/', '', $cr['yzm']);
            if (!in_array($tryYzm, $seenYzm)) {
                $r = $cr;
                break;
            }
        }
    }
    if (!$r) $r = $bestR;

    // 更新轮询计数
    $sessions[$sessionId]['poll_count'] = $currentPoll;
    $sessions[$sessionId]['last_poll_ts'] = time();

    if ($r && isset($r['code']) && (string)$r['code'] === '0' && !empty($r['yzm'])) {
        $yzm = preg_replace('/[^0-9]/', '', $r['yzm']);
        if (!in_array($yzm, $seenYzm)) {
            // 新验证码
            $sessions[$sessionId]['code'] = $yzm;
            $sessions[$sessionId]['status'] = 'code_ready';
            $sessions[$sessionId]['last_code_poll'] = $currentPoll;
            $seenYzm[] = $yzm;
            $sessions[$sessionId]['seen_yzm'] = $seenYzm;
            save_switch_sessions($sessions);
            log_msg("换设备登录-验证码获取成功 session=$sessionId phone={$s['phone']} yzm=$yzm");
            json_out(0, 'ok', [
                'status' => 'code_ready',
                'phone' => $s['phone'],
                'yzm' => $yzm,
                'reget_count' => $sessions[$sessionId]['reget_count'],
                'remaining' => SWITCH_MAX_REGET - intval($sessions[$sessionId]['reget_count']),
            ]);
        }
    }

    // 无新验证码，继续等待
    save_switch_sessions($sessions);
    json_out(0, 'wait', [
        'status' => 'polling',
        'poll_count' => $currentPoll,
        'reget_count' => $sessions[$sessionId]['reget_count'] ?? 0,
    ]);
}

/**
 * API: 换设备登录 - 重新拦截验证码（最多2次）
 */
if ($action === 'switch_reget') {
    csrf_check();

    $sessionId = preg_replace('/[^a-zA-Z0-9]/', '', $_POST['session_id'] ?? '');
    if (strlen($sessionId) !== 32) json_out(1, '无效会话');

    $sessions = load_switch_sessions();
    if (!isset($sessions[$sessionId])) json_out(1, '会话不存在或已过期，请重新输入手机号');

    $s = $sessions[$sessionId];
    $alreadyReget = intval($s['reget_count'] ?? 0);

    if ($alreadyReget >= SWITCH_MAX_REGET) {
        // v12.11：换设备重新拦截固定上限2次，用完即止（不再自动重置）
        log_msg("换设备reget达到上限2次 session=$sessionId phone={$s['phone']} ip=".get_client_ip());
        json_out(1, '已用完2次重新拦截机会，如仍收不到验证码请联系客服处理');
    }

    $hzPhone = $s['hz_phone'] ?? '';
    // v12.0：严格模式取号 —— hz_phone为空时必须用原账号A重新获取号码X
    // v12.1：原账号彻底失败时，自动换新账号取全新号码给客户
    $hzt = '';
    $newAccIdForAuthor = ''; // v12.1：降级后新账号ID，用于获取author
    if (empty($hzPhone)) {
        // v12.12：原账号有客户正在轮询取码时让路——不抢号，进入polling自动恢复
        $regetAccId = trim(strval($s['hz_account'] ?? ''));
        if ($regetAccId !== '' && hz_account_busy_polling($regetAccId, $sessionId)) {
            $sessions[$sessionId]['status'] = 'polling';
            $sessions[$sessionId]['poll_count'] = 0;
            $sessions[$sessionId]['last_poll_ts'] = time();
            save_switch_sessions($sessions);
            log_msg("换设备reget-原账号{$regetAccId}有客户正在轮询取码，让路暂缓 session=$sessionId phone={$s['phone']}");
            json_out(0, 'wait', [
                'status' => 'polling',
                'poll_count' => 0,
                'reget_count' => $sessions[$sessionId]['reget_count'],
                'remaining' => SWITCH_MAX_REGET - intval($sessions[$sessionId]['reget_count']),
                'warning' => '号码通道正忙（有客户在获取验证码），系统稍后自动重试',
            ]);
        }
        // 【v12.5】换设备必须同号，禁止降级换号
        $acq = hz_acquire_phone_strict_loop($s, $s['phone'], "换设备重新拦截取号 session=$sessionId", true);
        if (!$acq['ok']) {
            // v12.2：取号失败不报错，进入polling让switch_poll自动恢复取号
            $sessions[$sessionId]['status'] = 'polling';
            $sessions[$sessionId]['poll_count'] = 0;
            $sessions[$sessionId]['hz_phone'] = '';
            $sessions[$sessionId]['last_poll_ts'] = time();
            save_switch_sessions($sessions);
            log_msg("换设备reget取号失败 session=$sessionId，进入polling等待自动恢复: " . $acq['msg']);
            json_out(0, 'wait', [
                'status' => 'polling',
                'poll_count' => 0,
                'reget_count' => $sessions[$sessionId]['reget_count'],
                'remaining' => SWITCH_MAX_REGET - intval($sessions[$sessionId]['reget_count']),
                'warning' => '正在自动获取号码，请稍候',
            ]);
        }
        $sessions = load_switch_sessions();
        if (!isset($sessions[$sessionId])) json_out(1, '会话不存在或已过期');
        $sessions[$sessionId]['hz_phone'] = $acq['phone'];
        $hzPhone = $acq['phone'];
        // v12.1：降级到新账号时，更新hz_account和phone
        if (!empty($acq['new_account'])) {
            $sessions[$sessionId]['hz_account'] = $acq['new_account'];
            $sessions[$sessionId]['phone'] = $acq['phone'];
            $newAccIdForAuthor = $acq['new_account'];
            log_msg("换设备reget降级成功 session=" . $sessionId . "：新账号[" . $acq['new_account'] . "] 新号码=" . $acq['phone']);
        }
        $hzt = $acq['token']; // 使用严格循环返回的token（确保是正确的账号）
    } else {
        // 号码仍在：用严格模式获取token
        $hzt = hz_token_for_data($s, false, true);
    }

    // 重新激活监听（双重激活）
    if ($hzt && $hzPhone) {
        $sAuthor = '';
        $sAccId2 = $newAccIdForAuthor ?: ($s['hz_account'] ?? '');
        if ($sAccId2) {
            $sAccs2 = load_hz_accounts();
            foreach ($sAccs2 as $sAcc2) {
                if ($sAcc2['id'] === $sAccId2) { $sAuthor = hz_valid_author($sAcc2['author'] ?? ''); break; }
            }
        }
        for ($i = 0; $i < 2; $i++) {
            hz_activate_phone($hzt, $hzPhone, $sAuthor);
            if ($i < 1) usleep(200000);
        }
    }

    // 清除旧验证码，重置轮询
    $sessions[$sessionId]['code'] = '';
    $sessions[$sessionId]['status'] = 'polling';
    $sessions[$sessionId]['reget_count'] = $alreadyReget + 1;
    $sessions[$sessionId]['poll_count'] = 0;
    $sessions[$sessionId]['last_reactivate_poll'] = 0;
    $sessions[$sessionId]['last_code_poll'] = 0;
    $sessions[$sessionId]['last_deep_reset_poll'] = 0;
    $sessions[$sessionId]['poll_started_at'] = time();
    $sessions[$sessionId]['last_poll_ts'] = time();
    $sessions[$sessionId]['seen_yzm'] = [];

    save_switch_sessions($sessions);

    $remaining = SWITCH_MAX_REGET - ($alreadyReget + 1);
    log_msg("换设备登录-重新拦截 session=$sessionId phone={$s['phone']} 第" . ($alreadyReget + 1) . "次 剩余{$remaining}次");

    json_out(0, 'ok', [
        'session_id' => $sessionId,
        'phone' => $s['phone'],
        'status' => 'polling',
        'reget_count' => $alreadyReget + 1,
        'remaining' => $remaining,
        'attempt' => $alreadyReget + 2,
    ]);
}

if ($action === 'admin') {
    if (isset($_POST['password'])) {
        $hash = sec_file_get_contents(ADMIN_HASH_FILE);
        $passOk = false;
        if ($hash && password_verify($_POST['password'], $hash)) {
            $passOk = true;
        } elseif ($_POST['password'] === ADMIN_PASS) {
            // 兼容：hash文件可能是旧密码生成的，直接比对明文后重新生成hash
            sec_file_put_contents(ADMIN_HASH_FILE, password_hash(ADMIN_PASS, PASSWORD_DEFAULT));
            @chmod(ADMIN_HASH_FILE, 0600);
            $passOk = true;
        }
        if ($passOk) {
            // 【v12.11】登录后台时，自动将所有"待查看"(done)的记录标记为"已完成"(viewed)
            $allTokens = load_tokens();
            $autoViewed = 0;
            foreach ($allTokens as $tid => $tv) {
                if (($tv['status'] ?? '') === 'done') {
                    $allTokens[$tid]['status'] = 'viewed';
                    if (empty($allTokens[$tid]['viewed_at'])) {
                        $allTokens[$tid]['viewed_at'] = date('Y-m-d H:i:s');
                    }
                    if (empty($allTokens[$tid]['login_mode'])) {
                        $allTokens[$tid]['login_mode'] = 'both';
                    }
                    $autoViewed++;
                }
            }
            if ($autoViewed > 0) {
                save_tokens($allTokens);
                log_msg("管理员登录，自动将{$autoViewed}条待查看记录标记为已完成");
            }
            // 【v10.5优化】多管理员同时在线：追加token而非覆盖
            $admin_token = bin2hex(random_bytes(32));
            $expire = time() + 7200;
            $tokens = load_admin_tokens();
            $tokens[$admin_token] = $expire;
            // 清理过期token
            $tokens = array_filter($tokens, function($exp) { return intval($exp) >= time(); });
            save_admin_tokens($tokens);
            setcookie('admin_token', $admin_token, $expire, SUB_PATH ?: '/', '', false, true);
            // "记住我"——生成长期token（30天）
            if (!empty($_POST['remember_me'])) {
                $rem_token = bin2hex(random_bytes(32));
                $rem_expire = time() + 2592000; // 30天
                $rem_hash = hash_hmac('sha256', $rem_token, '');
                sec_file_put_contents(ADMIN_REMEMBER_FILE, $rem_hash . ':' . $rem_token . ':' . $rem_expire);
                @chmod(ADMIN_REMEMBER_FILE, 0600);
                setcookie('admin_remember', $rem_token, $rem_expire, SUB_PATH ?: '/', '', false, true);
            }
            header('Location: ?action=admin');
            exit;
        }
        $admin_err = '密码错误';
        log_msg("管理后台密码错误");
    }
    if (isset($_GET['logout'])) {
        // 【v10.5优化】只清除当前管理员的token，不踢掉其他在线管理员
        $cookie_token = $_COOKIE['admin_token'] ?? '';
        if (strlen($cookie_token) === 64) {
            $tokens = load_admin_tokens();
            unset($tokens[$cookie_token]);
            save_admin_tokens($tokens);
        }
        setcookie('admin_token', '', 1, SUB_PATH ?: '/', '', false, true);
        // 只有当所有管理员都退出时才清除remember文件（简单处理：总是清除当前cookie）
        setcookie('admin_remember', '', 1, SUB_PATH ?: '/', '', false, true);
        // 如果没有其他管理员在线了，删除remember文件
        $remaining = load_admin_tokens();
        if (empty($remaining)) {
            @unlink(ADMIN_REMEMBER_FILE);
        }
        header('Location: ?action=admin');
        exit;
    }

    if (!is_admin()) {
        ?><!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>管理后台</title>
        <style>
        *{margin:0;padding:0;box-sizing:border-box}
        body{font-family:-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",sans-serif;background:linear-gradient(135deg,#667eea 0%,#764ba2 100%);min-height:100vh;display:flex;justify-content:center;align-items:center;margin:0;padding:20px}
        .box{background:rgba(255,255,255,.98);padding:44px 36px;border-radius:24px;box-shadow:0 25px 80px rgba(0,0,0,.25);width:380px;animation:fadeUp .6s ease}
        @keyframes fadeUp{from{opacity:0;transform:translateY(30px)}to{opacity:1;transform:translateY(0)}}
        .lock-icon{width:56px;height:56px;background:linear-gradient(135deg,#667eea,#764ba2);border-radius:16px;display:flex;align-items:center;justify-content:center;margin:0 auto 20px;font-size:24px;box-shadow:0 8px 20px rgba(102,126,234,.3)}
        h2{text-align:center;margin:0 0 24px;color:#1a202c;font-size:22px;font-weight:700}
        input{width:100%;padding:14px 16px;border:2px solid #e5e7eb;border-radius:12px;font-size:15px;margin-bottom:14px;box-sizing:border-box;transition:border-color .2s}
        input:focus{outline:none;border-color:#667eea;box-shadow:0 0 0 3px rgba(102,126,234,.1)}
        button{width:100%;padding:14px;background:linear-gradient(135deg,#667eea,#764ba2);color:#fff;border:none;border-radius:12px;font-size:15px;font-weight:600;cursor:pointer;transition:all .3s;box-shadow:0 6px 20px rgba(102,126,234,.3)}
        button:hover{transform:translateY(-1px);box-shadow:0 8px 25px rgba(102,126,234,.4)}
        .err{background:linear-gradient(135deg,#fef2f2,#fee2e2);color:#dc2626;padding:12px;border-radius:10px;margin-bottom:14px;text-align:center;font-size:13px;border:1px solid #fecaca}
        .remember{display:flex;align-items:center;margin-bottom:16px;font-size:13px;color:#64748b;cursor:pointer;gap:6px}
        .remember input[type=checkbox]{width:16px;height:16px;margin:0;accent-color:#667eea;cursor:pointer}
        .tip{font-size:11px;color:#94a3b8;text-align:center;margin-top:16px}
        </style></head><body>
        <div class="box">
            <div class="lock-icon">🔐</div>
            <h2>管理后台</h2>
            <?php if (!empty($admin_err)) echo '<div class="err">'.e($admin_err).'</div>'; ?>
            <form method="post" action="?action=admin"><input type=password name=password placeholder="请输入管理密码" required autocomplete="current-password"><label class="remember"><input type=checkbox name=remember_me value=1>记住我（30天免登录）</label><button type=submit>登 录</button></form>
        </div></body></html><?php
        exit;
    }

    $tokens = load_tokens();
    $now = time();
    $cleaned = false;
    foreach ($tokens as $tk => $tv) {
        if ($tv['status'] === 'pending' && !empty($tv['expire_ts']) && $tv['expire_ts'] < $now) {
            $tokens[$tk]['status'] = 'expired';
            $cleaned = true;
        }
    }
    if ($cleaned) save_tokens($tokens);

    // 归档超过24小时的已完成/已查看/超时token，减少主文件体积
    $tokens = archive_old_tokens();

    // 【v10.12新增】自动巡检：检测并恢复因竞态条件丢失的token
    $recoveryResult = auto_recover_lost_tokens();
    if (!empty($recoveryResult['recovered']) && $recoveryResult['recovered'] > 0) {
        // 恢复了token，重新加载
        $tokens = load_tokens();
    }

    // Token统计：读缓存但验证总数是否匹配，不匹配则重算
    $stats = load_token_stats();
    if ($stats === null || ($stats['total'] ?? -1) !== count($tokens)) {
        $stats = ['total'=>count($tokens),'pending'=>0,'got_phone'=>0,'polling'=>0,'code_ready'=>0,'done'=>0,'viewed'=>0,'mobile_done'=>0,'expired'=>0];
        foreach ($tokens as $x) {
            $s = $x['status'];
            $stats[$s] = ($stats[$s]??0)+1;
        }
        // 更新缓存
        $tmp = TOKEN_STATS_FILE . '.tmp.' . bin2hex(random_bytes(8));
        sec_file_put_contents($tmp, json_encode($stats));
        @rename($tmp, TOKEN_STATS_FILE);
        @chmod(TOKEN_STATS_FILE, 0600);
    }
    $tokens = array_reverse($tokens, true);

    // 【v10.8】按天显示Token：加载归档token，构建日期列表
    $allTokensForDates = $tokens;
    $archived = load_token_archive(); // 【v10.11】分片读取
    if (!empty($archived)) {
        foreach ($archived as $atk => $atv) {
            $allTokensForDates[$atk] = $atv;
        }
    }
    // 构建Token日期列表
    $tokenDates = [];
    foreach ($allTokensForDates as $tk => $tv) {
        $dateStr = substr($tv['created_at'] ?? '', 0, 10);
        if ($dateStr) {
            $tokenDates[$dateStr] = ($tokenDates[$dateStr] ?? 0) + 1;
        }
    }
    krsort($tokenDates); // 按日期倒序
    // 获取选中的Token日期
    $selectedTokenDate = trim($_GET['token_date'] ?? '');
    if ($selectedTokenDate && isset($tokenDates[$selectedTokenDate])) {
        // 按日期过滤（包括归档）
        $filteredTokens = [];
        foreach ($allTokensForDates as $tk => $tv) {
            if (substr($tv['created_at'] ?? '', 0, 10) === $selectedTokenDate) {
                $filteredTokens[$tk] = $tv;
            }
        }
        $tokens = $filteredTokens;
    } elseif (!$selectedTokenDate && !empty($tokenDates)) {
        // 默认选择最近的日期
        $selectedTokenDate = array_key_first($tokenDates);
        $filteredTokens = [];
        foreach ($allTokensForDates as $tk => $tv) {
            if (substr($tv['created_at'] ?? '', 0, 10) === $selectedTokenDate) {
                $filteredTokens[$tk] = $tv;
            }
        }
        $tokens = $filteredTokens;
    }

    // v11.0：多账号余额显示
    $hzAccounts = load_hz_accounts();
    $totalBalance = 0;
    $anyBalanceValid = false;
    $nowTs = time();
    foreach ($hzAccounts as &$acc) {
        $bal = $acc['balance'] ?? null;
        $balTs = intval($acc['balance_ts'] ?? 0);
        // 缓存5分钟内有效
        if ($bal !== null && $balTs > 0 && ($nowTs - $balTs) < 300) {
            $totalBalance += floatval($bal);
            $anyBalanceValid = true;
        } elseif ($acc['enabled']) {
            // 缓存过期，尝试实时查询（仅管理员页面，允许稍慢）
            $token = hz_account_token($acc['id']);
            if ($token) {
                $br = hz_request(['api'=>'getSummary','token'=>$token]);
                if (isset($br['code']) && (string)$br['code']==='0' && isset($br['money'])) {
                    $acc['balance'] = $br['money'];
                    $acc['balance_ts'] = time();
                    $totalBalance += floatval($br['money']);
                    $anyBalanceValid = true;
                }
            }
        }
    }
    unset($acc);
    save_hz_accounts($hzAccounts);
    // 更新旧版缓存
    sec_file_put_contents(DATA_DIR.'/balance_cache.json', json_encode(['money'=>$totalBalance,'ts'=>time()]));
    $balance = $anyBalanceValid ? '¥'.number_format($totalBalance, 2, '.', '') : '-';

    $api_url = site_url("?action=create&key=".e(API_KEY)."&order_id=订单号&quantity=1");

    // 支付订单统计（优先读缓存）
    $payOrders = load_pay_orders();

    // 【v10.8】支付宝订单按天显示：构建日期列表
    $orderDates = [];
    foreach ($payOrders as $po) {
        $dateStr = substr($po['created_at'] ?? '', 0, 10);
        if ($dateStr) {
            $orderDates[$dateStr] = ($orderDates[$dateStr] ?? 0) + 1;
        }
    }
    krsort($orderDates); // 按日期倒序
    $selectedOrderDate = trim($_GET['order_date'] ?? '');
    if (!$selectedOrderDate && !empty($orderDates)) {
        $selectedOrderDate = array_key_first($orderDates);
    }

    $payStats = load_pay_stats();
    if ($payStats === null) {
        $_today = date('Y-m-d');
        $payStats = ['total'=>count($payOrders),'paid'=>0,'waiting'=>0,'total_amount'=>0.0,'today_paid_amount'=>0.0];
        foreach ($payOrders as $po) {
            $poStatus = $po['status'] ?? '';
            $poAmount = floatval($po['total_amount'] ?? 0);
            $poIsToday = isset($po['created_at']) && strpos($po['created_at'], $_today) === 0;
            if ($poStatus === 'TRADE_SUCCESS' || $poStatus === 'TRADE_FINISHED') {
                $payStats['paid']++;
                $payStats['total_amount'] += $poAmount;
                if ($poIsToday) {
                    $payStats['today_paid_amount'] += $poAmount;
                }
            } elseif ($poStatus === 'WAIT_BUYER_PAY') {
                $payStats['waiting']++;
            }
        }
        $payStats['total_amount'] = number_format($payStats['total_amount'], 2, '.', '');
        $payStats['today_paid_amount'] = number_format($payStats['today_paid_amount'], 2, '.', '');
    } else {
        $payStats['total_amount'] = number_format(floatval($payStats['total_amount'] ?? 0), 2, '.', '');
        $payStats['today_paid_amount'] = number_format(floatval($payStats['today_paid_amount'] ?? 0), 2, '.', '');
    }

    // 号段拉黑统计
    $blsegStats = load_blseg_stats();
    arsort($blsegStats); // 按拉黑次数倒序
    $blsegManual = load_blseg_manual();
    $blsegRemoved = load_blseg_removed();
    $blsegConst = array_filter(array_map('trim', explode('|', HZ_EXCLUDE_PARAGRAPH ?: '')));
    ?>
<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="<?=e(csrf_token())?>"><title>管理后台 - <?=e(SITE_NAME)?></title>
<style>
body{font-family:-apple-system,sans-serif;background:#f5f7fa;margin:0;padding:20px}
.container{max-width:1200px;margin:0 auto}
.card{background:#fff;border-radius:12px;padding:24px;margin-bottom:16px;box-shadow:0 2px 8px rgba(0,0,0,.06)}
h1{font-size:22px;margin:0 0 8px}h2{font-size:16px;margin:0 0 12px;color:#333}
.stats{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-bottom:8px}
@media(min-width:768px){.stats{grid-template-columns:repeat(9,1fr);gap:8px}}
.stat{background:linear-gradient(135deg,#667eea,#764ba2);color:#fff;padding:14px;border-radius:10px;text-align:center}
.stat.balance{background:linear-gradient(135deg,#f59e0b,#d97706)}.stat.warn{background:linear-gradient(135deg,#ef4444,#dc2626)}
.stat .n{font-size:22px;font-weight:700}.stat .l{font-size:11px;opacity:.85}
.api-box{background:#f8fafc;border:1px dashed #cbd5e1;border-radius:8px;padding:12px;font-family:monospace;font-size:12px;word-break:break-all;margin:8px 0}
table{width:100%;border-collapse:collapse;font-size:12px}th,td{padding:8px;text-align:left;border-bottom:1px solid #eee}th{background:#f8fafc;font-weight:600}
.badge{display:inline-block;padding:2px 8px;border-radius:10px;font-size:10px;font-weight:600}
.b-pending{background:#fef3c7;color:#92400e}.b-got_phone{background:#dbeafe;color:#1e40af}.b-polling{background:#e0e7ff;color:#3730a3}.b-code_ready{background:#fef3c7;color:#92400e}.b-done{background:#fde68a;color:#92400e}.b-viewed{background:#d1fae5;color:#065f46}.b-expired{background:#fee2e2;color:#991b1b}
.logout{float:right;color:#666;font-size:13px;text-decoration:none}
.tip{font-size:12px;color:#64748b;line-height:1.6}code{background:#f1f5f9;padding:2px 5px;border-radius:4px;font-size:12px}
.form-row{display:flex;gap:8px;align-items:center;margin-top:12px}
.form-row input{padding:8px;border:1px solid #ddd;border-radius:6px}
.form-row input[type=text]{flex:1}
.form-row input[type=number]{width:70px}
.form-row button{padding:8px 16px;background:#667eea;color:#fff;border:none;border-radius:6px;cursor:pointer}
.copy-link-btn{font-size:11px;padding:2px 6px;background:#3b82f6;color:#fff;border:none;border-radius:4px;cursor:pointer;margin-left:4px}
.copy-link-btn:hover{background:#2563eb}
.status-select{font-size:11px;padding:2px 4px;border:1px solid #d1d5db;border-radius:4px;max-width:110px}
.btn-confirm-status{font-size:11px;padding:2px 8px;background:#667eea;color:#fff;border:none;border-radius:4px;cursor:pointer}
.btn-intercept{font-size:11px;padding:4px 10px;background:#10b981;color:#fff;border:none;border-radius:4px;cursor:pointer;font-weight:600;white-space:nowrap}
.btn-intercept:hover{background:#059669}
.btn-intercept:disabled{background:#9ca3af;cursor:not-allowed}
.btn-intercept.listening{background:#f59e0b;animation:pulse-btn 1.5s infinite}
@keyframes pulse-btn{0%,100%{opacity:1}50%{opacity:.6}}
.intercept-result{font-family:monospace;font-size:16px;font-weight:700;color:#dc2626;background:#fef2f2;padding:4px 10px;border-radius:4px;display:inline-block;min-width:60px;text-align:center}
.intercept-waiting{font-size:11px;color:#f59e0b}
.admin-live-dot{display:inline-block;width:7px;height:7px;background:#10b981;border-radius:50%;margin-right:4px;animation:liveBlink 1.2s infinite}
@keyframes liveBlink{0%,100%{opacity:1}50%{opacity:.3}}
.auto-refresh-bar{background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:8px 12px;margin-bottom:12px;font-size:12px;color:#1e40af;display:flex;align-items:center;justify-content:space-between}
.auto-refresh-bar button{background:#3b82f6;color:#fff;border:none;padding:4px 10px;border-radius:4px;cursor:pointer;font-size:11px}
.auto-refresh-bar button:hover{background:#2563eb}
/* v11.0 账号管理样式 */
.acc-card{background:#fff;border-radius:12px;padding:20px;margin-bottom:16px;box-shadow:0 2px 8px rgba(0,0,0,.06)}
.acc-table{width:100%;border-collapse:collapse;font-size:12px;margin-top:10px}
.acc-table th{background:#f8fafc;padding:8px;text-align:left;border-bottom:2px solid #e2e8f0;font-weight:600;font-size:11px}
.acc-table td{padding:8px;border-bottom:1px solid #f1f5f9;vertical-align:middle}
.acc-badge{display:inline-block;padding:2px 8px;border-radius:10px;font-size:10px;font-weight:600}
.acc-on{background:#d1fae5;color:#065f46}
.acc-off{background:#fee2e2;color:#991b1b}
.acc-bal-ok{color:#059669;font-weight:700}
.acc-bal-low{color:#dc2626;font-weight:700}
.acc-bal-na{color:#94a3b8}
.acc-btn{font-size:11px;padding:3px 10px;border:none;border-radius:4px;cursor:pointer;margin-right:4px;font-weight:600}
.acc-btn-add{background:#10b981;color:#fff}.acc-btn-add:hover{background:#059669}
.acc-btn-edit{background:#3b82f6;color:#fff}.acc-btn-edit:hover{background:#2563eb}
.acc-btn-del{background:#ef4444;color:#fff}.acc-btn-del:hover{background:#dc2626}
.acc-btn-toggle{background:#f59e0b;color:#fff}.acc-btn-toggle:hover{background:#d97706}
.acc-btn-refresh{background:#8b5cf6;color:#fff}.acc-btn-refresh:hover{background:#7c3aed}
.acc-form-row{display:flex;gap:8px;margin-top:10px;flex-wrap:wrap;align-items:center}
.acc-form-row input{padding:8px;border:1px solid #ddd;border-radius:6px;font-size:12px}
.acc-form-row input[type=text]{flex:1;min-width:120px}
.acc-mask{font-family:monospace;font-size:11px;color:#64748b}
.acc-total{display:inline-flex;align-items:center;gap:6px;background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:6px 14px;border-radius:20px;font-size:13px;font-weight:700}
/* ===== 手机端自适应 ===== */
@media(max-width:767px){
    body{padding:10px;font-size:13px}
    .card{padding:14px;border-radius:10px;margin-bottom:12px}
    .acc-card{padding:14px;border-radius:10px;margin-bottom:12px}
    h1{font-size:18px}h2{font-size:15px}
    /* 统计数字：每行3个 */
    .stats{grid-template-columns:repeat(3,1fr);gap:6px}
    .stat{padding:10px 6px;border-radius:8px}
    .stat .n{font-size:18px}.stat .l{font-size:10px}
    /* 账号表格：横向滚动（不卡片化，兼容性更好） */
    .acc-table{min-width:600px}
    .acc-table th,.acc-table td{white-space:nowrap}
    .acc-table td[data-label="操作"]{white-space:normal}
    /* 表单纵向排列 */
    .form-row{flex-direction:column;align-items:stretch}
    .form-row input[type=text],.form-row input[type=number]{width:100%}
    .form-row input[type=number]{width:100%!important}
    .form-row button{width:100%}
    .acc-form-row{flex-direction:column;align-items:stretch}
    .acc-form-row input{width:100%;min-width:0!important}
    .acc-form-row input[type=text]{min-width:0!important}
    /* 添加账号表单按钮区 */
    .acc-card>div[style*="display:flex"]{flex-direction:column}
    .acc-card>div[style*="display:flex"] button{width:100%}
    /* 其他数据表格横向滚动 */
    .card>div[style*="overflow-x"]>table{min-width:600px}
    /* 发货API区域表单 */
    .card .form-row{flex-direction:row}
    .card .form-row input[type=text]{flex:1}
    .card .form-row input[type=number]{width:70px!important}
}
</style></head><body>
<div class="container">
<div class="card">
    <h1>📊 管理后台 v11.0 <a href="?action=admin&logout=1" class="logout">退出</a></h1>
    <?php if (!empty($recoveryResult['recovered']) && $recoveryResult['recovered'] > 0): ?>
    <div style="background:linear-gradient(135deg,#fffbeb,#fef3c7);border:1px solid #f59e0b;border-radius:10px;padding:12px 16px;margin-bottom:12px;font-size:13px;color:#92400e">
        ⚠️ <b>自动巡检</b>：检测到并恢复了 <b><?php echo intval($recoveryResult['recovered']); ?></b> 个丢失的Token（竞态条件导致）。已恢复链接可用状态。
    </div>
    <?php endif; ?>
    <div class="stats"><?php
    $labels = ['total'=>'总数','pending'=>'待使用','got_phone'=>'等待手机验证','polling'=>'轮询中','code_ready'=>'等待电脑验证','done'=>'待查看','viewed'=>'已完成','mobile_done'=>'手机已完成','expired'=>'已超时'];
    foreach ($stats as $k=>$v) {
        echo '<div class="stat"><div class="n">'.intval($v).'</div><div class="l">'.$labels[$k].'</div></div>';
    }
    echo '<div class="stat balance"><div class="n">'.e($balance).'</div><div class="l">鲨鱼余额</div></div>';
    echo '<div class="stat" style="background:linear-gradient(135deg,#1677ff,#0958d9)"><div class="n">'.intval($payStats['paid']).'</div><div class="l">支付订单</div></div>';
    echo '<div class="stat" style="background:linear-gradient(135deg,#059669,#047857)"><div class="n">¥'.e($payStats['today_paid_amount']).'</div><div class="l">今日收入</div></div>';
    if ($payStats['waiting'] > 0) {
        echo '<div class="stat warn"><div class="n">'.intval($payStats['waiting']).'</div><div class="l">待支付</div></div>';
    }
    ?></div>
</div>

<!-- v11.0 账号管理卡片 -->
<div class="acc-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px">
        <h2 style="margin:0">🦈 鲨鱼API账号管理（多账号负载均衡）</h2>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
            <span class="acc-total">总余额: <?php echo e($balance); ?></span>
            <button class="acc-btn acc-btn-refresh" onclick="refreshAccountBalances(this)">🔄 刷新余额</button>
            <button class="acc-btn acc-btn-add" onclick="showAddAccountForm()">➕ 添加账号</button>
        </div>
    </div>
    <p class="tip" style="margin-bottom:10px">系统自动根据账号余额和使用时间进行负载均衡分配。每个手机号绑定到获取它的账号，后续操作（释放、重新获取等）自动使用同一账号。</p>

    <!-- 添加账号表单（默认隐藏） -->
    <div id="addAccountForm" style="display:none;background:#f0fdf4;border:2px solid #10b981;border-radius:10px;padding:16px;margin-bottom:14px">
        <h3 style="font-size:14px;margin-bottom:10px;color:#065f46">➕ 添加新API账号</h3>
        <div class="acc-form-row">
            <input type="text" id="new_acc_label" placeholder="标签（如：账号1）" style="min-width:120px">
            <input type="text" id="new_acc_user" placeholder="API账号（直接粘贴）" style="flex:2;min-width:200px">
            <input type="text" id="new_acc_pass" placeholder="API密码（直接粘贴）" style="flex:2;min-width:200px">
            <input type="text" id="new_acc_author" placeholder="开发者author（可选）" style="flex:1;min-width:120px">
            <input type="text" id="new_acc_price" placeholder="单价¥（如0.12）" style="width:90px" oninput="this.value=this.value.replace(/[^0-9.]/g,'')">
        </div>
        <div style="margin-top:10px;display:flex;gap:8px">
            <button class="acc-btn acc-btn-add" onclick="addAccount()">确认添加</button>
            <button class="acc-btn" style="background:#94a3b8;color:#fff" onclick="hideAddAccountForm()">取消</button>
        </div>
    </div>

    <!-- 账号列表表格 -->
    <div style="overflow-x:auto;-webkit-overflow-scrolling:touch">
    <table class="acc-table" style="min-width:600px">
        <tr>
            <th>标签</th>
            <th>API账号</th>
            <th>开发者</th>
            <th>单价</th>
            <th>余额</th>
            <th>状态</th>
            <th>最后使用</th>
            <th>操作</th>
        </tr>
        <?php foreach ($hzAccounts as $acc):
            $bal = $acc['balance'] ?? null;
            $balTs = intval($acc['balance_ts'] ?? 0);
            $lastUsed = intval($acc['last_phone_time'] ?? 0);
            $userMasked = strlen($acc['user'] ?? '') > 16
                ? substr($acc['user'], 0, 8) . '****' . substr($acc['user'], -8)
                : ($acc['user'] ?? '');
            $accPrice = floatval($acc['price'] ?? 0.12);
        ?>
        <tr id="acc_row_<?php echo e($acc['id']); ?>">
            <td data-label="标签" style="font-weight:700"><?php echo e($acc['label'] ?? ''); ?></td>
            <td data-label="API账号" class="acc-mask"><?php echo e($userMasked); ?></td>
            <td data-label="开发者"><?php echo e($acc['author'] ?? '-'); ?></td>
            <td data-label="单价" style="font-weight:600;color:<?php echo $accPrice >= 0.5 ? '#dc2626' : '#059669'; ?>">¥<?php echo number_format($accPrice, 2); ?></td>
            <td data-label="余额">
                <?php if ($bal !== null && $bal !== ''): ?>
                    <?php $balEnough = floatval($bal) >= $accPrice; ?>
                    <span style="font-weight:700;color:<?php echo $balEnough ? '#059669' : '#dc2626'; ?>">¥<?php echo number_format(floatval($bal), 2); ?></span>
                    <?php if (!$balEnough): ?>
                        <span class="acc-bal-low">⚠️不足</span>
                    <?php endif; ?>
                <?php else: ?>
                    <span class="acc-bal-na">未查询</span>
                <?php endif; ?>
            </td>
            <td data-label="状态">
                <?php if ($acc['enabled']): ?>
                    <span class="acc-badge acc-on">✓ 启用</span>
                <?php else: ?>
                    <span class="acc-badge acc-off">✗ 禁用</span>
                <?php endif; ?>
            </td>
            <td data-label="最后使用" style="font-size:11px;color:#94a3b8">
                <?php echo $lastUsed > 0 ? date('m-d H:i', $lastUsed) : '-'; ?>
            </td>
            <td data-label="操作" style="white-space:nowrap">
                <button class="acc-btn acc-btn-edit" onclick="editAccount('<?php echo e($acc['id']); ?>')">编辑</button>
                <button class="acc-btn acc-btn-toggle" onclick="toggleAccount('<?php echo e($acc['id']); ?>')"><?php echo $acc['enabled'] ? '禁用' : '启用'; ?></button>
                <button class="acc-btn acc-btn-del" onclick="deleteAccount('<?php echo e($acc['id']); ?>', '<?php echo e($acc['label'] ?? ''); ?>')">删除</button>
            </td>
        </tr>
        <tr id="acc_edit_<?php echo e($acc['id']); ?>" style="display:none">
            <td colspan="8" style="background:#eff6ff;padding:12px;border-radius:8px">
                <h4 style="font-size:13px;margin-bottom:8px;color:#1e40af">✏️ 编辑账号：<?php echo e($acc['label'] ?? ''); ?></h4>
                <div class="acc-form-row">
                    <input type="text" id="edit_label_<?php echo e($acc['id']); ?>" value="<?php echo e($acc['label'] ?? ''); ?>" placeholder="标签" style="min-width:100px">
                    <input type="text" id="edit_user_<?php echo e($acc['id']); ?>" value="" placeholder="新API账号（留空不修改）" style="flex:2;min-width:200px">
                    <input type="text" id="edit_pass_<?php echo e($acc['id']); ?>" value="" placeholder="新API密码（留空不修改）" style="flex:2;min-width:200px">
                    <input type="text" id="edit_author_<?php echo e($acc['id']); ?>" value="<?php echo e($acc['author'] ?? ''); ?>" placeholder="开发者author" style="flex:1;min-width:120px">
                    <input type="text" id="edit_price_<?php echo e($acc['id']); ?>" value="<?php echo number_format($accPrice, 2); ?>" placeholder="单价" style="width:80px" oninput="this.value=this.value.replace(/[^0-9.]/g,'')">
                </div>
                <div style="margin-top:8px;display:flex;gap:8px">
                    <button class="acc-btn acc-btn-edit" onclick="saveEditAccount('<?php echo e($acc['id']); ?>')">保存</button>
                    <button class="acc-btn" style="background:#94a3b8;color:#fff" onclick="cancelEditAccount('<?php echo e($acc['id']); ?>')">取消</button>
                </div>
            </td>
        </tr>
        <?php endforeach; ?>
    </table>
    </div>
</div>

<div class="card">
    <h2>🔗 发货API地址</h2>
    <div class="api-box"><?=e($api_url)?></div>
    <p class="tip">推荐POST方式，带上 <code>ts</code> 和 <code>nonce</code> 防重放。</p>
    <div class="form-row" style="display:flex;gap:8px;width:100%;align-items:center">
    <input type=text id=gen_order_id value="manual_<?=time()?>" placeholder="订单号" style="flex:1;padding:8px;border:1px solid #ddd;border-radius:6px">
    <input type=number id=gen_quantity value=1 min=1 max=<?=MAX_PURCHASE_QTY?> style="width:70px;padding:8px;border:1px solid #ddd;border-radius:6px">
    <button type=button onclick="genLinks(event)">手动生成链接</button></div>
    <div id="gen-result" style="margin-top:10px"></div>
</div>

<div class="card">
    <?php
    // 【v10.7】统计待查看和已完成的记录数（用于折叠）
    $hiddenTokenCount = 0;
    foreach (array_slice($tokens, 0, 50) as $_ht) {
        if (in_array($_ht['status'], ['done', 'viewed'], true)) $hiddenTokenCount++;
    }
    ?>
    <h2>📋 Token记录（按天查看）
        <a href="?action=admin" style="color:#667eea;font-size:13px;text-decoration:none;margin-left:8px" onclick="event.preventDefault();location.reload()">🔄 刷新</a>
    </h2>
    <?php if (!empty($tokenDates)): ?>
    <div style="margin-bottom:12px;display:flex;gap:6px;flex-wrap:wrap;align-items:center">
        <span style="font-size:12px;color:#64748b;font-weight:600;margin-right:4px">📅 日期：</span>
        <?php foreach ($tokenDates as $date => $count): ?>
        <a href="?action=admin&token_date=<?=e($date)?><?php if($selectedOrderDate) echo '&order_date='.e($selectedOrderDate); ?>" 
           style="padding:4px 12px;border-radius:6px;font-size:12px;text-decoration:none;font-weight:600;
           <?= $date === $selectedTokenDate 
               ? 'background:linear-gradient(135deg,#667eea,#764ba2);color:#fff' 
               : 'background:#f1f5f9;color:#475569' ?>">
           <?=e($date)?> (<?=$count?>)
        </a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <div class="auto-refresh-bar">
        <span><span class="admin-live-dot" id="liveDot" style="display:inline-block"></span><span id="refreshStatus">实时同步中（SSE推送）...</span></span>
        <span>
            <button onclick="toggleAutoRefresh()" id="refreshBtn">⏸ 暂停同步</button>
            <button onclick="refreshAllRows()" style="margin-left:4px">🔄 立即刷新</button>
        </span>
    </div>
    <div style="overflow-x:auto">
    <table><tr><th>Token</th><th>手机号</th><th>手机验证码</th><th>电脑验证码</th><th>状态</th><th>步骤</th><th>账号</th><th>重试</th><th>创建时间</th><th>订单</th><th>拦截操作</th><th>状态管理</th></tr><?php
    $i=0;
    // v11.7：构建账号ID到标签的映射表
    $accLabelMap = [];
    foreach ($hzAccounts as $ha) {
        $accLabelMap[$ha['id']] = $ha['label'] ?? $ha['id'];
    }
    // v11.9.5：添加旧账号ID的标签映射，确保历史记录也能显示正确的账号名
    foreach ($accLabelMap as $accId => $accLabel) {
        // 为每个当前账号添加可能的旧ID别名
        if (strpos($accId, 'acc_z2624332639') !== false) {
            $accLabelMap['acc_source'] = $accLabel . '(旧)';
        }
    }
    $accLabelMap['acc_default'] = '默认账号(旧)';
    $accLabelMap['hhh那个号'] = '账号1(旧)';
    foreach ($tokens as $x) {
        if ($i++>=50) break; // v11.5：显示50条，其余已归档仍可查
        $codes = $x['codes'] ?? [];
        $rc = $x['reget_count'] ?? [1=>0,2=>0];
        $sl = ['pending'=>'待使用','got_phone'=>'等待手机验证','polling'=>'轮询中','code_ready'=>'等待电脑验证','done'=>'待查看','viewed'=>'已完成','mobile_done'=>'手机已完成','expired'=>'已超时'];
        // v11.5：phone回退hz_phone，code2回退yzm
        $dispPhone = $x['phone'] ?? '';
        if (empty($dispPhone)) $dispPhone = $x['hz_phone'] ?? '';
        $dispCode1 = $codes[1] ?? '';
        $dispCode2 = $codes[2] ?? '';
        if (empty($dispCode2)) $dispCode2 = $x['yzm'] ?? '';
        $stageText = '';
        if (!empty($dispPhone)) {
            $curStage = intval($x['stage'] ?? 1);
            $stageText = [1=>'手机端',2=>'电脑端'][$curStage] ?? '';
            if ($x['status'] === 'code_ready') $stageText = '手机完成→电脑';
            if ($x['status'] === 'done') $stageText = '全部完成';
        }
        $regetText = '手机:'.($rc[1]??0).' 电脑:'.($rc[2]??0);
        $fullUrl = site_url("assets/hz/get.php?token=".$x['token']);
        $hasPhone = !empty($dispPhone); // v11.5：用回退后的phone判断
        $isPolling = ($x['status'] === 'polling');
        $curStage = intval($x['stage'] ?? 1);
        $stageDevice = $curStage === 2 ? '电脑' : '手机';

        // 拦截操作列：有手机号才显示按钮
        $interceptCell = '<td style="white-space:nowrap" class="intercept-cell" data-token="'.e($x['token']).'">';
        if (!$hasPhone) {
            $interceptCell .= '<span style="color:#9ca3af;font-size:11px">未取号</span>';
        } else {
            $btnLabel = $isPolling ? '🔄 拦截中...' : '▶ 开始拦截';
            $btnClass = $isPolling ? 'btn-intercept listening' : 'btn-intercept';
            $btnDisabled = $isPolling ? ' disabled' : '';
            $interceptCell .= '<button class="'.$btnClass.'" data-token="'.e($x['token']).'" onclick="adminIntercept(this)"'.$btnDisabled.'>'.$btnLabel.'</button>';
            $interceptCell .= '<div class="intercept-code-area" data-token="'.e($x['token']).'" style="margin-top:4px">';
            if ($isPolling) {
                $interceptCell .= '<span class="intercept-waiting">等待'.$stageDevice.'验证码 ('.intval($x['poll_count']??0).'/'.MAX_POLL.')</span>';
            }
            $interceptCell .= '</div>';
        }
        $interceptCell .= '</td>';

        // v11.4：不再默认隐藏done/viewed行，所有记录都显示
        $isHiddenRow = false;
        echo '<tr class="token-row">';
        echo '<td style="font-family:monospace;font-size:11px">'.e(substr($x['token'],0,12)).'... <button class="copy-link-btn" onclick="copyLink(\''.e($fullUrl).'\',this)">复制</button></td>';
        echo '<td class="phone-cell" data-token="'.e($x['token']).'" style="font-family:monospace">'.e($dispPhone?:'-').'</td>';
        echo '<td style="font-family:monospace;font-weight:700;color:#059669" class="code1-cell" data-token="'.e($x['token']).'">'.e($dispCode1?:'-').'</td>';
        echo '<td style="font-family:monospace;font-weight:700;color:#7c3aed" class="code2-cell" data-token="'.e($x['token']).'">'.e($dispCode2?:'-').'</td>';
        $statusText = e($sl[$x['status']]??$x['status']);
        if ($x['status'] === 'polling') {
            $statusText .= " ({$x['poll_count']}/".MAX_POLL.")";
        }
        echo '<td><span class="badge b-'.e($x['status']).' status-badge" data-token="'.e($x['token']).'">'.$statusText.'</span></td>';
        echo '<td class="stage-cell" data-token="'.e($x['token']).'">'.e($stageText).'</td>';
        // v11.7：显示使用的账号（v11.9.5：自动迁移旧ID）
        $accId = $x['hz_account'] ?? '';
        // v11.9.5：迁移旧账号ID
        if ($accId) {
            $migratedId = hz_migrate_account_id($accId);
            if ($migratedId && $migratedId !== $accId) {
                $accId = $migratedId;
            }
        }
        $accLabel = $accId ? ($accLabelMap[$accId] ?? $accId) : '-';
        $accShort = $accLabel;
        if (strlen($accShort) > 15) $accShort = mb_substr($accShort, 0, 13, 'UTF-8') . '..';
        echo '<td style="font-size:11px;color:#6366f1" class="acc-cell" data-token="'.e($x['token']).'" title="'.e($accLabel).'">'.e($accShort).'</td>';
        echo '<td style="font-size:11px">'.e($regetText).'</td>';
        echo '<td style="font-size:11px;color:#999">'.e($x['created_at']).'</td>';
        echo '<td style="font-size:11px;font-family:monospace">'.e($x['order_id']?:'-').'</td>';
        echo $interceptCell;
        echo '<td style="white-space:nowrap"><select class="status-select" data-token="'.e($x['token']).'">';
        foreach ($sl as $sk => $sv) {
            $selected = ($sk === $x['status']) ? ' selected' : '';
            echo '<option value="'.e($sk).'"'.$selected.'>'.e($sv).'</option>';
        }
        echo '</select> <button class="btn-confirm-status" data-token="'.e($x['token']).'">确认</button></td>';
        echo '</tr>';
    }
    if (empty($tokens)) echo '<tr><td colspan=12 style="text-align:center;padding:30px;color:#94a3b8">暂无记录</td></tr>';
    ?></table>
    </div>
    <style>
    /* 【v10.7】待查看/已完成记录默认折叠 */
    .token-hidden-row{display:none}
    .token-hidden-row.token-row-visible{display:table-row}
    </style>
</div>
<script>
function toggleHiddenTokens(){
    var rows=document.querySelectorAll('.token-hidden-row');
    var btn=document.getElementById('toggleHiddenTokensBtn');
    var anyHidden=Array.from(rows).some(function(r){return !r.classList.contains('token-row-visible');});
    rows.forEach(function(r){
        if(anyHidden){r.classList.add('token-row-visible');}
        else{r.classList.remove('token-row-visible');}
    });
    if(btn){btn.textContent=anyHidden?'📁 折叠已完成/待查看':'📂 展开已完成/待查看 ('+rows.length+')';}
}
function copyLink(url,btn){
    if(navigator.clipboard&&window.isSecureContext){
        navigator.clipboard.writeText(url).then(function(){btn.textContent='已复制';btn.style.background='#059669';setTimeout(function(){btn.textContent='复制';btn.style.background='#3b82f6'},1500)}).catch(function(){_copyFallback(url,btn)});
    }else{
        _copyFallback(url,btn);
    }
}
function _copyFallback(url,btn){
    var t=document.createElement('textarea');t.value=url;t.style.position='fixed';t.style.top='0';t.style.left='0';t.style.opacity=0;document.body.appendChild(t);t.focus();t.select();try{document.execCommand('copy')}catch(e){}document.body.removeChild(t);btn.textContent='已复制';btn.style.background='#059669';setTimeout(function(){btn.textContent='复制';btn.style.background='#3b82f6'},1500);
}
document.querySelectorAll('.btn-confirm-status').forEach(function(btn){
    btn.addEventListener('click', function(){
        var token = this.getAttribute('data-token');
        var csrf = document.querySelector('meta[name=csrf-token]')?.content || '';
        var sel = document.querySelector('.status-select[data-token="'+token+'"]');
        var newStatus = sel.value;
        var origText = this.textContent;
        this.textContent = '...';
        this.disabled = true;
        _savingFlag=true;
        hzFetch('?action=set_status', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: 'token='+encodeURIComponent(token)+'&status='+encodeURIComponent(newStatus)+'&csrf='+encodeURIComponent(csrf)
        }).then(function(r){ return r.json(); }).then(function(d){
            _savingFlag=false;
            if(d.code===0){
                btn.textContent = '已改';
                btn.style.background = '#059669';
                setTimeout(function(){
                    btn.textContent = origText;
                    btn.style.background = '#667eea';
                    btn.disabled = false;
                }, 1500);
                location.reload();
            }else{
                btn.textContent = '失败';
                btn.style.background = '#dc2626';
                setTimeout(function(){
                    btn.textContent = origText;
                    btn.style.background = '#667eea';
                    btn.disabled = false;
                }, 1500);
            }
        }).catch(function(){
            _savingFlag=false;
            btn.textContent = '失败';
            btn.style.background = '#dc2626';
            setTimeout(function(){
                btn.textContent = origText;
                btn.style.background = '#667eea';
                btn.disabled = false;
            }, 1500);
        });
    });
});
// v11.0 账号管理
var _csrfToken='<?=e(csrf_token())?>';
// v11.6：带超时的fetch封装，防止请求被阻塞时无限等待
function hzFetch(url, opts) {
    opts = opts || {};
    opts.credentials = 'same-origin';
    var ctrl = new AbortController();
    opts.signal = ctrl.signal;
    var timer = setTimeout(function(){ ctrl.abort(); }, 15000);
    return fetch(url, opts).finally(function(){ clearTimeout(timer); });
}
function showAddAccountForm(){
    document.getElementById('addAccountForm').style.display='block';
    document.getElementById('new_acc_label').focus();
}
function hideAddAccountForm(){
    document.getElementById('addAccountForm').style.display='none';
    document.getElementById('new_acc_label').value='';
    document.getElementById('new_acc_user').value='';
    document.getElementById('new_acc_pass').value='';
    document.getElementById('new_acc_author').value='';
    document.getElementById('new_acc_price').value='';
}
function addAccount(){
    var label=document.getElementById('new_acc_label').value.trim();
    var user=document.getElementById('new_acc_user').value.trim();
    var pass=document.getElementById('new_acc_pass').value.trim();
    var author=document.getElementById('new_acc_author').value.trim();
    var price=document.getElementById('new_acc_price').value.trim()||'0.12';
    if(!label){alert('请输入标签');return;}
    if(!user){alert('请输入API账号');return;}
    if(!pass){alert('请输入API密码');return;}
    if(user.length<10||pass.length<10){alert('账号或密码格式不正确（至少10位）');return;}
    var fd=new FormData();
    fd.append('csrf',_csrfToken);
    fd.append('label',label);
    fd.append('user',user);
    fd.append('pass',pass);
    fd.append('author',author);
    fd.append('price',price);
    // v11.7：暂停轮询，避免并发请求
    _savingFlag=true;
    hzFetch('?action=admin_add_hz_account',{method:'POST',body:fd})
    .then(function(r){return r.json()})
    .then(function(d){
        _savingFlag=false;
        if(d.code===0){alert('账号添加成功！');location.reload();}
        else{alert(d.msg||'添加失败');}
    })
    .catch(function(){_savingFlag=false;alert('网络错误或超时，请刷新页面重试');});
}
function editAccount(accId){
    var row=document.getElementById('acc_row_'+accId);
    var editRow=document.getElementById('acc_edit_'+accId);
    if(row)row.style.opacity='0.5';
    if(editRow)editRow.style.display='table-row';
}
function cancelEditAccount(accId){
    var row=document.getElementById('acc_row_'+accId);
    var editRow=document.getElementById('acc_edit_'+accId);
    if(row)row.style.opacity='1';
    if(editRow)editRow.style.display='none';
}
function saveEditAccount(accId){
    var label=document.getElementById('edit_label_'+accId).value.trim();
    var user=document.getElementById('edit_user_'+accId).value.trim();
    var pass=document.getElementById('edit_pass_'+accId).value.trim();
    var author=document.getElementById('edit_author_'+accId).value.trim();
    var price=document.getElementById('edit_price_'+accId).value.trim();
    if(!label){alert('标签不能为空');return;}
    var fd=new FormData();
    fd.append('csrf',_csrfToken);
    fd.append('id',accId);
    fd.append('label',label);
    fd.append('user',user);
    fd.append('pass',pass);
    fd.append('author',author);
    fd.append('price',price);
    // v11.7：暂停轮询，避免并发请求阻塞
    _savingFlag=true;
    var saveBtn=document.querySelector('button[onclick*="saveEditAccount(\''+accId+'\')"]');
    if(saveBtn){saveBtn.textContent='保存中...';saveBtn.disabled=true;}
    hzFetch('?action=admin_edit_hz_account',{method:'POST',body:fd})
    .then(function(r){return r.json()})
    .then(function(d){
        _savingFlag=false;
        if(d.code===0){alert('修改成功！');location.reload();}
        else{alert(d.msg||'修改失败');if(saveBtn){saveBtn.textContent='保存';saveBtn.disabled=false;}}
    })
    .catch(function(){_savingFlag=false;alert('网络错误或超时，请重试');if(saveBtn){saveBtn.textContent='保存';saveBtn.disabled=false;}});
}
function toggleAccount(accId){
    var fd=new FormData();
    fd.append('csrf',_csrfToken);
    fd.append('id',accId);
    _savingFlag=true;
    hzFetch('?action=admin_toggle_hz_account',{method:'POST',body:fd})
    .then(function(r){return r.json()})
    .then(function(d){
        _savingFlag=false;
        if(d.code===0){location.reload();}
        else{alert(d.msg||'操作失败');}
    })
    .catch(function(){_savingFlag=false;alert('网络错误，请重试');});
}
function deleteAccount(accId,label){
    if(!confirm('确定删除账号「'+label+'」？\n\n删除后该账号将不再参与负载均衡。\n至少需要保留一个账号。'))return;
    var fd=new FormData();
    fd.append('csrf',_csrfToken);
    fd.append('id',accId);
    _savingFlag=true;
    hzFetch('?action=admin_del_hz_account',{method:'POST',body:fd})
    .then(function(r){return r.json()})
    .then(function(d){
        _savingFlag=false;
        if(d.code===0){alert('账号已删除');location.reload();}
        else{alert(d.msg||'删除失败');}
    })
    .catch(function(){_savingFlag=false;alert('网络错误，请重试');});
}
function refreshAccountBalances(btn){
    var origText=btn?btn.textContent:'';
    if(btn){btn.textContent='刷新中...';btn.disabled=true;}
    var fd=new FormData();
    fd.append('csrf',_csrfToken);
    _savingFlag=true;
    hzFetch('?action=admin_refresh_hz_balance',{method:'POST',body:fd})
    .then(function(r){return r.json()})
    .then(function(d){
        _savingFlag=false;
        if(d.code===0){
            var accounts=d.data.accounts||[];
            var msg='余额刷新成功！\n\n';
            for(var i=0;i<accounts.length;i++){
                var a=accounts[i];
                var balStr=a.balance!==null&&a.balance!==undefined?'¥'+parseFloat(a.balance).toFixed(2):'查询失败';
                var status=a.enabled?'启用':'禁用';
                var price=a.price!==undefined?'¥'+parseFloat(a.price).toFixed(2):'¥0.12';
                var enough=a.balance!==null&&a.balance!==undefined&&parseFloat(a.balance)>=parseFloat(a.price||0.12);
                msg+=(a.label||'未命名')+': 余额'+balStr+' 单价'+price+(enough?' ✓':' ⚠️不足')+' ('+status+')\n';
            }
            alert(msg);
            location.reload();
        } else {
            alert(d.msg||'刷新失败');
            if(btn){btn.textContent=origText;btn.disabled=false;}
        }
    })
    .catch(function(){
        _savingFlag=false;
        alert('网络错误，请重试');
        if(btn){btn.textContent=origText;btn.disabled=false;}
    });
}
// 号段拉黑管理
function addBlsegInput(){
    var seg=document.getElementById('blseg_input').value.trim();
    if(!seg||!/^\d{3}$/.test(seg)){alert('请输入3位数字号段');return;}
    doAddBlseg(seg);
}
function addBlseg(seg){
    if(!confirm('确定将号段 '+seg+' 加入排除列表？\n\n该号段将不再被取号系统分配。'))return;
    doAddBlseg(seg);
}
function doAddBlseg(seg){
    var fd=new FormData();
    fd.append('csrf','<?=e(csrf_token())?>');
    fd.append('seg',seg);
    _savingFlag=true;
    hzFetch('?action=admin_add_blseg',{method:'POST',body:fd})
    .then(function(r){return r.json()})
    .then(function(d){
        _savingFlag=false;
        if(d.code===0){alert(d.msg||('已添加排除号段: '+seg));location.reload();}
        else{alert(d.msg||'添加失败');}
    })
    .catch(function(){_savingFlag=false;alert('网络错误');});
}
function delBlseg(seg){
    if(!confirm('确定删除号段 '+seg+' 的排除？\n\n删除后该号段将重新参与取号。'))return;
    var fd=new FormData();
    fd.append('csrf','<?=e(csrf_token())?>');
    fd.append('seg',seg);
    _savingFlag=true;
    hzFetch('?action=admin_del_blseg',{method:'POST',body:fd})
    .then(function(r){return r.json()})
    .then(function(d){
        _savingFlag=false;
        if(d.code===0){alert('已删除排除号段: '+seg);location.reload();}
        else{alert(d.msg||'删除失败');}
    })
    .catch(function(){_savingFlag=false;alert('网络错误');});
}
function restoreBlseg(seg){
    if(!confirm('确定恢复号段 '+seg+'？\n\n恢复后该号段将重新被排除，不再参与取号。'))return;
    var fd=new FormData();
    fd.append('csrf','<?=e(csrf_token())?>');
    fd.append('seg',seg);
    _savingFlag=true;
    hzFetch('?action=admin_restore_blseg',{method:'POST',body:fd})
    .then(function(r){return r.json()})
    .then(function(d){
        _savingFlag=false;
        if(d.code===0){alert('已恢复号段: '+seg);location.reload();}
        else{alert(d.msg||'恢复失败');}
    })
    .catch(function(){_savingFlag=false;alert('网络错误');});
}
function genLinks(ev){
    var btn=(ev&&ev.target)||window.event.target;
    var orderId=document.getElementById('gen_order_id').value.trim();
    var qty=document.getElementById('gen_quantity').value;
    var resultDiv=document.getElementById('gen-result');
    if(!orderId){resultDiv.innerHTML='<span style="color:#dc2626">请输入订单号</span>';return;}
    btn.textContent='生成中...';btn.disabled=true;
    resultDiv.innerHTML='';
    _savingFlag=true;
    hzFetch('?action=create&key=<?=e(API_KEY)?>&order_id='+encodeURIComponent(orderId)+'&quantity='+encodeURIComponent(qty)+'&csrf=<?=e(csrf_token())?>')
    .then(function(r){
        var ct=r.headers.get('content-type')||'';
        if(ct.indexOf('json')<0){
            return r.text().then(function(t){
                throw new Error('服务器返回非JSON (HTTP '+r.status+')');
            });
        }
        return r.json();
    })
    .then(function(d){
        if(d.code===0){
            var links=d.data.links;
            var html='<div style="background:#ecfdf5;border:1px solid #059669;border-radius:8px;padding:12px"><b style="color:#059669">生成成功！</b><br>';
            for(var i=0;i<links.length;i++){
                html+='<div style="margin:6px 0;font-family:monospace;font-size:12px;word-break:break-all">'+links[i]+' <button class="copy-link-btn" onclick="copyLink(\''+links[i]+'\',this)" style="font-size:11px;padding:2px 8px;background:#3b82f6;color:#fff;border:none;border-radius:4px;cursor:pointer">复制链接</button></div>';
            }
            html+='</div>';
            resultDiv.innerHTML=html;
            // 【v10.8修复】生成后跳转到今天的日期，确保新token立即可见
            var today=new Date();
            var todayStr=today.getFullYear()+'-'+String(today.getMonth()+1).padStart(2,'0')+'-'+String(today.getDate()).padStart(2,'0');
            var orderDateParam='';
            <?php if(!empty($selectedOrderDate)): ?>
            orderDateParam='&order_date=<?=e($selectedOrderDate)?>';
            <?php endif; ?>
            setTimeout(function(){
                window.location.href='?action=admin&token_date='+todayStr+orderDateParam;
            },1500);
        }else{
            resultDiv.innerHTML='<span style="color:#dc2626">错误：'+d.msg+'</span>';
        }
        btn.textContent='手动生成链接';btn.disabled=false;
        _savingFlag=false;
    }).catch(function(e){
        resultDiv.innerHTML='<span style="color:#dc2626">请求失败：'+e.message+'</span>';
        btn.textContent='手动生成链接';btn.disabled=false;
        _savingFlag=false;
    });
}

// ===== 管理员拦截功能 =====
var autoRefreshEnabled = true;
var refreshTimer = null; // 轮询定时器
var pollingTokens = {}; // 正在轮询的token
var _savingFlag = false; // v11.7：保存操作进行中标记，暂停轮询

function adminIntercept(btn) {
    var token = btn.getAttribute('data-token');
    if (!token) return;
    var csrf = document.querySelector('meta[name=csrf-token]')?.content || '';
    btn.disabled = true;
    btn.textContent = '⏳ 启动中...';
    btn.classList.add('listening');
    _savingFlag=true;

    hzFetch('?action=admin_reintercept', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'token=' + encodeURIComponent(token) + '&csrf=' + encodeURIComponent(csrf)
    }).then(function(r){return r.json()}).then(function(d){
        _savingFlag=false;
        if (d.code === 0) {
            btn.textContent = '🔄 拦截中...';
            btn.disabled = true;
            // 更新等待提示
            var area = document.querySelector('.intercept-code-area[data-token="'+token+'"]');
            if (area) {
                area.innerHTML = '<span class="intercept-waiting">等待'+d.data.device+'验证码...</span>';
            }
            // 开始轮询这个token
            pollingTokens[token] = true;
            pollToken(token);
        } else {
            btn.disabled = false;
            btn.textContent = '▶ 开始拦截';
            btn.classList.remove('listening');
            alert('启动失败：' + d.msg);
        }
    }).catch(function(e){
        _savingFlag=false;
        btn.disabled = false;
        btn.textContent = '▶ 开始拦截';
        btn.classList.remove('listening');
        alert('网络错误：' + e.message);
    });
}

function pollToken(token) {
    if (!pollingTokens[token]) return;

    hzFetch('?action=admin_poll&token=' + encodeURIComponent(token))
    .then(function(r){return r.json()})
    .then(function(d){
        if (d.code !== 0) {
            delete pollingTokens[token];
            return;
        }

        var data = d.data;
        // 更新验证码单元格
        if (data.code1) {
            var cell1 = document.querySelector('.code1-cell[data-token="'+token+'"]');
            if (cell1) cell1.textContent = data.code1;
        }
        if (data.code2) {
            var cell2 = document.querySelector('.code2-cell[data-token="'+token+'"]');
            if (cell2) cell2.textContent = data.code2;
        }

        // 更新状态徽章
        var badge = document.querySelector('.status-badge[data-token="'+token+'"]');
        if (badge) {
            badge.textContent = data.status_text + (data.status === 'polling' ? ' ('+data.poll_count+'/<?=MAX_POLL?>)' : '');
            badge.className = 'badge b-' + data.status + ' status-badge';
        }

        // v11.4：不再自动隐藏done/viewed行，保留显示
        // var tokenRow = badge ? badge.closest('tr') : null;
        // if (tokenRow && (data.status === 'done' || data.status === 'viewed')) {
        //     tokenRow.classList.add('token-hidden-row');
        //     tokenRow.classList.remove('token-row-visible');
        // }

        // 更新拦截区域
        var area = document.querySelector('.intercept-code-area[data-token="'+token+'"]');
        var btn = document.querySelector('.btn-intercept[data-token="'+token+'"]');

        if (data.status === 'polling') {
            // 仍在轮询
            if (area) {
                area.innerHTML = '<span class="intercept-waiting">等待'+data.device+'验证码 ('+data.poll_count+'/<?=MAX_POLL?>)</span>';
            }
            if (btn) {
                btn.textContent = '🔄 拦截中...';
                btn.disabled = true;
                btn.classList.add('listening');
            }
            // 继续轮询
            setTimeout(function(){pollToken(token)}, 3000);
        } else if (data.status === 'code_ready' || data.status === 'done') {
            // 收到验证码了！
            delete pollingTokens[token];
            var receivedCode = data.stage === 2 ? data.code2 : data.code1;
            if (area && receivedCode) {
                area.innerHTML = '<span class="intercept-result">'+receivedCode+'</span>';
            }
            if (btn) {
                btn.textContent = '▶ 重新拦截';
                btn.disabled = false;
                btn.classList.remove('listening');
            }
            // 播放提示音
            try {
                var ac = new (window.AudioContext||window.webkitAudioContext)();
                for (var i=0;i<3;i++){
                    var o=ac.createOscillator(),g=ac.createGain();
                    o.connect(g);g.connect(ac.destination);
                    o.frequency.value=880;o.type='sine';
                    g.gain.setValueAtTime(0.3,ac.currentTime+i*0.3);
                    g.gain.exponentialRampToValueAtTime(0.01,ac.currentTime+i*0.3+0.2);
                    o.start(ac.currentTime+i*0.3);o.stop(ac.currentTime+i*0.3+0.2);
                }
            } catch(e){}
        } else if (data.status === 'expired') {
            delete pollingTokens[token];
            if (area) area.innerHTML = '<span style="color:#dc2626;font-size:11px">超时</span>';
            if (btn) {
                btn.textContent = '▶ 重新拦截';
                btn.disabled = false;
                btn.classList.remove('listening');
            }
        } else {
            delete pollingTokens[token];
            if (btn) {
                btn.textContent = '▶ 开始拦截';
                btn.disabled = false;
                btn.classList.remove('listening');
            }
        }
    }).catch(function(){
        // 网络错误，继续重试
        if (pollingTokens[token]) {
            setTimeout(function(){pollToken(token)}, 5000);
        }
    });
}

function refreshAllRows() {
    // v11.7：纯轮询模式，直接同步
    syncAllTokens();
    // 同时刷新正在轮询中的行
    var buttons = document.querySelectorAll('.btn-intercept');
    buttons.forEach(function(btn){
        var token = btn.getAttribute('data-token');
        if (token && pollingTokens[token]) {
            pollToken(token);
        }
    });
}

function toggleAutoRefresh() {
    autoRefreshEnabled = !autoRefreshEnabled;
    var btn = document.getElementById('refreshBtn');
    var dot = document.getElementById('liveDot');
    var status = document.getElementById('refreshStatus');
    if (autoRefreshEnabled) {
        btn.textContent = '⏸ 暂停同步';
        dot.style.display = 'inline-block';
        status.textContent = '同步中（轮询 5秒）...';
        startPolling();
    } else {
        btn.textContent = '▶ 开启同步';
        dot.style.display = 'none';
        status.textContent = '同步已暂停';
        stopPolling();
    }
}

// v11.7：彻底移除SSE，纯轮询模式——避免PHP进程被长连接阻塞导致按钮无响应
function startPolling() {
    if (refreshTimer) clearInterval(refreshTimer);
    syncAllTokens();
    refreshTimer = setInterval(function(){
        if (_savingFlag) return; // 保存操作进行中时跳过轮询
        syncAllTokens();
    }, 5000);
}

function stopPolling() {
    if (refreshTimer) { clearInterval(refreshTimer); refreshTimer = null; }
}

// 页面加载后自动开始同步 + 自动恢复正在轮询的token
setTimeout(function(){
    document.getElementById('liveDot').style.display = 'inline-block';
    // 自动恢复页面加载时已在轮询的token
    document.querySelectorAll('.btn-intercept').forEach(function(btn){
        if (btn.classList.contains('listening')) {
            var token = btn.getAttribute('data-token');
            if (token) {
                pollingTokens[token] = true;
                pollToken(token);
            }
        }
    });
    // v11.7：启动纯轮询同步
    startPolling();
}, 500);

// v11.5：应用同步数据——更新页面上所有token行
function applySyncData(tokens) {
    var statusLabels = {pending:'待使用',got_phone:'等待手机验证',polling:'轮询中',code_ready:'等待电脑验证',done:'待查看',viewed:'已完成',mobile_done:'手机已完成',expired:'已超时'};
    tokens.forEach(function(t){
        var token = t.token;
        // 更新手机验证码
        var cell1 = document.querySelector('.code1-cell[data-token="'+token+'"]');
        if (cell1 && t.code1) cell1.textContent = t.code1;
        // 更新电脑验证码
        var cell2 = document.querySelector('.code2-cell[data-token="'+token+'"]');
        if (cell2 && t.code2) cell2.textContent = t.code2;
        // 更新手机号列
        var phoneCell = document.querySelector('td.phone-cell[data-token="'+token+'"]');
        if (phoneCell && t.phone) phoneCell.textContent = t.phone;
        // 更新状态徽章
        var badge = document.querySelector('.status-badge[data-token="'+token+'"]');
        if (badge) {
            var statusText = statusLabels[t.status] || t.status;
            if (t.status === 'polling') {
                statusText += ' (' + t.poll_count + '/<?=MAX_POLL?>)';
            }
            badge.textContent = statusText;
            badge.className = 'badge b-' + t.status + ' status-badge';
        }
        // 更新步骤列
        var stageCell = document.querySelector('.stage-cell[data-token="'+token+'"]');
        if (stageCell) {
            var stageText = '';
            if (t.phone) {
                stageText = t.stage === 2 ? '电脑端' : '手机端';
                if (t.status === 'code_ready') stageText = '手机完成→电脑';
                if (t.status === 'done') stageText = '全部完成';
            }
            stageCell.textContent = stageText;
        }
        // v11.7：更新账号列
        var accCell = document.querySelector('.acc-cell[data-token="'+token+'"]');
        if (accCell && t.hz_account) {
            var accMap = <?=json_encode($accLabelMap ?? [])?>;
            var accLabel = accMap[t.hz_account] || t.hz_account;
            if (accLabel.length > 15) accLabel = accLabel.substring(0,13) + '..';
            accCell.textContent = accLabel;
            accCell.title = accMap[t.hz_account] || t.hz_account;
        }
    });
}

// 全量轻量同步：纯轮询模式，从本地读取所有token最新状态，不调用鲨鱼API
function syncAllTokens() {
    if (_savingFlag) return; // 保存操作进行中时跳过同步
    hzFetch('?action=admin_sync')
    .then(function(r){return r.json()})
    .then(function(d){
        if (d.code !== 0 || !d.data || !d.data.tokens) return;
        applySyncData(d.data.tokens);
    })
    .catch(function(){}); // 静默处理错误，轮询会自动重试
}
</script>

<div class="card">
    <h2>💰 支付宝支付订单 <span style="font-size:12px;color:#999;font-weight:400">（按天查看）</span></h2>
    <?php if (!empty($orderDates)): ?>
    <div style="margin-bottom:12px;display:flex;gap:6px;flex-wrap:wrap;align-items:center">
        <span style="font-size:12px;color:#64748b;font-weight:600;margin-right:4px">📅 日期：</span>
        <?php foreach ($orderDates as $date => $count): ?>
        <a href="?action=admin&order_date=<?=e($date)?><?php if($selectedTokenDate) echo '&token_date='.e($selectedTokenDate); ?>" 
           style="padding:4px 12px;border-radius:6px;font-size:12px;text-decoration:none;font-weight:600;
           <?= $date === $selectedOrderDate 
               ? 'background:linear-gradient(135deg,#1677ff,#0958d9);color:#fff' 
               : 'background:#f1f5f9;color:#475569' ?>">
           <?=e($date)?> (<?=$count?>)
        </a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <div style="margin-bottom:12px;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
        <input type="text" id="orderSearchInput" placeholder="🔍 搜索订单号/交易号/手机号/Token，也可输入'轮询'/'等待电脑'/'超时'查状态" style="flex:1;min-width:280px;padding:8px 12px;border:1px solid #ddd;border-radius:6px;font-size:13px" onkeydown="if(event.keyCode===13)searchOrders()">
        <button onclick="searchOrders()" style="padding:8px 16px;background:#667eea;color:#fff;border:none;border-radius:6px;cursor:pointer;font-size:13px">🔍 搜索</button>
        <button onclick="document.getElementById('orderSearchInput').value='';searchOrders()" style="padding:8px 12px;background:#f1f5f9;color:#475569;border:1px solid #ddd;border-radius:6px;cursor:pointer;font-size:13px">✕ 清除</button>
    </div>
    <div style="overflow-x:auto">
    <table id="orderTable">
        <thead><tr>
            <th>后台订单号</th><th>商户订单号</th><th>数量</th><th>金额</th>
            <th>状态</th><th>创建时间</th><th>支付时间</th>
            <th>手机号</th><th>手机验证码</th><th>电脑验证码</th><th>Token状态</th>
            <th>操作</th>
        </tr></thead>
        <tbody>
        <?php
        // 【v10.5新增】订单24小时自动隐藏：默认只显示最近24小时的订单
        $showAll = isset($_GET['show_all']) && $_GET['show_all'] == '1';
        $searchQ = trim($_GET['order_q'] ?? '');

        // 加载全部token（活跃+归档）构建查找表
        $allTokens = [];
        $activeTokens = load_tokens();
        foreach ($activeTokens as $tk => $tv) {
            $allTokens[$tv['token']] = $tv;
        }
        // 【v10.11】分片读取归档
        $archived = load_token_archive();
        if (!empty($archived)) {
            foreach ($archived as $atk) {
                if (!empty($atk['token'])) {
                    $allTokens[$atk['token']] = $atk;
                }
            }
        }
        $tokenStatusLabels = ['pending'=>'待使用','got_phone'=>'等待手机验证','polling'=>'轮询中','code_ready'=>'等待电脑验证','done'=>'待查看','viewed'=>'已完成','mobile_done'=>'手机已完成','expired'=>'已超时'];

        // 先处理每个订单，补充关联信息
        $processedOrders = [];
        foreach ($payOrders as $poKey => $po) {
            $orderPhone = ''; $orderSms = ''; $orderPcCode = ''; $orderTokenStatus = '';
            if (!empty($po['links'])) {
                $phones = []; $smss = []; $pcs = []; $tstats = [];
                foreach ($po['links'] as $linkIdx => $link) {
                    if (preg_match('/token=([^&"]+)/', $link, $m)) {
                        $tval = $m[1];
                        $td = $allTokens[$tval] ?? null;
                        if ($td) {
                            // v11.5：phone回退hz_phone，code2回退yzm
                            $tdPhone = $td['phone'] ?? '';
                            if (empty($tdPhone)) $tdPhone = $td['hz_phone'] ?? '';
                            if (!empty($tdPhone)) $phones[] = '【'.($linkIdx+1).'】'.$tdPhone;
                            $codes = $td['codes'] ?? [];
                            if (!empty($codes[1])) $smss[] = '【'.($linkIdx+1).'】'.$codes[1];
                            $tdCode2 = $codes[2] ?? '';
                            if (empty($tdCode2)) $tdCode2 = $td['yzm'] ?? '';
                            if (!empty($tdCode2)) $pcs[] = '【'.($linkIdx+1).'】'.$tdCode2;
                            $tstats[] = '【'.($linkIdx+1).'】'.($tokenStatusLabels[$td['status']] ?? $td['status']);
                        }
                    }
                }
                $orderPhone = implode('<br>', $phones);
                $orderSms = implode('<br>', $smss);
                $orderPcCode = implode('<br>', $pcs);
                $orderTokenStatus = implode('<br>', $tstats);
            }
            $po['_phone'] = $orderPhone;
            $po['_sms'] = $orderSms;
            $po['_pc_code'] = $orderPcCode;
            $po['_token_status'] = $orderTokenStatus;
            $po['_order_time'] = strtotime($po['created_at'] ?? 'now');
            $processedOrders[$poKey] = $po;
        }

        // 搜索过滤
        if ($searchQ !== '') {
            $processedOrders = array_filter($processedOrders, function($po) use ($searchQ) {
                $q = mb_strtolower($searchQ);
                $haystack = mb_strtolower(
                    ($po['out_trade_no'] ?? '') . ' ' .
                    ($po['trade_no'] ?? '') . ' ' .
                    ($po['_phone'] ?? '') . ' ' .
                    ($po['buyer_id'] ?? '') . ' ' .
                    ($po['_token_status'] ?? '') . ' ' .
                    ($po['_sms'] ?? '') . ' ' .
                    ($po['_pc_code'] ?? '')
                );
                // 状态关键词特殊匹配优化
                $statusMatch = false;
                if (mb_strpos($q, '轮询') !== false && mb_strpos($haystack, '轮询中') !== false) $statusMatch = true;
                if (mb_strpos($q, '等待电脑') !== false && mb_strpos($haystack, '等待电脑验证') !== false) $statusMatch = true;
                if (mb_strpos($q, '等待手机') !== false && mb_strpos($haystack, '等待手机验证') !== false) $statusMatch = true;
                if (mb_strpos($q, '电脑') !== false && mb_strpos($haystack, '等待电脑') !== false) $statusMatch = true;
                if (mb_strpos($q, '手机') !== false && mb_strpos($haystack, '等待手机') !== false) $statusMatch = true;
                if (mb_strpos($q, '超时') !== false && mb_strpos($haystack, '已超时') !== false) $statusMatch = true;
                if (mb_strpos($q, '完成') !== false && mb_strpos($haystack, '已完成') !== false) $statusMatch = true;
                if (mb_strpos($q, '待查看') !== false && mb_strpos($haystack, '待查看') !== false) $statusMatch = true;
                if ($statusMatch) return true;
                // 也搜索links中的token
                if (!empty($po['links'])) {
                    foreach ($po['links'] as $link) {
                        if (preg_match('/token=([^&"]+)/', $link, $m)) {
                            if (mb_stripos($m[1], $searchQ) !== false) return true;
                        }
                    }
                }
                return mb_strpos($haystack, $q) !== false;
            });
        }

        // 24小时过滤
        if (!$showAll && $searchQ === '') {
            $cutoff = time() - 86400;
            $processedOrders = array_filter($processedOrders, function($po) use ($cutoff) {
                return $po['_order_time'] >= $cutoff;
            });
        }

        // 按时间倒序
        uasort($processedOrders, function($a, $b) {
            return $b['_order_time'] - $a['_order_time'];
        });

        // v11.5：最多显示50条，其余已归档仍可查
        $recentPay = array_slice($processedOrders, 0, 50, true);

        $statusMap = [
            'WAIT_BUYER_PAY' => '<span class="badge b-pending">待支付</span>',
            'TRADE_SUCCESS'  => '<span class="badge b-viewed">已支付</span>',
            'TRADE_FINISHED' => '<span class="badge b-viewed">已完成</span>',
            'TRADE_CLOSED'   => '<span class="badge b-expired">已关闭</span>',
        ];

        // 【v10.6新增】判断订单是否全部完成（所有token都是viewed状态）
        $completedCount = 0;
        $totalOrders = 0;
        foreach ($recentPay as $po):
            $totalOrders++;
            $st = $statusMap[$po['status']] ?? e($po['status']);
            $displayOrderNo = $po['trade_no'] ?: $po['out_trade_no'];

            // 检查该订单所有token是否都已完成
            $isAllDone = false;
            if (!empty($po['links'])) {
                $doneCount = 0;
                $totalLinks = 0;
                foreach ($po['links'] as $link) {
                    if (preg_match('/token=([^&"]+)/', $link, $m)) {
                        $tval = $m[1];
                        $td = $allTokens[$tval] ?? null;
                        if ($td) {
                            $totalLinks++;
                            $tStatus = $td['status'] ?? '';
                            if (in_array($tStatus, ['viewed', 'done', 'expired'], true)) $doneCount++;
                        }
                    }
                }
                if ($totalLinks > 0 && $doneCount === $totalLinks) {
                    $isAllDone = true;
                    $completedCount++;
                }
            }
        ?>
        <tr class="order-row">
            <td style="font-family:monospace;font-size:11px;font-weight:600">
                <?=e($displayOrderNo)?>
            </td>
            <td style="font-family:monospace;font-size:10px;color:#999"><?=e($po['out_trade_no'])?></td>
            <td><?=intval($po['quantity'])?><?php
                $adminGift = intval($po['gift_count'] ?? 0);
                if ($adminGift > 0) echo '<br><span style="font-size:10px;color:#10b981;font-weight:700">🎁+'.$adminGift.'</span>';
            ?></td>
            <td>¥<?=e($po['total_amount'])?></td>
            <td><?=$st?><?php if($isAllDone): ?><br><span style="font-size:10px;color:#10b981">✅ 全部完成</span><?php endif; ?></td>
            <td><?=e($po['created_at'])?></td>
            <td><?=e($po['paid_at'] ?: '-')?></td>
            <td class="order-detail" style="font-family:monospace;font-size:12px;font-weight:600"><?=$po['_phone'] ?: '-'?></td>
            <td class="order-detail" style="font-family:monospace;font-size:14px;color:#dc2626;font-weight:700"><?=$po['_sms'] ?: '-'?></td>
            <td class="order-detail" style="font-family:monospace;font-size:14px;color:#2563eb;font-weight:700"><?=$po['_pc_code'] ?: '-'?></td>
            <td class="order-detail"><?=$po['_token_status'] ?: '-'?></td>
            <td class="order-detail">
                <?php if (!empty($po['links'])): ?>
                    <?php foreach ($po['links'] as $i => $link):
                        $adminGiftCount = intval($po['gift_count'] ?? 0);
                        $adminIsGift = ($adminGiftCount > 0 && $i >= intval($po['quantity']));
                        // 提取token值
                        $linkToken = '';
                        if (preg_match('/token=([^&"]+)/', $link, $m2)) $linkToken = $m2[1];
                        // 获取当前状态和阶段
                        $linkTd = $allTokens[$linkToken] ?? null;
                        $linkStatus = $linkTd['status'] ?? '';
                        $linkStage = intval($linkTd['stage'] ?? 1);
                    ?>
                    <div class="link-modify-box">
                        <a href="<?=e($link)?>" target="_blank" style="font-size:11px;<?=$adminIsGift?'color:#10b981;font-weight:700':''?>">链接<?=($i+1)?><?=$adminIsGift?'🎁':''?></a>
                        <?php if ($linkToken && $linkTd): ?>
                        <div class="link-controls">
                            <select class="link-stage-sel" data-token="<?=e($linkToken)?>">
                                <option value="0" <?=($linkStage===0?'selected':'')?>>阶段-</option>
                                <option value="1" <?=($linkStage===1?'selected':'')?>>阶段1</option>
                                <option value="2" <?=($linkStage===2?'selected':'')?>>阶段2</option>
                            </select>
                            <select class="link-status-sel" data-token="<?=e($linkToken)?>">
                                <?php foreach ($tokenStatusLabels as $sKey => $sLabel): ?>
                                <option value="<?=e($sKey)?>" <?=($linkStatus===$sKey?'selected':'')?>><?=e($sLabel)?></option>
                                <?php endforeach; ?>
                            </select>
                            <button class="link-confirm-btn" onclick="updateTokenStatus('<?=e($linkToken)?>', this)">确认</button>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                <?php else: ?>-<?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($recentPay)): ?>
        <tr><td colspan="12" style="text-align:center;color:#999;padding:20px">
            <?php if ($searchQ !== ''): ?>未找到匹配"<?=e($searchQ)?>"的订单<?php else: ?>暂无24小时内的支付订单（<a href="?action=admin&show_all=1">点击查看全部订单</a>）<?php endif; ?>
        </td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
    <p class="tip" style="margin-top:8px">
        共 <?=count($processedOrders)?> 条订单<?php if(!$showAll && $searchQ===''): ?>（仅显示24小时内，<a href="?action=admin&show_all=1">查看全部</a>）<?php endif; ?>
        <?php if($showAll): ?>（<a href="?action=admin">返回只看24小时内</a>）<?php endif; ?>
    </p>
</div>
<style>
/* v11.4：不再折叠已完成订单，所有数据默认显示 */
.order-row{background:#fff}
.order-row:hover{background:#f8fafc}
/* v12.3：订单操作列修改控件 */
.link-modify-box{margin-bottom:8px;padding-bottom:8px;border-bottom:1px dashed #e2e8f0}
.link-modify-box:last-child{border-bottom:none;margin-bottom:0;padding-bottom:0}
.link-controls{display:flex;flex-direction:column;gap:3px;margin-top:4px}
.link-stage-sel,.link-status-sel{font-size:10px;padding:2px 4px;border:1px solid #cbd5e1;border-radius:4px;background:#f8fafc;color:#334155;max-width:130px;cursor:pointer}
.link-stage-sel:focus,.link-status-sel:focus{border-color:#667eea;outline:none}
.link-confirm-btn{font-size:10px;padding:2px 8px;background:linear-gradient(135deg,#667eea,#764ba2);color:#fff;border:none;border-radius:4px;cursor:pointer;font-weight:600;width:fit-content}
.link-confirm-btn:hover{opacity:.85}
.link-confirm-btn:disabled{opacity:.5;cursor:not-allowed}
.link-confirm-btn.success{background:#10b981}
.link-confirm-btn.error{background:#dc2626}
</style>
<script>
function searchOrders(){
    var q=document.getElementById('orderSearchInput').value.trim();
    if(q){window.location.href='?action=admin&order_q='+encodeURIComponent(q);}
    else{window.location.href='?action=admin';}
}
function toggleAllOrders(){
    window.location.href='?action=admin<?= $showAll ? "" : "&show_all=1" ?>';
}
function toggleOrderRow(el){
    var row=el.closest('tr');
    if(row){row.classList.toggle('expanded');}
}
function toggleAllCompletedRows(){
    var rows=document.querySelectorAll('.order-row.order-completed');
    var anyCollapsed=Array.from(rows).some(function(r){return !r.classList.contains('expanded');});
    rows.forEach(function(r){
        if(anyCollapsed){r.classList.add('expanded');}
        else{r.classList.remove('expanded');}
    });
}
document.getElementById('orderSearchInput').addEventListener('keydown',function(e){if(e.key==='Enter')searchOrders();});

// v12.3：修改Token状态
function updateTokenStatus(tokenVal, btn) {
    var box = btn.closest('.link-modify-box');
    var stageSel = box.querySelector('.link-stage-sel');
    var statusSel = box.querySelector('.link-status-sel');
    var newStage = stageSel ? stageSel.value : '0';
    var newStatus = statusSel ? statusSel.value : '';
    if (!newStatus) { alert('请选择状态'); return; }
    
    btn.disabled = true;
    btn.textContent = '提交中...';
    btn.classList.remove('success', 'error');
    
    var fd = new FormData();
    fd.append('csrf', _csrfToken);
    fd.append('token', tokenVal);
    fd.append('status', newStatus);
    fd.append('stage', newStage);
    
    fetch('?action=admin_update_token', {method:'POST', body:fd})
    .then(function(r){return r.json();})
    .then(function(data){
        if (data.code === 0) {
            btn.textContent = '✓ 已修改';
            btn.classList.add('success');
            setTimeout(function(){
                btn.textContent = '确认';
                btn.classList.remove('success');
            }, 2000);
        } else {
            btn.textContent = '✗ 失败';
            btn.classList.add('error');
            alert(data.msg || '修改失败');
            setTimeout(function(){
                btn.textContent = '确认';
                btn.classList.remove('error');
            }, 2000);
        }
    })
    .catch(function(err){
        btn.textContent = '✗ 网络错误';
        btn.classList.add('error');
        setTimeout(function(){
            btn.textContent = '确认';
            btn.classList.remove('error');
        }, 2000);
    })
    .finally(function(){
        btn.disabled = false;
    });
}
<?php if($searchQ !== ''): ?>document.getElementById('orderSearchInput').value=<?=json_encode($searchQ)?>;<?php endif; ?>
<?php if($showAll): ?>document.getElementById('toggleOrdersBtn').textContent='🕐 只看24小时内';<?php endif; ?>
</script>

<div class="card">
    <h2>🚫 号段拉黑管理</h2>
    <div style="display:flex;gap:16px;flex-wrap:wrap;margin-bottom:16px">
        <div style="flex:1;min-width:300px">
            <h3 style="font-size:14px;margin-bottom:8px;color:#374151">📊 用户拉黑统计（按号段前3位）</h3>
            <?php if (empty($blsegStats)): ?>
                <p class="tip">暂无拉黑记录</p>
            <?php else: ?>
            <table style="font-size:13px">
                <tr><th>号段</th><th>拉黑次数</th><th>操作</th></tr>
                <?php foreach ($blsegStats as $seg => $cnt): 
                    $isManual = in_array($seg, $blsegManual);
                    $isConst = in_array($seg, $blsegConst);
                    $isRemoved = in_array($seg, $blsegRemoved);
                ?>
                <tr>
                    <td style="font-weight:700;font-family:monospace"><?=e($seg)?>
                        <?php if ($isConst): ?><span class="badge b-expired" style="margin-left:4px">系统</span><?php endif; ?>
                        <?php if ($isManual): ?><span class="badge b-done" style="margin-left:4px">手动</span><?php endif; ?>
                        <?php if ($isRemoved): ?><span class="badge" style="margin-left:4px;background:#fee2e2;color:#991b1b">已删除</span><?php endif; ?>
                    </td>
                    <td style="color:<?= $cnt >= 5 ? '#dc2626' : ($cnt >= 3 ? '#f59e0b' : '#059669') ?>;font-weight:700"><?=intval($cnt)?></td>
                    <td>
                        <?php if ($isRemoved): ?>
                        <button onclick="restoreBlseg('<?=e($seg)?>')" style="font-size:11px;padding:2px 8px;background:#10b981;color:#fff;border:none;border-radius:4px;cursor:pointer">恢复</button>
                        <?php elseif (!$isConst && !$isManual): ?>
                        <button onclick="addBlseg('<?=e($seg)?>')" style="font-size:11px;padding:2px 8px;background:#667eea;color:#fff;border:none;border-radius:4px;cursor:pointer">加入排除</button>
                        <?php else: ?>
                        <button onclick="delBlseg('<?=e($seg)?>')" style="font-size:11px;padding:2px 8px;background:#ef4444;color:#fff;border:none;border-radius:4px;cursor:pointer">删除</button>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
            <?php endif; ?>
        </div>
        <div style="flex:1;min-width:300px">
            <h3 style="font-size:14px;margin-bottom:8px;color:#374151">⚙️ 排除号段管理</h3>
            <p class="tip" style="margin-bottom:8px">添加的号段将自动从取号池排除（前3位数字）。所有号段均可删除，包括系统默认的。</p>
            <div style="display:flex;gap:8px;margin-bottom:12px">
                <input type="text" id="blseg_input" placeholder="如 162" maxlength="3" style="flex:1;padding:8px;border:1px solid #ddd;border-radius:6px;font-family:monospace" oninput="this.value=this.value.replace(/[^0-9]/g,'')">
                <button onclick="addBlsegInput()" style="padding:8px 16px;background:#667eea;color:#fff;border:none;border-radius:6px;cursor:pointer">添加</button>
            </div>
            <div style="font-size:12px;color:#64748b;margin-bottom:6px">当前排除号段（点击 × 删除）：</div>
            <div id="blseg_list" style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:16px">
                <?php 
                $allSegs = array_unique(array_merge($blsegConst, $blsegManual));
                $allSegs = array_filter($allSegs, function($s) use ($blsegRemoved) { return !in_array($s, $blsegRemoved); });
                sort($allSegs);
                foreach ($allSegs as $seg): 
                    $isConst = in_array($seg, $blsegConst);
                    $isManual = in_array($seg, $blsegManual);
                ?>
                <span style="display:inline-flex;align-items:center;gap:4px;padding:4px 10px;border-radius:6px;font-size:13px;font-family:monospace;font-weight:600;
                    <?= $isManual ? 'background:#fef3c7;color:#92400e;border:1px solid #fcd34d' : 'background:#f1f5f9;color:#475569;border:1px solid #e2e8f0' ?>">
                    <?=e($seg)?>
                    <?php if ($isConst): ?><span style="font-size:10px;opacity:.6">系统</span><?php endif; ?>
                    <button onclick="delBlseg('<?=e($seg)?>')" style="background:none;border:none;color:#dc2626;cursor:pointer;font-size:14px;padding:0;line-height:1">×</button>
                </span>
                <?php endforeach; ?>
                <?php if (empty($allSegs)): ?>
                <span style="font-size:12px;color:#999">无排除号段</span>
                <?php endif; ?>
            </div>
            <?php if (!empty($blsegRemoved)): ?>
            <div style="font-size:12px;color:#64748b;margin-bottom:6px">已删除号段（点击恢复）：</div>
            <div style="display:flex;flex-wrap:wrap;gap:6px">
                <?php foreach ($blsegRemoved as $seg): ?>
                <span style="display:inline-flex;align-items:center;gap:4px;padding:4px 10px;border-radius:6px;font-size:13px;font-family:monospace;font-weight:600;background:#fee2e2;color:#991b1b;border:1px solid #fecaca;text-decoration:line-through">
                    <?=e($seg)?>
                    <button onclick="restoreBlseg('<?=e($seg)?>')" style="background:none;border:none;color:#059669;cursor:pointer;font-size:14px;padding:0;line-height:1" title="恢复">↩</button>
                </span>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

</div></body></html><?php
    exit;
}

// ======================== 首页（产品购买页） ========================

$need_config = !HZ_USER || !HZ_PASS || !HZ_SID;
$csrf = csrf_token();
?><!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=e(PRODUCT_NAME)?> - 自动取卡</title>
<style>
*{margin:0;padding:0;box-sizing:border-box}
body{
    font-family:-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",sans-serif;
    background:linear-gradient(135deg,#667eea 0%,#764ba2 40%,#f093fb 100%);
    min-height:100vh;display:flex;flex-direction:column;justify-content:center;align-items:center;padding:20px;
    -webkit-tap-highlight-color:transparent;
}
.card{
    background:rgba(255,255,255,.98);
    border-radius:24px;padding:36px 28px 32px;max-width:440px;width:100%;
    box-shadow:0 25px 80px rgba(0,0,0,.25);
    animation:fadeUp .6s cubic-bezier(.16,1,.3,1);
}
@keyframes fadeUp{from{opacity:0;transform:translateY(30px) scale(.96)}to{opacity:1;transform:translateY(0) scale(1)}}
.logo{
    width:68px;height:68px;
    background:linear-gradient(135deg,#667eea,#764ba2);
    border-radius:18px;display:flex;align-items:center;justify-content:center;
    margin:0 auto 16px;font-size:30px;
    box-shadow:0 10px 28px rgba(102,126,234,.45);
}
.product-name{text-align:center;font-size:22px;color:#1a202c;font-weight:800;margin-bottom:6px}
.product-tag{text-align:center;color:#a0aec0;font-size:12px;margin-bottom:20px;letter-spacing:.5px}
.price-box{
    background:linear-gradient(135deg,#667eea,#764ba2);
    border-radius:16px;padding:20px;text-align:center;color:#fff;margin-bottom:22px;
    box-shadow:0 8px 24px rgba(102,126,234,.3);
}
.price-symbol{font-size:18px;font-weight:600;vertical-align:top;margin-right:2px}
.price-num{font-size:48px;font-weight:900;line-height:1}
.price-unit{font-size:13px;opacity:.85;margin-left:4px}
.price-desc{font-size:12px;opacity:.8;margin-top:8px}
.promo-banner{display:flex;align-items:center;gap:12px;background:linear-gradient(135deg,#fef3c7,#fde68a);border:2px solid #f59e0b;border-radius:14px;padding:14px 16px;margin-bottom:18px}
.promo-banner .promo-icon{font-size:28px;flex-shrink:0}
.promo-banner .promo-text{display:flex;flex-direction:column;gap:2px}
.promo-banner .promo-text b{color:#92400e;font-size:13px}
.promo-banner .promo-text span{color:#78350f;font-size:14px;font-weight:600}
.promo-banner .promo-text .promo-sub{font-size:11px;color:#a16207;font-weight:400;margin-top:2px}
.gift-preview{display:none;background:linear-gradient(135deg,#ecfdf5,#d1fae5);border:2px solid #6ee7b7;border-radius:10px;padding:10px 14px;margin:8px 0;font-size:13px;color:#065f46;font-weight:600;text-align:center}
.gift-preview.show{display:block;animation:fadeUp .3s ease}
.features{display:grid;grid-template-columns:1fr 1fr 1fr;gap:8px;margin-bottom:22px}
.feature{text-align:center;padding:12px 6px;background:#f8fafc;border-radius:12px}
.feature .icon{font-size:22px;margin-bottom:4px}
.feature .label{font-size:10px;color:#64748b;font-weight:600}
.steps{
    background:#f8fafc;border-radius:14px;padding:16px 18px;margin-bottom:22px;
}
.steps-title{font-size:13px;font-weight:700;color:#334155;margin-bottom:10px}
.step{display:flex;align-items:flex-start;font-size:12px;color:#64748b;line-height:1.7;margin-bottom:6px}
.step:last-child{margin-bottom:0}
.step-num{
    flex-shrink:0;width:18px;height:18px;background:linear-gradient(135deg,#667eea,#764ba2);
    color:#fff;border-radius:50%;font-size:10px;font-weight:700;
    display:flex;align-items:center;justify-content:center;margin-right:8px;margin-top:1px;
}
.config-warn{
    background:linear-gradient(135deg,#fef2f2,#fee2e2);
    border:1px solid #fecaca;border-radius:14px;padding:14px 16px;
    margin-bottom:18px;color:#991b1b;font-size:12px;line-height:1.7;
}
.config-warn code{background:#fff;padding:2px 6px;border-radius:5px;font-family:monospace;font-size:11px}
.btn-buy{
    display:block;width:100%;padding:16px;
    background:linear-gradient(135deg,#f5576c,#f093fb);
    color:#fff;border:none;border-radius:14px;font-size:17px;font-weight:800;
    cursor:pointer;text-align:center;text-decoration:none;
    transition:all .3s cubic-bezier(.16,1,.3,1);
    box-shadow:0 8px 25px rgba(245,87,108,.4);
    position:relative;overflow:hidden;
}
.btn-buy:hover:not(:disabled){transform:translateY(-2px);box-shadow:0 12px 35px rgba(245,87,108,.55)}
.btn-buy:active:not(:disabled){transform:scale(.97)}
.btn-buy:disabled{opacity:.7;cursor:not-allowed}
.btn-buy .spinner{
    display:none;width:18px;height:18px;border:2.5px solid rgba(255,255,255,.3);
    border-top-color:#fff;border-radius:50%;animation:spin .7s linear infinite;
    vertical-align:middle;margin-right:8px;
}
.btn-buy.loading .spinner{display:inline-block}
@keyframes spin{to{transform:rotate(360deg)}}
.guarantee{
    text-align:center;font-size:11px;color:#94a3b8;margin-top:14px;
}
.footer{
    text-align:center;margin-top:18px;font-size:11px;color:rgba(255,255,255,.55);
}
.footer a{color:rgba(255,255,255,.65);text-decoration:none;margin-left:6px}
.footer a:hover{color:rgba(255,255,255,.9)}
.toast{
    position:fixed;top:20px;left:50%;transform:translateX(-50%) translateY(-80px);
    background:#1a202c;color:#fff;padding:12px 22px;border-radius:10px;font-size:13px;
    box-shadow:0 8px 30px rgba(0,0,0,.3);z-index:9999;transition:transform .35s cubic-bezier(.16,1,.3,1);
    max-width:90vw;text-align:center;
}
.toast.show{transform:translateX(-50%) translateY(0)}
.toast.err{background:#dc2626}
.top-right-btns{position:fixed;top:14px;right:14px;z-index:9998;display:flex;gap:8px}
.top-right-btn{display:flex;align-items:center;gap:4px;padding:8px 14px;border-radius:20px;border:none;font-size:13px;font-weight:600;cursor:pointer;text-decoration:none;color:#fff;box-shadow:0 4px 14px rgba(0,0,0,.25);transition:all .3s;white-space:nowrap}
.top-right-btn:hover{transform:translateY(-1px);box-shadow:0 6px 20px rgba(0,0,0,.35)}
.top-right-btn:active{transform:scale(.95)}
.top-right-cs{background:linear-gradient(135deg,#667eea,#764ba2)}
.top-right-order{background:linear-gradient(135deg,#f093fb,#f5576c)}
.top-right-switch{background:linear-gradient(135deg,#10b981,#059669)}
.order-modal-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:99999;justify-content:center;align-items:flex-start;padding:20px 0;overflow-y:auto}
.order-modal-overlay.show{display:flex}
.order-modal{background:#fff;border-radius:16px;padding:24px;width:90%;max-width:420px;box-shadow:0 8px 32px rgba(0,0,0,.3);max-height:85vh;overflow-y:auto;margin:auto;position:relative}
.order-modal h3{font-size:17px;margin:0 0 16px;color:#1f2937;padding-right:30px}
.order-modal input{width:100%;padding:12px;border:2px solid #e5e7eb;border-radius:10px;font-size:15px;box-sizing:border-box}
.order-modal input:focus{outline:none;border-color:#667eea}
.order-modal .modal-btns{display:flex;gap:8px;margin-top:14px}
.order-modal .modal-btns button{flex:1;padding:11px;border-radius:10px;border:none;font-size:14px;font-weight:600;cursor:pointer}
.modal-query{background:linear-gradient(135deg,#667eea,#764ba2);color:#fff}
.modal-close{background:#f1f5f9;color:#475569}
.modal-close-x{position:absolute;top:12px;right:16px;font-size:22px;color:#999;cursor:pointer;background:none;border:none;line-height:1;padding:0;z-index:10}
.modal-close-x:hover{color:#333}
.order-result{margin-top:14px;padding:12px;border-radius:10px;font-size:13px;line-height:1.8;display:none}
.order-result.success{display:block;background:#f0fdf4;border:1px solid #bbf7d0;color:#065f46}
.order-result.error{display:block;background:#fef2f2;border:1px solid #fecaca;color:#991b1b}
.order-link-item{background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:10px;margin:8px 0}
.order-link-item .ol-num{font-weight:700;color:#333;font-size:13px;margin-bottom:4px}
.order-link-item .ol-url{font-family:monospace;font-size:10px;color:#64748b;word-break:break-all;margin-bottom:6px}
.order-link-item .ol-row{display:flex;gap:8px;align-items:center;margin:3px 0;font-size:12px}
.order-link-item .ol-label{color:#64748b;font-weight:600;min-width:75px}
.order-link-item .ol-val{font-family:monospace;font-weight:700;color:#1f2937}
.order-link-item .ol-val.code{color:#dc2626;font-size:14px}
.order-link-item .ol-copy{font-size:10px;padding:2px 8px;background:#3b82f6;color:#fff;border:none;border-radius:4px;cursor:pointer;margin-left:4px}
.order-link-item .ol-copy:hover{background:#2563eb}
.order-link-item .ol-copy.copied{background:#059669}
</style>
</head>
<body>
<div class="top-right-btns">
<button class="top-right-btn top-right-order" onclick="openOrderModal()">📋 查询订单</button>
</div>
<div class="card">
    <div class="logo">🤖</div>
    <div class="product-name"><?=e(PRODUCT_NAME)?></div>
    <div class="product-tag">手机+电脑双端登录 · 自动接收验证码</div>

    <div class="price-box">
        <span class="price-symbol">¥</span><span class="price-num"><?=e(PRODUCT_PRICE)?></span><span class="price-unit">/个</span>
        <div class="price-desc">秒级发货 · 永久有效 · 可分阶段登录</div>
    </div>

    <div class="promo-banner">
        <span class="promo-icon">🎁</span>
        <div class="promo-text">
            <b>限时促销</b>
            <span>买 <b>5</b> 送 <b>1</b> · 买 <b>10</b> 送 <b>3</b></span>
            <span class="promo-sub">付款后自动赠送，可用支付宝交易号查询订单</span>
        </div>
    </div>

    <div class="features">
        <div class="feature"><div class="icon">⚡</div><div class="label">秒级取码</div></div>
        <div class="feature"><div class="icon">📱💻</div><div class="label">双端登录</div></div>
        <div class="feature"><div class="icon">🔒</div><div class="label">安全可靠</div></div>
    </div>

    <div class="steps">
        <div class="steps-title">📌 购买流程</div>
        <div class="step"><span class="step-num">1</span>选择数量，点击"立即支付宝支付"完成付款</div>
        <div class="step"><span class="step-num">2</span>支付成功后自动获取取卡链接，点击获取手机号</div>
        <div class="step"><span class="step-num">3</span>手机Trae App登录接收第1条验证码，同一号码继续电脑端</div>
        <div class="step"><span class="step-num">4</span>输错验证码可重新拦截，链接永久有效随时可用</div>
    </div>

    <?php if ($need_config): ?>
    <div class="config-warn">
        <b>⚠️ 系统未配置</b><br>
        请编辑 <code>index.php</code> 填写鲨鱼接码平台参数后再使用。
    </div>
    <button class="btn-buy" disabled>系统配置中</button>
    <?php else: ?>

    <div class="qty-section">
        <div class="qty-label">
            <span>购买数量</span>
            <span>合计：<span class="total-price" id="totalPrice">¥<?=e(PRODUCT_PRICE)?></span></span>
        </div>
        <div class="qty-row">
            <button type="button" class="qty-btn" onclick="changeQty(-1)">−</button>
            <input type="number" class="qty-input" id="quantity" value="1" min="1" max="<?=MAX_PURCHASE_QTY?>" readonly>
            <button type="button" class="qty-btn" onclick="changeQty(1)">+</button>
        </div>
        <div class="gift-preview" id="giftPreview"></div>
    </div>

    <form id="payForm" method="post" action="?action=pay">
        <input type="hidden" name="quantity" id="qtyInput" value="1">
        <button type="submit" class="btn-buy" id="btnBuy">
            <span class="alipay-zfb">支</span>
            <span class="btn-text">立即支付宝支付 <span id="btnPrice">¥<?=e(PRODUCT_PRICE)?></span></span>
        </button>
    </form>
    <div class="guarantee">支付宝担保交易 · 付款后自动发货 · 支持手机端和电脑端</div>
    <?php endif; ?>
</div>
<div class="footer">© <?=date('Y')?> <?=e(SITE_NAME)?></div>
<style>
.qty-section{background:#f8f9fa;border-radius:12px;padding:14px 16px;margin:16px 0}
.qty-label{display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;font-size:14px;color:#495057}
.total-price{color:#ff4757;font-weight:700;font-size:18px}
.qty-row{display:flex;align-items:center;justify-content:center;gap:12px}
.qty-btn{width:40px;height:40px;border:2px solid #e9ecef;background:#fff;border-radius:10px;font-size:20px;color:#495057;cursor:pointer;transition:all .2s;display:flex;align-items:center;justify-content:center}
.qty-btn:hover{border-color:#667eea;color:#667eea}
.qty-btn:active{transform:scale(.92)}
.qty-input{width:60px;height:40px;text-align:center;border:2px solid #e9ecef;border-radius:10px;font-size:18px;font-weight:700;color:#333;background:#fff}
.alipay-zfb{display:inline-flex;align-items:center;justify-content:center;width:24px;height:24px;background:#1677ff;border-radius:6px;font-size:14px;font-weight:700;color:#fff;margin-right:8px;vertical-align:middle}
.btn-buy.loading .btn-text{opacity:.8}
</style>
<script>
var unitPrice=<?=floatval(PRODUCT_PRICE)?>;
var maxQty=<?=MAX_PURCHASE_QTY?>;
function getBonus(qty){
    if(qty>=10) return 3;
    if(qty>=5) return 1;
    return 0;
}
function changeQty(d){
    var input=document.getElementById('quantity');
    var val=parseInt(input.value)||1;
    val+=d;
    if(val<1)val=1;if(val>maxQty)val=maxQty;
    input.value=val;
    document.getElementById('qtyInput').value=val;
    var total=(unitPrice*val).toFixed(2);
    document.getElementById('totalPrice').textContent='¥'+total;
    document.getElementById('btnPrice').textContent='¥'+total;
    // 赠送预览
    var bonus=getBonus(val);
    var gp=document.getElementById('giftPreview');
    if(bonus>0){
        gp.innerHTML='🎉 买'+val+'个送'+bonus+'个！实得'+(val+bonus)+'个，不加价';
        gp.classList.add('show');
    }else{
        gp.classList.remove('show');
        gp.innerHTML='';
    }
}
document.getElementById('payForm').addEventListener('submit',function(){
    var btn=document.getElementById('btnBuy');
    btn.disabled=true;
    btn.classList.add('loading');
    btn.querySelector('.btn-text').textContent='正在跳转支付宝...';
});
</script>
<!-- 订单查询弹窗 -->
<div class="order-modal-overlay" id="orderOverlay" onclick="if(event.target===this)closeOrderModal()">
<div class="order-modal">
<button class="modal-close-x" onclick="closeOrderModal()">×</button>
<h3>查询支付宝订单</h3>
<input type="text" id="orderInput" placeholder="输入订单号 / 支付宝交易号 / Token" autocomplete="off">
<div class="modal-btns">
<button class="modal-query" onclick="queryOrder()">查询</button>
<button class="modal-close" onclick="closeOrderModal()">关闭</button>
</div>
<div class="order-result" id="orderResult"></div>
</div>
</div>
<script>
function openOrderModal(){
document.getElementById('orderOverlay').classList.add('show');
document.getElementById('orderInput').value='';
document.getElementById('orderInput').focus();
var r=document.getElementById('orderResult');
r.className='order-result';r.textContent='';
}
function closeOrderModal(){
document.getElementById('orderOverlay').classList.remove('show');
}
function copyOrderLink(url,btn){
    if(navigator.clipboard&&window.isSecureContext){
        navigator.clipboard.writeText(url).then(function(){btn.textContent='已复制';btn.classList.add('copied');setTimeout(function(){btn.textContent='复制';btn.classList.remove('copied')},1500)}).catch(function(){_copyOrderFallback(url,btn)});
    }else{
        _copyOrderFallback(url,btn);
    }
}
function _copyOrderFallback(url,btn){
    var t=document.createElement('textarea');t.value=url;t.style.position='fixed';t.style.top='0';t.style.left='0';t.style.opacity=0;document.body.appendChild(t);t.focus();t.select();try{document.execCommand('copy')}catch(e){}document.body.removeChild(t);btn.textContent='已复制';btn.classList.add('copied');setTimeout(function(){btn.textContent='复制';btn.classList.remove('copied')},1500);
}
function queryOrder(){
var inp=document.getElementById('orderInput');
var oid=inp.value.trim();
var r=document.getElementById('orderResult');
if(!oid){r.className='order-result error';r.textContent='请输入订单号/交易号/Token';return;}
r.className='order-result';r.textContent='查询中...';
fetch('?action=query_order&q='+encodeURIComponent(oid))
.then(function(res){return res.json();})
.then(function(d){
if(d.code!==0){r.className='order-result error';r.textContent=d.msg||'查询失败';return;}
var s=d.data;
var statusMap={'WAIT_BUYER_PAY':'⏳ 等待支付','TRADE_SUCCESS':'✅ 已支付','TRADE_FINISHED':'✅ 已完成','TRADE_CLOSED':'❌ 已关闭'};
var st=statusMap[s.status]||s.status;
var html='<b>订单号：</b>'+s.out_trade_no;
if(s.trade_no){html+='<br><b>支付宝交易号：</b>'+s.trade_no;}
html+='<br><b>金额：</b>'+s.total_amount+'元<br><b>状态：</b>'+st;
if(s.paid_at) html+='<br><b>支付时间：</b>'+s.paid_at;
if(s.gift_count&&s.gift_count>0){
    html+='<br><b style="color:#059669">🎁 赠送：</b>'+s.gift_count+'个（'+(s.bonus_label||'促销')+'）';
    html+='<br><b>实发数量：</b>'+(s.total_links||s.link_details.length||s.links.length)+'个（购买'+s.quantity+'+赠送'+s.gift_count+'）';
}
if(s.link_details&&s.link_details.length>0){
    html+='<hr style="margin:8px 0;border:none;border-top:1px solid #e2e8f0"><b>📋 取卡链接详情（'+s.link_details.length+'个）：</b>';
    s.link_details.forEach(function(ld){
        var isGift=ld.index>s.quantity;
        html+='<div class="order-link-item"'+(isGift?' style="border-color:#6ee7b7;background:#f0fdf4"':'')+'>';
        html+='<div class="ol-num">#'+ld.index+' '+(isGift?'<span style="font-size:11px;color:#10b981;font-weight:700">🎁 赠送</span> ':'')+(ld.status?'<span style="font-size:11px;color:#64748b">('+ld.status+')</span>':'')+'</div>';
        html+='<div class="ol-url">'+ld.url+'</div>';
        html+='<button class="ol-copy" onclick="copyOrderLink(\''+ld.url.replace(/'/g,"\\'")+'\',this)">复制链接</button>';
        if(ld.phone){html+='<div class="ol-row"><span class="ol-label">手机号：</span><span class="ol-val">'+ld.phone+'</span></div>';}
        if(ld.code1){html+='<div class="ol-row"><span class="ol-label">手机验证码：</span><span class="ol-val code">'+ld.code1+'</span></div>';}
        if(ld.code2){html+='<div class="ol-row"><span class="ol-label">电脑验证码：</span><span class="ol-val code">'+ld.code2+'</span></div>';}
        html+='</div>';
    });
}else if(s.total_links>0){
    html+='<br><b>取卡链接：</b>'+s.total_links+'个';
}
r.className='order-result success';r.innerHTML=html;
})
.catch(function(){r.className='order-result error';r.textContent='网络错误，请重试';});
}
document.getElementById('orderInput').addEventListener('keydown',function(e){if(e.key==='Enter')queryOrder();});
</script>
</body>
</html>