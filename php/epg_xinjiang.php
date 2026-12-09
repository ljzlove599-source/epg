<?php
/**
 * 新疆电视台 xjtvs EPG采集器 增强通用版
 * 兼容：宝塔 / 群晖DSM(Docker) / Windows / Linux
 * 支持：历史回溯天数 + 未来前瞻天数，自定义输出路径，自动创建目录
 */
error_reporting(E_ALL ^ E_WARNING ^ E_NOTICE);
date_default_timezone_set('Asia/Shanghai');

// ======================== 【配置区域 按需修改】========================
$config = [
    // 频道映射 [tvChannelId => 频道名称]
    'channels' => [
        1  => '新疆卫视',
        3  => '新疆维语新闻',
        4  => '新疆哈语新闻',
        16  => '新疆汉语综艺',
        17  => '新疆维语影视',
        21  => '新疆体育健康',
        23  => '新疆少儿',
    ],
    'days_backward'  => 3,      // 向前采集历史节目天数(过去N天，0=不采集历史)
    'days_forward'   => 2,      // 向后采集未来节目天数
    'request_delay'  => 150000, // 请求间隔(微秒，150000=0.15秒，防止封IP)
    'retry_times'    => 2,      // 请求失败最大重试次数
    // 输出文件路径【支持绝对路径/相对子目录，不存在目录自动生成】
    // 示例1 相对子目录：'./xml/epg.xml'
    // 示例2 群晖绝对路径：'/volume1/share/iptv/epg/xjtvs.xml'
    // 示例3 Windows绝对路径：'D:/iptv/epg/xjtvs.xml'
    'output_file'    => __DIR__ . '/epg_sources/epg_xinjiang.xml',
    'lock_file'      => __DIR__ . '/epg_xinjiang.lock', // 进程锁文件路径
    'cookie_file'    => __DIR__ . '/epg_xinjiang_cookie.tmp'    // 持久Cookie
];
// ======================================================================

// ============ 进程锁：防止定时任务并发执行 ============
$lockHandle = fopen($config['lock_file'], 'w+');
if (!$lockHandle || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    exit("【提示】采集进程正在运行，禁止重复启动！\n");
}
register_shutdown_function(function () use ($lockHandle, $config) {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
    @unlink($config['lock_file']);
});

$requestHeaders = [
    "Origin: https://www.xjtvs.com.cn",
    "Referer: https://www.xjtvs.com.cn/",
    "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/134.0.0.0 Safari/537.36",
    "Accept: */*"
];

/**
 * HTTP请求封装，自动url编码参数、失败重试、持久Cookie
 */
function httpGet(string $baseApi, array $query, array $headers, int $retryMax, string $cookieFile): ?array
{
    $queryStr = http_build_query($query);
    $fullUrl = $baseApi . '?' . $queryStr;

    for ($i = 0; $i <= $retryMax; $i++) {
        $ch = curl_init($fullUrl);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_TIMEOUT        => 25,
            CURLOPT_COOKIEFILE     => $cookieFile,
            CURLOPT_COOKIEJAR      => $cookieFile,
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode === 200 && !empty($response)) {
            $jsonData = json_decode($response, true);
            if ($jsonData && isset($jsonData['success']) && $jsonData['success'] === true) {
                return $jsonData;
            }
        }
        if ($i < $retryMax) {
            echo "[重试 {$i}/{$retryMax}] HTTP {$httpCode} \n";
            usleep(300000);
        } else {
            echo "[警告] 请求最终失败: {$fullUrl} \n";
        }
    }
    return null;
}

/**
 * XML内容安全转义，防止特殊字符破坏XML文件
 */
function xmlSafe(string $str): string
{
    return htmlspecialchars($str, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/**
 * 自动创建输出目录
 */
function prepareOutputPath(string $filePath): void
{
    $dir = dirname($filePath);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
        echo "【目录自动创建】{$dir}\n";
    }
}

// ===================== 程序主逻辑开始 =====================
prepareOutputPath($config['output_file']);

$xmlBuffer = [];
$xmlBuffer[] = '<?xml version="1.0" encoding="UTF-8"?>';
$xmlBuffer[] = '<!DOCTYPE tv SYSTEM "xmltv.dtd">';
$xmlBuffer[] = '<tv source-info-url="https://www.xjtvs.com.cn" source-info-name="新疆电视台" generator-info-name="xjtvs-epg-crawler">';

// 写入频道定义块
foreach ($config['channels'] as $channelId => $channelName) {
    $safeDispName = xmlSafe($channelName);
    $xmlBuffer[] = <<<CHANNEL
<channel id="{$channelId}">
    <display-name>{$safeDispName}</display-name>
</channel>
CHANNEL;
}

echo "==================== 开始采集EPG ====================\n";
echo "历史回溯天数：{$config['days_backward']} 天\n";
echo "未来前瞻天数：{$config['days_forward']} 天\n";
echo "输出文件路径：{$config['output_file']}\n\n";

$today = new DateTime('now', new DateTimeZone('Asia/Shanghai'));
$startOffset = -1 * $config['days_backward'];
$endOffset = $config['days_forward'];

// 循环遍历每一天
for ($offset = $startOffset; $offset <= $endOffset; $offset++) {
    $currentDay = (clone $today)->modify("{$offset} days");
    $dateApiText = $currentDay->format('Y-n-j') . " 00:00:00";
    $dateShow = $currentDay->format('Y-m-d');
    echo ">> 当前采集日期：{$dateShow}\n";

    foreach ($config['channels'] as $cid => $cname) {
        usleep($config['request_delay']);
        $query = [
            'tvChannelId' => $cid,
            'date'         => $dateApiText,
            'json'         => 'true'
        ];
        $apiResult = httpGet(
            "https://slstapi.xjtvs.com.cn/api/TVLiveV100/TVGuideList",
            $query,
            $requestHeaders,
            $config['retry_times'],
            $config['cookie_file']
        );

        if (empty($apiResult['data']) || !is_array($apiResult['data'])) {
            continue;
        }

        foreach ($apiResult['data'] as $program) {
            $title = xmlSafe($program['Name']);
            $progBaseDate = $program['TVDate'];
            $startHM = $program['StartTime'];
            $endHM = $program['EndTime'];

            $startTimestamp = strtotime("{$progBaseDate} {$startHM}");
            $endTimestamp = strtotime("{$progBaseDate} {$endHM}");

            // 跨零点节目自动修正结束日期 +1天
            if ($endTimestamp < $startTimestamp) {
                $endTimestamp += 86400;
            }
            $startXmlTime = date('YmdHis', $startTimestamp) . " +0800";
            $stopXmlTime = date('YmdHis', $endTimestamp) . " +0800";

            $xmlBuffer[] = <<<PROGRAM
<programme start="{$startXmlTime}" stop="{$stopXmlTime}" channel="{$cid}">
    <title>{$title}</title>
</programme>
PROGRAM;
        }
        echo "   └ {$cname} 节目解析完成\n";
    }
}

$xmlBuffer[] = '</tv>';
$finalXmlContent = implode("\n", $xmlBuffer);
file_put_contents($config['output_file'], $finalXmlContent, LOCK_EX);

echo "\n==================== 采集完成 ====================\n";
echo "生成文件：" . $config['output_file'] . "\n";
echo "频道数量：" . count($config['channels']) . "\n";
echo "时间范围：前{$config['days_backward']}天 ~ 后{$config['days_forward']}天\n";
?>
