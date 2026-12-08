<?php
date_default_timezone_set('Asia/Shanghai');
// ===================== 【全局统一配置区】可全部自行修改 =====================
// 基准目录：脚本所在目录
$baseDir = __DIR__;

// 一、通用路径配置（全部改为相对基准）
$outputDir = $baseDir . '/epg_sources/';
$logDir = $baseDir . '/logs/';
$scriptLockFile = $logDir . 'epg_hebei.lock'; // 全局唯一进程锁
$logFile = $logDir . 'epg_hebei.log';
// 移除临时原始XML，仅保留最终压缩包
$XML_GZ_PATH  = $outputDir . 'epg_hebei.xml.gz';

// 二、通用日志配置
$maxLogSize = 1024 * 1024; // 日志1MB自动轮转备份
$logBackupSuffix = '_bak';

// 三、网络通用超时
$globalTimeout = 30;
$CURL_TIMEOUT = 10000;
$REQUEST_DELAY = 200000; // API频道间延时200ms
$RETRY_TIMES = 2; // HTTP请求重试次数

// ========== 子配置1：远程XML筛选源（各地市频道） ==========
$remoteEpgUrl = 'https://epg.mb6.top/heiptv.xml';
$targetChannelNames = [
    '睛彩河北', '河北杂技频道','石家庄新闻综合','石家庄文化娱乐','石家庄城市服务',
    '承德新闻综合','承德旅游文化','张家口新闻综合','张家口公共',
    '秦皇岛新闻综合','秦皇岛民生','唐山新闻综合','唐山生活服务',
    '唐山影视','唐山公共','廊坊新闻','廊坊公共','沧州新闻综合',
    '沧州公共','沧州影视娱乐','保定新闻综合','保定公共频道','保定民生',
    '保定生活健康','衡水新闻综合','衡水经济科教','邢台综合',
    '邢台城市生活','邯郸新闻综合','邯郸公共','邯郸科技教育',
    '河北卫视','河北经济生活','河北都市','河北文旅体育','河北少儿科教'
];

// ========== 子配置2：河北广电官方API源（省级卫视频道） ==========
$CHANNEL_MAP = [
    "河北卫视"     => "462",
    "河北经济生活"     => "114",
    "河北都市"     => "62",
    "河北文旅体育"     => "334",
    "河北少儿科教"     => "70",
    "河北三农"     => "118"
];
$EPG_API_URL = "https://api.cmc.hebrts.cn/spidercrms/api/live/liveShowSet/findNoPage";
$TENANT_ID   = "0d91d6cfb98f5b206ac1e752757fc5a9";
$DAY_BACK = 2;    // 采集往前2天
$DAY_FORWARD = 2; // 采集往后2天
// ===================== 配置区结束 =====================

// ===================== 全局通用工具函数（统一复用） =====================
/**
 * 统一日志函数：写入文件+控制台输出，带日志轮转
 */
function writeLog($message, $level = 'INFO') {
    global $logFile, $maxLogSize, $logBackupSuffix;
    // 日志轮转
    if (file_exists($logFile) && filesize($logFile) > $maxLogSize) {
        $bakName = $logFile . $logBackupSuffix . '_' . date('YmdHis');
        rename($logFile, $bakName);
        echo "[" . date('Y-m-d H:i:s') . "] [ROTATE] 日志超1MB，备份至 {$bakName}\n";
    }
    $timestamp = date('Y-m-d H:i:s');
    $logContent = "[$timestamp] [$level] $message" . PHP_EOL;
    // 写入文件锁防并发乱码
    file_put_contents($logFile, $logContent, FILE_APPEND | LOCK_EX);
    // 控制台同步输出
    echo $logContent;
}

/**
 * 目录自动创建+权限校验
 */
function checkDirWritable($dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
        writeLog("自动创建目录: $dir");
    }
    if (!is_writable($dir)) {
        writeLog("目录权限错误，不可写入: $dir，请修改文件夹权限0755", 'ERROR');
        exit(1);
    }
    return true;
}

/**
 * 全局进程锁，防止脚本重复运行
 */
function checkScriptLock() {
    global $scriptLockFile;
    if (file_exists($scriptLockFile)) {
        $pid = trim(file_get_contents($scriptLockFile));
        // 判断进程是否存活
        if (function_exists('posix_kill') && posix_kill((int)$pid, 0)) {
            writeLog("检测到脚本正在运行 PID:{$pid}，本次任务终止", 'ERROR');
            exit(1);
        } else {
            @unlink($scriptLockFile);
            writeLog("残留无效锁文件已清理", 'WARNING');
        }
    }
    // 写入当前PID
    file_put_contents($scriptLockFile, getmypid());
    // 脚本结束自动删除锁
    register_shutdown_function(function() use ($scriptLockFile) {
        @unlink($scriptLockFile);
        writeLog("脚本正常退出，释放进程锁");
    });
}

/**
 * 数字补零工具
 */
function padZero(int $num): string
{
    return $num < 10 ? '0' . $num : (string)$num;
}

/**
 * 获取偏移日期 Y-m-d
 */
function getOffsetDate(int $offset = 0): string
{
    $time = strtotime("{$offset} day");
    return date('Y-m-d', $time);
}

/**
 * 判断节目是否正在播出（仅API源使用）
 */
function isProgramPlaying(string $playDate, string $startTime, string $endTime): bool
{
    $now = time();
    $startTs = strtotime("{$playDate} {$startTime}");
    $endTs   = strtotime("{$playDate} {$endTime}");
    return $now >= $startTs && $now <= $endTs;
}

/**
 * CURL POST JSON 请求，带重试
 */
function curlPostJson(string $url, array $headers, string $body, int $retry): string
{
    global $CURL_TIMEOUT;
    $try = 0;
    while ($try <= $retry) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS     => $CURL_TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_HTTPHEADER     => $headers
        ]);
        $resp = curl_exec($ch);
        $errNo = curl_errno($ch);
        $errMsg = curl_error($ch);
        curl_close($ch);
        if ($errNo === 0 && !empty($resp)) {
            return $resp;
        }
        $try++;
        writeLog("CURL请求失败({$try}/{$retry}) 错误:{$errMsg}", 'WARNING');
        usleep(500000);
    }
    return '';
}

/**
 * 加载远程XML源并筛选匹配频道，返回 [频道数组, 节目数组]
 */
function loadFilterRemoteXml(): array
{
    global $remoteEpgUrl, $targetChannelNames, $globalTimeout;
    writeLog("开始加载远程XML源: {$remoteEpgUrl}");
    // XML加载上下文
    libxml_set_streams_context(stream_context_create([
        'http' => [
            'timeout' => $globalTimeout,
            'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36'
        ]
    ]));
    libxml_use_internal_errors(true);
    $xmlRaw = simplexml_load_file($remoteEpgUrl);
    if ($xmlRaw === false) {
        $errors = libxml_get_errors();
        foreach ($errors as $err) {
            writeLog("远程XML解析失败 行{$err->line}: {$err->message}", 'ERROR');
        }
        return [[], []];
    }
    writeLog("远程XML加载完成，开始筛选目标频道");

    $matchedChannelIds = [];
    $remoteChannels = []; // [chId => chName]
    $remotePrograms = [];
    $matchCount = 0;

    // 筛选channel节点
    foreach ($xmlRaw->channel ?? [] as $ch) {
        $cid = trim((string)($ch['id'] ?? ''));
        $cName = trim((string)($ch->{'display-name'}[0] ?? ''));
        if (empty($cid) || empty($cName)) continue;
        foreach ($targetChannelNames as $target) {
            if (mb_strpos($cName, $target, 0, 'UTF-8') !== false) {
                $matchedChannelIds[$cid] = true;
                $remoteChannels[$cid] = $cName;
                $matchCount++;
                writeLog("远程源匹配频道: {$cName} ID={$cid}");
                break;
            }
        }
    }
    writeLog("远程源共匹配 {$matchCount} 个地市频道");

    // 筛选programme节目
    $progCnt = 0;
    foreach ($xmlRaw->programme ?? [] as $prog) {
        $cid = trim((string)($prog['channel'] ?? ''));
        if (!isset($matchedChannelIds[$cid])) continue;
        // 提取节目基础信息
        $start = trim((string)($prog['start'] ?? ''));
        $stop  = trim((string)($prog['stop'] ?? ''));
        $title = trim((string)($prog->title[0] ?? ''));
        $desc  = trim((string)($prog->desc[0] ?? ''));
        if (empty($start) || empty($stop) || empty($title)) continue;
        $remotePrograms[] = [
            'cid' => $cid,
            'start' => $start,
            'stop' => $stop,
            'title' => $title,
            'desc' => $desc
        ];
        $progCnt++;
    }
    writeLog("远程源筛选节目单共 {$progCnt} 条");
    return [$remoteChannels, $remotePrograms];
}

/**
 * 单频道单日抓取广电API节目
 */
function getChannelEpg(string $sourceId, string $targetDate): array
{
    global $EPG_API_URL, $TENANT_ID, $RETRY_TIMES;
    $postData = [
        'sourceId'  => $sourceId,
        'tenantId'  => $TENANT_ID,
        'day'       => $targetDate,
        'dayEnd'    => $targetDate
    ];
    $jsonBody = json_encode($postData, JSON_UNESCAPED_UNICODE);
    $headers = [
        'Content-Type: application/json',
        "tenantId: {$TENANT_ID}"
    ];
    $response = curlPostJson($EPG_API_URL, $headers, $jsonBody, $RETRY_TIMES);
    if (empty($response)) {
        writeLog("API抓取无返回 频道ID:{$sourceId} 日期:{$targetDate}", 'WARNING');
        return [];
    }
    $resData = json_decode($response, true);
    if (!$resData['success'] || empty($resData['data']) || !isset($resData['data'][$targetDate])) {
        return [];
    }
    $rawList = $resData['data'][$targetDate];
    $epgList = [];
    foreach ($rawList as $item) {
        [$playDate, $startTime] = explode(' ', $item['startDateTime']);
        [$_, $endTime] = explode(' ', $item['endDateTime']);
        $startRaw = str_replace(['-', ' ', ':'], '', $item['startDateTime']) . " +0800";
        $endRaw   = str_replace(['-', ' ', ':'], '', $item['endDateTime']) . " +0800";
        $epgList[] = [
            'channel_name' => $item['sourceName'],
            'source_id'    => $sourceId,
            'program_name' => $item['name'],
            'start_xmltv'  => $startRaw,
            'stop_xmltv'   => $endRaw,
            'desc'         => "" // 官方API无节目简介
        ];
    }
    return $epgList;
}

/**
 * 批量抓取广电全部频道全日期节目，返回 [api频道数组, api节目数组]
 */
function fetchAllApiEpg(): array
{
    global $CHANNEL_MAP, $DAY_BACK, $DAY_FORWARD, $REQUEST_DELAY;
    $apiChannels = []; // [chId => chName]
    $apiPrograms = [];
    $offsetList = [];
    // 生成日期偏移
    for ($i = -$DAY_BACK; $i < 0; $i++) $offsetList[] = $i;
    $offsetList[] = 0;
    for ($i = 1; $i <= $DAY_FORWARD; $i++) $offsetList[] = $i;
    writeLog("开始抓取河北广电API源，采集日期偏移: " . implode(',', $offsetList));

    foreach ($CHANNEL_MAP as $chName => $sid) {
        writeLog("抓取省级频道: {$chName} 频道ID:{$sid}");
        $apiChannels[$sid] = $chName;
        foreach ($offsetList as $offset) {
            $dayStr = getOffsetDate($offset);
            $list = getChannelEpg($sid, $dayStr);
            foreach ($list as $prog) {
                $apiPrograms[] = $prog;
            }
            writeLog("  日期{$dayStr} 获取节目 " . count($list) . " 条");
            usleep($REQUEST_DELAY);
        }
    }
    writeLog("广电API抓取完成，共" . count($apiChannels) . "个省级频道，" . count($apiPrograms) . "条节目");
    return [$apiChannels, $apiPrograms];
}

/**
 * 合并两套频道+节目，生成标准XMLTV DOM对象
 * 规则：API频道优先，覆盖远程XML同名频道ID冲突
 */
function buildMergeXmlTv(array $apiChannels, array $apiPrograms, array $remoteChannels, array $remotePrograms): DOMDocument
{
    $dom = new DOMDocument('1.0', 'utf-8');
    $dom->formatOutput = true;
    $tvRoot = $dom->createElement('tv');
    $tvRoot->setAttribute('generator-info-name', 'HeBei-EPG-Merge-PHP');
    $tvRoot->setAttribute('generator-info-url', 'Local-Docker-Synology');
    $dom->appendChild($tvRoot);

    // 频道去重：API频道优先存入map
    $allChannelMap = $apiChannels;
    foreach ($remoteChannels as $cid => $cname) {
        if (!isset($allChannelMap[$cid])) {
            $allChannelMap[$cid] = $cname;
        }
    }
    writeLog("合并后总频道数量：" . count($allChannelMap));

    // 写入所有channel节点
    foreach ($allChannelMap as $chId => $chName) {
        $chNode = $dom->createElement('channel');
        $chNode->setAttribute('id', $chId);
        $dispNode = $dom->createElement('display-name', htmlspecialchars($chName, ENT_XML1, 'UTF-8'));
        $chNode->appendChild($dispNode);
        $tvRoot->appendChild($chNode);
    }

    // 写入API节目
    $apiProgCnt = 0;
    foreach ($apiPrograms as $prog) {
        $progNode = $dom->createElement('programme');
        $progNode->setAttribute('channel', $prog['source_id']);
        $progNode->setAttribute('start', $prog['start_xmltv']);
        $progNode->setAttribute('stop', $prog['stop_xmltv']);
        $titleNode = $dom->createElement('title', htmlspecialchars($prog['program_name'], ENT_XML1, 'UTF-8'));
        $progNode->appendChild($titleNode);
        if (!empty($prog['desc'])) {
            $descNode = $dom->createElement('desc', htmlspecialchars($prog['desc'], ENT_XML1, 'UTF-8'));
            $progNode->appendChild($descNode);
        }
        $tvRoot->appendChild($progNode);
        $apiProgCnt++;
    }

    // 写入远程XML节目
    $remoteProgCnt = 0;
    foreach ($remotePrograms as $prog) {
        $progNode = $dom->createElement('programme');
        $progNode->setAttribute('channel', $prog['cid']);
        $progNode->setAttribute('start', $prog['start']);
        $progNode->setAttribute('stop', $prog['stop']);
        $titleNode = $dom->createElement('title', htmlspecialchars($prog['title'], ENT_XML1, 'UTF-8'));
        $progNode->appendChild($titleNode);
        if (!empty($prog['desc'])) {
            $descNode = $dom->createElement('desc', htmlspecialchars($prog['desc'], ENT_XML1, 'UTF-8'));
            $progNode->appendChild($descNode);
        }
        $tvRoot->appendChild($progNode);
        $remoteProgCnt++;
    }
    writeLog("节目汇总：API源{$apiProgCnt}条 | 远程XML源{$remoteProgCnt}条");
    return $dom;
}

/**
 * 直接传入DOM对象，内存生成xml字符串压缩输出，不落地临时xml文件
 */
function gzipXmlFromDom(DOMDocument $dom, string $gzPath): void
{
    $xmlContent = $dom->saveXML(); // 直接内存获取完整XML文本
    $gzHandle = gzopen($gzPath, 'wb9'); // 压缩级别9
    gzwrite($gzHandle, $xmlContent);
    gzclose($gzHandle);
    $gzSize = filesize($gzPath);
    writeLog("Gzip压缩完成，输出文件：{$gzPath} 压缩包大小:{$gzSize} 字节");
}

// ===================== 主执行流程 =====================
try {
    // 初始化前置检查
    checkScriptLock();
    checkDirWritable($outputDir);
    checkDirWritable($logDir);
    // 清空本次日志
    file_put_contents($logFile, '');
    writeLog("====== 河北EPG合并采集脚本启动 ======");

    // 1. 抓取官方API省级频道数据
    [$apiChannels, $apiPrograms] = fetchAllApiEpg();
    // 2. 下载并筛选远程XML地市频道数据
    [$remoteChannels, $remotePrograms] = loadFilterRemoteXml();
    // 3. 合并两套数据生成标准XMLTV DOM
    $domDoc = buildMergeXmlTv($apiChannels, $apiPrograms, $remoteChannels, $remotePrograms);
    // 4. 直接内存压缩生成xml.gz，不再保存原始xml文件
    gzipXmlFromDom($domDoc, $XML_GZ_PATH);

    writeLog("====== 全部任务执行完成！仅输出压缩包 ======");
    writeLog("压缩XMLTV：{$XML_GZ_PATH}");
    exit(0);
} catch (Exception $e) {
    writeLog("脚本致命异常：" . $e->getMessage() . "\n堆栈：" . $e->getTraceAsString(), 'FATAL');
    exit(2);
}
?>
