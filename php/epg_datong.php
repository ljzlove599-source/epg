<?php
date_default_timezone_set('Asia/Shanghai');

// ====================== 【配置区】 ======================
$xmlTvDir    = __DIR__ . '/epg_sources/';  // 电视XML保存目录
$xmlRadioDir = __DIR__ . '/xml/';          // 广播XML保存目录
$m3uBaseDir  = __DIR__ . '/m3u/';          // M3U保存目录

// 【可选】网站对外访问根地址，末尾带 /
// 本地/离线使用时可以留空，M3U 将不输出 x-tvg-url
// $httpBaseUrl = 'https://xxx.xxx.com/epg/';
$httpBaseUrl = '';
// ==========================================================

$xmlFileTV    = $xmlTvDir . 'epg_datong_tv.xml';
$xmlFileRadio = $xmlRadioDir . 'epg_datong_radio.xml';

$m3uFileTV    = $m3uBaseDir . 'datong_tv.m3u';
$m3uFileRadio = $m3uBaseDir . 'datong_radio.m3u';

$daysBack      = 1;       // 回溯天数：1=昨天
$daysFuture    = 1;       // 未来天数：1=明天
$sleepMs       = 300000;  // 请求间隔 微秒 300000=0.3秒

// ========== 内置别名映射 ==========
$aliasMap = [
    '新闻综合频道' => '大同新闻综合',
    '大同生活频道' => '大同生活',
    '公共频道' => '大同公共',
    '新闻综合广播' => '大同新闻综合广播',
    '经济文艺广播' => '大同经济文艺广播',
    '交通广播' => '大同交通广播',
];
// =======================================================

// 自动创建所有输出目录
foreach([$xmlTvDir, $xmlRadioDir, $m3uBaseDir] as $dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
        echo "📂 自动创建输出目录：{$dir}\n";
    }
    if (!is_writable($dir)) {
        die("❌ 目录无写入权限：{$dir}\n");
    }
}

/**
 * 通用HTTP GET请求
 */
function httpGet(string $url, array $query = []): array
{
    if (!empty($query)) {
        $url .= (strpos($url, '?') ? '&' : '?') . http_build_query($query);
    }
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
        CURLOPT_REFERER => 'https://mapi.dtradio.com.cn/',
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
    ]);
    $resp = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if (!empty($curlErr)) {
        echo "❌ CURL错误：{$curlErr}\n";
        return [];
    }
    if ($httpCode !== 200) {
        echo "❌ HTTP状态码 {$httpCode}\n";
        return [];
    }
    $jsonData = json_decode($resp, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($jsonData)) {
        echo "❌ JSON解析失败：" . json_last_error_msg() . "\n";
        return [];
    }
    return $jsonData;
}

/**
 * 读取频道列表，自动区分电视/广播
 */
function fetchAllChannels(array $aliasMap): array
{
    $channelApi = 'https://mapi.dtradio.com.cn/api/v1/channel.php';
    echo "【正在获取电视频道列表】\n";
    $tvRaw = httpGet($channelApi, ['is_audio' => 0, 'category_id' => 1]);
    echo "【正在获取广播频道列表】\n";
    $radioRaw = httpGet($channelApi, ['is_audio' => 1]);

    $tvChannels = [];
    foreach ($tvRaw as $item) {
        $origName = trim($item['name']);
        $showName = isset($aliasMap[$origName]) ? $aliasMap[$origName] : $origName;
        $tvChannels[] = [
            'id'      => $item['id'],
            'name'    => $origName,
            'show_name' => $showName,
            'logo'    => $item['logo'] ?? [],
            'm3u8'    => $item['m3u8'] ?? '',
            '_type'   => 'tv'
        ];
    }

    $radioChannels = [];
    foreach ($radioRaw as $item) {
        $origName = trim($item['name']);
        $showName = isset($aliasMap[$origName]) ? $aliasMap[$origName] : $origName;
        $radioChannels[] = [
            'id'      => $item['id'],
            'name'    => $origName,
            'show_name' => $showName,
            'logo'    => $item['logo'] ?? [],
            'm3u8'    => $item['m3u8'] ?? '',
            '_type'   => 'radio'
        ];
    }

    echo "✅ 电视频道：" . count($tvChannels) . " 个，广播频道：" . count($radioChannels) . " 个\n\n";
    return [$tvChannels, $radioChannels];
}

/**
 * 抓取节目单，支持回溯+未来多天
 */
function fetchProgramForChannels(array $channelList, int $daysBack, int $daysFuture, int $sleepMs): array
{
    $programApi = 'https://mapi.dtradio.com.cn/api/v1/program.php';
    $chanPrograms = [];

    foreach ($channelList as $ch) {
        $cid = $ch['id'];
        $cShowName = $ch['show_name'];
        $chanPrograms[$cid] = [];
        echo "===== 抓取频道 {$cid} | {$cShowName} =====\n";

        for ($zone = -$daysBack; $zone <= $daysFuture; $zone++) {
            echo "zone={$zone} ";
            $progList = httpGet($programApi, [
                'channel_id' => $cid,
                'zone' => $zone
            ]);

            if (empty($progList) || isset($progList['ErrorCode'])) {
                echo "无节目\n";
                usleep($sleepMs);
                continue;
            }

            echo "节目：" . count($progList) . "条\n";
            foreach ($progList as $p) {
                // 兼容接口字段：优先使用 start_time 时间戳，其次 stime+时分
                if (!empty($p['start_time'])) {
                    $ts = (int)$p['start_time'];
                } elseif (!empty($p['stime'])) {
                    $baseTs = strtotime(date('Y-m-d') . ' 00:00:00') + $zone * 86400;
                    list($h, $m) = explode(':', $p['stime']);
                    $ts = $baseTs + intval($h) * 3600 + intval($m) * 60;
                } else {
                    continue;
                }

                $title = $p['program'] ?? $p['theme'] ?? '';
                if (empty($title)) continue;

                $chanPrograms[$cid][] = [
                    'startTs' => $ts,
                    'title'   => trim($title)
                ];
            }
            usleep($sleepMs);
        }

        usort($chanPrograms[$cid], function ($a, $b) {
            return $a['startTs'] - $b['startTs'];
        });
    }
    return $chanPrograms;
}

/**
 * 生成标准XMLTV文件
 */
function buildXmlEpg(array $channelList, array $chanPrograms, string $outXmlPath): void
{
    $dom = new DOMDocument('1.0', 'UTF-8');
    $dom->formatOutput = true;
    $root = $dom->createElement('tv');
    $root->setAttribute('generator-info-name', 'DTRadio EPG Grabber(Fusion)');
    $dom->appendChild($root);

    $channelMap = [];
    foreach ($channelList as $ch) {
        $cid = $ch['id'];
        $cidStr = "channel-{$cid}";
        $channelMap[$cid] = $cidStr;

        $chanNode = $dom->createElement('channel');
        $chanNode->setAttribute('id', $cidStr);
        $dispNode = $dom->createElement('display-name', htmlspecialchars($ch['show_name'], ENT_QUOTES | ENT_XML1, 'UTF-8'));
        $chanNode->appendChild($dispNode);

        if (!empty($ch['logo']['rectangle'])) {
            $logoInfo = $ch['logo']['rectangle'];
            $logoUrl = $logoInfo['host'] . $logoInfo['dir'] . $logoInfo['filepath'] . '58x58/' . $logoInfo['filename'];
            $iconNode = $dom->createElement('icon');
            $iconNode->setAttribute('src', htmlspecialchars($logoUrl, ENT_QUOTES | ENT_XML1, 'UTF-8'));
            $chanNode->appendChild($iconNode);
        }
        $root->appendChild($chanNode);
    }

    $totalCnt = 0;
    foreach ($channelList as $ch) {
        $cid = $ch['id'];
        $list = $chanPrograms[$cid] ?? [];
        $cnt = count($list);
        if ($cnt === 0) continue;

        $cidStr = $channelMap[$cid];
        for ($i = 0; $i < $cnt; $i++) {
            $p = $list[$i];
            $startTs = $p['startTs'];

            if ($i < $cnt - 1) {
                $endTs = $list[$i+1]['startTs'];
            } else {
                $dt = new DateTime("@{$startTs}");
                $dt->setTimezone(new DateTimeZone('Asia/Shanghai'));
                $dt->setTime(23,59,59);
                $endTs = $dt->getTimestamp();
            }

            $startStr = date('YmdHis', $startTs) . ' +0800';
            $endStr   = date('YmdHis', $endTs) . ' +0800';

            $progNode = $dom->createElement('programme');
            $progNode->setAttribute('start', $startStr);
            $progNode->setAttribute('stop', $endStr);
            $progNode->setAttribute('channel', $cidStr);

            $titleNode = $dom->createElement('title', htmlspecialchars($p['title'], ENT_QUOTES | ENT_XML1, 'UTF-8'));
            $progNode->appendChild($titleNode);
            $root->appendChild($progNode);
            $totalCnt++;
        }
    }

    if ($dom->save($outXmlPath)) {
        echo "\n✅ 【" . basename($outXmlPath) . "】生成节目：{$totalCnt} 条\n";
        echo "✅ 文件输出：{$outXmlPath}\n\n";
    } else {
        echo "\n❌ 【" . basename($outXmlPath) . "】写入失败！\n\n";
    }
}

/**
 * 从频道数据直接提取直播源地址（无需额外请求）
 */
function buildLiveMap(array $allChannels): array
{
    $liveMap = [];
    foreach ($allChannels as $ch) {
        $liveMap[$ch['id']] = $ch['m3u8'] ?? '';
        if (empty($ch['m3u8'])) {
            echo "⚠️ {$ch['show_name']} 无直播源\n";
        }
    }
    return $liveMap;
}

/**
 * 分别生成电视、广播M3U，绑定对应EPG
 */
function buildSeparateM3U(
    array $tvChannels,
    array $radioChannels,
    array $liveMap,
    string $httpBaseUrl,
    string $xmlTvFileName,
    string $xmlRadioFileName,
    string $m3uTvPath,
    string $m3uRadioPath
): void
{
    // 电视M3U
    $tvM3u = '#EXTM3U';
    if (!empty($httpBaseUrl)) {
        $tvM3u .= ' x-tvg-url="' . $httpBaseUrl . 'epg_sources/' . $xmlTvFileName . '"';
    }
    $tvM3u .= PHP_EOL . PHP_EOL;

    foreach ($tvChannels as $ch) {
        $cid = $ch['id'];
        $cidStr = "channel-{$cid}";
        $showName = $ch['show_name'];
        $liveUrl = $liveMap[$cid] ?? '';
        if (empty($liveUrl)) continue;

        $logoUrl = '';
        if (!empty($ch['logo']['rectangle'])) {
            $logoInfo = $ch['logo']['rectangle'];
            $logoUrl = $logoInfo['host'] . $logoInfo['dir'] . $logoInfo['filepath'] . '58x58/' . $logoInfo['filename'];
        }

        $extinf = '#EXTINF:-1 tvg-id="' . $cidStr . '" tvg-name="' . htmlspecialchars($showName, ENT_NOQUOTES) . '" group-title="大同电视"';
        if (!empty($logoUrl)) {
            $extinf .= ' tvg-logo="' . htmlspecialchars($logoUrl, ENT_NOQUOTES) . '"';
        }
        $extinf .= ',' . $showName . PHP_EOL;
        $tvM3u .= $extinf . $liveUrl . PHP_EOL . PHP_EOL;
    }

    if (file_put_contents($m3uTvPath, $tvM3u)) {
        echo "✅ 电视M3U生成完成：{$m3uTvPath}\n";
    } else {
        echo "❌ 电视M3U写入失败！\n";
    }

    // 广播M3U
    $radioM3u = '#EXTM3U';
    if (!empty($httpBaseUrl)) {
        $radioM3u .= ' x-tvg-url="' . $httpBaseUrl . 'xml/' . $xmlRadioFileName . '"';
    }
    $radioM3u .= PHP_EOL . PHP_EOL;

    foreach ($radioChannels as $ch) {
        $cid = $ch['id'];
        $cidStr = "channel-{$cid}";
        $showName = $ch['show_name'];
        $liveUrl = $liveMap[$cid] ?? '';
        if (empty($liveUrl)) continue;

        $logoUrl = '';
        if (!empty($ch['logo']['rectangle'])) {
            $logoInfo = $ch['logo']['rectangle'];
            $logoUrl = $logoInfo['host'] . $logoInfo['dir'] . $logoInfo['filepath'] . '58x58/' . $logoInfo['filename'];
        }

        $extinf = '#EXTINF:-1 tvg-id="' . $cidStr . '" tvg-name="' . htmlspecialchars($showName, ENT_NOQUOTES) . '" group-title="大同广播"';
        if (!empty($logoUrl)) {
            $extinf .= ' tvg-logo="' . htmlspecialchars($logoUrl, ENT_NOQUOTES) . '"';
        }
        $extinf .= ',' . $showName . PHP_EOL;
        $radioM3u .= $extinf . $liveUrl . PHP_EOL . PHP_EOL;
    }

    if (file_put_contents($m3uRadioPath, $radioM3u)) {
        echo "✅ 广播M3U生成完成：{$m3uRadioPath}\n";
    } else {
        echo "❌ 广播M3U写入失败！\n";
    }
}

// ====================== 主流程 ======================
list($tvChannels, $radioChannels) = fetchAllChannels($aliasMap);

// 生成电视EPG
echo "===== 抓取电视节目单 =====" . PHP_EOL;
$tvProgs = fetchProgramForChannels($tvChannels, $daysBack, $daysFuture, $sleepMs);
buildXmlEpg($tvChannels, $tvProgs, $xmlFileTV);

// 生成广播EPG
echo "===== 抓取广播节目单 =====" . PHP_EOL;
$radioProgs = fetchProgramForChannels($radioChannels, $daysBack, $daysFuture, $sleepMs);
buildXmlEpg($radioChannels, $radioProgs, $xmlFileRadio);

// 构建直播源映射并生成M3U
$allChannels = array_merge($tvChannels, $radioChannels);
$liveSourceMap = buildLiveMap($allChannels);

buildSeparateM3U(
    $tvChannels,
    $radioChannels,
    $liveSourceMap,
    $httpBaseUrl,
    basename($xmlFileTV),
    basename($xmlFileRadio),
    $m3uFileTV,
    $m3uFileRadio
);

echo "\n🎉 全部任务完成！\n";
