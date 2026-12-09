<?php
date_default_timezone_set('Asia/Shanghai');

// ========== 配置项 ==========
const BASE_API = 'https://p.cztv.com/api/paas';
const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
const REFERER = 'https://www.cztv.com/';
const FILLER_PATTERN = '/^(?:精彩节目|敬请期待|节目预告|测试信号)$/u';
const FETCH_DAYS = 2;   // 抓取天数，从今天开始向后计算
const REQUEST_TIMEOUT = 20;

/**
 * 统一 JSON 请求封装（带请求头、超时、状态校验）
 */
function getJson($url)
{
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => implode("\r\n", [
                'User-Agent: ' . UA,
                'Referer: ' . REFERER,
                'Accept: application/json, text/plain, */*',
            ]),
            'timeout' => REQUEST_TIMEOUT,
            'ignore_errors' => true,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);

    $response = @file_get_contents($url, false, $context);

    // HTTP 状态码校验
    if (isset($http_response_header[0])) {
        preg_match('/HTTP\/\d\.\d\s+(\d+)/', $http_response_header[0], $matches);
        $statusCode = (int)($matches[1] ?? 0);
        if ($statusCode < 200 || $statusCode >= 300) {
            throw new Exception("HTTP 状态码 {$statusCode}");
        }
    }

    if ($response === false) {
        throw new Exception('网络连接失败');
    }

    $data = json_decode($response, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new Exception('JSON 解析失败：' . json_last_error_msg());
    }

    // 业务状态校验（state===0 为成功）
    if (!isset($data['state']) || $data['state'] !== 0) {
        $msg = $data['alertMessage'] ?? $data['message'] ?? '接口业务错误';
        throw new Exception($msg);
    }

    return $data;
}

/**
 * 频道名称补全省名
 */
function fullName($raw)
{
    $n = trim((string)$raw);
    if (!$n) return '';
    if (preg_match('/^(?:浙江|之江)/u', $n)) {
        return $n;
    }
    return '浙江' . $n;
}

/**
 * 占位节目判定
 */
function isFiller($title)
{
    return preg_match(FILLER_PATTERN, trim((string)$title)) === 1;
}

/**
 * 动态获取官方频道列表
 */
function fetchChannelList()
{
    $data = getJson(BASE_API . '/channel/tv');
    $channels = [];

    foreach ($data['content']['list'] ?? [] as $item) {
        if (empty($item['station_code']) || empty($item['name'])) {
            continue;
        }
        $channels[] = [
            'code' => (string)$item['station_code'],
            'name' => fullName($item['name']),
            'logo' => $item['logo'] ?? '',
        ];
    }

    return $channels;
}

/**
 * 生成抓取日期列表（Ymd 格式）
 */
function buildDateList()
{
    $dates = [];
    for ($i = 0; $i < FETCH_DAYS; $i++) {
        $dates[] = date('Ymd', strtotime("+{$i} day"));
    }
    return $dates;
}

/**
 * 抓取单频道单日节目（含过滤、排序、时长兜底）
 */
function fetchDayPrograms($stationCode, $dateStr)
{
    $data = getJson(BASE_API . "/program/{$stationCode}/{$dateStr}");
    $rawList = $data['content']['list'][0]['list'] ?? [];

    if (!is_array($rawList) || empty($rawList)) {
        return [];
    }

    // 1. 过滤占位 + 有效性校验 + 标题清洗
    $items = [];
    foreach ($rawList as $p) {
        $title = trim((string)($p['program_title'] ?? ''));
        $playTime = (int)($p['play_time'] ?? 0);
        $duration = (int)($p['duration'] ?? 0);

        if (isFiller($title)) continue;
        if ($title === '' || $playTime <= 0) continue;

        $items[] = [
            'start_ms' => $playTime,
            'duration_ms' => $duration,
            'title' => preg_replace('/\s+/u', ' ', $title),
        ];
    }

    if (empty($items)) {
        return [];
    }

    // 2. 按开始时间升序排序，处理上游乱序
    usort($items, function ($a, $b) {
        return $a['start_ms'] - $b['start_ms'];
    });

    // 3. 计算结束时间 + 异常时长兜底
    $programs = [];
    $count = count($items);
    $sixHoursMs = 6 * 3600 * 1000;
    $defaultLastDur = 3600 * 1000;
    $minDur = 60 * 1000;

    for ($i = 0; $i < $count; $i++) {
        $current = $items[$i];
        $startMs = $current['start_ms'];
        $durMs = $current['duration_ms'];

        if ($i < $count - 1) {
            $stopMs = $items[$i + 1]['start_ms'];
        } else {
            $stopMs = $startMs + ($durMs > 0 ? $durMs : $defaultLastDur);
        }

        // 兜底：间隔异常过大时退回自身时长
        if ($durMs > 0 && ($stopMs - $startMs) > max($durMs * 2, $sixHoursMs)) {
            $stopMs = $startMs + $durMs;
        }

        // 兜底：结束时间异常时补最小时长
        if ($stopMs <= $startMs) {
            $stopMs = $startMs + ($durMs > 0 ? $durMs : $minDur);
        }

        $programs[] = [
            'start_ms' => $startMs,
            'stop_ms' => $stopMs,
            'title' => $current['title'],
        ];
    }

    return $programs;
}

/**
 * 主函数：生成多日 XMLTV 并压缩输出
 */
function fetchEPG()
{
    $baseDir = __DIR__;
    $outputDir = $baseDir . '/epg_sources';
    $outputFile = $outputDir . '/epg_zhejiang.xml.gz';

    try {
        echo "=== 浙江广电 EPG 采集工具（多日版） ===\n";
        $dateList = buildDateList();
        echo "抓取范围：{$dateList[0]} ~ {$dateList[count($dateList)-1]}（共 " . count($dateList) . " 天）\n\n";

        // 1. 动态拉取频道列表
        echo "1/3 获取频道列表... ";
        $channels = fetchChannelList();
        if (empty($channels)) {
            throw new Exception('未获取到任何有效频道');
        }
        echo "成功，共 " . count($channels) . " 个频道\n";

        // 2. 构建 XML 头部 + 频道节点
        $xmlContent = '<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE tv SYSTEM "xmltv.dtd">
<tv generator-info-name="CZTV EPG Generator (Multi-Day)">';

        foreach ($channels as $ch) {
            $name = escapeXml($ch['name']);
            $xmlContent .= "
  <channel id=\"{$name}\">
    <display-name lang=\"zh\">{$name}</display-name>";
            if (!empty($ch['logo'])) {
                $xmlContent .= "
    <icon src=\"" . escapeXml($ch['logo']) . "\" />";
            }
            $xmlContent .= "
  </channel>";
        }

        // 3. 逐频道、逐天采集节目
        echo "\n2/3 采集节目数据...\n";
        $validChannelCount = 0;
        $totalProgramCount = 0;

        foreach ($channels as $ch) {
            echo "  - {$ch['name']} ({$ch['code']}): ";
            $allPrograms = [];

            foreach ($dateList as $date) {
                try {
                    $dayPrograms = fetchDayPrograms($ch['code'], $date);
                    if (!empty($dayPrograms)) {
                        $allPrograms = array_merge($allPrograms, $dayPrograms);
                    }
                } catch (Exception $e) {
                    // 单天抓取失败不影响整体
                    continue;
                }
            }

            if (empty($allPrograms)) {
                echo "无真实节目（已过滤占位内容）\n";
                continue;
            }

            // 写入该频道所有天的节目
            foreach ($allPrograms as $p) {
                $start = formatXmltvTime($p['start_ms']);
                $stop = formatXmltvTime($p['stop_ms']);
                $title = escapeXml($p['title']);
                $channelName = escapeXml($ch['name']);

                $xmlContent .= "
  <programme start=\"{$start}\" stop=\"{$stop}\" channel=\"{$channelName}\">
    <title lang=\"zh\">{$title}</title>
  </programme>";
            }

            $validChannelCount++;
            $totalProgramCount += count($allPrograms);
            echo count($allPrograms) . " 条\n";
        }

        $xmlContent .= "\n</tv>";

        // 4. 压缩并保存文件
        echo "\n3/3 生成压缩文件... ";
        if (!is_dir($outputDir)) {
            if (!mkdir($outputDir, 0777, true)) {
                throw new Exception("无法创建输出目录：{$outputDir}");
            }
        }

        $compressed = gzencode($xmlContent, 9);
        if ($compressed === false) {
            throw new Exception('XML 压缩失败');
        }
        if (file_put_contents($outputFile, $compressed) === false) {
            throw new Exception("文件写入失败：{$outputFile}");
        }

        echo "完成\n\n";
        echo "✅ 生成成功：{$outputFile}\n";
        echo "📊 统计：{$validChannelCount}/" . count($channels) . " 个有效频道，共 {$totalProgramCount} 条真实节目\n";
        echo "ℹ️  说明：本接口仅当天返回真实节目，未来日期的占位内容已自动过滤\n";

    } catch (Exception $e) {
        echo "\n❌ 运行失败：{$e->getMessage()}\n";
        exit(1);
    }
}

// 时间格式化（毫秒转 XMLTV 标准格式）
function formatXmltvTime($ms)
{
    $ts = (int)($ms / 1000);
    return date('YmdHis O', $ts);
}

// XML 转义
function escapeXml($unsafe)
{
    return htmlspecialchars((string)$unsafe, ENT_XML1, 'UTF-8');
}

// 执行
fetchEPG();
