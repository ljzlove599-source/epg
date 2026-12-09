<?php
// ===================== 常量定义（统一魔法数字） =====================
define('MEM_LIMIT', '1024M');
define('SOCKET_TIMEOUT', 120);
define('CHUNK_READ_SIZE', 2048);
define('XML_CHUNK_WRITE', 500);
define('MAX_RETRY', 3);
define('RETRY_DELAY_BASE', 2);
define('LOCK_TIMEOUT', 300);
define('LOG_MAX_SIZE', 1024 * 1024);
define('LOG_BAK_SUFFIX', '_bak');

// ===================== 全局路径配置（基于脚本所在目录） =====================
$baseDir = __DIR__;
$outputDir = $baseDir . '/epg_sources/';
$logDir = $baseDir . '/logs/';
$outputXmlFile = $outputDir . 'epg_sichuan.xml';
$outputGzFile = $outputDir . 'epg_sichuan.xml.gz';
$lastBackupXml = $outputDir . 'epg_sichuan_last_ok.xml';
$logFile = $logDir . 'epg_sichuan.log';
$scriptLockFile = $logDir . 'epg_sichuan.lock';

// ===================== 频道别名归一映射（解决名称不统一问题） =====================
$channelAliasMap = [
    'SCTV-2高清' => '四川经济',
    'SCTV-3高清' => '四川文化旅游',
    'SCTV-4高清' => '四川新闻',
    'SCTV-5高清' => '四川影视文艺',
    'SCTV-7高清' => '四川妇女儿童',
    'SCTV-科教高清' => '四川科技教育',
    '四川乡村高清' => '四川乡村',
];

// ===================== 多数据源统一配置数组（新增源只需追加） =====================
$sourceList = [
    [
        'name' => 'mxdyeah-gz',
        'url' => 'https://tv.evorit.dpdns.org/epgphp/t.xml.gz',
        'type' => 'gz',
        'priority' => 1, // 数字越小优先级越高，同频道保留高优先级
        'matchKeywords' => ['四川卫视', '四川新闻','四川经济','四川妇女儿童','四川科教','四川文化旅游','四川乡村','四川影视文艺']
    ],
    [
        'name' => 'kuke31-GZ',
        'url' => 'https://gh-proxy.org/https://raw.githubusercontent.com/kuke31/xmlgz/main/all.xml.gz',
        'type' => 'gz',
        'priority' => 2,
        'matchKeywords' => ['四川卫视', '四川新闻','四川经济','四川妇女儿童','四川科教','四川文化旅游','四川乡村','四川影视文艺']
    ],
    [
        'name' => 'liliu-GZ',
        'url' => 'https://liliu.serv00.net/epg/download.php/cn.xml.gz',
        'type' => 'gz',
        'priority' => 3,
        'matchKeywords' => ['四川卫视', '四川新闻','四川经济','四川妇女儿童','四川科教','四川文化旅游','四川乡村','四川影视文艺']
    ],
    [
        'name' => 'SCTV_EPG',
        'url' => 'https://gh-proxy.org/https://raw.githubusercontent.com/mytv-android/SCTV_EPG/main/epg.xml',
        'type' => 'xml',
        'priority' => 3,
        'matchKeywords' => ['SCTV-2高清','SCTV-3高清','SCTV-4高清','SCTV-5高清','SCTV-6高清','SCTV-7高清','SCTV-科教高清','四川卫视高清','四川乡村高清']
    ]
];

// --------------- 通用工具函数 ---------------
/**
 * 日志写入，自动切割超大日志
 */
function writeLog(string $message, string $level = 'INFO'): void
{
    global $logFile;
    if (file_exists($logFile) && filesize($logFile) > LOG_MAX_SIZE) {
        $bakName = $logFile . LOG_BAK_SUFFIX . '_' . date('YmdHis');
        rename($logFile, $bakName);
    }
    $timestamp = date('Y-m-d H:i:s');
    $memUsed = round(memory_get_usage(true) / 1024 / 1024, 2);
    $memPeak = round(memory_get_peak_usage(true) / 1024 / 1024, 2);
    $logContent = "[$timestamp] [$level] [当前内存:{$memUsed}MB|峰值:{$memPeak}MB] $message" . PHP_EOL;
    file_put_contents($logFile, $logContent, FILE_APPEND | LOCK_EX);
}

/**
 * 目录创建+权限校验，兜底0775
 */
function checkDirWritable(string $dir): bool
{
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
        writeLog("自动创建目录: $dir");
    }
    if (!is_writable($dir)) {
        writeLog("目录不可写: $dir，请检查权限", 'ERROR');
        exit(1);
    }
    return true;
}

/**
 * 进程锁校验，兼容Windows无posix扩展，超时自动清理死锁
 */
function checkScriptLock(): void
{
    global $scriptLockFile;
    if (file_exists($scriptLockFile)) {
        $lockContent = file_get_contents($scriptLockFile);
        [$pid, $lockTime] = array_pad(explode('|', $lockContent), 2, 0);
        $pid = (int)$pid;
        $lockTime = (int)$lockTime;
        $now = time();

        // 锁超时强制删除
        if ($now - $lockTime > LOCK_TIMEOUT) {
            @unlink($scriptLockFile);
            writeLog("锁文件超时失效，自动清理死锁");
        } elseif (function_exists('posix_kill')) {
            if (posix_kill($pid, 0)) {
                writeLog("脚本正在运行(PID:$pid)，终止本次执行", 'ERROR');
                exit(1);
            } else {
                @unlink($scriptLockFile);
                writeLog("清理残留无效锁文件");
            }
        } else {
            writeLog("当前环境无posix扩展，无法校验PID，强制覆盖锁", 'WARNING');
            @unlink($scriptLockFile);
        }
    }
    // 写入PID+当前时间戳
    file_put_contents($scriptLockFile, getmypid() . '|' . time());
    register_shutdown_function(function() use ($scriptLockFile) {
        @unlink($scriptLockFile);
    });
}

/**
 * 带重试、状态码校验的HTTP请求上下文
 */
function getHttpCtx(): array
{
    $uaList = [
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/118 Safari/537.36',
        'Mozilla/5.0 (X11; Linux x86_64) Firefox/115.0'
    ];
    $randomUa = $uaList[array_rand($uaList)];
    return [
        'http' => [
            'timeout' => SOCKET_TIMEOUT,
            'user_agent' => $randomUa,
            'follow_location' => 1,
            'max_redirects' => 5
        ],
        'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false
        ]
    ];
}

/**
 * 带指数退避重试的远程文件获取，校验HTTP状态码
 */
function fetchRemoteContent(string $url): string
{
    $ctx = stream_context_create(getHttpCtx());
    $retry = 0;
    while ($retry < MAX_RETRY) {
        $retry++;
        try {
            $handle = fopen($url, 'rb', false, $ctx);
            if (!$handle) throw new Exception("流打开失败");
            $meta = stream_get_meta_data($handle);
            $statusCode = isset($meta['wrapper_data'][0]) ? (int)explode(' ', $meta['wrapper_data'][0])[1] : 200;
            if ($statusCode < 200 || $statusCode >= 400) {
                fclose($handle);
                throw new Exception("HTTP错误码: $statusCode");
            }
            $buffer = '';
            while (!feof($handle)) {
                $buffer .= fread($handle, CHUNK_READ_SIZE);
            }
            fclose($handle);
            return $buffer;
        } catch (Exception $e) {
            $delay = RETRY_DELAY_BASE * $retry;
            writeLog("第{$retry}次请求失败({$e->getMessage()})，{$delay}秒后重试");
            sleep($delay);
        }
    }
    writeLog("远程地址请求全部重试失败: $url", 'ERROR');
    return '';
}

/**
 * GZ远程流式下载解压，try-finally强制清理临时文件
 */
function streamDownloadAndUncompressGz(string $url): string
{
    $tmpGzPath = tempnam(sys_get_temp_dir(), 'epg_gz_');
    try {
        $gzRaw = fetchRemoteContent($url);
        if (empty($gzRaw)) throw new Exception("远程GZ下载为空");
        file_put_contents($tmpGzPath, $gzRaw);
        $gzHandle = gzopen($tmpGzPath, 'rb');
        if (!$gzHandle) throw new Exception("临时GZ文件打开失败");
        $xmlRaw = '';
        while (!gzeof($gzHandle)) {
            $xmlRaw .= gzgets($gzHandle, 4096);
            gc_collect_cycles();
        }
        gzclose($gzHandle);
        unset($gzRaw);
        return $xmlRaw;
    } catch (Exception $e) {
        writeLog("GZ流式解压异常：" . $e->getMessage(), 'ERROR');
        return '';
    } finally {
        @unlink($tmpGzPath);
        gc_collect_cycles();
    }
}

/**
 * 完整克隆SimpleXMLElement所有子节点+属性，无信息丢失
 */
function cloneSimpleXmlNode(SimpleXMLElement $node): SimpleXMLElement
{
    return simplexml_load_string($node->asXML());
}

/**
 * 标准化频道名称，统一别名
 */
function getStandardChannelName(string $displayName): string
{
    global $channelAliasMap;
    foreach ($channelAliasMap as $raw => $std) {
        if (mb_strpos($displayName, $raw, 0, 'UTF-8') !== false) {
            return $std;
        }
    }
    return $displayName;
}

/**
 * 单数据源处理，返回 [频道数组, 节目数组]
 */
function processSingleSource(array $source): array
{
    $srcName = trim($source['name']);
    $srcUrl = $source['url'];
    $srcType = $source['type'];
    $matchKeywords = $source['matchKeywords'];
    $priority = $source['priority'];

    writeLog("===== 开始处理数据源【{$srcName}】优先级:$priority =====");
    $xmlText = '';
    if ($srcType === 'gz') {
        writeLog("【{$srcName}】流式远程读取+解压GZ");
        $xmlText = streamDownloadAndUncompressGz($srcUrl);
    } else {
        writeLog("【{$srcName}】下载XML源: {$srcUrl}");
        $xmlText = fetchRemoteContent($srcUrl);
    }
    if (empty($xmlText)) {
        writeLog("【{$srcName}】数据源读取失败，跳过", 'ERROR');
        return [[], []];
    }
    libxml_use_internal_errors(true);
    $xml = simplexml_load_string($xmlText);
    unset($xmlText);
    gc_collect_cycles();
    if ($xml === false) {
        $errs = libxml_get_errors();
        writeLog("【{$srcName}】XML解析失败", 'ERROR');
        foreach ($errs as $e) writeLog("行{$e->line}: {$e->message}", 'ERROR');
        return [[], []];
    }
    $channelPool = [];
    $programmePool = [];
    $foundChannelNames = [];
    // 筛选频道
    foreach ($xml->channel ?? [] as $ch) {
        $cid = trim((string)($ch['id'] ?? ''));
        $displayName = trim((string)($ch->{'display-name'}[0] ?? ''));
        if (empty($cid) || empty($displayName)) continue;
        $stdName = getStandardChannelName($displayName);
        foreach ($matchKeywords as $kw) {
            if (mb_strpos($displayName, $kw, 0, 'UTF-8') !== false) {
                $channelPool[$cid] = [
                    'node' => cloneSimpleXmlNode($ch),
                    'std_name' => $stdName,
                    'priority' => $priority
                ];
                $foundChannelNames[] = "$displayName(ID:$cid)";
                break;
            }
        }
    }
    writeLog("【{$srcName}】匹配频道总数：" . count($channelPool));
    if (!empty($foundChannelNames)) {
        writeLog("【{$srcName}】匹配频道列表: " . implode(' | ', array_unique($foundChannelNames)));
    } else {
        writeLog("【{$srcName}】未匹配到目标频道", 'WARNING');
    }
    // 提取节目
    $progCount = 0;
    foreach ($xml->programme ?? [] as $prog) {
        $cid = trim((string)($prog['channel'] ?? ''));
        if (!isset($channelPool[$cid])) continue;
        $start = (string)($prog['start'] ?? '');
        $uniqueKey = md5($cid . '|' . $start); // 节目唯一去重键
        $programmePool[$uniqueKey] = cloneSimpleXmlNode($prog);
        $progCount++;
        if ($progCount % XML_CHUNK_WRITE === 0) gc_collect_cycles();
    }
    writeLog("【{$srcName}】提取节目数量：$progCount");
    unset($xml);
    gc_collect_cycles();
    writeLog("===== 数据源【{$srcName}】处理完成 ====" . PHP_EOL);
    return [$channelPool, $programmePool];
}

/**
 * 完整复制XMLTV节点所有子节点与属性
 */
function copyAllXmlNodes(SimpleXMLElement $sourceNode, SimpleXMLElement $targetNode): void
{
    // 复制当前节点属性
    foreach ($sourceNode->attributes() as $attrKey => $attrVal) {
        $targetNode->addAttribute(
            $attrKey,
            htmlspecialchars((string)$attrVal, ENT_XML1, 'UTF-8')
        );
    }
    // 复制文本内容
    $srcText = trim((string)$sourceNode);
    if ($srcText !== '') {
        $targetNode[0] = htmlspecialchars($srcText, ENT_XML1, 'UTF-8');
    }
    // 递归复制所有子节点
    foreach ($sourceNode->children() as $child) {
        $newChild = $targetNode->addChild($child->getName());
        copyAllXmlNodes($child, $newChild);
    }
}

// --------------- 主程序入口 ---------------
// 初始化环境
checkScriptLock();
checkDirWritable($outputDir);
checkDirWritable($logDir);
writeLog('=== 四川多源EPG合并脚本启动【相对路径版】 ===');
ini_set('default_socket_timeout', SOCKET_TIMEOUT);
ini_set('default_charset', 'UTF-8');
ini_set('memory_limit', MEM_LIMIT);
libxml_use_internal_errors(true);

// 遍历处理所有数据源
$mergedChannels = [];
$mergedPrograms = [];
foreach ($sourceList as $source) {
    list($srcCh, $srcProg) = processSingleSource($source);
    // 合并频道：同ID保留高优先级（数字小）
    foreach ($srcCh as $cid => $chData) {
        if (!isset($mergedChannels[$cid]) || $chData['priority'] < $mergedChannels[$cid]['priority']) {
            $mergedChannels[$cid] = $chData;
        }
    }
    // 合并节目：md5唯一键自动去重
    $mergedPrograms = array_merge($mergedPrograms, $srcProg);
    gc_collect_cycles();
}
$totalChannel = count($mergedChannels);
$totalProg = count($mergedPrograms);
writeLog("全局合并汇总：有效频道 {$totalChannel} 个，去重后节目 {$totalProg} 条");

// 构建标准XMLTV根
$newXml = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
$newXml->addAttribute('generator-info-name', 'Multi-Source sichuan EPG Merge LowMem Fixed');
$newXml->addChild('generator')->addChild('name', 'PHP EPG Merge Script');
$newXml->addChild('source-name', 'Multi-Source Merged sichuan TV EPG');

// 写入频道节点
writeLog("组装频道节点");
foreach ($mergedChannels as $cid => $chData) {
    $srcChNode = $chData['node'];
    $newCh = $newXml->addChild('channel');
    $newCh->addAttribute('id', htmlspecialchars($cid, ENT_XML1, 'UTF-8'));
    copyAllXmlNodes($srcChNode, $newCh);
}
unset($mergedChannels);
gc_collect_cycles();

// 写入节目节点
writeLog("组装节目节点");
foreach ($mergedPrograms as $progNode) {
    $newProg = $newXml->addChild('programme');
    copyAllXmlNodes($progNode, $newProg);
}
unset($mergedPrograms);
gc_collect_cycles();

// 生成XML文本
$xmlOutput = $newXml->asXML();
if (empty($xmlOutput)) {
    writeLog("生成XML内容为空，终止", 'ERROR');
    exit(1);
}
// 清理BOM、统一编码
$xmlOutput = preg_replace('/^\xEF\xBB\xBF/', '', $xmlOutput);
$xmlOutput = mb_convert_encoding($xmlOutput, 'UTF-8', 'auto');

// 校验XML合法性
$xmlCheck = simplexml_load_string($xmlOutput);
if ($xmlCheck === false) {
    writeLog("输出XML格式损坏，放弃覆盖文件", 'ERROR');
    exit(1);
}

// 备份上一次正常文件
if (file_exists($outputXmlFile)) {
    copy($outputXmlFile, $lastBackupXml);
    writeLog("已备份上一版正常EPG至: $lastBackupXml");
}

// 写入原始XML
$writeSize = file_put_contents($outputXmlFile, $xmlOutput, LOCK_EX);
if ($writeSize === false) {
    writeLog("写入XML失败，权限不足", 'ERROR');
    exit(1);
}

// 同步生成压缩gz文件
$gzHandle = gzopen($outputGzFile, 'wb9');
gzwrite($gzHandle, $xmlOutput);
gzclose($gzHandle);
$gzSize = filesize($outputGzFile);

writeLog("脚本执行成功！");
writeLog("原始XML大小: {$writeSize} 字节 | GZ压缩包: {$gzSize} 字节");
writeLog("频道总数:$totalChannel | 去重节目:$totalProg");
writeLog('=== EPG合并脚本全部执行完毕 ===');
exit(0);
?>
