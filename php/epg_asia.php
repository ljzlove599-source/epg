<?php
/**
 * 亚洲卫视EPG抓取生成XMLTV
 * ✅ 自动适配 Windows本地 / 群晖NAS Linux 双环境
 * ✅ 自动创建目录，屏蔽错误输出，防止污染XML
 * ✅ 增加调试开关，正式运行自动删除debug_page.html
 */
// 屏蔽警告输出，避免污染XML
error_reporting(E_ALL ^ E_WARNING);
ini_set('display_errors', 0);
ob_start();
ini_set('default_charset', 'UTF-8');
mb_internal_encoding('UTF-8');
ini_set("max_execution_time", 0);
ini_set('date.timezone','Asia/Shanghai');

// ========= 调试开关：true保留debug网页，false抓取后自动删除 =========
define('EPG_DEBUG', false);

// ========= 自动识别系统，设置存储根路径 =========
if (strpos(PHP_OS, 'WIN') !== false) {
    // Windows本地调试：脚本同目录 epg_sources
    $basePath = __DIR__ . DIRECTORY_SEPARATOR . 'xml' . DIRECTORY_SEPARATOR;
} else {
    // 群晖Linux
    $basePath = '/volume1/web/epg/';
}
// 递归自动创建文件夹
if (!file_exists($basePath)) {
    mkdir($basePath, 0755, true);
}
$logPath     = $basePath . 'logs/epg_asia_error.log';
$debugPath   = $basePath . 'debug_page.html';
$xmlPath     = $basePath . 'epg_sources/epg_asia.xml';
$saveLogPath = $basePath . 'logs/epg_asia_log.txt';

// 日志大小限制：超过2MB清空日志
if(file_exists($logPath) && filesize($logPath) > 2*1024*1024){
    file_put_contents($logPath, '');
}

/**
 * 安全记录错误日志
 */
function log_error($message, $logPath) {
    $logContent = date('Y-m-d H:i:s') . " - ERROR: {$message}\n";
    file_put_contents($logPath, $logContent, FILE_APPEND | LOCK_EX);
}

/**
 * 清理HTML空白字符
 */
function compress_html($string) {
    $string = str_replace(["\r", "\t"], '', $string);
    $string = preg_replace('/\s+/', ' ', $string);
    return trim($string);
}

/**
 * 修复时间格式（如1630→16:30）
 */
function fix_time_format($time) {
    if (empty($time)) return '';
    if (strlen($time) == 4 && strpos($time, ':') === false) {
        return substr($time, 0, 2) . ':' . substr($time, 2);
    }
    return $time;
}

/**
 * 生成XMLTV格式的EPG数据
 */
function generateXML($programData) {
    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $xml .= '<!DOCTYPE tv SYSTEM "http://api.torrent-tv.ru/xmltv.dtd">' . "\n";
    $xml .= '<tv generator-info-name="TBC有線" generator-info-url="https://www.tbc.net.tw/Epg/Epg/indexV2/0/1">' . "\n";

    // 频道定义
    $xml .= '  <channel id="亚洲卫视">' . "\n";
    $xml .= '    <display-name>亚洲卫视</display-name>' . "\n";
    $xml .= '  </channel>' . "\n";

    $baseDate = date('Ymd', strtotime('monday this week'));
    if(!is_array($programData) || empty($programData)){
        global $logPath;
        log_error("节目数据为空", $logPath);
    }

    foreach ($programData as $weekDayKey => $dayPrograms) {
        if (empty($dayPrograms) || !is_array($dayPrograms)) continue;

        $dayOffset = $weekDayKey - 1;
        $currentDate = date('Ymd', strtotime($baseDate . ' + ' . $dayOffset . ' days'));

        foreach ($dayPrograms as $program) {
            $startTime = fix_time_format($program['start_time'] ?? '');
            $endTime = fix_time_format($program['end_time'] ?? '');
            $title = $program['title'] ?? '';

            if (empty($title) || empty($startTime) || empty($endTime)) continue;

            $xmlStartTime = $currentDate . str_replace(':', '', $startTime) . '00 +0800';

            if ($endTime === '00:00') {
                $nextDate = date('Ymd', strtotime($currentDate . ' +1 day'));
                $xmlStopTime = $nextDate . '000000 +0800';
            } else {
                $xmlStopTime = $currentDate . str_replace(':', '', $endTime) . '00 +0800';
            }
            $xml .= '  <programme start="' . $xmlStartTime . '" stop="' . $xmlStopTime . '" channel="亚洲卫视">' . "\n";
            $xml .= '    <title>' . htmlspecialchars($title, ENT_XML1, 'UTF-8') . '</title>' . "\n";
            $xml .= '    <desc>节目描述</desc>' . "\n";
            $xml .= '    <category>综艺</category>' . "\n";

            $episodeNum = !empty($program['id']) ? htmlspecialchars($program['id'], ENT_XML1, 'UTF-8') : '';
            if(!empty($episodeNum)){
                $xml .= '    <episode-num>' . $episodeNum . '</episode-num>' . "\n";
            }

            $xml .= '  </programme>' . "\n";
        }
    }

    $xml .= '</tv>';
    return $xml;
}

// ===================== 核心执行逻辑 =====================
$programData = [];
$errorOccurred = false;
ob_clean();

$targetUrl = 'https://www.asiasatv.com/zb';
$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL => $targetUrl,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => false,
    CURLOPT_ENCODING => 'gzip,deflate',
    CURLOPT_TIMEOUT => 30,
    CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
    CURLOPT_HTTPHEADER => [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,*/*;q=0.8',
        'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
        'Cache-Control: no-cache',
        'Pragma: no-cache',
        'Upgrade-Insecure-Requests: 1'
    ]
]);
$htmlContent = curl_exec($ch);
$curlError = curl_error($ch);
curl_close($ch);

if ($curlError || $htmlContent === false) {
    log_error("CURL请求失败：{$curlError}", $logPath);
    $errorOccurred = true;
} else {
    file_put_contents($debugPath, $htmlContent);
    log_error("网页内容已保存到{$debugPath}，大小：" . strlen($htmlContent) . "字节", $logPath);
    // 非调试模式，自动删除debug网页
    if (!EPG_DEBUG) {
        @unlink($debugPath);
    }

    $htmlContent = compress_html($htmlContent);

    $matchSuccess = preg_match('/var jsonData = ({.*?})\s*showData\(\);/is', $htmlContent, $matches);

    if (!$matchSuccess || empty($matches[1])) {
        log_error("未找到JSON数据，请检查{$debugPath}", $logPath);
        $errorOccurred = true;
    } else {
        $jsonString = $matches[1];
        $programData = json_decode($jsonString, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            log_error("JSON解析失败：" . json_last_error_msg(), $logPath);
            $errorOccurred = true;
        }
    }
}

// 再次清空缓冲区，杜绝多余输出
ob_clean();
header('Content-Type: application/xml; charset=UTF-8');

if ($errorOccurred) {
    $outputXml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $outputXml .= '<tv generator-info-name="TBC有線">' . "\n";
    $outputXml .= '  <error>数据获取失败，请查看日志</error>' . "\n";
    $outputXml .= '</tv>';
    echo $outputXml;
} else {
    $xmlContent = generateXML($programData);
    echo $xmlContent;

    $saveResult = file_put_contents($xmlPath, $xmlContent);

    if ($saveResult !== false) {
        $logContent = date('Y-m-d H:i:s') . " - XML生成完成，保存路径：{$xmlPath}，大小：{$saveResult} 字节\n";
        file_put_contents($saveLogPath, $logContent, FILE_APPEND | LOCK_EX);
    } else {
        log_error("XML文件保存失败，请检查{$xmlPath}的写入权限", $logPath);
    }
}
ob_end_flush();
exit;
?>
