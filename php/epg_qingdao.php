<?php
header('Content-Type: text/plain; charset=utf-8');
error_reporting(E_ALL);
ini_set('display_errors', 1);

// ====================== 【配置区 自行修改】 ======================
$days_backward = 3;   // 往前（过去）采集天数，0=不采集历史
$days_forward  = 2;   // 往后（未来）采集天数，0=只采集当天
$timezone_str  = '+0800';
$output_xml_path = './epg_sources/epg_qingdao.xml';

// 电视频道：对齐 JS 实测表，QTV-5 epgChannel=6
$tv_channels = [
    [
        'api_channel' => '1',
        'xmltv_id'    => 'qingdao-1',
        'name'        => '青岛新闻综合'
    ],
    [
        'api_channel' => '2',
        'xmltv_id'    => 'qingdao-2',
        'name'        => '青岛经济生活'
    ],
    [
        'api_channel' => '3',
        'xmltv_id'    => 'qingdao-3',
        'name'        => '青岛影视'
    ],
    [
        'api_channel' => '4',
        'xmltv_id'    => 'qingdao-4',
        'name'        => '青岛银色年华'
    ],
    [
        'api_channel' => '6',
        'xmltv_id'    => 'qingdao-5',
        'name'        => '青岛教育'
    ],
];

// 广播频道（保留原有列表）
$radio_channels = [
    [
        'api_channel' => '9',
        'xmltv_id'    => 'radio_9.qtv.com.cn',
        'name'        => '青岛新闻广播'
    ],
    [
        'api_channel' => '10',
        'xmltv_id'    => 'radio_10.qtv.com.cn',
        'name'        => '青岛经济广播'
    ],
    [
        'api_channel' => '11',
        'xmltv_id'    => 'radio_11.qtv.com.cn',
        'name'        => '青岛文艺广播'
    ],
    [
        'api_channel' => '12',
        'xmltv_id'    => 'radio_12.qtv.com.cn',
        'name'        => '青岛交通广播'
    ],
    [
        'api_channel' => '13',
        'xmltv_id'    => 'radio_13.qtv.com.cn',
        'name'        => '青岛音乐体育广播'
    ],
    [
        'api_channel' => '14',
        'xmltv_id'    => 'radio_14.qtv.com.cn',
        'name'        => '青岛故事广播'
    ],
];
// =================================================================

define('MAX_BYTES', 512 * 1024);
define('PLAYER_PAGE', 'https://www.qtv.com.cn/live/tv/');
define('EPG_API', 'https://video10.qtv.com.cn/api/v1/bls_adapters');
define('CALLBACK', 'success_jsonp_callback');
define('UA', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36');

/**
 * 上海时区当天起止时间戳（毫秒），不受服务器时区影响
 */
function shanghaiDayRange(string $dayYmd): array
{
    if (!preg_match('/^\d{8}$/', $dayYmd)) {
        throw new Exception('日期参数非法，需要 YYYYMMDD');
    }
    $y = (int)substr($dayYmd, 0, 4);
    $m = (int)substr($dayYmd, 4, 2);
    $d = (int)substr($dayYmd, 6, 2);

    $utcZero = gmmktime(0, 0, 0, $m, $d, $y) * 1000;
    $shanghaiOffset = 8 * 60 * 60 * 1000;
    $start = $utcZero - $shanghaiOffset;
    $stop = $start + 24 * 60 * 60 * 1000;
    return [$start, $stop];
}

/**
 * 生成需要采集的 Ymd 日期列表（过去 ~ 未来）
 */
function get_day_list(int $backward, int $forward): array
{
    $list = [];
    $now = new DateTime('now', new DateTimeZone('Asia/Shanghai'));
    for ($i = -$backward; $i <= $forward; $i++) {
        $d = (clone $now)->modify("{$i} days");
        $list[] = $d->format('Ymd');
    }
    return $list;
}

/**
 * 通用 JSONP 解析，兼容裸 JSON
 */
function parseJsonp(string $text): array
{
    $body = trim($text);
    if (preg_match('/^[\w$.]+\s*\(([\s\S]*)\)\s*;?$/', $body, $m)) {
        $body = $m[1];
    }
    $data = json_decode($body, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new Exception('JSONP 解析失败：' . json_last_error_msg());
    }
    return $data;
}

/**
 * 节目清洗：过滤 visible、日期范围、去重、修正结束时间
 */
function parseProgrammes(array $payload, string $dayYmd): array
{
    if (!isset($payload['status']) || (int)$payload['status'] !== 0) {
        throw new Exception('接口返回异常 status: ' . ($payload['status'] ?? 'null'));
    }
    if (!is_array($payload['epg_data'])) {
        throw new Exception('epg_data 不是数组');
    }
    [$rangeStart, $rangeStop] = shanghaiDayRange($dayYmd);
    $items = [];
    $readable = 0;

    foreach ($payload['epg_data'] as $row) {
        $start = (float)($row['start_time'] ?? 0) * 1000;
        $stop = (float)($row['end_time'] ?? 0) * 1000;
        $readable++;
        $title = trim($row['name'] ?? '');
        if (($row['visible'] ?? true) === false || $title === '' || $start <= 0) {
            continue;
        }
        if ($start < $rangeStart || $start >= $rangeStop) {
            continue;
        }
        $items[] = [
            'title' => $title,
            'start' => $start,
            'stop'  => $stop
        ];
    }
    if (!empty($payload['epg_data']) && $readable === 0) {
        throw new Exception('返回有原始数据，但没有可读节目，接口格式可能变更');
    }
    // 排序 + 同开始时间去重
    usort($items, function ($a, $b) {
        return $a['start'] <=> $b['start'];
    });
    $unique = [];
    $lastStart = null;
    foreach ($items as $it) {
        if ($it['start'] !== $lastStart) {
            $unique[] = $it;
            $lastStart = $it['start'];
        }
    }
    // 补齐 stop，不跨下一条
    $fixed = [];
    $cnt = count($unique);
    for ($i = 0; $i < $cnt; $i++) {
        $cur = $unique[$i];
        $nextStart = isset($unique[$i + 1]) ? $unique[$i + 1]['start'] : null;
        $stop = $cur['stop'];
        if ($stop <= $cur['start']) {
            $stop = $nextStart ?? $rangeStop;
        }
        if ($nextStart !== null && $stop > $nextStart) {
            $stop = $nextStart;
        }
        $fixed[] = [
            'title' => $cur['title'],
            'start' => $cur['start'],
            'stop'  => $stop
        ];
    }
    return $fixed;
}

/**
 * CURL 请求
 * 说明：接口无论 days 传多大，返回范围有限，这里固定传 days=8 尽量拉足后端缓存数据
 */
function fetch_epg_raw(string $channelId): array
{
    $url = EPG_API . '?' . http_build_query([
        'channel'  => $channelId,
        'days'     => 8,
        'callback' => CALLBACK
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_USERAGENT      => UA,
        CURLOPT_REFERER        => PLAYER_PAGE,
        CURLOPT_HTTPHEADER     => [
            'Origin: https://www.qtv.com.cn',
            'Accept: */*'
        ],
        CURLOPT_RETURNTRANSFER => true,
    ]);
    $resp = curl_exec($ch);
    $info = curl_getinfo($ch);
    $err = curl_error($ch);
    curl_close($ch);

    if (!empty($err)) {
        throw new Exception("CURL 错误：{$err}");
    }
    if ($info['http_code'] < 200 || $info['http_code'] >= 300) {
        throw new Exception("HTTP 状态码 {$info['http_code']}");
    }
    if ($info['size_download'] > MAX_BYTES) {
        throw new Exception("响应体积超过上限");
    }
    return parseJsonp($resp);
}

/**
 * 毫秒时间戳 → XMLTV 时间格式
 */
function format_xmltv_time(float $ms): string
{
    $sec = (int)($ms / 1000);
    return date('YmdHis', $sec) . ' ' . $GLOBALS['timezone_str'];
}

/**
 * 采集一组频道，返回 channel xml、program xml
 */
function collect_group_epg(array $channel_list, array $day_list): array
{
    $xml_channel = '';
    $xml_program = '';

    foreach ($channel_list as $ch) {
        $xml_channel .= "  <channel id=\"{$ch['xmltv_id']}\">
    <display-name>" . htmlspecialchars($ch['name']) . "</display-name>
  </channel>
";
        echo "\n正在采集 {$ch['name']} (channel:{$ch['api_channel']})\n";
        try {
            $raw = fetch_epg_raw($ch['api_channel']);
            foreach ($day_list as $dayYmd) {
                echo "  -> 日期 {$dayYmd} ";
                $programs = parseProgrammes($raw, $dayYmd);
                echo "有效节目：" . count($programs) . "\n";
                foreach ($programs as $p) {
                    $start = format_xmltv_time($p['start']);
                    $stop = format_xmltv_time($p['stop']);
                    $title = htmlspecialchars($p['title']);
                    $xml_program .= "  <programme start=\"{$start}\" stop=\"{$stop}\" channel=\"{$ch['xmltv_id']}\">
    <title>{$title}</title>
  </programme>
";
                }
            }
        } catch (Exception $e) {
            echo "=====> 采集异常：" . $e->getMessage() . "\n";
        }
        usleep(600000);
    }
    return [$xml_channel, $xml_program];
}

function ensure_dir($file_path)
{
    $dir = dirname($file_path);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
}

// ========== 执行 ==========
$day_list = get_day_list($days_backward, $days_forward);
echo "待采集日期列表：" . implode(', ', $day_list) . "\n\n";

echo "===== 开始采集电视频道 =====\n";
[$tv_channel_xml, $tv_program_xml] = collect_group_epg($tv_channels, $day_list);

echo "\n===== 开始采集广播频道 =====\n";
[$radio_channel_xml, $radio_program_xml] = collect_group_epg($radio_channels, $day_list);

$full_xml = '<?xml version="1.0" encoding="UTF-8"?>
<tv generator-info-name="QTV-Optimized-PHP-Crawler-MultiDay" generator-info-url="">
' . $tv_channel_xml . $radio_channel_xml . $tv_program_xml . $radio_program_xml . '</tv>';

ensure_dir($output_xml_path);
file_put_contents($output_xml_path, $full_xml);

echo "\n===================== 任务完成 =====================\n";
echo "输出文件路径：{$output_xml_path}\n";
?>
