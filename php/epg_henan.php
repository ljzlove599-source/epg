<?php
// ==================== 全局通用配置 ====================
define('TIMEZONE', 'Asia/Shanghai');
define('REQUEST_TIMEOUT', 25);
define('MAX_RETRY', 3);
define('SECRET_KEY', '6ca114a836ac7d73');

// 日志路径
define('RUN_LOG', __DIR__ . '/epg_henan_all.log');
define('PHP_ERROR_LOG', __DIR__ . '/php_error.log');

// ==================== 电视EPG配置 ====================
define('LIVE_API_URL', 'https://pubmod.hntv.tv/program/getAuth/live/class/program/11');
define('VOD_API_BASE', 'https://pubmod.hntv.tv/program/getAuth/vod/originStream/program/');
define('CHANNEL_API_URL', 'https://pubmod.hntv.tv/program/getAuth/channel/channelIds/1/');
define('OUTPUT_TV_XML', __DIR__ . '/epg_sources/epg_henan_tv.xml');
define('OUTPUT_TV_M3U', __DIR__ . '/m3u/henan_tv.m3u');

// 电视频道显示名别名映射
define('CHANNEL_ALIASES', [
    '新闻频道'     => '河南新闻',
    '都市频道'     => '河南都市',
    '民生频道'     => '河南民生',
    '法治频道'     => '河南法治',
    '公共频道'     => '河南公共',
    '河南乡村频道' => '河南乡村',
    '电视剧频道'   => '河南电视剧',
    '武术频道'   => '武术世界',
]);

// 电视直播频道映射：标识 => [频道ID, 中文名称]
$TV_LIVE_MAP = [
    'hnws'  => [145, '河南卫视'],
    'hnds'  => [141, '河南都市'],
    'hnms'  => [146, '河南民生'],
    'hnfz'  => [147, '河南法治'],
    'hndsj' => [148, '河南电视剧'],
    'hnxw'  => [149, '河南新闻'],
    'htgw'  => [150, '欢腾购物'],
    'hngg'  => [151, '河南公共'],
    'hnxc'  => [152, '河南乡村'],
    'hnly'  => [154, '河南梨园'],
    'wwbk'  => [155, '文物宝库'],
    'wspd'  => [156, '武术世界'],
    'jczy'  => [157, '睛彩中原'],
    'ydxq'  => [163, '移动戏曲'],
    'xsj'   => [183, '象视界'],
    'gxpd'  => [194, '国学频道'],
    'zzxw'  => [197, '郑州新闻综合'],
    'ayxw'  => [206, '安阳新闻综合'],
    'lhxw'  => [221, '漯河新闻综合'],
    'kfxw'  => [198, '开封新闻综合'],
    'lyxw'  => [204, '洛阳新闻综合'],
    'pdsxw' => [205, '平顶山新闻综合'],
    'pyxw'  => [219, '濮阳新闻综合'],
    'sqxw'  => [224, '商丘新闻综合'],
    'hbxw'  => [207, '鹤壁新闻综合'],
    'jy1'   => [228, '济源一套'],
    'jzzh'  => [209, '焦作综合'],
    'nyxw'  => [223, '南阳新闻综合'],
    'smxxw' => [222, '三门峡新闻综合'],
    'xczh'  => [220, '许昌综合'],
    'xxxw'  => [208, '新乡新闻综合'],
    'xyxw'  => [225, '信阳新闻综合'],
    'zkxw'  => [226, '周口新闻综合'],
    'zmdxw' => [227, '驻马店新闻综合'],
];

// ==================== 广播EPG配置 ====================
define('RADIO_BASE_API', 'https://pubmod.hntv.tv/program/getAuth/vod/program');
define('RADIO_DAY_OFFSET_START', -2);
define('RADIO_DAY_OFFSET_END', 2);
define('OUTPUT_RADIO_XML', __DIR__ . '/xml/epg_henan_radio.xml');
define('OUTPUT_RADIO_M3U', __DIR__ . '/m3u/henan_radio.m3u');

// 广播频道列表 ID => 显示名称
$RADIO_LIST = [
    1   => '河南新闻广播',
    2   => '河南经济广播',
    3   => '河南交通广播',
    5   => '河南音乐广播',
    8   => '旅游广播私家车广播999',
    7   => 'My Radio',
    10  => '河南信息广播',
    4   => '河南戏曲广播',
    9   => '河南教育广播',
    6   => '大象资讯台',
    11  => 'Big Radio',
    166 => '卷卷猫电台',
    18  => '爵士FM',
    19  => '摇滚天空台',
    20  => '民谣音乐台',
    21  => '经典FM',
    22  => '80后音悦台',
    23 => '潮流音悦台',
//    118 => '易象孕育台',
//    133 => '十三师广播电视台',
    138 => '格莱美音乐台',
    140 => '安全百科网络台',
//    143 => '天波音乐台',
//    180 => '因为用心所以动听',
//    181 => '大嘴探店',
    185 => '天籁之音‑HiFi Radio',
    186 => '天籁之音‑国风',
    187 => '天籁之音‑经典正流行',
    188 => '民谣蓝调',
    189 => '舞迷心窍',
    190 => '心灵音乐馆',
//    16 => '三门峡综合广播',
    17 => '天籁古典',
//    25 => '国乐悠扬',
    117 => '警广之声',
//    119 => '有声文摘',
    120 => '星河音乐台',
    33 => '许昌交通广播',
    34 => '许昌新闻广播',
//    36 => '许昌汽车音乐',
    37 => '驻马店经济广播',
    38 => '驻马店综合广播',
    39 => '商丘新闻广播',
    40 => '商丘交通广播',
//    12 => '洛阳新闻广播',
//    13 => '洛阳交通广播',
//    14 => '洛阳城市广播',
    51 => '安阳汽车音乐',
    42 => '安阳交通广播',
    43 => '郑州新闻广播',
    44 => '郑州怀旧经典',
    45 => '郑州经济广播',
    46 => '郑州汽车912',
    47 => '郑州音乐广播',
//    48 => '郑州城市广播',
    49 => '郑州私家车',
    52 => '安阳topradio',
    58 => '新乡新闻广播',
    59 => '新乡私家车',
//    60 => '新乡都市之声',
    61 => '新乡旅游广播',
    62 => '开封综合广播',
    63 => '开封交通广播',
    64 => '开封经济广播',
    65 => '焦作新闻广播',
    66 => '焦作交通旅游广播',
//    67 => '鹤壁综合广播',
    68 => '鹤壁经济广播',
    69 => '鹤壁快乐935',
    71 => '濮阳经典调频',
    72 => '濮阳快乐调频',
    73 => '周口交通广播',
//    74 => '周口音乐广播',
//    75 => '新乡音乐',
    76 => '新乡交通',
    77 => '信阳综合广播',
    78 => '信阳交通广播',
//    79 => '信阳音乐广播',
    80 => '济源新闻广播',
//    81 => '济源交通广播',
    82 => '漯河综合广播',
    83 => '漯河交通广播',
//    84 => '漯河私家车广播',
    85 => '项城936',
    86 => '巩义新闻广播',
    87 => '长恒FM95.7',
//    88 => '平舆981',
//    89 => '宝丰交通音乐',
//    90 => '西华918',
//    91 => '郏县 活力884',
//    93 => '淇县朝哥之声',
    92 => '登封音乐',
//    95 => '新乡动听925',
//    96 => '濮阳炫动107',
//    97 => '许昌私家车',
//    98 => '平顶山城市之声',
//    99 => '平顶山汽车音乐',
//    100 => '平顶山活力947',
//    101 => '漯河城市',
//    113 => '汝州之声',
//    134 => '三门峡交通文艺广播',
    121 => '尉氏交通音乐广播',
//    122 => '永城新闻综合广播',
//    123 => '永城交通广播',
//    165 => '上蔡FM98.4',
];

// ==================== 全局初始化 ====================
date_default_timezone_set(TIMEZONE);
ini_set('log_errors', 1);
ini_set('error_log', PHP_ERROR_LOG);
error_reporting(E_ALL);

function logMsg(string $msg): void {
    $logLine = '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
    echo $logLine;
    @file_put_contents(RUN_LOG, $logLine, FILE_APPEND | LOCK_EX);
}

// ==================== 通用工具函数 ====================
function generateSignature(): array {
    $timestamp = (string)time();
    $sign = hash('sha256', SECRET_KEY . $timestamp);
    return ['timestamp' => $timestamp, 'sign' => $sign];
}

function curlRequest(string $url, array $headers = []): ?string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => REQUEST_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_ENCODING       => '',
        CURLOPT_HTTPHEADER     => array_merge([
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/134.0.0.0 Safari/537.36'
        ], $headers),
    ]);

    $response  = false;
    $lastError = '';
    $httpCode  = 0;
    $retry     = 0;

    while ($retry <= MAX_RETRY && $response === false) {
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $lastError = curl_error($ch);
        if ($response === false || $httpCode !== 200) {
            $retry++;
            usleep(500000);
        } else {
            break;
        }
    }
    curl_close($ch);

    if ($response === false) {
        logMsg("请求失败 [{$url}]: " . ($lastError ?: "HTTP状态码 {$httpCode}"));
        return null;
    }
    return $response;
}

function timestampToXmltv(int $timestamp): string {
    return date('YmdHis', $timestamp) . ' +0800';
}

// ==================== 电视EPG模块 ====================
function fetchTvChannelList(): array {
    $auth = generateSignature();
    $headers = [
        'timestamp: ' . $auth['timestamp'],
        'sign: ' . $auth['sign']
    ];
    $response = curlRequest(LIVE_API_URL, $headers);
    if ($response === null) {
        logMsg("【电视】频道列表获取失败");
        return [];
    }
    $data = json_decode($response, true);
    if (!$data || !is_array($data)) {
        logMsg("【电视】频道列表数据解析失败，响应片段: " . mb_substr($response, 0, 300));
        return [];
    }
    $cids = array_column($data, 'cid');
    $cids = array_filter($cids, function ($cid) {
        return !empty($cid);
    });
    logMsg("【电视】解析到 " . count($cids) . " 个频道ID");
    return array_values($cids);
}

function fetchTvChannelData(string $channelId): ?array {
    $auth = generateSignature();
    $url = VOD_API_BASE . $channelId . '/' . $auth['timestamp'];
    $headers = [
        'timestamp: ' . $auth['timestamp'],
        'sign: ' . $auth['sign']
    ];
    $response = curlRequest($url, $headers);
    if ($response === null) {
        return null;
    }
    $data = json_decode($response, true);
    if (!$data || !isset($data['name'], $data['programs']) || !is_array($data['programs'])) {
        logMsg("【电视】频道 {$channelId} 数据格式异常");
        return null;
    }
    $programs = [];
    foreach ($data['programs'] as $p) {
        if (!isset($p['beginTime'], $p['endTime'], $p['title'])) continue;
        $programs[] = [
            'beginTime' => (int)$p['beginTime'],
            'endTime'   => (int)$p['endTime'],
            'title'     => trim($p['title'])
        ];
    }
    usort($programs, function ($a, $b) {
        return $a['beginTime'] - $b['beginTime'];
    });
    $channelName = $data['name'];
    if (isset(CHANNEL_ALIASES[$channelName])) {
        $channelName = CHANNEL_ALIASES[$channelName];
    }
    return ['name' => $channelName, 'programs' => $programs];
}

function generateTvEpg(array $channelIds): void {
    if (empty($channelIds)) {
        logMsg("【电视】无有效频道ID，跳过生成");
        return;
    }
    $outputDir = dirname(OUTPUT_TV_XML);
    if (!is_dir($outputDir)) {
        mkdir($outputDir, 0755, true);
    }
    $dom = new DOMDocument('1.0', 'utf-8');
    $dom->formatOutput = true;
    $dom->preserveWhiteSpace = false;
    $tv = $dom->createElement('tv');
    $tv->setAttribute('info-name', 'by spark');
    $tv->setAttribute('info-url', 'https://epg.112114.xyz');
    $dom->appendChild($tv);

    $successCount = 0;
    foreach ($channelIds as $cid) {
        $channelData = fetchTvChannelData($cid);
        if (!$channelData) continue;
        $successCount++;

        $channel = $dom->createElement('channel');
        $channel->setAttribute('id', (string)$cid);
        $displayName = $dom->createElement('display-name');
        $displayName->setAttribute('lang', 'zh');
        $displayName->appendChild($dom->createTextNode($channelData['name']));
        $channel->appendChild($displayName);
        $tv->appendChild($channel);

        foreach ($channelData['programs'] as $program) {
            $programme = $dom->createElement('programme');
            $programme->setAttribute('channel', (string)$cid);
            $programme->setAttribute('start', timestampToXmltv($program['beginTime']));
            $programme->setAttribute('stop', timestampToXmltv($program['endTime']));
            $title = $dom->createElement('title');
            $title->setAttribute('lang', 'zh');
            $title->appendChild($dom->createTextNode($program['title']));
            $programme->appendChild($title);
            $tv->appendChild($programme);
        }
    }
    $dom->save(OUTPUT_TV_XML);
    logMsg("【电视】EPG生成完成：成功 {$successCount}/" . count($channelIds) . " 个频道");
}

// ==================== 电视直播M3U生成模块 ====================
function fetchTvLiveStream(int $channelId): ?string {
    $auth = generateSignature();
    $headers = [
        'timestamp: ' . $auth['timestamp'],
        'sign: ' . $auth['sign'],
        'Referer: https://static.hntv.tv/',
    ];
    $url = CHANNEL_API_URL . $channelId;
    $response = curlRequest($url, $headers);
    if ($response === null) return null;

    $data = json_decode($response, true);
    if (
        !$data ||
        !is_array($data) ||
        !isset($data[0]['video_streams'][0]) ||
        empty($data[0]['video_streams'][0])
    ) {
        return null;
    }

    $m3u8 = $data[0]['video_streams'][0];
    return str_replace('http:', 'https:', $m3u8);
}

function generateTvM3u(array $tvLiveMap): void {
    $m3uLines = ['#EXTM3U'];
    $successCount = 0;
    $total = count($tvLiveMap);

    logMsg("【电视】开始生成直播M3U，共 {$total} 个频道");

    foreach ($tvLiveMap as $key => $item) {
        [$channelId, $channelName] = $item;
        $streamUrl = fetchTvLiveStream($channelId);

        if ($streamUrl === null) {
            logMsg("【电视】{$channelName} (ID:{$channelId}) 无有效直播流，跳过");
            continue;
        }

        $m3uLines[] = "#EXTINF:-1 tvg-id=\"{$channelId}\" group-title=\"河南电视\",{$channelName}";
        $m3uLines[] = $streamUrl;
        $successCount++;
    }

    $m3uDir = dirname(OUTPUT_TV_M3U);
    if (!is_dir($m3uDir)) mkdir($m3uDir, 0755, true);
    file_put_contents(OUTPUT_TV_M3U, implode("\n", $m3uLines));

    logMsg("【电视】M3U生成完成：成功 {$successCount}/{$total} 个频道");
}

// ==================== 广播EPG模块 ====================
function fetchRadioDayData(int $cid, int $dayZeroTs): ?array {
    $url = RADIO_BASE_API . "/{$cid}/{$dayZeroTs}";
    $auth = generateSignature();
    $headers = [
        'Accept: application/json, text/plain, */*',
        'Accept-Encoding: gzip, deflate, br, zstd',
        'Origin: https://www.hndt.com',
        'Referer: https://www.hndt.com/',
        "timestamp: {$auth['timestamp']}",
        "sign: {$auth['sign']}",
    ];
    $respRaw = curlRequest($url, $headers);
    if ($respRaw === null) return null;
    $jsonData = json_decode($respRaw, true);
    if (json_last_error() !== JSON_ERROR_NONE) return null;
    if (isset($jsonData['code']) && $jsonData['code'] !== 0) return null;
    return $jsonData;
}

function generateRadioEpgAndM3u(array $radioList): void {
    try {
        $channelInfo   = [];
        $allProgrammes = [];
        $m3uLines      = ['#EXTM3U'];
        $gotLiveCids   = [];
        $totalRadios = count($radioList);
        logMsg("【广播】共配置 {$totalRadios} 个电台，开始采集...");

        for ($offset = RADIO_DAY_OFFSET_START; $offset <= RADIO_DAY_OFFSET_END; $offset++) {
            $dayStr = date('Y-m-d', strtotime("{$offset} day"));
            $dayZeroTs = strtotime($dayStr . ' 00:00:00');
            logMsg("【广播】抓取日期：{$dayStr}");

            foreach ($radioList as $cid => $channelName) {
                $data = fetchRadioDayData($cid, $dayZeroTs);

                // 提取直播流（每个电台只取一次）
                if (!isset($gotLiveCids[$cid])) {
                    $hasStream = false;
                    if ($data && !empty($data['streams']) && is_array($data['streams'])) {
                        $liveUrl = trim($data['streams'][0]);
                        if (!empty($liveUrl)) {
                            $m3uLines[] = "#EXTINF:-1 tvg-id=\"{$cid}\" group-title=\"河南广播\",{$channelName}";
                            $m3uLines[] = $liveUrl;
                            $hasStream = true;
                        }
                    }
                    $gotLiveCids[$cid] = true;
                    if (!$hasStream) {
                        logMsg("【广播】{$channelName} (ID:{$cid}) 无直播流");
                    }
                }

                // 处理EPG节目单
                if (!$data || empty($data['programs'])) {
                    continue;
                }
                if (!isset($channelInfo[$cid])) {
                    $channelInfo[$cid] = htmlspecialchars($channelName, ENT_XML1);
                }
                foreach ($data['programs'] as $item) {
                    if (!isset($item['beginTime'], $item['endTime'])) continue;
                    $start = timestampToXmltv((int)$item['beginTime']);
                    $stop  = timestampToXmltv((int)$item['endTime']);
                    $title = htmlspecialchars($item['title'] ?? '未知节目', ENT_XML1);
                    $allProgrammes[] = [
                        'ch'    => $cid,
                        'start' => $start,
                        'stop'  => $stop,
                        'title' => $title
                    ];
                }
            }
        }

        // 写入M3U
        $m3uDir = dirname(OUTPUT_RADIO_M3U);
        if (!is_dir($m3uDir)) mkdir($m3uDir, 0755, true);
        file_put_contents(OUTPUT_RADIO_M3U, implode("\n", $m3uLines));
        $m3uCount = count($gotLiveCids);
        logMsg("【广播】M3U输出完成，共 {$m3uCount} 个电台直播源");

        // 构建XMLTV
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<tv info-name="河南广播EPG" info-url="https://www.hndt.com">' . "\n";
        foreach ($channelInfo as $cidKey => $cname) {
            $xml .= "  <channel id=\"{$cidKey}\">\n";
            $xml .= "    <display-name lang=\"zh\">{$cname}</display-name>\n";
            $xml .= "  </channel>\n\n";
        }
        foreach ($allProgrammes as $p) {
            $xml .= "  <programme channel=\"{$p['ch']}\" start=\"{$p['start']}\" stop=\"{$p['stop']}\">\n";
            $xml .= "    <title lang=\"zh\">{$p['title']}</title>\n";
            $xml .= "  </programme>\n";
        }
        $xml .= '</tv>';
        file_put_contents(OUTPUT_RADIO_XML, $xml);
        $epgCount = count($channelInfo);
        logMsg("【广播】EPG生成完成：{$epgCount} 个电台有节目单，共 " . count($allProgrammes) . " 条节目");
    } catch (Exception $e) {
        logMsg("【广播】致命异常：" . $e->getMessage());
    }
}

// ==================== Web直播流跳转模块 ====================
function handleWebLiveRequest(array $tvLiveMap): void {
    header('Access-Control-Allow-Origin: *');
    $id = $_GET['id'] ?? null;

    // 无id参数：输出频道列表页
    if ($id === null) {
        echo '<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>河南广电直播频道</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; max-width: 800px; margin: 30px auto; padding: 0 20px; }
        h2 { color: #333; border-bottom: 2px solid #e5e5e5; padding-bottom: 8px; }
        .channel-list { display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 10px; margin-top: 20px; }
        .channel-item { padding: 12px; background: #f5f7fa; border-radius: 6px; text-align: center; }
        .channel-item a { color: #1a73e8; text-decoration: none; font-size: 14px; }
        .channel-item a:hover { text-decoration: underline; }
    </style>
</head>
<body>
    <h2>河南广电直播频道列表</h2>
    <div class="channel-list">';
        foreach ($tvLiveMap as $key => $item) {
            $name = htmlspecialchars($item[1]);
            echo "<div class=\"channel-item\"><a href=\"?id={$key}\" target=\"_blank\">{$name}</a></div>";
        }
        echo '
    </div>
</body>
</html>';
        exit;
    }

    // 校验频道标识
    if (!isset($tvLiveMap[$id])) {
        http_response_code(404);
        echo 'Channel not found';
        exit;
    }

    $channelId = $tvLiveMap[$id][0];
    $auth = generateSignature();
    $headers = [
        'timestamp: ' . $auth['timestamp'],
        'sign: ' . $auth['sign'],
        'Referer: https://static.hntv.tv/',
    ];

    $url = CHANNEL_API_URL . $channelId;
    $response = curlRequest($url, $headers);

    if ($response === null) {
        http_response_code(500);
        echo 'Failed to fetch stream';
        exit;
    }

    $data = json_decode($response, true);
    if (
        !$data ||
        !is_array($data) ||
        !isset($data[0]['video_streams'][0]) ||
        empty($data[0]['video_streams'][0])
    ) {
        http_response_code(500);
        echo 'Invalid stream data';
        exit;
    }

    $m3u8 = $data[0]['video_streams'][0];
    $m3u8 = str_replace('http:', 'https:', $m3u8);
    header("Location: {$m3u8}", true, 302);
    exit;
}

// ==================== 主入口：自动识别运行模式 ====================
if (php_sapi_name() === 'cli') {
    // CLI 模式：执行 EPG 采集 + M3U 生成
    logMsg("===== 河南广电EPG采集任务开始 =====");

    logMsg("--- 电视EPG采集开始 ---");
    $tvChannelIds = fetchTvChannelList();
    if (!empty($tvChannelIds)) {
        generateTvEpg($tvChannelIds);
    } else {
        logMsg("【电视】未获取到频道列表，请检查接口地址和密钥");
    }

    logMsg("--- 电视直播M3U生成开始 ---");
    generateTvM3u($TV_LIVE_MAP);

    logMsg("--- 广播EPG采集开始 ---");
    generateRadioEpgAndM3u($RADIO_LIST);

    logMsg("===== 全部任务结束 =====" . PHP_EOL);
} else {
    // Web 模式：处理直播流跳转请求
    handleWebLiveRequest($TV_LIVE_MAP);
}
