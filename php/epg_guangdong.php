<?php
/**
 * 广东广播电视台 EPG 三源整合采集脚本
 * 核心能力整合：官方API鉴权采集 + 官网静态XML直采 + 第三方远程源筛选合并
 * 输出：标准 XMLTV 格式，支持 .xml / .xml.gz 输出，兼容主流 IPTV 播放器
 * 适配：PHP 7.4+ / PHP 8.x，兼容群晖/Docker/OpenWrt/Windows 等环境
 */

// 强制设置北京时间，避免服务器时区差异
date_default_timezone_set('Asia/Shanghai');
ini_set('memory_limit', '512M');
libxml_use_internal_errors(true);
// 修复PHP8弃用警告
if (PHP_VERSION_ID < 80000) {
    libxml_disable_entity_loader(false);
}

// ===================== 配置区（修改这里即可，无需改动核心逻辑） =====================
$config = [
    // 运行模式：api=官方API采集 crawl=官网静态XML直采 remote=远程源筛选 auto=三源合并
    'run_mode' => 'auto',

    // ---------- 官方API模式（api）专属配置 ----------
    'api' => [
        'sign_key'    => 'dfkcY1c3sfuw1Cii9DWj8UO3iQy2hqlDxyvDXd1oVMxwYVDSgeB6phO9eW1dfuwX',
        'ca_key'      => '89541943007407288657755311868534',
        'device_id'   => 'WEB_9b6aa720-df28-11f1-b7ce-354b08786002',
        'client_type' => 'WEB_PC',
        'base_url'    => 'https://gdtv-api.gdtv.cn/api/tv/v2/tvMenu',
        'timeout'     => 20,
        'http_retry'  => 3,
        'cache_ttl'   => 1800, // 接口缓存时长（秒），默认30分钟
        'date_start'  => date('Y-m-d'),
        'date_end'    => date('Y-m-d', strtotime('+7 days')),
        // 官方频道映射表 [拼音别名 => [频道PK, 频道名称]]
        'channel_map' => [
            'gdws'   => ['43',  '广东卫视'],
            'gdzj'   => ['44',  '广东珠江'],
            'gdxw'   => ['45',  '广东新闻'],
            'gdms'   => ['48',  '广东民生'],
            'gdty'   => ['47',  '广东体育'],
            'nfws'   => ['51',  '广东大湾区卫视'],
            'dwqws2' => ['46',  '广东大湾区卫视海外版'],
            'gdys'   => ['53',  '广东影视'],
            'gd4k'   => ['16',  '广东4K超高清'],
            'gdse'   => ['54',  '广东少儿'],
            'jjkt'   => ['66',  '广东嘉佳卡通'],
            'nfgw'   => ['42',  '南方购物'],
            'lnxq'   => ['15',  '广东岭南戏曲'],
            'gdyd'   => ['74',  '广东移动'],
            'gdsh'   => ['102', 'GRTN生活频道'],
        ],
    ],

    // ---------- 官网直采模式（crawl）专属配置 ----------
    'crawl' => [
        'base_url'   => 'https://epg.gdtv.cn/f',
        'date_start' => date('Y-m-d'),
        'date_end'   => date('Y-m-d', strtotime('+7 days')),
        'timeout'    => 10,
        'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
        'http_retry' => 3,
        'skip_empty' => true,
    ],

    // ---------- 远程模式（remote）专属配置 ----------
    'remote' => [
        'epg_url'           => 'https://gh-proxy.org/https://raw.githubusercontent.com/litiande03/epg/master/pl.xml.gz',
        'timeout'           => 30,
        'http_retry'        => 3,
        'max_download_size' => 200 * 1024 * 1024,
        'download_buffer'   => 8192,
    ],

    // ---------- 频道筛选配置（全模式生效） ----------
    'channel_filter' => [
        'enable' => true,
        'include_patterns' => [
            '广东*', '岭南戏曲', '广州*', '深圳*', '佛山*', '4K超高清', '嘉佳卡通', '大湾区*',
            '东莞*', '惠州*', '江门综合', '中山综合', '湛江*',  '肇庆*', '汕头*', '汕尾*',  '揭阳*', '潮州*',
            '茂名*', '阳江*', '云浮综合', '清远新闻综合', '韶关新闻综合', '河源*', '梅州*', 'GRTN*'
        ],
        'exclude_patterns' => [],
    ],

    // ---------- 频道别名映射（全模式生效） ----------
    'channel_alias' => [
        'enable' => true,
        'map' => [
            '4K超高清'   => '广东4K超高清',
            '广东4K'   => '广东4K超高清',
        ],
    ],

    // ---------- 多源合并模式（auto）专属配置 ----------
    'merge' => [
        'channel_dedup' => true,   // 频道按ID去重，优先级 API > 官网直采 > 远程源
        'program_dedup' => false,  // 节目按频道ID+开始时间去重，关闭可保留多源互补数据
    ],

    // ---------- 输出配置 ----------
    'output' => [
        'dir'            => __DIR__ . '/epg_sources/',
        'xml_filename'   => 'epg_guangdong.xml',
        'gz_filename'    => 'epg_guangdong.xml.gz',
        'save_raw_xml'   => false,
        'compress_level' => 6,
    ],

    // ---------- 缓存配置（API模式使用） ----------
    'cache' => [
        'dir' => __DIR__ . '/epg_cache/',
    ],

    // ---------- 日志配置 ----------
    'log' => [
        'dir'         => __DIR__ . '/logs/',
        'file_prefix' => 'epg_guangdong_',
        'keep_days'   => 1,
    ],

    // ---------- 单实例锁配置 ----------
    'lock' => [
        'file'    => __DIR__ . '/logs/epg_guangdong.lock',
        'timeout' => 7200,
    ],

    // ---------- 输出元数据 ----------
    'generator_name' => 'GDRT-EPG-AllInOne-Merged',
    'source_name'    => 'Guangdong Official API + Web + Remote Merged',
];
// ===================== 配置结束 =====================

// ===================== 通用工具函数 =====================

/**
 * 写入日志（按天分割，同一天追加写入）
 */
function writeLog(string $message, string $level = 'INFO'): void
{
    global $config;
    $logFile = $config['log']['dir'] . $config['log']['file_prefix'] . date('Ymd') . '.log';
    $timestamp = date('Y-m-d H:i:s');
    $logContent = "[$timestamp] [$level] $message" . PHP_EOL;
    @file_put_contents($logFile, $logContent, FILE_APPEND | LOCK_EX);
}

/**
 * 目录创建与权限校验
 */
function checkDirWritable(string $dir): bool
{
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
        @chmod($dir, 0775);
        writeLog("自动创建目录: $dir");
    }
    if (!is_writable($dir)) {
        writeLog("目录权限不足，无法写入: $dir", 'FATAL');
        exit(1);
    }
    return true;
}

/**
 * 清理过期日志文件
 */
function cleanOldLogs(): void
{
    global $config;
    $pattern = $config['log']['dir'] . $config['log']['file_prefix'] . '*.log';
    $logFiles = glob($pattern);
    if (empty($logFiles)) return;

    $keepTime = time() - $config['log']['keep_days'] * 86400;
    foreach ($logFiles as $file) {
        if (filemtime($file) < $keepTime) {
            @unlink($file);
        }
    }
}

/**
 * 获取脚本单实例排他锁，带死锁超时自动清理
 */
function getScriptLock()
{
    global $config;
    $lockFile = $config['lock']['file'];
    $timeout = $config['lock']['timeout'];

    $fp = fopen($lockFile, 'c+');
    if (!$fp) {
        writeLog("锁文件创建失败: $lockFile", 'FATAL');
        exit(1);
    }

    if (!flock($fp, LOCK_EX | LOCK_NB)) {
        if (file_exists($lockFile) && (time() - filemtime($lockFile) > $timeout)) {
            writeLog("检测到超时死锁，强制清理旧锁文件", 'WARN');
            fclose($fp);
            @unlink($lockFile);
            $fp = fopen($lockFile, 'c+');
            if (!$fp || !flock($fp, LOCK_EX | LOCK_NB)) {
                writeLog("清理死锁后仍无法获取锁，终止执行", 'ERROR');
                exit(1);
            }
        } else {
            writeLog("脚本正在运行中，排他锁占用，终止本次执行", 'ERROR');
            exit(1);
        }
    }

    register_shutdown_function(function() use ($fp, $lockFile) {
        flock($fp, LOCK_UN);
        fclose($fp);
        @unlink($lockFile);
    });

    ftruncate($fp, 0);
    fwrite($fp, getmypid());
    fflush($fp);
    writeLog("成功获取脚本运行排他锁");
    return $fp;
}

/**
 * 通用 HTTP GET 请求，支持重试
 */
function http_get(string $url, int $timeout, string $ua, int $retry = 1): string|false
{
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => $timeout,
        CURLOPT_USERAGENT      => $ua,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_FAILONERROR    => true,
    ]);

    for ($i = 1; $i <= $retry; $i++) {
        $data = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($code === 200 && $data !== false) {
            curl_close($ch);
            return $data;
        }
        if ($i < $retry) sleep(2);
    }

    curl_close($ch);
    return false;
}

/**
 * 官方API专用请求：自动计算HMAC-SHA256签名，携带全套鉴权头
 */
function gdtv_api_request(string $url): ?string
{
    global $config;
    $cfg = $config['api'];

    $timestamp = (string)round(microtime(true) * 1000);
    $sign = base64_encode(hash_hmac("SHA256", "GET\n$url\n$timestamp\n", $cfg['sign_key'], true));

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => $cfg['timeout'],
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_ENCODING       => '',
        CURLOPT_HTTPHEADER     => [
            'Referer: https://www.gdtv.cn/',
            'Origin: https://www.gdtv.cn',
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:160.0) Gecko/20100101 Firefox/160.0',
            'Accept: application/json, text/plain, */*',
            'Content-Type: application/json',
            'X-ITOUCHTV-Ca-Key: '      . $cfg['ca_key'],
            'X-ITOUCHTV-Ca-Signature: ' . $sign,
            'X-ITOUCHTV-Ca-Timestamp: ' . $timestamp,
            'X-ITOUCHTV-CLIENT: ' . $cfg['client_type'],
            'X-ITOUCHTV-DEVICE-ID: '   . $cfg['device_id'],
        ],
    ]);

    for ($i = 1; $i <= $cfg['http_retry']; $i++) {
        $data = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($data !== false && $httpCode < 400) {
            curl_close($ch);
            return $data;
        }
        $err = curl_error($ch);
        writeLog("API请求第{$i}次失败 HTTP=$httpCode err=$err url=$url", 'WARN');
        if ($i < $cfg['http_retry']) sleep(2);
    }

    curl_close($ch);
    return null;
}

/**
 * 读取本地缓存
 */
function cache_get(string $key, int $ttl = 1800): ?array
{
    global $config;
    $file = $config['cache']['dir'] . md5($key) . '.json';
    if (!file_exists($file) || time() - filemtime($file) >= $ttl) return null;
    $data = @file_get_contents($file);
    if ($data === false) return null;
    $arr = json_decode($data, true);
    return is_array($arr) ? $arr : null;
}

/**
 * 写入本地缓存
 */
function cache_set(string $key, array $value): void
{
    global $config;
    $dir = $config['cache']['dir'];
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    @file_put_contents($dir . '/' . md5($key) . '.json', json_encode($value, JSON_UNESCAPED_UNICODE));
}

/**
 * 通配符匹配频道名
 */
function isChannelMatch(string $channelName, array $includePatterns, array $excludePatterns): bool
{
    $matched = false;
    foreach ($includePatterns as $pattern) {
        if (fnmatch($pattern, $channelName, FNM_CASEFOLD)) {
            $matched = true;
            break;
        }
    }
    if (!$matched) return false;

    foreach ($excludePatterns as $pattern) {
        if (fnmatch($pattern, $channelName, FNM_CASEFOLD)) {
            return false;
        }
    }
    return true;
}

/**
 * 应用频道别名映射
 */
function applyChannelAlias(string $channelName, array $aliasMap): string
{
    foreach ($aliasMap as $original => $target) {
        if (strcasecmp($channelName, $original) === 0) {
            return $target;
        }
    }
    return $channelName;
}

/**
 * Unix 时间戳（秒）转 XMLTV 标准时间格式
 */
function ts_to_xmltv(int $ts): string
{
    return date('YmdHis', $ts) . ' +0800';
}

/**
 * 生成连续日期数组
 */
function generateDateRange(string $start, string $end): array
{
    $dates = [];
    $current = strtotime($start);
    $endTs = strtotime($end);
    while ($current <= $endTs) {
        $dates[] = date('Y-m-d', $current);
        $current = strtotime('+1 day', $current);
    }
    return $dates;
}

/**
 * 清洗 XML 非法控制字符
 */
function cleanXmlString(string $str): string
{
    return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', trim($str));
}

/**
 * XML 安全转义
 */
function xmlSafeStr($str): string
{
    return htmlspecialchars((string)$str, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/**
 * 递归复制 XML 子节点（含属性）
 */
function copyXmlNodes(SimpleXMLElement $source, SimpleXMLElement $dest): void
{
    foreach ($source->attributes() as $k => $v) {
        $dest->addAttribute((string)$k, xmlSafeStr((string)$v));
    }
    foreach ($source->children() as $child) {
        $newChild = $dest->addChild($child->getName(), xmlSafeStr((string)$child));
        copyXmlNodes($child, $newChild);
    }
}

/**
 * 校验文件是否为有效 Gzip 格式
 */
function isValidGzip(string $filePath): bool
{
    if (!file_exists($filePath) || filesize($filePath) < 2) return false;
    $fp = fopen($filePath, 'rb');
    if (!$fp) return false;
    $magic = fread($fp, 2);
    fclose($fp);
    return $magic === "\x1f\x8b";
}

/**
 * 流式下载远程 Gzip 文件
 */
function downloadRemoteGz(string $url, string $savePath, array $config): bool
{
    $tmpPath = $savePath . '.tmp';
    $ctx = stream_context_create([
        'http' => [
            'timeout'         => $config['timeout'],
            'user_agent'      => 'Mozilla/5.0 (Linux; Synology Docker) PHP-EPG',
            'follow_location' => 3,
            'max_redirects'   => 5,
        ],
        'ssl' => [
            'verify_peer'      => false,
            'verify_peer_name' => false,
        ],
    ]);

    for ($i = 1; $i <= $config['http_retry']; $i++) {
        writeLog("第{$i}次尝试下载源文件: $url");
        $downloaded = 0;
        try {
            $remoteFp = fopen($url, 'rb', false, $ctx);
            if (!$remoteFp) throw new Exception("远程连接失败");

            $localFp = fopen($tmpPath, 'wb');
            if (!$localFp) throw new Exception("临时文件创建失败");

            while (!feof($remoteFp)) {
                $chunk = fread($remoteFp, $config['download_buffer']);
                if ($chunk === false) break;
                $downloaded += strlen($chunk);
                if ($downloaded > $config['max_download_size']) {
                    fclose($remoteFp);
                    fclose($localFp);
                    @unlink($tmpPath);
                    throw new Exception("文件大小超过上限");
                }
                fwrite($localFp, $chunk);
            }
            fclose($remoteFp);
            fclose($localFp);

            if (!isValidGzip($tmpPath)) {
                @unlink($tmpPath);
                throw new Exception("下载文件不是有效Gzip格式");
            }

            rename($tmpPath, $savePath);
            writeLog("源gz文件下载完成，大小：{$downloaded}字节");
            return true;
        } catch (Exception $e) {
            @unlink($tmpPath);
            writeLog("第{$i}次下载失败: " . $e->getMessage(), 'WARN');
            sleep(2);
        }
    }

    writeLog("所有下载重试耗尽，拉取远程源失败", 'ERROR');
    return false;
}

/**
 * 读取 Gzip 文件中的 XML 文本
 */
function readGzXml(string $gzPath): string
{
    if (!file_exists($gzPath)) return '';
    $handle = gzopen($gzPath, 'rb');
    if (!$handle) {
        writeLog("解压gz文件失败: $gzPath", 'FATAL');
        exit(1);
    }

    $xmlRaw = '';
    while (!gzeof($handle)) {
        $xmlRaw .= gzread($handle, 40960);
    }
    gzclose($handle);

    $xmlRaw = preg_replace('/^\xEF\xBB\xBF/', '', $xmlRaw);
    $xmlRaw = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $xmlRaw);
    return $xmlRaw;
}

/**
 * 将文本保存为 Gzip 压缩文件
 */
function saveStringToGz(string $content, string $gzPath, int $level = 6): int|false
{
    $gzFp = gzopen($gzPath, 'wb' . $level);
    if (!$gzFp) return false;
    $writeLen = gzwrite($gzFp, $content);
    gzclose($gzFp);
    return $writeLen;
}

// ===================== 业务逻辑函数 =====================

/**
 * 采集源1：官方JSON API鉴权采集
 */
function crawlFromOfficialApi(): SimpleXMLElement
{
    global $config;
    $cfg = $config['api'];
    $filterCfg = $config['channel_filter'];
    $aliasCfg = $config['channel_alias'];

    writeLog("【官方API】开始采集，数据源：gdtv-api.gdtv.cn");

    // 1. 筛选有效频道
    $validChannels = [];
    foreach ($cfg['channel_map'] as $alias => $info) {
        [$pk, $name] = $info;
        // 频道筛选
        if ($filterCfg['enable']) {
            if (!isChannelMatch($name, $filterCfg['include_patterns'], $filterCfg['exclude_patterns'])) {
                continue;
            }
        }
        // 别名映射
        if ($aliasCfg['enable']) {
            $name = applyChannelAlias($name, $aliasCfg['map']);
        }
        $validChannels[$pk] = $name;
    }

    writeLog("【官方API】频道筛选完成，共 " . count($validChannels) . " 个有效频道");

    // 2. 构建输出XML
    $tv = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
    $tv->addAttribute('generator-info-name', $config['generator_name']);
    $tv->addAttribute('source-info-name', 'Official GDTV API');

    foreach ($validChannels as $pk => $name) {
        $channelNode = $tv->addChild('channel');
        $channelNode->addAttribute('id', xmlSafeStr($pk));
        $displayName = $channelNode->addChild('display-name', xmlSafeStr($name));
        $displayName->addAttribute('lang', 'zh');
    }

    // 3. 逐频道采集节目
    $dates = generateDateRange($cfg['date_start'], $cfg['date_end']);
    $from = $dates[0];
    $to = end($dates);
    $totalPrograms = 0;

    foreach ($validChannels as $pk => $name) {
        $cacheKey = "gdtv_menu|{$pk}|{$from}|{$to}";
        $cached = cache_get($cacheKey, $cfg['cache_ttl']);

        if ($cached !== null) {
            $menus = $cached;
            writeLog("【官方API】{$name} 命中本地缓存");
        } else {
            writeLog("【官方API】正在采集：{$name} (PK: {$pk})");
            $url = $cfg['base_url'] . "?tvChannelPk={$pk}&beginAt={$from}&endAt={$to}";
            $raw = gdtv_api_request($url);
            if ($raw === null) {
                writeLog("【官方API】{$name} 采集失败，跳过", 'WARN');
                continue;
            }

            $json = json_decode($raw, true);
            if (!isset($json['resultList']) || !is_array($json['resultList'])) {
                writeLog("【官方API】{$name} 返回数据格式异常", 'WARN');
                continue;
            }

            // 解析并整理节目单
            $menus = [];
            foreach ($json['resultList'] as $day) {
                if (empty($day['tvMenus'])) continue;
                foreach ($day['tvMenus'] as $m) {
                    if (empty($m['beginAt']) || empty($m['endAt'])) continue;
                    $menus[] = [
                        'beginAt' => (int)$m['beginAt'],
                        'endAt'   => (int)$m['endAt'],
                        'name'    => isset($m['name']) ? cleanXmlString($m['name']) : '',
                    ];
                }
            }

            // 按时间排序并去重
            usort($menus, function ($a, $b) {
                return $a['beginAt'] <=> $b['beginAt'];
            });
            $seen = [];
            $unique = [];
            foreach ($menus as $m) {
                $k = $m['beginAt'];
                if (isset($seen[$k])) continue;
                $seen[$k] = true;
                $unique[] = $m;
            }
            $menus = $unique;
            cache_set($cacheKey, $menus);
        }

        // 写入节目节点
        $progCount = 0;
        foreach ($menus as $m) {
            if (empty($m['name'])) continue;
            $startStr = ts_to_xmltv(intdiv($m['beginAt'], 1000));
            $stopStr  = ts_to_xmltv(intdiv($m['endAt'], 1000));

            $progNode = $tv->addChild('programme');
            $progNode->addAttribute('start', $startStr);
            $progNode->addAttribute('stop', $stopStr);
            $progNode->addAttribute('channel', xmlSafeStr($pk));

            $titleNode = $progNode->addChild('title', xmlSafeStr($m['name']));
            $titleNode->addAttribute('lang', 'zh');
            $progCount++;
        }

        $totalPrograms += $progCount;
        writeLog("【官方API】{$name} 采集完成，共 {$progCount} 条节目");
    }

    writeLog("【官方API】全部采集完成，节目总数：{$totalPrograms} 条");
    return $tv;
}

/**
 * 采集源2：官网静态XML直采
 */
function crawlFromOfficial(): SimpleXMLElement
{
    global $config;
    $cfg = $config['crawl'];
    $filterCfg = $config['channel_filter'];
    $aliasCfg = $config['channel_alias'];

    writeLog("【官网直采】正在拉取官方频道列表...");
    $channelXml = http_get($cfg['base_url'] . '/1.xml', $cfg['timeout'], $cfg['user_agent'], $cfg['http_retry']);
    if ($channelXml === false) {
        writeLog("【官网直采】无法获取频道列表，该源失效", 'ERROR');
        return new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
    }

    $sxml = simplexml_load_string($channelXml, 'SimpleXMLElement', LIBXML_NOCDATA);
    if ($sxml === false) {
        writeLog("【官网直采】频道列表XML解析失败，该源失效", 'ERROR');
        return new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
    }

    // 解析并筛选频道
    $channels = [];
    foreach ($sxml->channel as $ch) {
        $id = (string)$ch['id'];
        $name = cleanXmlString((string)$ch->ctitle);
        if (empty($name)) continue;

        if ($filterCfg['enable']) {
            if (!isChannelMatch($name, $filterCfg['include_patterns'], $filterCfg['exclude_patterns'])) {
                continue;
            }
        }

        if ($aliasCfg['enable']) {
            $name = applyChannelAlias($name, $aliasCfg['map']);
        }

        $channels[$id] = $name;
    }

    writeLog("【官网直采】频道筛选完成，共 " . count($channels) . " 个有效频道");

    // 构建输出XML
    $tv = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
    $tv->addAttribute('generator-info-name', $config['generator_name']);
    $tv->addAttribute('source-info-name', 'Official GDRT Static XML');

    foreach ($channels as $cid => $cname) {
        $channelNode = $tv->addChild('channel');
        $channelNode->addAttribute('id', xmlSafeStr($cid));
        $displayName = $channelNode->addChild('display-name', xmlSafeStr($cname));
        $displayName->addAttribute('lang', 'zh');
    }

    // 逐天采集节目
    $dates = generateDateRange($cfg['date_start'], $cfg['date_end']);
    writeLog("【官网直采】采集日期：{$cfg['date_start']} ~ {$cfg['date_end']}");

    $totalPrograms = 0;
    foreach ($channels as $cid => $cname) {
        $progCount = 0;
        writeLog("【官网直采】正在采集：{$cname} (ID: {$cid})");

        foreach ($dates as $date) {
            $url = $cfg['base_url'] . "/{$cid}/{$date}.xml";
            $xml = http_get($url, $cfg['timeout'], $cfg['user_agent'], $cfg['http_retry']);
            if ($xml === false) continue;

            $daySxml = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NOCDATA);
            if ($daySxml === false || !isset($daySxml->epglist->content)) continue;

            foreach ($daySxml->epglist->content as $prog) {
                $start = (int)$prog['time1'];
                $stop  = (int)$prog['time2'];
                $title = cleanXmlString((string)$prog);

                if ($start <= 0 || empty($title)) continue;

                $startStr = ts_to_xmltv($start);
                $stopStr  = ts_to_xmltv($stop);

                $progNode = $tv->addChild('programme');
                $progNode->addAttribute('start', $startStr);
                $progNode->addAttribute('stop', $stopStr);
                $progNode->addAttribute('channel', xmlSafeStr($cid));

                $titleNode = $progNode->addChild('title', xmlSafeStr($title));
                $titleNode->addAttribute('lang', 'zh');

                $progCount++;
            }
        }

        $totalPrograms += $progCount;
        writeLog("【官网直采】{$cname} 采集完成，共 {$progCount} 条节目");
    }

    writeLog("【官网直采】全部采集完成，节目总数：{$totalPrograms} 条");
    return $tv;
}

/**
 * 采集源3：远程第三方源筛选处理
 */
function processRemoteSource(): SimpleXMLElement
{
    global $config;
    $cfg = $config['remote'];
    $filterCfg = $config['channel_filter'];
    $aliasCfg = $config['channel_alias'];

    $tmpGzFile = tempnam(sys_get_temp_dir(), 'epg_dl_');
    register_shutdown_function(function() use ($tmpGzFile) {
        @unlink($tmpGzFile);
        @unlink($tmpGzFile . '.tmp');
    });

    $dlOk = downloadRemoteGz($cfg['epg_url'], $tmpGzFile, $cfg);
    if (!$dlOk) {
        writeLog("【远程源】下载失败，该源失效", 'ERROR');
        return new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
    }

    $xmlRaw = readGzXml($tmpGzFile);
    if (empty($xmlRaw)) {
        writeLog("【远程源】解压后内容为空", 'ERROR');
        return new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
    }

    $sourceXml = simplexml_load_string($xmlRaw);
    if ($sourceXml === false) {
        writeLog("【远程源】XML解析失败", 'ERROR');
        return new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
    }
    writeLog("【远程源】XML加载完成，开始筛选处理");

    $newTv = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
    $newTv->addAttribute('generator-info-name', $config['generator_name']);
    $newTv->addAttribute('source-info-name', 'Remote Community EPG');

    $matchedChannelIds = [];
    $matchCount = 0;

    foreach ($sourceXml->channel as $chNode) {
        $cid = trim((string)$chNode['id']);
        $displayName = trim((string)$chNode->{'display-name'}[0] ?? '');
        if (empty($cid) || empty($displayName)) continue;

        if ($filterCfg['enable']) {
            if (!isChannelMatch($displayName, $filterCfg['include_patterns'], $filterCfg['exclude_patterns'])) {
                continue;
            }
        }

        if (isset($matchedChannelIds[$cid])) continue;

        if ($aliasCfg['enable']) {
            $displayName = applyChannelAlias($displayName, $aliasCfg['map']);
        }

        $matchedChannelIds[$cid] = true;
        $matchCount++;

        $newCh = $newTv->addChild('channel');
        $newCh->addAttribute('id', xmlSafeStr($cid));
        $newDisplayName = $newCh->addChild('display-name', xmlSafeStr($displayName));
        $newDisplayName->addAttribute('lang', 'zh');
    }

    writeLog("【远程源】频道匹配完成，共匹配到 {$matchCount} 个频道");

    $progCount = 0;
    foreach ($sourceXml->programme as $progNode) {
        $progCid = trim((string)$progNode['channel']);
        if (!isset($matchedChannelIds[$progCid])) continue;

        copyXmlNodes($progNode, $newTv->addChild('programme'));
        $progCount++;
    }

    writeLog("【远程源】节目筛选完成，共 {$progCount} 条节目数据");
    return $newTv;
}

/**
 * 合并多个EPG XML数据源（按传入顺序优先级从高到低）
 * @param SimpleXMLElement ...$sources 多个数据源，越靠前优先级越高
 * @return SimpleXMLElement 合并后的XML
 */
function mergeEpgData(SimpleXMLElement ...$sources): SimpleXMLElement
{
    global $config;
    $mergeCfg = $config['merge'];

    $merged = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
    $merged->addAttribute('generator-info-name', $config['generator_name']);
    $merged->addAttribute('source-info-name', $config['source_name']);

    $existingChannelIds = [];
    $existingProgramKeys = [];
    $channelCount = 0;
    $programCount = 0;

    foreach ($sources as $source) {
        // 合并频道
        foreach ($source->channel as $ch) {
            $cid = (string)$ch['id'];
            if ($mergeCfg['channel_dedup'] && isset($existingChannelIds[$cid])) continue;

            $newCh = $merged->addChild('channel');
            copyXmlNodes($ch, $newCh);
            $existingChannelIds[$cid] = true;
            $channelCount++;
        }

        // 合并节目
        foreach ($source->programme as $prog) {
            $cid = (string)$prog['channel'];
            $start = (string)$prog['start'];
            $key = $cid . '_' . $start;

            if ($mergeCfg['program_dedup'] && isset($existingProgramKeys[$key])) continue;

            $newProg = $merged->addChild('programme');
            copyXmlNodes($prog, $newProg);
            $existingProgramKeys[$key] = true;
            $programCount++;
        }
    }

    writeLog("【多源合并】完成，共合并 {$channelCount} 个频道，{$programCount} 条节目");
    return $merged;
}

// ===================== 主执行流程 =====================
$startTime = microtime(true);
writeLog('====== 广东EPG三源整合脚本启动 ======');
writeLog("运行模式：{$config['run_mode']}");

// 初始化目录与锁
checkDirWritable($config['output']['dir']);
checkDirWritable($config['log']['dir']);
checkDirWritable($config['cache']['dir']);
cleanOldLogs();
$lockFp = getScriptLock();

// 执行对应模式的业务逻辑
if ($config['run_mode'] === 'api') {
    $resultXml = crawlFromOfficialApi();
} elseif ($config['run_mode'] === 'crawl') {
    $resultXml = crawlFromOfficial();
} elseif ($config['run_mode'] === 'remote') {
    $resultXml = processRemoteSource();
} elseif ($config['run_mode'] === 'auto') {
    writeLog("=== 开始三源合并模式（优先级：API > 官网直采 > 远程源） ===");
    $apiXml = crawlFromOfficialApi();
    $crawlXml = crawlFromOfficial();
    $remoteXml = processRemoteSource();
    $resultXml = mergeEpgData($apiXml, $crawlXml, $remoteXml);
} else {
    writeLog("未知运行模式: {$config['run_mode']}", 'FATAL');
    exit(1);
}

// 生成最终XML并校验
$finalXml = $resultXml->asXML();
if (empty($finalXml)) {
    writeLog("生成目标XML为空", 'FATAL');
    exit(1);
}

$checkXml = simplexml_load_string($finalXml);
if ($checkXml === false) {
    writeLog("生成的XML格式存在异常，终止保存", 'WARN');
    exit(1);
}

// 输出文件
$outputPath = rtrim($config['output']['dir'], '/') . '/';
$gzFullPath = $outputPath . $config['output']['gz_filename'];

$writeGzSize = saveStringToGz($finalXml, $gzFullPath, $config['output']['compress_level']);
if ($writeGzSize === false) {
    writeLog("写入压缩EPG文件失败：{$gzFullPath}", 'FATAL');
    exit(1);
}
writeLog("压缩EPG文件已生成：{$gzFullPath}，大小：{$writeGzSize} 字节");

// 可选原始XML输出
if ($config['output']['save_raw_xml']) {
    $xmlFullPath = $outputPath . $config['output']['xml_filename'];
    $writeRawSize = file_put_contents($xmlFullPath, $finalXml, LOCK_EX);
    if ($writeRawSize === false) {
        writeLog("写入原始XML文件失败", 'WARN');
    } else {
        writeLog("原始XML文件已生成：{$xmlFullPath}，大小：{$writeRawSize} 字节");
    }
}

// 统计收尾
$endTime = microtime(true);
$costTime = round($endTime - $startTime, 3);
$peakMemory = round(memory_get_peak_usage(true) / 1024 / 1024, 2);

writeLog("任务执行成功！执行耗时：{$costTime} 秒 | 内存峰值：{$peakMemory} MB");
writeLog('====== 脚本正常结束 ======' . PHP_EOL);
exit(0);
