<?php
/**
 * Baoer EPG采集 PHP 【群晖超时/444防护增强版｜兼容PHP7.4】
 * 支持代理、重试、分离连接/读取超时，失败不覆盖旧文件
 */
$sourceUrl = 'https://baoer.org.cn/x.xml.gz';
$saveDir = __DIR__ . DIRECTORY_SEPARATOR . 'epg_sources';
$saveFile = $saveDir . DIRECTORY_SEPARATOR . 'baoer.xml';
$logFile = __DIR__ . DIRECTORY_SEPARATOR . 'epg_baoer.log'; // 独立日志，避免并行争抢

// ========== 配置区 ==========
$connectTimeout = 15;  // 建立连接超时（15s，不要太长）
$readTimeout = 45;     // 传输读取超时
$maxRetry = 2;         // 重试次数
$useProxy = false;     // 是否开启代理，true启用
$proxyAddr = '127.0.0.1:7890'; // 代理地址，Lucky/Clash本地端口
$proxyType = CURLPROXY_HTTP; // CURLPROXY_SOCKS5 为socks5
$userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';
// ============================

if (!is_dir($saveDir)) {
    mkdir($saveDir, 0755, true);
}

function writeLog($msg, $logFile)
{
    $time = date('Y-m-d H:i:s');
    file_put_contents($logFile, "[{$time}] {$msg}" . PHP_EOL, FILE_APPEND | LOCK_EX);
}

$try = 0;
$xmlContent = '';
$ok = false;

while ($try <= $maxRetry) {
    $ch = curl_init($sourceUrl);
    $curlOpt = [
        CURLOPT_CONNECTTIMEOUT => $connectTimeout,
        CURLOPT_TIMEOUT        => $readTimeout,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING       => 'gzip', // 强制gzip解压
        CURLOPT_USERAGENT      => $userAgent,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1, // 强制http1.1，部分源http2容易444
    ];
    if ($useProxy) {
        $curlOpt[CURLOPT_PROXY] = $proxyAddr;
        $curlOpt[CURLOPT_PROXYTYPE] = $proxyType;
    }
    curl_setopt_array($ch, $curlOpt);

    $xmlContent = curl_exec($ch);
    $curlErrno = curl_errno($ch);
    $curlError = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    // 444、超时、网络错误 直接重试
    if ($curlErrno === 28 || $httpCode === 444 || $curlErrno !== 0) {
        $try++;
        $msg = "第{$try}次请求失败，Errno:{$curlErrno}, HTTP:{$httpCode}，准备重试";
        echo $msg . PHP_EOL;
        writeLog($msg, $logFile);
        sleep(2);
        continue;
    }
    // 成功跳出循环
    $ok = true;
    break;
}

if (!$ok) {
    $msg = "❌ 全部重试失败，超时/被源站拒绝(444)，保留旧EPG文件";
    echo $msg . PHP_EOL;
    writeLog($msg, $logFile);
    exit(1);
}

// 兼容PHP7.4，替换str_contains
if (strpos($xmlContent, '今日免费次数已用完') !== false) {
    $msg = "⚠️ 源站免费次数耗尽！不覆盖旧EPG文件";
    echo $msg . PHP_EOL;
    writeLog($msg, $logFile);
    exit(0);
}

if (empty(trim($xmlContent))) {
    $msg = "⚠️ 返回内容为空，跳过写入";
    echo $msg . PHP_EOL;
    writeLog($msg, $logFile);
    exit(1);
}

libxml_use_internal_errors(true);
$simpleXml = simplexml_load_string($xmlContent);
libxml_clear_errors();
if (!$simpleXml) {
    $msg = "⚠️ XML校验失败，返回非EPG内容，跳过写入";
    echo $msg . PHP_EOL;
    echo "片段：" . substr($xmlContent, 0, 300) . PHP_EOL;
    writeLog($msg, $logFile);
    exit(1);
}

if (file_put_contents($saveFile, $xmlContent) === false) {
    $msg = "❌ 写入文件失败，检查目录权限";
    echo $msg . PHP_EOL;
    writeLog($msg, $logFile);
    exit(1);
}

$msg = "✅ 采集成功 | 大小：" . number_format(strlen($xmlContent)) . " bytes";
echo $msg . PHP_EOL;
writeLog($msg, $logFile);
exit(0);

