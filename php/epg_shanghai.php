<?php
date_default_timezone_set('Asia/Shanghai');
// ===================== 【全局统一配置区】相对路径版 =====================
$base = __DIR__;

// 一、通用路径配置（相对于脚本所在目录）
$outputDir = $base . '/epg_sources/';
$logDir    = $base . '/logs/';
$scriptLockFile = $logDir . 'epg_shanghai.lock';
$logFile        = $logDir . 'epg_shanghai.log';
$XML_GZ_PATH    = $outputDir . 'epg_shanghai.xml.gz';

// 二、通用日志配置
$maxLogSize = 1024 * 1024; // 日志1MB自动轮转备份
$logBackupSuffix = '_bak';

// 三、网络通用超时
$globalTimeout = 30;
$CURL_TIMEOUT  = 10000;
$REQUEST_DELAY = 200000;
$RETRY_TIMES   = 2;

// ========== 子配置1：远程XML筛选源（各地市频道） ==========
$remoteEpgUrl = 'https://epg.deny.vip/sh/tel-epg.xml';
$targetChannelNames = [
    '快乐垂钓', '茶频道', '游戏风云', '生活时尚', '动漫秀场', '乐游', '都市剧场',
    '法治天地', '都市频道', '哈哈炫动', '东方影视', '新闻综合', '五星体育', '第一财经',
    '上海教育', '东方财经', '金色学堂', '欢笑剧场', '嘉佳卡通', '家庭理财'
];
$channelNameMap = [
    '新闻综合'   => '上海新闻综合',
    '都市频道'   => '上海都市',
];

// ========== 子配置2：KKNews上海EPG源 ==========
$kkEpgConfig = [
    'past_days'   => 2,
    'future_days' => 1,
    'sleep_us'    => 400000,
];
$kkConfig = [
    'userAgent'  => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/134.0.0.0 Safari/537.36',
    'baseUrl'    => 'https://kapi.kankanews.com',
    'apiVersion' => 'v1',
    'version'    => '2.42.15',
    'salt'       => '28c8edde3d61a0411511d3b1866f0636',
    'platform'   => 'pc',
    'referer'    => 'https://live.kankanews.com/',
];
$channelList = [
    '1'  => ['name' => '东方卫视',     'xml_id' => 'dongfang.weishi'],
    '2'  => ['name' => '上海新闻综合', 'xml_id' => 'sh.news'],
    '5'  => ['name' => '第一财经',     'xml_id' => 'yicai'],
    '10' => ['name' => '五星体育',     'xml_id' => 'wuxing.sport'],
    '4'  => ['name' => '上海都市',     'xml_id' => 'sh.dushi'],
    '9'  => ['name' => '哈哈炫动',     'xml_id' => 'haha.xuandong'],
];
// ===================== 配置区结束 =====================

function writeLog($message, $level = 'INFO') {
    global $logFile, $maxLogSize, $logBackupSuffix;
    if (file_exists($logFile) && filesize($logFile) > $maxLogSize) {
        $bakName = $logFile . $logBackupSuffix . '_' . date('YmdHis');
        rename($logFile, $bakName);
        echo "[" . date('Y-m-d H:i:s') . "] [ROTATE] 日志超1MB，备份至 {$bakName}\n";
    }
    $timestamp = date('Y-m-d H:i:s');
    $logContent = "[$timestamp] [$level] $message" . PHP_EOL;
    file_put_contents($logFile, $logContent, FILE_APPEND | LOCK_EX);
    echo $logContent;
}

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

function checkScriptLock() {
    global $scriptLockFile;
    if (file_exists($scriptLockFile)) {
        $pid = trim(file_get_contents($scriptLockFile));
        if (function_exists('posix_kill') && posix_kill((int)$pid, 0)) {
            writeLog("检测到脚本正在运行 PID:{$pid}，本次任务终止", 'ERROR');
            exit(1);
        } else {
            @unlink($scriptLockFile);
            writeLog("残留无效锁文件已清理", 'WARNING');
        }
    }
    file_put_contents($scriptLockFile, getmypid());
    register_shutdown_function(function() use ($scriptLockFile) {
        @unlink($scriptLockFile);
        writeLog("脚本正常退出，释放进程锁");
    });
}

function padZero(int $num): string
{
    return $num < 10 ? '0' . $num : (string)$num;
}

function getOffsetDate(int $offset = 0): string
{
    $time = strtotime("{$offset} day");
    return date('Y-m-d', $time);
}

function isProgramPlaying(string $playDate, string $startTime, string $endTime): bool
{
    $now = time();
    $startTs = strtotime("{$playDate} {$startTime}");
    $endTs   = strtotime("{$playDate} {$endTime}");
    return $now >= $startTs && $now <= $endTs;
}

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

function generateNonce(): string
{
    $charset = '0123456789abcdefghijklmnopqrstuvwxyz';
    $str = '';
    for ($i = 0; $i < 8; $i++) {
        $str .= $charset[random_int(0, strlen($charset) - 1)];
    }
    return $str;
}

function generateSign(string $channelId, string $date, int $timestamp, string $nonce, array $kk): string
{
    $signStr = sprintf(
        'Api-Version=%s&channel_id=%s&date=%s&nonce=%s&platform=%s&timestamp=%d&version=%s&%s',
        $kk['apiVersion'], $channelId, $date, $nonce,
        $kk['platform'], $timestamp, $kk['version'], $kk['salt']
    );
    return md5(md5($signStr));
}

function fetchKkProgram(string $providerChId, string $date, array $kk): ?array
{
    $ts = time();
    $nonce = generateNonce();
    $sign = generateSign($providerChId, $date, $ts, $nonce, $kk);

    $query = http_build_query(['date' => $date, 'channel_id' => $providerChId]);
    $url = $kk['baseUrl'] . '/content/pc/tv/programs?' . $query;

    $headers = [
        'Referer: ' . $kk['referer'],
        'Origin: ' . $kk['referer'],
        'User-Agent: ' . $kk['userAgent'],
        'timestamp: ' . $ts,
        'nonce: ' . $nonce,
        'sign: ' . $sign,
        'platform: ' . $kk['platform'],
        'Api-Version: ' . $kk['apiVersion'],
        'version: ' . $kk['version'],
    ];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
    ]);

    $raw = curl_exec($ch);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($curlErr) {
        writeLog("[CURL ERROR] {$curlErr}", 'WARNING');
        return null;
    }
    if (!$raw) {
        writeLog("[ERR] 空响应 channel:{$providerChId} date:{$date}", 'WARNING');
        return null;
    }
    $json = json_decode($raw, true);
    if (!is_array($json)) {
        writeLog("[ERR] JSON解析失败", 'WARNING');
        return null;
    }
    if ($json['code'] !== '1000') {
        writeLog("[API ERR] code:{$json['code']} msg:{$json['message']}", 'WARNING');
        return null;
    }
    return $json['result']['programs'] ?? [];
}

function parseProgramDateTime(string $datetimeStr): ?DateTime
{
    try {
        return DateTime::createFromFormat('Y-m-d H:i:s', $datetimeStr, new DateTimeZone('Asia/Shanghai')) ?: null;
    } catch (Exception $e) {
        return null;
    }
}

function loadFilterRemoteXml(): array
{
    global $remoteEpgUrl, $targetChannelNames, $globalTimeout, $channelNameMap;
    writeLog("开始加载远程XML源: {$remoteEpgUrl}");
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
    $remoteChannels = [];
    $remotePrograms = [];
    $matchCount = 0;

    foreach ($xmlRaw->channel ?? [] as $ch) {
        $cid = trim((string)($ch['id'] ?? ''));
        $cName = trim((string)($ch->{'display-name'}[0] ?? ''));
        if (empty($cid) || empty($cName)) continue;
        foreach ($targetChannelNames as $target) {
            if (mb_strpos($cName, $target, 0, 'UTF-8') !== false) {
                $matchedChannelIds[$cid] = true;
                if (isset($channelNameMap[$cName])) {
                    $newName = $channelNameMap[$cName];
                    writeLog("频道名称映射：{$cName} → {$newName}");
                    $cName = $newName;
                }
                $remoteChannels[$cid] = $cName;
                $matchCount++;
                writeLog("远程源匹配频道: {$cName} ID={$cid}");
                break;
            }
        }
    }
    writeLog("远程源共匹配 {$matchCount} 个地市频道");

    $progCnt = 0;
    foreach ($xmlRaw->programme ?? [] as $prog) {
        $cid = trim((string)($prog['channel'] ?? ''));
        if (!isset($matchedChannelIds[$cid])) continue;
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

function fetchAllApiEpg(): array
{
    global $channelList, $kkEpgConfig, $kkConfig;
    $apiChannels = [];
    $apiPrograms = [];

    $startOffset = -$kkEpgConfig['past_days'];
    $endOffset   = $kkEpgConfig['future_days'];
    writeLog("开始抓取KKNews上海EPG，偏移：{$startOffset} ~ {$endOffset}");

    foreach ($channelList as $pid => $info) {
        $xmlChId = $info['xml_id'];
        $chName  = $info['name'];
        $apiChannels[$xmlChId] = $chName;
        writeLog("抓取频道: {$chName}  xml_id:{$xmlChId} provider_id:{$pid}");

        for ($d = $startOffset; $d <= $endOffset; $d++) {
            $targetDate = getOffsetDate($d);
            writeLog("  请求日期：{$targetDate}");
            $programs = fetchKkProgram($pid, $targetDate, $kkConfig);
            if (empty($programs)) {
                writeLog("  → 无节目数据");
                usleep($kkEpgConfig['sleep_us']);
                continue;
            }
            writeLog("  → 获取 " . count($programs) . " 条节目");
            foreach ($programs as $p) {
                $startDt = parseProgramDateTime($p['start_time_string']);
                $endDt   = parseProgramDateTime($p['end_time_string']);
                if (!$startDt || !$endDt) continue;
                $startRaw = $startDt->format('YmdHis') . ' +0800';
                $endRaw   = $endDt->format('YmdHis') . ' +0800';
                $apiPrograms[] = [
                    'channel_name' => $chName,
                    'source_id'    => $xmlChId,
                    'program_name' => $p['name'],
                    'start_xmltv'  => $startRaw,
                    'stop_xmltv'   => $endRaw,
                    'desc'         => ""
                ];
            }
            usleep($kkEpgConfig['sleep_us']);
        }
    }
    writeLog("KKNews抓取完成，共" . count($apiChannels) . "个频道，" . count($apiPrograms) . "条节目");
    return [$apiChannels, $apiPrograms];
}

function buildMergeXmlTv(array $apiChannels, array $apiPrograms, array $remoteChannels, array $remotePrograms): DOMDocument
{
    $dom = new DOMDocument('1.0', 'utf-8');
    $dom->formatOutput = true;
    $tvRoot = $dom->createElement('tv');
    $tvRoot->setAttribute('generator-info-name', 'shanghai-EPG-Merge-PHP');
    $tvRoot->setAttribute('generator-info-url', 'Local-Docker-Synology');
    $dom->appendChild($tvRoot);

    $allChannelMap = $apiChannels;
    foreach ($remoteChannels as $cid => $cname) {
        if (!isset($allChannelMap[$cid])) {
            $allChannelMap[$cid] = $cname;
        }
    }
    writeLog("合并后总频道数量：" . count($allChannelMap));

    foreach ($allChannelMap as $chId => $chName) {
        $chNode = $dom->createElement('channel');
        $chNode->setAttribute('id', $chId);
        $dispNode = $dom->createElement('display-name', htmlspecialchars($chName, ENT_XML1, 'UTF-8'));
        $chNode->appendChild($dispNode);
        $tvRoot->appendChild($chNode);
    }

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
    writeLog("节目汇总：KKNews源{$apiProgCnt}条 | 远程XML源{$remoteProgCnt}条");
    return $dom;
}

function gzipXmlFromDom(DOMDocument $dom, string $gzPath): void
{
    $xmlContent = $dom->saveXML();
    $gzHandle = gzopen($gzPath, 'wb9');
    gzwrite($gzHandle, $xmlContent);
    gzclose($gzHandle);
    $gzSize = filesize($gzPath);
    writeLog("Gzip压缩完成，输出文件：{$gzPath} 压缩包大小:{$gzSize} 字节");
}

try {
    checkScriptLock();
    checkDirWritable($outputDir);
    checkDirWritable($logDir);
    file_put_contents($logFile, '');
    writeLog("====== 上海KKNews+远程EPG合并采集脚本启动 ======");

    [$apiChannels, $apiPrograms] = fetchAllApiEpg();
    [$remoteChannels, $remotePrograms] = loadFilterRemoteXml();
    $domDoc = buildMergeXmlTv($apiChannels, $apiPrograms, $remoteChannels, $remotePrograms);
    gzipXmlFromDom($domDoc, $XML_GZ_PATH);

    writeLog("====== 全部任务执行完成！仅输出压缩包 ======");
    writeLog("压缩XMLTV：{$XML_GZ_PATH}");
    exit(0);
} catch (Exception $e) {
    writeLog("脚本致命异常：" . $e->getMessage() . "\n堆栈：" . $e->getTraceAsString(), 'FATAL');
    exit(2);
}
?>
