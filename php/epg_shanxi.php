<?php
/**
 * 山西广播电视台 EPG 采集生成 XMLTV
 * 特性：
 * 1. 自动剥离 JSONP 回调 liveList.jsonpCallback()
 * 2. 时间过滤：仅保留【过去7天 ~ 未来7天】节目，精简文件体积
 * 3. 兼容 Windows/宝塔/群晖Docker PHP CLI / Web运行
 * 4. 输出路径顶部集中配置，支持绝对路径 / 相对子目录
 * 5. 异常容错、输出清晰日志
 * 6. 标准 XMLTV 输出，支持TVBox、IPTV客户端
 */
date_default_timezone_set('Asia/Shanghai');

// ===================== 【顶部集中配置区，全部在这里修改】=====================
$channelList = [
    'SXTV1' => '山西卫视',
    'SXTV2' => '黄河电视台',
    'SXTV3' => '山西经济与科技',
    'SXTV4' => '山西影视',
    'SXTV5' => '山西社会与法治',
    'SXTV6' => '山西文体生活',
    'taiyuan' => '太原-1',
    'jinzhong' => '晋中综合',
    'linfen' => '临汾-1'
];

// ✅ 输出文件路径支持三种写法示例，按需取消注释选择一种：
// 写法1：相对当前脚本目录（子文件夹）
// $outputPath = __DIR__ . DIRECTORY_SEPARATOR . 'epg' . DIRECTORY_SEPARATOR . 'sx_xmltv.xml';
// 写法2：纯绝对路径（群晖 / Linux）
// $outputPath = '/volume1/share/epg/sx_xmltv.xml';
// 写法3：Windows绝对路径
// $outputPath = 'E:\EServer-data\www\epg\xmltv\sx_xmltv.xml';
// 默认：脚本同目录 sx_xmltv.xml
$outputPath = __DIR__ . DIRECTORY_SEPARATOR . 'epg_sources' . DIRECTORY_SEPARATOR . 'epg_shanxi.xml';

$baseApi    = 'https://apphhplushttps.sxrtv.com/epg/%s.json';
$userAgent  = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36';
$referer    = 'https://www.sxrtv.com/tv/index.shtml';

// 时间范围：保留 前7天 ~ 后7天
$daysBackward = 7;
$daysForward  = 7;
// ===========================================================================

$programData = [];

/**
 * CURL 请求，兼容多服务器环境
 */
function curlGet(string $url, string $ua, string $referer, int $timeout = 12): ?array
{
    if (!function_exists('curl_init')) {
        echo "【致命错误】当前环境未启用CURL扩展！\n";
        return null;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_USERAGENT     => $ua,
        CURLOPT_REFERER       => $referer,
        CURLOPT_HTTPHEADER    => [
            'Accept: */*',
            'Accept-Language: zh-CN,zh;q=0.9',
        ]
    ]);

    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    echo "HTTP状态码: {$code} \n";
    if (!empty($err)) {
        echo "CURL错误: {$err}\n";
        return null;
    }
    $raw = trim($raw);
    if ($raw === '') {
        echo "接口返回空字符串\n";
        return null;
    }

    // 剥离 JSONP 外层 liveList.jsonpCallback(...)
    if (preg_match('/^liveList\.jsonpCallback\(\s*(.*?)\s*\);?$/s', $raw, $match)) {
        $jsonStr = $match[1];
    } else {
        $jsonStr = $raw;
    }

    $data = json_decode($jsonStr, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        echo "JSON解析失败！\n";
        return null;
    }
    return $data;
}

/**
 * 转为 XMLTV 标准时间格式 YmdHis +0800
 */
function toXmlTvTime(string $dtStr): string
{
    $dt = new DateTime($dtStr, new DateTimeZone('Asia/Shanghai'));
    return $dt->format('YmdHis') . ' +0800';
}

/**
 * 判断节目时间是否在允许区间内
 */
function isInTimeRange(string $startTimeStr, int $daysBack, int $daysForward): bool
{
    $now = new DateTime('now', new DateTimeZone('Asia/Shanghai'));
    $startLimit = (clone $now)->modify("-{$daysBack} days");
    $endLimit   = (clone $now)->modify("+{$daysForward} days");

    try {
        $progTime = new DateTime($startTimeStr, new DateTimeZone('Asia/Shanghai'));
    } catch (Exception $e) {
        return false;
    }
    // 节目开始时间 >=7天前 并且 <=7天后
    return ($progTime >= $startLimit && $progTime <= $endLimit);
}

// 采集主循环
foreach ($channelList as $code => $chName) {
    echo "\n=====================================\n";
    echo "正在采集：{$chName} [{$code}]\n";
    $apiUrl = sprintf($baseApi, $code);
    echo "请求地址：{$apiUrl}\n";

    $json = curlGet($apiUrl, $userAgent, $referer);
    if (!is_array($json)) {
        echo "【失败】{$chName} 获取数据异常\n";
        continue;
    }
    echo "接口原始节目总数：" . count($json) . "\n";

    $saveCount = 0;
    foreach ($json as $item) {
        if (empty($item['name']) || empty($item['start_time']) || empty($item['end_time'])) {
            continue;
        }
        // 时间过滤
        if (!isInTimeRange($item['start_time'], $daysBackward, $daysForward)) {
            continue;
        }

        $programData[] = [
            'channel' => $chName,
            'title'   => trim($item['name']),
            'start'   => toXmlTvTime($item['start_time']),
            'stop'    => toXmlTvTime($item['end_time'])
        ];
        $saveCount++;
    }
    echo "筛选后保留节目：{$saveCount} 条\n";
}

echo "\n=====================================\n";
echo "准备生成文件：{$outputPath}\n";

// 自动创建目标目录（不存在则递归创建，Windows/群晖/宝塔通用）
$targetDir = dirname($outputPath);
if (!is_dir($targetDir)) {
    mkdir($targetDir, 0755, true);
    echo "目录不存在，已自动创建：{$targetDir}\n";
}

$xml = new DOMDocument('1.0', 'UTF-8');
$xml->formatOutput = true;
$root = $xml->createElement('tv');
$root->setAttribute('generator-info-name', 'SXRTV-EPG-PHP-Crawler');
$xml->appendChild($root);

// 写入频道节点
foreach ($channelList as $code => $chName) {
    $chNode = $xml->createElement('channel');
    $chNode->setAttribute('id', $chName);
    $disp = $xml->createElement('display-name', htmlspecialchars($chName, ENT_XML1));
    $chNode->appendChild($disp);
    $root->appendChild($chNode);
}

// 写入节目
foreach ($programData as $prog) {
    $progNode = $xml->createElement('programme');
    $progNode->setAttribute('channel', $prog['channel']);
    $progNode->setAttribute('start', $prog['start']);
    $progNode->setAttribute('stop', $prog['stop']);

    $titleNode = $xml->createElement('title', htmlspecialchars($prog['title'], ENT_XML1));
    $progNode->appendChild($titleNode);
    $root->appendChild($progNode);
}

$xml->save($outputPath);

echo "文件输出完成：" . $outputPath . "\n";
echo "最终有效写入节目：" . count($programData) . " 条\n";
echo "任务执行完毕！\n";
?>
