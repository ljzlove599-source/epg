<?php
date_default_timezone_set('Asia/Shanghai');

// ===================== 配置区（统一修改这里） =====================
$config = [
    // 多个 EPG 源地址，支持明文 xml 或者 .gz 压缩包
    'remote_urls'   => [
        'https://raw.githubusercontent.com/mytv-android/SCTV_EPG/main/epg.xml',
        'https://raw.githubusercontent.com/tanst/IPTV/main/epg.xml.gz',
    ],
    // 频道通配规则，fnmatch，不区分大小写
    'patterns'     => ['重庆*', 'CQTV*'],

    // 代理（本地环境按需开，GitHub Actions 一般保持 false）
    'use_proxy'    => false,
    'proxy_type'   => 'http', // http / socks5
    'proxy_addr'   => '192.168.25.2:7890',

    'timeout'      => 45,
    'retry'        => 3,
    'cache_ttl'    => 4 * 3600, // 缓存有效期秒
    'gz_level'     => 6,
    'max_log_size' => 1 * 1024 * 1024, // 日志轮转阈值
];

// 目录结构：脚本所在目录为基准，多环境统一
$basePath    = rtrim(__DIR__, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
$outputDir   = $basePath . 'epg_sources' . DIRECTORY_SEPARATOR;
$logDir      = $basePath . 'logs' . DIRECTORY_SEPARATOR;
$cacheDir    = $basePath . 'cache' . DIRECTORY_SEPARATOR;

$outGzFile   = $outputDir . 'epg_chongqing.xml.gz';
$logFile     = $logDir . 'epg_chongqing.log';
$lockFile    = $logDir . 'epg_chongqing.lock';

// ===================== 工具函数 =====================
function writeLog($msg, $level = 'INFO') {
    global $logFile, $max_log_size;
    if (file_exists($logFile) && filesize($logFile) > $max_log_size) {
        $bak = $logFile . '_bak_' . date('YmdHis');
        rename($logFile, $bak);
    }
    $ts = date('Y-m-d H:i:s');
    $line = "[$ts] [$level] $msg" . PHP_EOL;
    echo $line;
    file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
}

function ensureDir($dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
        writeLog("自动创建目录：{$dir}");
    }
    if (!is_writable($dir)) {
        writeLog("目录不可写：{$dir}", 'FATAL');
        exit(1);
    }
}

function checkExtensions() {
    $need = ['curl', 'SimpleXML', 'zlib'];
    foreach ($need as $ext) {
        if (!extension_loaded(strtolower($ext))) {
            writeLog("缺少必须扩展：{$ext}", 'FATAL');
            exit(1);
        }
    }
}

function getLock($lockPath) {
    $fp = fopen($lockPath, 'c+');
    if (!$fp) {
        writeLog("锁文件创建失败：{$lockPath}", 'FATAL');
        exit(1);
    }
    if (!flock($fp, LOCK_EX | LOCK_NB)) {
        writeLog("脚本正在运行，排他锁占用，退出", 'ERROR');
        exit(1);
    }
    register_shutdown_function(function () use ($fp, $lockPath) {
        flock($fp, LOCK_UN);
        fclose($fp);
        @unlink($lockPath);
    });
    writeLog("成功获取运行锁");
    return $fp;
}

function xmlSafeStr($str): string {
    return htmlspecialchars((string)$str, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function copyXmlTree(SimpleXMLElement $src, SimpleXMLElement $dst) {
    foreach ($src->attributes() as $k => $v) {
        $dst->addAttribute((string)$k, xmlSafeStr((string)$v));
    }
    foreach ($src->children() as $child) {
        $newChild = $dst->addChild($child->getName(), xmlSafeStr((string)$child));
        copyXmlTree($child, $newChild);
    }
}

/**
 * @return string|false
 */
function downloadRaw(array $cfg, string $url) {
    $ua = 'PHP-EPG-Filter MultiEnv';
    for ($i = 1; $i <= $cfg['retry']; $i++) {
        writeLog("第 {$i} 次下载源：{$url}");
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_USERAGENT      => $ua,
            CURLOPT_TIMEOUT        => $cfg['timeout'],
            CURLOPT_CONNECTTIMEOUT => $cfg['timeout'],
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
        ]);

        if ($cfg['use_proxy']) {
            curl_setopt($ch, CURLOPT_PROXY, $cfg['proxy_addr']);
            $type = strtolower($cfg['proxy_type']) === 'socks5' ? CURLPROXY_SOCKS5 : CURLPROXY_HTTP;
            curl_setopt($ch, CURLOPT_PROXYTYPE, $type);
            writeLog("使用代理：{$cfg['proxy_type']}://{$cfg['proxy_addr']}");
        }

        $raw = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err !== '') {
            writeLog("CURL 错误：{$err}", 'WARN');
            sleep(2);
            continue;
        }
        if ($code < 200 || $code >= 300) {
            writeLog("HTTP 状态码：{$code}", 'WARN');
            sleep(2);
            continue;
        }
        if ($raw === false || strlen($raw) < 1024) {
            writeLog("返回内容过短或为空", 'WARN');
            sleep(2);
            continue;
        }
        return $raw;
    }
    writeLog("全部重试失败，下载源失败：{$url}", 'ERROR');
    return false;
}

/**
 * @return string|false
 */
function decompressGz(string $bin) {
    $out = gzdecode($bin);
    if ($out === false) {
        writeLog("gzdecode 解压失败", 'ERROR');
        return false;
    }
    return $out;
}

function readXmlText(string $rawBin, bool $isGz): string {
    if ($isGz) {
        $rawBin = decompressGz($rawBin);
        if ($rawBin === false) return '';
    }
    $xml = $rawBin;
    $xml = preg_replace('/^\xEF\xBB\xBF/', '', $xml);
    $xml = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $xml);
    return $xml;
}

/**
 * @return int|false
 */
function saveToGz($content, $path, $level) {
    $fp = gzopen($path, 'wb' . $level);
    if (!$fp) return false;
    $w = gzwrite($fp, $content);
    gzclose($fp);
    return $w;
}

function isUrlGz(string $url): bool {
    $ext = strtolower(pathinfo(parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
    return $ext === 'gz';
}

// ===================== 主流程 =====================
checkExtensions();
ensureDir($outputDir);
ensureDir($logDir);
ensureDir($cacheDir);
$lock = getLock($lockFile);

writeLog('====== EPG Filter Start (Multi-Source + Gz Support) ======');
ini_set('memory_limit', '512M');
libxml_use_internal_errors(true);
libxml_disable_entity_loader(true);

$target = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
$target->addAttribute('generator-info-name', 'PHP EPG Filter MultiEnv MultiSource');

$matchedCid = [];
$allChannelList = [];
$totalChannel = 0;
$totalProg = 0;

foreach ($config['remote_urls'] as $srcUrl) {
    writeLog("-------- 开始处理源：{$srcUrl} --------");
    $bin = downloadRaw($config, $srcUrl);
    if ($bin === false) {
        continue;
    }
    $isGz = isUrlGz($srcUrl);
    $xmlText = readXmlText($bin, $isGz);
    if (empty($xmlText)) {
        writeLog("该源解析后 XML 为空，跳过：{$srcUrl}", 'WARN');
        continue;
    }
    $src = simplexml_load_string($xmlText);
    if ($src === false) {
        foreach (libxml_get_errors() as $e) {
            writeLog("XML 解析错误：{$e->message} 行 {$e->line}", 'ERROR');
        }
        continue;
    }

    // 合并频道，cid 去重
    foreach ($src->channel as $ch) {
        $cid = trim((string)$ch['id']);
        $dn  = trim((string)($ch->{'display-name'}[0] ?? ''));
        if (empty($cid) || empty($dn)) continue;
        $ok = false;
        foreach ($config['patterns'] as $p) {
            if (fnmatch($p, $dn, FNM_CASEFOLD)) {
                $ok = true;
                break;
            }
        }
        if (!$ok) continue;
        if (isset($matchedCid[$cid])) continue;

        $matchedCid[$cid] = true;
        $totalChannel++;
        $allChannelList[] = "{$dn} (ID:{$cid})";
        writeLog("匹配频道：{$dn} | {$cid}");

        $newCh = $target->addChild('channel');
        copyXmlTree($ch, $newCh);
    }

    // 合并节目，只保留已经匹配到的 cid
    foreach ($src->programme as $prog) {
        $pcid = trim((string)$prog['channel']);
        if (!isset($matchedCid[$pcid])) continue;
        $newP = $target->addChild('programme');
        copyXmlTree($prog, $newP);
        $totalProg++;
    }
}

writeLog("全部源处理完毕，共 {$totalChannel} 个唯一频道，{$totalProg} 条节目");
if ($allChannelList) {
    writeLog("匹配频道列表：" . implode(' | ', $allChannelList));
} else {
    writeLog("警告：没有匹配任何频道，请检查 pattern 或源地址", 'WARNING');
}

$finalXml = $target->asXML();
if (empty($finalXml)) {
    writeLog("生成 XML 为空", 'FATAL');
    exit(1);
}
$check = simplexml_load_string($finalXml);
if ($check === false) {
    writeLog("校验失败，产出 XML 异常", 'WARN');
    exit(1);
}

$gzSize = saveToGz($finalXml, $outGzFile, $config['gz_level']);
if ($gzSize === false) {
    writeLog("写入 gz 文件失败：{$outGzFile}", 'FATAL');
    exit(1);
}
writeLog("输出压缩文件：{$outGzFile}，压缩后大小：{$gzSize}");

writeLog("任务结束。频道：{$totalChannel}，节目：{$totalProg}");
writeLog('====== EPG Filter End ======' . PHP_EOL);
exit(0);


