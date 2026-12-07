<?php
// ===================== 配置分离（修改这里即可，无需动核心逻辑） =====================
// 1. 路径配置（使用__DIR__适配CLI/Docker绝对路径，兼容群晖）
$basePath = rtrim(__DIR__, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
$outputDir = $basePath . 'epg_sources' . DIRECTORY_SEPARATOR;
$logDir = $basePath . 'logs' . DIRECTORY_SEPARATOR;
$cacheDir = $basePath . 'cache/'; // 本地缓存目录
// 输出改为 gz 压缩包
$outputXmlGzFile = $outputDir . 'epg_chongqing.xml.gz';
// 如需同时保留原始xml，开启下面一行
// $outputXmlRawFile = $outputDir . 'epg_hebei.xml';
$logFile = $logDir . 'epg_chongqing.log';
$cacheGzFile = $cacheDir . 'epg_chongqing.gz'; // 远程gz缓存文件
$remoteEpgUrl = 'https://gh-proxy.org/https://raw.githubusercontent.com/zsz520/epg/main/cqcu.xml.gz';

// ========== 新增代理配置，按需开启 ==========
$useProxy = false;          // true启用代理，false不使用
$proxyType = 'http';        // http / socks5
$proxyAddress = '192.168.25.2:7890';
// =====================

// 2. 日志配置
$maxLogSize = 1024 * 1024; // 日志最大1MB，超过则轮转
$logBackupSuffix = '_bak';
// 3. 【通配符频道规则】支持 * ? 通配符，FNM_CASEFOLD忽略大小写
$targetChannelPatterns = [
    '重庆*', 'CQTV*'
];
// 4. 网络&缓存配置
$timeout = 30;
$httpRetry = 3; // 下载重试次数
$cacheExpire = 4 * 3600; // 缓存4小时过期，重新拉取远程
$scriptLockFile = $logDir . 'epg_chongqing.lock';
$gzipCompressLevel = 6; // 压缩等级 1最快-9最小，6均衡
// ===================== 配置结束 =====================
// --------------- 通用工具函数（全平台兼容优化） ---------------
/**
 * 日志写入（带自动轮转，不再清空历史日志）
 */
function writeLog($message, $level = 'INFO') {
    global $logFile, $maxLogSize, $logBackupSuffix;
    if (file_exists($logFile) && filesize($logFile) > $maxLogSize) {
        $bakName = $logFile . $logBackupSuffix . '_' . date('YmdHis');
        rename($logFile, $bakName);
    }
    $timestamp = date('Y-m-d H:i:s');
    $logContent = "[$timestamp] [$level] $message" . PHP_EOL;
    file_put_contents($logFile, $logContent, FILE_APPEND | LOCK_EX);
}
/**
 * 目录创建+权限校验，自动775兼容群晖web权限
 */
function checkDirWritable($dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
        writeLog("自动创建目录: $dir");
    }
    if (!is_writable($dir)) {
        writeLog("目录权限不足，不可写入: $dir", 'FATAL');
        exit(1);
    }
    return true;
}
/**
 * 跨平台单实例锁（flock文件排他锁，抛弃posix_kill）
 */
function getScriptLock() {
    global $scriptLockFile;
    $fp = fopen($scriptLockFile, 'c+');
    if (!$fp) {
        writeLog("锁文件创建失败: $scriptLockFile", 'FATAL');
        exit(1);
    }
    // 非阻塞排他锁，获取失败直接退出
    if (!flock($fp, LOCK_EX | LOCK_NB)) {
        writeLog("脚本正在运行中，排他锁占用，终止本次执行", 'ERROR');
        exit(1);
    }
    // 脚本结束自动释放锁（进程销毁OS自动释放，无残留）
    register_shutdown_function(function() use ($fp, $scriptLockFile) {
        flock($fp, LOCK_UN);
        fclose($fp);
        @unlink($scriptLockFile);
    });
    writeLog("成功获取脚本运行排他锁");
    return $fp;
}
/**
 * 安全XML转义，兼容单双引号 ENT_QUOTES
 */
function xmlSafeStr($str): string {
    return htmlspecialchars((string)$str, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/**
 * 【重写】使用CURL下载远程gz，支持代理，解决SSL reset by peer
 */
function downloadRemoteGz(string $url, string $savePath, int $retry, int $timeout): bool {
    global $useProxy, $proxyType, $proxyAddress;
    $ua = 'Mozilla/5.0 (Linux; Synology Docker) PHP-EPG-Filter';

    for ($i = 1; $i <= $retry; $i++) {
        writeLog("第{$i}次尝试下载源文件: $url");
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_USERAGENT => $ua,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
        ]);

        // 启用代理
        if ($useProxy) {
            curl_setopt($ch, CURLOPT_PROXY, $proxyAddress);
            if (strtolower($proxyType) === 'socks5') {
                curl_setopt($ch, CURLOPT_PROXYTYPE, CURLPROXY_SOCKS5);
            } else {
                curl_setopt($ch, CURLOPT_PROXYTYPE, CURLPROXY_HTTP);
            }
            writeLog("本次下载启用代理：$proxyType://$proxyAddress");
        }

        $raw = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($curlErr !== '') {
            writeLog("第{$i}次curl错误: {$curlErr}", 'WARN');
            sleep(2);
            continue;
        }
        if ($httpCode < 200 || $httpCode >=300) {
            writeLog("第{$i}次HTTP状态码异常：$httpCode", 'WARN');
            sleep(2);
            continue;
        }
        if ($raw === false || strlen($raw) < 1024) {
            writeLog("第{$i}次返回内容过短/空，疑似下载中断", 'WARN');
            sleep(2);
            continue;
        }
        // 写入缓存文件
        file_put_contents($savePath, $raw, LOCK_EX);
        writeLog("源gz文件下载完成，保存至: $savePath，文件大小：" . strlen($raw) . "字节");
        return true;
    }
    writeLog("所有下载重试耗尽，拉取远程源失败", 'FATAL');
    return false;
}

/**
 * 读取gzip文件原始XML文本
 */
function readGzXml(string $gzPath): string {
    if (!file_exists($gzPath)) return '';
    $handle = gzopen($gzPath, 'rb');
    if (!$handle) {
        writeLog("解压gz文件失败: $gzPath", 'FATAL');
        exit(1);
    }
    $xmlRaw = '';
    while (!gzeof($handle)) {
        $xmlRaw .= gzread($handle, 4096 * 10); // 分块读取防内存溢出
    }
    gzclose($handle);
    // 清理BOM、不可见控制字符
    $xmlRaw = preg_replace('/^\xEF\xBB\xBF/', '', $xmlRaw);
    $xmlRaw = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $xmlRaw);
    return $xmlRaw;
}
/**
 * 递归复制全部子节点（完整保留XMLTV所有字段）
 */
function copyAllXmlNodes(SimpleXMLElement $source, SimpleXMLElement $dest): void {
    // 复制当前节点所有属性
    foreach ($source->attributes() as $k => $v) {
        $dest->addAttribute((string)$k, xmlSafeStr((string)$v));
    }
    // 复制所有子节点（递归，兼容所有EPG标签）
    foreach ($source->children() as $child) {
        $newChild = $dest->addChild($child->getName(), xmlSafeStr((string)$child));
        copyAllXmlNodes($child, $newChild);
    }
}
/**
 * 将文本直接保存为 gz 压缩文件
 */
function saveStringToGz(string $content, string $gzPath, int $level = 6): int|false {
    $gzFp = gzopen($gzPath, 'wb' . $level);
    if (!$gzFp) return false;
    $writeLen = gzwrite($gzFp, $content);
    gzclose($gzFp);
    return $writeLen;
}
// --------------- 初始化流程 ---------------
checkDirWritable($outputDir);
checkDirWritable($logDir);
checkDirWritable($cacheDir);
$lockFp = getScriptLock();
writeLog('====== EPG筛选脚本启动（输出xml.gz压缩版） ======');
// 全局环境配置
ini_set('default_socket_timeout', $timeout);
ini_set('memory_limit', '512M');
libxml_use_internal_errors(true);
libxml_disable_entity_loader(false);
// 处理缓存：判断是否过期，重新下载gz
$needRefresh = true;
if (file_exists($cacheGzFile)) {
    $mtime = filemtime($cacheGzFile);
    if (time() - $mtime < $cacheExpire) {
        $needRefresh = false;
        writeLog("本地缓存未过期，复用缓存文件");
    } else {
        writeLog("缓存已过期，重新拉取远程源");
    }
}
if ($needRefresh) {
    $dlOk = downloadRemoteGz($remoteEpgUrl, $cacheGzFile, $httpRetry, $timeout);
    if (!$dlOk) exit(1);
}
// 解压读取XML原始文本
$xmlRawText = readGzXml($cacheGzFile);
if (empty($xmlRawText)) {
    writeLog("解压后XML内容为空", 'FATAL');
    exit(1);
}
// 加载源XML
$sourceXml = simplexml_load_string($xmlRawText);
if ($sourceXml === false) {
    $errs = libxml_get_errors();
    foreach ($errs as $e) writeLog("XML解析错误：{$e->message} 行{$e->line}", 'ERROR');
    exit(1);
}
writeLog("源XML加载完成，开始频道匹配（通配符规则共" . count($targetChannelPatterns) . "条）");
// 新建目标XML
$newTv = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
$newTv->addAttribute('generator-info-name', 'PHP EPG Filter - Wildcard & Gzip Output');
$newTv->addAttribute('source-info-name', 'Chongqing Local Filtered EPG');
$matchedChannelIds = [];
$foundChannelList = [];
$matchChannelTotal = 0;
// 频道遍历 + 通配符匹配核心逻辑
foreach ($sourceXml->channel as $chNode) {
    $cid = trim((string)$chNode['id']);
    $displayName = trim((string)$chNode->{'display-name'}[0] ?? '');
    if (empty($cid) || empty($displayName)) continue;
    // 循环所有通配规则匹配
    $isMatch = false;
    foreach ($targetChannelPatterns as $pattern) {
        if (fnmatch($pattern, $displayName, FNM_CASEFOLD)) {
            $isMatch = true;
            break;
        }
    }
    if (!$isMatch) continue;
    // 去重：同一频道ID只写入一次
    if (isset($matchedChannelIds[$cid])) continue;
    $matchedChannelIds[$cid] = true;
    $matchChannelTotal++;
    $foundChannelList[] = "$displayName (ID:$cid)";
    writeLog("匹配通配符规则：$displayName | ChannelID: $cid");
    // 完整复制频道所有节点（递归复制全部字段）
    $newCh = $newTv->addChild('channel');
    copyAllXmlNodes($chNode, $newCh);
}
writeLog("频道匹配完成，共匹配到 $matchChannelTotal 个唯一频道");
if (!empty($foundChannelList)) {
    writeLog("匹配频道列表：" . implode(' | ', $foundChannelList));
} else {
    writeLog("未匹配到任何符合通配规则的频道，请检查频道名称规则", 'WARNING');
}
// 筛选节目单
$programTotal = 0;
writeLog("开始筛选匹配频道的节目单");
foreach ($sourceXml->programme as $progNode) {
    $progCid = trim((string)$progNode['channel']);
    if (!isset($matchedChannelIds[$progCid])) continue;
    $newProg = $newTv->addChild('programme');
    copyAllXmlNodes($progNode, $newProg);
    $programTotal++;
}
writeLog("节目单筛选完成，共 $programTotal 条节目数据");
// 生成完整XML文本
$finalXml = $newTv->asXML();
if (empty($finalXml)) {
    writeLog("生成目标XML为空", 'FATAL');
    exit(1);
}
// 先校验XML合法性（压缩前校验，避免产出损坏压缩包）
$checkXml = simplexml_load_string($finalXml);
if ($checkXml === false) {
    writeLog("警告：生成的XML格式存在异常，终止保存", 'WARN');
    exit(1);
}
// 1. 输出压缩包 xml.gz（核心新增逻辑）
$writeGzSize = saveStringToGz($finalXml, $outputXmlGzFile, $gzipCompressLevel);
if ($writeGzSize === false) {
    writeLog("写入压缩EPG文件失败：$outputXmlGzFile", 'FATAL');
    exit(1);
}
// 可选：同时输出原始xml文件，取消注释即可
/*
$writeRawSize = file_put_contents($outputXmlRawFile, $finalXml, LOCK_EX);
if ($writeRawSize === false) {
    writeLog("写入原始XML文件失败：$outputXmlRawFile", 'WARN');
} else {
    writeLog("原始XML保存成功，大小：$writeRawSize 字节");
}
*/
writeLog("任务执行成功！压缩EPG文件：$outputXmlGzFile");
writeLog("统计：匹配频道=$matchChannelTotal | 节目条数=$programTotal");
writeLog("原始XML文本长度：" . strlen($finalXml) . " 字节，压缩后：$writeGzSize 字节");
writeLog('====== 脚本正常结束 ======' . PHP_EOL);
exit(0);
?>
