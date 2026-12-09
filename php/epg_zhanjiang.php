<?php
/**
 * 湛江电视台 EPG 批量采集脚本（多频道+跨天版）
 * 数据源：湛江网络广播电视台 zjwtv.com
 * 输出标准 XMLTV 格式，合并所有频道所有日期到单个文件
 */

// 强制设置北京时间时区
date_default_timezone_set('Asia/Shanghai');

// ===================== 配置区 =====================
$config = [
    // 多频道配置，可按需增删
    'channels' => [
        [
            'tv_id'        => 13,
            'channel_id'   => 'zjtv_xwzh',
            'channel_name' => '湛江新闻综合',
        ],
        // 示例：添加更多频道
        // [
        //     'tv_id'        => 14,
        //     'channel_id'   => 'zjtv_sh',
        //     'channel_name' => '湛江生活频道',
        // ],
    ],

    // 采集天数配置
    'days_past'   => 3,   // 采集过去 N 天（不含今天填0，填1则包含昨天）
    'days_future' => 3,   // 采集未来 N 天（不含今天填0，填3则包含今明后3天）

    // 单页拉取条数，无需修改
    'page_size'   => 999,

    // 输出文件路径（固定为 xml/zhanjiang_epg.xml）
    'output_path' => __DIR__ . '/epg_sources/epg_zhanjiang.xml',
];
// ==================================================

/**
 * 请求指定频道、指定日期的节目列表
 * @param int $tvId 频道ID
 * @param string $date 日期 Y-m-d
 * @param int $pageSize 单页条数
 * @return array|false 节目列表数组，失败返回false
 */
function fetchProgramList(int $tvId, string $date, int $pageSize)
{
    $startTs = strtotime($date . ' 00:00:00');
    $endTs   = strtotime($date . ' 23:59:59');

    $apiUrl = 'https://www.zjwtv.com/tvradio/Tvprogram/tvProgramList?' . http_build_query([
        'index'      => 1,
        'page_size'  => $pageSize,
        'start_time' => $startTs,
        'end_time'   => $endTs,
        'tv_id'      => $tvId,
    ]);

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $apiUrl,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
    ]);

    $response = curl_exec($ch);
    $errno    = curl_errno($ch);
    $error    = curl_error($ch);
    curl_close($ch);

    if ($errno) {
        error_log("[请求失败] 频道{$tvId} 日期{$date}: {$error} ({$errno})");
        return false;
    }

    $data = json_decode($response, true);
    if (json_last_error() !== JSON_ERROR_NONE || !isset($data['code']) || $data['code'] != 200) {
        error_log("[解析失败] 频道{$tvId} 日期{$date}: " . json_last_error_msg());
        return false;
    }

    return $data['data']['list'] ?? [];
}

// 初始化 XMLTV 文档
$xml = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv/>');
$xml->addAttribute('generator-info-name', 'Zhanjiang TV EPG Batch Collector');
$xml->addAttribute('generator-info-url', 'https://www.zjwtv.com/');

// 先添加所有频道节点（XMLTV规范：频道信息在前，节目在后）
foreach ($config['channels'] as $channel) {
    $channelNode = $xml->addChild('channel');
    $channelNode->addAttribute('id', $channel['channel_id']);
    $displayName = $channelNode->addChild(
        'display-name',
        htmlspecialchars($channel['channel_name'], ENT_XML1, 'UTF-8')
    );
    $displayName->addAttribute('lang', 'zh');
}

// 统计变量
$totalProgram = 0;
$successDays  = 0;
$failItems    = [];

// 日期循环：从过去 days_past 天 到 未来 days_future 天
$totalDays = $config['days_past'] + $config['days_future'] + 1;
for ($i = -$config['days_past']; $i <= $config['days_future']; $i++) {
    $currentDate = date('Y-m-d', strtotime("{$i} day"));
    $dayEndTs    = strtotime($currentDate . ' 23:59:59');

    foreach ($config['channels'] as $channel) {
        $programList = fetchProgramList($channel['tv_id'], $currentDate, $config['page_size']);

        if ($programList === false) {
            $failItems[] = "频道[{$channel['channel_name']}] 日期[{$currentDate}]";
            continue;
        }
        if (empty($programList)) {
            continue;
        }

        // 按开始时间升序排序
        usort($programList, function ($a, $b) {
            return intval($a['start_time']) - intval($b['start_time']);
        });

        // 生成节目节点
        $count = count($programList);
        foreach ($programList as $idx => $prog) {
            $startTs = intval($prog['start_time']);
            // 结束时间取下一节开始，最后一节取当日结束
            $stopTs = ($idx < $count - 1)
                ? intval($programList[$idx + 1]['start_time'])
                : $dayEndTs;

            $startStr = date('YmdHis', $startTs) . ' +0800';
            $stopStr  = date('YmdHis', $stopTs)  . ' +0800';

            $programme = $xml->addChild('programme');
            $programme->addAttribute('start',   $startStr);
            $programme->addAttribute('stop',    $stopStr);
            $programme->addAttribute('channel', $channel['channel_id']);

            $title = $programme->addChild(
                'title',
                htmlspecialchars($prog['tv_program_name'], ENT_XML1, 'UTF-8')
            );
            $title->addAttribute('lang', 'zh');

            $totalProgram++;
        }

        $successDays++;
    }
}

// 自动创建输出目录
$outputDir = dirname($config['output_path']);
if (!is_dir($outputDir)) {
    mkdir($outputDir, 0755, true);
}

// 保存 XML 文件
$saveResult = $xml->asXML($config['output_path']);
if (!$saveResult) {
    exit("文件写入失败，请检查目录权限：{$config['output_path']}\n");
}

// 输出采集结果
echo "===== 湛江EPG批量采集完成 =====\n";
echo "频道数量：" . count($config['channels']) . " 个\n";
echo "采集天数：{$totalDays} 天\n";
echo "成功条目：{$successDays} 条（频道×日期）\n";
echo "节目总数：{$totalProgram} 条\n";
echo "输出文件：{$config['output_path']}\n";

if (!empty($failItems)) {
    echo "\n失败列表：\n";
    foreach ($failItems as $item) {
        echo "  - {$item}\n";
    }
}
