<?php
/**
 * 广东广播电视台 EPG 三源整合采集脚本 - 多环境适配版
 * 适配：GitHub Actions / 群晖 DSM / 宝塔 Web+CLI / Linux / Docker PHP
 * PHP 要求：7.4 ~ 8.x
 * 模式：api / crawl / remote / auto（API > 官网直采 > 远程源）
 */
date_default_timezone_set('Asia/Shanghai');
ini_set('memory_limit', '512M');
libxml_use_internal_errors(true);

// ========== 环境预检 ==========
$requiredExt = ['curl', 'SimpleXML', 'json', 'zlib'];
foreach ($requiredExt as $ext) {
    if (!extension_loaded($ext)) {
        echo "[FATAL] 缺少扩展: {$ext}\n";
        exit(1);
    }
}
$isCli = php_sapi_name() === 'cli';

// ===================== 配置区 =====================
$config = [
    'run_mode' => 'auto',

    'api' => [
        'sign_key'    => 'dfkcY1c3sfuw1Cii9DWj8UO3iQy2hqlDxyvDXd1oVMxwYVDSgeB6phO9eW1dfuwX',
        'ca_key'      => '89541943007407288657755311868534',
        'device_id'   => 'WEB_9b6aa720-df28-11f1-b7ce-354b08786002',
        'client_type' => 'WEB_PC',
        'base_url'    => 'https://gdtv-api.gdtv.cn/api/tv/v2/tvMenu',
        'timeout'     => 20,
        'http_retry'  => 3,
        'cache_ttl'   => 1800,
        'date_start'  => date('Y-m-d'),
        'date_end'    => date('Y-m-d', strtotime('+7 days')),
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

    'crawl' => [
        'base_url'   => 'https://epg.gdtv.cn/f',
        'date_start' => date('Y-m-d'),
        'date_end'   => date('Y-m-d', strtotime('+7 days')),
        'timeout'    => 10,
        'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
        'http_retry' => 3,
        'skip_empty' => true,
    ],

    'remote' => [
        'epg_url'           => 'https://gh-proxy.com/https://raw.githubusercontent.com/litiande03/epg/master/pl.xml.gz',
        'timeout'           => 30,
        'http_retry'        => 3,
        'max_download_size' => 200 * 1024 * 1024,
    ],

    'channel_filter' => [
        'enable' => true,
        'include_patterns' => [
            '广东*', '岭南戏曲', '广州*', '深圳*', '佛山*', '4K超高清', '嘉佳卡通', '大湾区*',
            '东莞*', '惠州*', '江门综合', '中山综合', '湛江*',  '肇庆*', '汕头*', '汕尾*',  '揭阳*', '潮州*',
            '茂名*', '阳江*', '云浮综合', '清远新闻综合', '韶关新闻综合', '河源*', '梅州*', 'GRTN*'
        ],
        'exclude_patterns' => [],
    ],

    'channel_alias' => [
        'enable' => true,
        'map' => [
            '4K超高清'   => '广东4K超高清',
            '广东4K'   => '广东4K超高清',
        ],
    ],

    'merge' => [
        'channel_dedup' => true,
        'program_dedup' => false,
    ],

    'output' => [
        'dir'            => __DIR__ . '/epg_sources/',
        'xml_filename'   => 'epg_guangdong.xml',
        'gz_filename'    => 'epg_guangdong.xml.gz',
        'save_raw_xml'   => false,
        'compress_level' => 6,
    ],

    'cache' => [
        'dir' => __DIR__ . '/epg_cache/',
    ],

    'log' => [
        'dir'         => __DIR__ . '/logs/',
        'file_prefix' => 'epg_guangdong_',
        'keep_days'   => 1,
    ],

    'lock' => [
        'file'    => __DIR__ . '/logs/epg_guangdong.lock',
        'timeout' => 7200,
    ],

    'generator_name' => 'GDRT-EPG-AllInOne-Merged',
    'source_name'    => 'Guangdong Official API + Web + Remote Merged',
];

// ===================== 通用工具函数 =====================
function writeLog(string $message, string $level = 'INFO'): void
{
    global $config, $isCli;
    $logFile = rtrim($config['log']['dir'], '/') . '/' . $config['log']['file_prefix'] . date('Ymd') . '.log';
    $ts = date('Y-m-d H:i:s');
    $line = "[$ts] [$level] $message" . PHP_EOL;
    @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
    if ($isCli) {
        echo $line;
    }
}

function checkDirWritable(string $dir): bool
{
    if (!is_dir($dir)) {
        if (!mkdir($dir, 0775, true)) {
            writeLog("目录创建失败: $dir", 'FATAL');
            exit(1);
        }
        chmod($dir, 0775);
        writeLog("自动创建目录: $dir");
    }
    if (!is_writable($dir)) {
        writeLog("目录不可写: $dir", 'FATAL');
        exit(1);
    }
    return true;
}

function cleanOldLogs(): void
{
    global $config;
    $pattern = rtrim($config['log']['dir'], '/') . '/' . $config['log']['file_prefix'] . '*.log';
    $files = glob($pattern);
    if (!$files) return;
    $expire = time() - $config['log']['keep_days'] * 86400;
    foreach ($files as $f) {
        if (filemtime($f) < $expire) {
            @unlink($f);
        }
    }
}

function getScriptLock()
{
    global $config, $isCli;
    $lockFile = $config['lock']['file'];
    $timeout = $config['lock']['timeout'];

    $fp = fopen($lockFile, 'c+');
    if (!$fp) {
        writeLog("锁文件打开失败: $lockFile", 'FATAL');
        exit(1);
    }
    if (!flock($fp, LOCK_EX | LOCK_NB)) {
        if (file_exists($lockFile) && (time() - filemtime($lockFile) > $timeout)) {
            writeLog("检测到超时死锁，清理旧锁", 'WARN');
            fclose($fp);
            @unlink($lockFile);
            $fp = fopen($lockFile, 'c+');
            if (!$fp || !flock($fp, LOCK_EX | LOCK_NB)) {
                writeLog("清理死锁后仍无法获取锁", 'ERROR');
                exit(1);
            }
        } else {
            writeLog("脚本正在运行，锁占用", 'ERROR');
            exit(1);
        }
    }
    ftruncate($fp, 0);
    fwrite($fp, getmypid());
    fflush($fp);

    register_shutdown_function(function () use ($fp, $lockFile) {
        flock($fp, LOCK_UN);
        fclose($fp);
        @unlink($lockFile);
    });
    writeLog("成功获取运行锁");
    if (!$isCli) {
        writeLog("注意：Web 环境运行锁有效，但并发访问风险更高，优先 CLI 计划任务", 'WARN');
    }
    return $fp;
}

/**
 * @return string|false
 */
function curlGet(string $url, int $timeout, string $ua, int $retry = 3)
{
    for ($i = 1; $i <= $retry; $i++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => max(5, (int)($timeout / 3)),
            CURLOPT_USERAGENT      => $ua,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($resp !== false && $code >= 200 && $code < 300) {
            return $resp;
        }
        writeLog("HTTP GET 重试 {$i}/{$retry} code={$code} err={$err} url={$url}", 'WARN');
        if ($i < $retry) sleep(2);
    }
    return false;
}

function curlDownloadToFile(string $url, string $savePath, int $timeout, int $retry, int $maxSize): bool
{
    for ($i = 1; $i <= $retry; $i++) {
        $tmp = $savePath . '.tmp';
        $fh = fopen($tmp, 'wb');
        if (!$fh) {
            writeLog("临时文件创建失败 {$tmp}", 'WARN');
            if ($i < $retry) sleep(2);
            continue;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE           => $fh,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => max(5, (int)($timeout / 3)),
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
        ]);
        curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $dlSize = curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD);
        $err = curl_error($ch);
        curl_close($ch);
        fclose($fh);

        if ($code >= 200 && $code < 300 && $dlSize > 0 && $dlSize <= $maxSize) {
            if (isValidGzip($tmp)) {
                rename($tmp, $savePath);
                writeLog("下载成功 {$url} -> {$savePath} size:{$dlSize}");
                return true;
            } else {
                @unlink($tmp);
                writeLog("下载返回不是合法 gzip {$url}", 'WARN');
            }
        } else {
            @unlink($tmp);
            writeLog("下载重试 {$i}/{$retry} code={$code} size={$dlSize} err={$err}", 'WARN');
        }
        if ($i < $retry) sleep(2);
    }
    return false;
}

function isValidGzip(string $path): bool
{
    if (!file_exists($path) || filesize($path) < 2) return false;
    $f = fopen($path, 'rb');
    $magic = fread($f, 2);
    fclose($f);
    return $magic === "\x1f\x8b";
}

/**
 * @return string|null
 */
function gdtv_api_request(string $url)
{
    global $config;
    $cfg = $config['api'];
    $ts = (string)round(microtime(true) * 1000);
    $sign = base64_encode(hash_hmac("SHA256", "GET\n$url\n$ts\n", $cfg['sign_key'], true));

    $headers = [
        'Referer: https://www.gdtv.cn/',
        'Origin: https://www.gdtv.cn',
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:160.0) Gecko/20100101 Firefox/160.0',
        'Accept: application/json, text/plain, */*',
        'Content-Type: application/json',
        'X-ITOUCHTV-Ca-Key: ' . $cfg['ca_key'],
        'X-ITOUCHTV-Ca-Signature: ' . $sign,
        'X-ITOUCHTV-Ca-Timestamp: ' . $ts,
        'X-ITOUCHTV-CLIENT: ' . $cfg['client_type'],
        'X-ITOUCHTV-DEVICE-ID: ' . $cfg['device_id'],
    ];
    for ($i = 1; $i <= $cfg['http_retry']; $i++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $cfg['timeout'],
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_ENCODING       => '',
            CURLOPT_HTTPHEADER     => $headers,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($resp !== false && $code < 400) {
            return $resp;
        }
        writeLog("API 请求重试 {$i}/{$cfg['http_retry']} HTTP={$code} err={$err} url={$url}", 'WARN');
        if ($i < $cfg['http_retry']) sleep(2);
    }
    return null;
}

/**
 * @return array|null
 */
function cache_get(string $key, int $ttl = 1800)
{
    global $config;
    $file = rtrim($config['cache']['dir'], '/') . '/' . md5($key) . '.json';
    if (!file_exists($file) || (time() - filemtime($file)) >= $ttl) return null;
    $raw = @file_get_contents($file);
    if ($raw === false) return null;
    $d = json_decode($raw, true);
    return is_array($d) ? $d : null;
}

function cache_set(string $key, array $value): void
{
    global $config;
    $dir = rtrim($config['cache']['dir'], '/');
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    @file_put_contents($dir . '/' . md5($key) . '.json', json_encode($value, JSON_UNESCAPED_UNICODE));
}

function isChannelMatch(string $name, array $inc, array $exc): bool
{
    $ok = false;
    foreach ($inc as $p) {
        if (fnmatch($p, $name, FNM_CASEFOLD)) {
            $ok = true;
            break;
        }
    }
    if (!$ok) return false;
    foreach ($exc as $p) {
        if (fnmatch($p, $name, FNM_CASEFOLD)) return false;
    }
    return true;
}

function applyChannelAlias(string $name, array $map): string
{
    foreach ($map as $src => $dst) {
        if (strcasecmp($name, $src) === 0) return $dst;
    }
    return $name;
}

function ts_to_xmltv(int $ts): string
{
    return date('YmdHis', $ts) . ' +0800';
}

function generateDateRange(string $start, string $end): array
{
    $out = [];
    $cur = strtotime($start);
    $endTs = strtotime($end);
    while ($cur <= $endTs) {
        $out[] = date('Y-m-d', $cur);
        $cur = strtotime('+1 day', $cur);
    }
    return $out;
}

function cleanXmlString(string $s): string
{
    return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', trim($s));
}

function xmlSafeStr($s): string
{
    return htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function copyXmlNodes(SimpleXMLElement $src, SimpleXMLElement $dst): void
{
    foreach ($src->attributes() as $k => $v) {
        $dst->addAttribute((string)$k, xmlSafeStr((string)$v));
    }
    foreach ($src->children() as $child) {
        $sub = $dst->addChild($child->getName(), xmlSafeStr((string)$child));
        copyXmlNodes($child, $sub);
    }
}

function readGzXml(string $gzPath): string
{
    if (!file_exists($gzPath)) return '';
    $h = gzopen($gzPath, 'rb');
    if (!$h) {
        writeLog("gzopen 失败 {$gzPath}", 'FATAL');
        exit(1);
    }
    $buf = '';
    while (!gzeof($h)) {
        $buf .= gzread($h, 40960);
    }
    gzclose($h);
    $buf = preg_replace('/^\xEF\xBB\xBF/', '', $buf);
    $buf = cleanXmlString($buf);
    return $buf;
}

/**
 * @return int|false
 */
function saveStringToGz(string $content, string $path, int $level = 6)
{
    $h = gzopen($path, 'wb' . $level);
    if (!$h) return false;
    gzwrite($h, $content);
    gzclose($h);
    return filesize($path);
}

// ===================== 采集业务 =====================
function crawlFromOfficialApi(): SimpleXMLElement
{
    global $config;
    $cfg = $config['api'];
    $filterCfg = $config['channel_filter'];
    $aliasCfg = $config['channel_alias'];
    writeLog("【官方API】开始采集");

    $validChannels = [];
    foreach ($cfg['channel_map'] as $alias => $info) {
        [$pk, $name] = $info;
        if ($filterCfg['enable'] && !isChannelMatch($name, $filterCfg['include_patterns'], $filterCfg['exclude_patterns'])) continue;
        if ($aliasCfg['enable']) $name = applyChannelAlias($name, $aliasCfg['map']);
        $validChannels[$pk] = $name;
    }
    writeLog("【官方API】筛选频道数：" . count($validChannels));

    $tv = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
    $tv->addAttribute('generator-info-name', $config['generator_name']);
    $tv->addAttribute('source-info-name', 'Official GDTV API');

    foreach ($validChannels as $pk => $name) {
        $chNode = $tv->addChild('channel');
        $chNode->addAttribute('id', xmlSafeStr($pk));
        $dn = $chNode->addChild('display-name', xmlSafeStr($name));
        $dn->addAttribute('lang', 'zh');
    }

    $dates = generateDateRange($cfg['date_start'], $cfg['date_end']);
    $from = $dates[0];
    $to = end($dates);
    $totalProg = 0;

    foreach ($validChannels as $pk => $name) {
        $cacheKey = "gdtv_menu|{$pk}|{$from}|{$to}";
        $cached = cache_get($cacheKey, $cfg['cache_ttl']);
        if ($cached !== null) {
            $menus = $cached;
            writeLog("【官方API】{$name} 命中缓存");
        } else {
            writeLog("【官方API】采集 {$name} PK:{$pk}");
            $url = $cfg['base_url'] . "?tvChannelPk={$pk}&beginAt={$from}&endAt={$to}";
            $raw = gdtv_api_request($url);
            if ($raw === null) {
                writeLog("【官方API】{$name} 请求失败，跳过", 'WARN');
                continue;
            }
            $json = json_decode($raw, true);
            if (!isset($json['resultList']) || !is_array($json['resultList'])) {
                writeLog("【官方API】{$name} 返回格式异常", 'WARN');
                continue;
            }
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
            usort($menus, function($a, $b) {
                return $a['beginAt'] <=> $b['beginAt'];
            });
            $seen = [];
            $uniq = [];
            foreach ($menus as $m) {
                $k = $m['beginAt'];
                if (isset($seen[$k])) continue;
                $seen[$k] = true;
                $uniq[] = $m;
            }
            $menus = $uniq;
            cache_set($cacheKey, $menus);
        }
        $cnt = 0;
        foreach ($menus as $m) {
            if (empty($m['name'])) continue;
            $s = ts_to_xmltv(intdiv($m['beginAt'], 1000));
            $e = ts_to_xmltv(intdiv($m['endAt'], 1000));
            $p = $tv->addChild('programme');
            $p->addAttribute('start', $s);
            $p->addAttribute('stop', $e);
            $p->addAttribute('channel', xmlSafeStr($pk));
            $title = $p->addChild('title', xmlSafeStr($m['name']));
            $title->addAttribute('lang', 'zh');
            $cnt++;
        }
        $totalProg += $cnt;
        writeLog("【官方API】{$name} 节目 {$cnt} 条");
    }
    writeLog("【官方API】合计节目 {$totalProg}");
    return $tv;
}

function crawlFromOfficial(): SimpleXMLElement
{
    global $config;
    $cfg = $config['crawl'];
    $filterCfg = $config['channel_filter'];
    $aliasCfg = $config['channel_alias'];
    writeLog("【官网直采】开始");

    $channelXml = curlGet($cfg['base_url'] . '/1.xml', $cfg['timeout'], $cfg['user_agent'], $cfg['http_retry']);
    if ($channelXml === false) {
        writeLog("【官网直采】频道列表获取失败", 'ERROR');
        return new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
    }
    $sxml = simplexml_load_string($channelXml, 'SimpleXMLElement', LIBXML_NOCDATA);
    if (!$sxml) {
        writeLog("【官网直采】频道列表解析失败", 'ERROR');
        return new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
    }

    $channels = [];
    foreach ($sxml->channel as $ch) {
        $id = (string)$ch['id'];
        $name = cleanXmlString((string)$ch->ctitle);
        if (empty($name)) continue;
        if ($filterCfg['enable'] && !isChannelMatch($name, $filterCfg['include_patterns'], $filterCfg['exclude_patterns'])) continue;
        if ($aliasCfg['enable']) $name = applyChannelAlias($name, $aliasCfg['map']);
        $channels[$id] = $name;
    }
    writeLog("【官网直采】筛选频道数：" . count($channels));

    $tv = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
    $tv->addAttribute('generator-info-name', $config['generator_name']);
    $tv->addAttribute('source-info-name', 'Official GDRT Static XML');

    foreach ($channels as $cid => $cname) {
        $chNode = $tv->addChild('channel');
        $chNode->addAttribute('id', xmlSafeStr($cid));
        $dn = $chNode->addChild('display-name', xmlSafeStr($cname));
        $dn->addAttribute('lang', 'zh');
    }

    $dates = generateDateRange($cfg['date_start'], $cfg['date_end']);
    writeLog("【官网直采】采集日期：{$cfg['date_start']} ~ {$cfg['date_end']}");
    $totalProg = 0;
    foreach ($channels as $cid => $cname) {
        $cnt = 0;
        writeLog("【官网直采】采集 {$cname} ID:{$cid}");
        foreach ($dates as $d) {
            $url = $cfg['base_url'] . "/{$cid}/{$d}.xml";
            $xml = curlGet($url, $cfg['timeout'], $cfg['user_agent'], $cfg['http_retry']);
            if ($xml === false) continue;
            $dayXml = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NOCDATA);
            if (!$dayXml || !isset($dayXml->epglist->content)) continue;
            foreach ($dayXml->epglist->content as $prog) {
                $start = (int)$prog['time1'];
                $stop  = (int)$prog['time2'];
                $title = cleanXmlString((string)$prog);
                if ($start <= 0 || empty($title)) continue;
                $p = $tv->addChild('programme');
                $p->addAttribute('start', ts_to_xmltv($start));
                $p->addAttribute('stop', ts_to_xmltv($stop));
                $p->addAttribute('channel', xmlSafeStr($cid));
                $t = $p->addChild('title', xmlSafeStr($title));
                $t->addAttribute('lang', 'zh');
                $cnt++;
            }
        }
        $totalProg += $cnt;
        writeLog("【官网直采】{$cname} 节目 {$cnt} 条");
    }
    writeLog("【官网直采】合计节目 {$totalProg}");
    return $tv;
}

function processRemoteSource(): SimpleXMLElement
{
    global $config;
    $cfg = $config['remote'];
    $filterCfg = $config['channel_filter'];
    $aliasCfg = $config['channel_alias'];
    writeLog("【远程源】开始");

    $tmpGz = sys_get_temp_dir() . '/epg_remote_' . getmypid() . '.gz';
    $dlOk = curlDownloadToFile($cfg['epg_url'], $tmpGz, $cfg['timeout'], $cfg['http_retry'], $cfg['max_download_size']);
    if (!$dlOk) {
        writeLog("【远程源】下载失败", 'ERROR');
        return new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
    }
    $xmlRaw = readGzXml($tmpGz);
    @unlink($tmpGz);
    if (empty($xmlRaw)) {
        writeLog("【远程源】解压后为空", 'ERROR');
        return new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
    }
    $srcXml = simplexml_load_string($xmlRaw);
    if (!$srcXml) {
        writeLog("【远程源】XML解析失败", 'ERROR');
        return new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
    }

    $newTv = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
    $newTv->addAttribute('generator-info-name', $config['generator_name']);
    $newTv->addAttribute('source-info-name', 'Remote Community EPG');

    $matchedIds = [];
    $matchCount = 0;
    foreach ($srcXml->channel as $chNode) {
        $cid = trim((string)$chNode['id']);
        $dn = trim((string)($chNode->{'display-name'}[0] ?? ''));
        if (empty($cid) || empty($dn)) continue;
        if ($filterCfg['enable'] && !isChannelMatch($dn, $filterCfg['include_patterns'], $filterCfg['exclude_patterns'])) continue;
        if (isset($matchedIds[$cid])) continue;
        if ($aliasCfg['enable']) $dn = applyChannelAlias($dn, $aliasCfg['map']);
        $matchedIds[$cid] = true;
        $matchCount++;
        $newCh = $newTv->addChild('channel');
        $newCh->addAttribute('id', xmlSafeStr($cid));
        $ndn = $newCh->addChild('display-name', xmlSafeStr($dn));
        $ndn->addAttribute('lang', 'zh');
    }
    writeLog("【远程源】匹配频道 {$matchCount}");
    $progCount = 0;
    foreach ($srcXml->programme as $progNode) {
        $pcid = trim((string)$progNode['channel']);
        if (!isset($matchedIds[$pcid])) continue;
        copyXmlNodes($progNode, $newTv->addChild('programme'));
        $progCount++;
    }
    writeLog("【远程源】节目 {$progCount} 条");
    return $newTv;
}

function mergeEpgData(SimpleXMLElement ...$sources): SimpleXMLElement
{
    global $config;
    $mergeCfg = $config['merge'];
    $merged = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
    $merged->addAttribute('generator-info-name', $config['generator_name']);
    $merged->addAttribute('source-info-name', $config['source_name']);

    $existCh = [];
    $existProgKey = [];
    $chCnt = 0;
    $progCnt = 0;
    foreach ($sources as $s) {
        foreach ($s->channel as $ch) {
            $cid = (string)$ch['id'];
            if ($mergeCfg['channel_dedup'] && isset($existCh[$cid])) continue;
            $newCh = $merged->addChild('channel');
            copyXmlNodes($ch, $newCh);
            $existCh[$cid] = true;
            $chCnt++;
        }
        foreach ($s->programme as $p) {
            $cid = (string)$p['channel'];
            $start = (string)$p['start'];
            $key = "{$cid}|{$start}";
            if ($mergeCfg['program_dedup'] && isset($existProgKey[$key])) continue;
            $newP = $merged->addChild('programme');
            copyXmlNodes($p, $newP);
            $existProgKey[$key] = true;
            $progCnt++;
        }
    }
    writeLog("【合并】频道 {$chCnt}，节目 {$progCnt}");
    return $merged;
}

// ===================== 主流程 =====================
$startTs = microtime(true);
writeLog('====== 广东三源 EPG 采集启动 ======');
writeLog("运行模式：{$config['run_mode']}");

checkDirWritable($config['output']['dir']);
checkDirWritable($config['log']['dir']);
checkDirWritable($config['cache']['dir']);
cleanOldLogs();
$lock = getScriptLock();

if ($config['run_mode'] === 'api') {
    $result = crawlFromOfficialApi();
} elseif ($config['run_mode'] === 'crawl') {
    $result = crawlFromOfficial();
} elseif ($config['run_mode'] === 'remote') {
    $result = processRemoteSource();
} elseif ($config['run_mode'] === 'auto') {
    writeLog("三源合并：API > 官网直采 > 远程");
    $a = crawlFromOfficialApi();
    $c = crawlFromOfficial();
    $r = processRemoteSource();
    $result = mergeEpgData($a, $c, $r);
} else {
    writeLog("无效 run_mode", 'FATAL');
    exit(1);
}

$finalXml = $result->asXML();
if (!$finalXml) {
    writeLog("生成 XML 为空", 'FATAL');
    exit(1);
}
$check = simplexml_load_string($finalXml);
if (!$check) {
    writeLog("最终 XML 校验失败", 'FATAL');
    exit(1);
}

$gzPath = rtrim($config['output']['dir'], '/') . '/' . $config['output']['gz_filename'];
$gzSize = saveStringToGz($finalXml, $gzPath, $config['output']['compress_level']);
if ($gzSize === false) {
    writeLog("写入 gz 失败 {$gzPath}", 'FATAL');
    exit(1);
}
writeLog("输出 gz：{$gzPath} 大小 {$gzSize}");

if ($config['output']['save_raw_xml']) {
    $xmlPath = rtrim($config['output']['dir'], '/') . '/' . $config['output']['xml_filename'];
    $rawSize = file_put_contents($xmlPath, $finalXml, LOCK_EX);
    if ($rawSize === false) {
        writeLog("写入原始 xml 失败", 'WARN');
    } else {
        writeLog("输出 xml：{$xmlPath} 大小 {$rawSize}");
    }
}

$cost = round(microtime(true) - $startTs, 3);
$peakMem = round(memory_get_peak_usage(true) / 1024 / 1024, 2);
writeLog("执行完成，耗时 {$cost} s，内存峰值 {$peakMem} MB");
writeLog('====== 结束 ======' . PHP_EOL);
exit(0);

