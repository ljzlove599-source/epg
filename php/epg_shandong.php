<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);
date_default_timezone_set('Asia/Shanghai');

// ===================== 【核心配置区，自定义路径】 =====================
define('API_BASE', 'https://sdxw.iqilu.com/v1/app/play/program/qilu');
define('LOCK_FILE', __DIR__ . '/epg_iqilu.lock');

define('OUTPUT_FILE', __DIR__ . '/epg_sources/epg_iqilu.xml');
define('OUTPUT_GZ', false);

define('PAST_DAYS', 2);
define('FUTURE_DAYS', 0);
define('CURL_TIMEOUT_SEC', 15);
define('MAX_RETRY', 2);
// =====================================================================

function logMsg(string $text): void
{
    if (php_sapi_name() === 'cli') {
        fwrite(STDERR, $text . PHP_EOL);
    }
}

function prepareFilePath(string $filePath): void
{
    $dir = dirname($filePath);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
}

function acquireLock()
{
    $fp = fopen(LOCK_FILE, 'w');
    if (!$fp) return false;
    if (!flock($fp, LOCK_EX | LOCK_NB)) {
        fclose($fp);
        return false;
    }
    return $fp;
}

function releaseLock($fp)
{
    if ($fp) {
        flock($fp, LOCK_UN);
        fclose($fp);
        @unlink(LOCK_FILE);
    }
}

function fetchWithRetry(string $url, array $headers = [], int $retry = MAX_RETRY, int $timeout = CURL_TIMEOUT_SEC): stdClass
{
    $hArr = [];
    foreach ($headers as $k => $v) {
        $hArr[] = "$k: $v";
    }

    $res = new stdClass();
    $res->ok = false;
    $res->status = 0;
    $res->body = '';

    for ($i = 0; $i <= $retry; $i++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_HTTPHEADER => $hArr,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response !== false && $httpCode >= 200 && $httpCode < 300) {
            $res->ok = true;
            $res->status = $httpCode;
            $res->body = (string)$response;
            break;
        }
        usleep(300000);
    }
    return $res;
}

function getEpgIqilu(string $channelId, DateTime $date): array
{
    $dateStr = $date->format('Y-m-d');
    $url = API_BASE . "?channelID={$channelId}&date={$dateStr}";

    $res = fetchWithRetry($url, [
        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
        'Accept' => 'application/json, text/plain, */*',
        'Referer' => 'https://sdxw.iqilu.com/',
        'Accept-Language' => 'zh-CN,zh;q=0.9',
        'Sec-Fetch-Dest' => 'empty',
        'Sec-Fetch-Mode' => 'cors',
        'Sec-Fetch-Site' => 'same-origin',
    ]);

    $rawBody = trim($res->body);
    if ($rawBody === '') {
        logMsg("[WARN] Channel:{$channelId} Date:{$dateStr} 返回空内容");
        return [];
    }

    if (preg_match('/^\w+\((.*)\);?$/s', $rawBody, $m)) {
        $jsonStr = $m[1];
    } else {
        $jsonStr = $rawBody;
    }

    $data = json_decode($jsonStr);
    if (!isset($data->code) || $data->code !== 1) {
        logMsg("[INFO] {$dateStr} 返回code异常 Channel:{$channelId} raw=" . substr($rawBody,0,200));
        return [];
    }

    if (!isset($data->data->infos) || $data->data->infos === null || !is_array($data->data->infos)) {
        logMsg("[INFO] {$dateStr} 无节目数据 Channel:{$channelId}");
        return [];
    }

    $epgs = [];
    foreach ($data->data->infos as $prog) {
        // 核心修复：name有可能是数组，先判断
        $rawName = is_array($prog->name) ? '' : (string)($prog->name ?? '');
        $title = trim(preg_replace('/\s+/', ' ', $rawName));
        if (empty($title)) {
            continue;
        }

        $startTs = $prog->begintime ?? null;
        $stopTs = $prog->endtime ?? null;
        if (!$startTs || !$stopTs || $startTs >= $stopTs) continue;

        try {
            $start = new DateTime("@" . $startTs);
            $stop = new DateTime("@" . $stopTs);
            $start->setTimezone(new DateTimeZone('Asia/Shanghai'));
            $stop->setTimezone(new DateTimeZone('Asia/Shanghai'));
        } catch (Throwable $e) {
            continue;
        }

        $epgs[] = [
            'start' => $start,
            'stop' => $stop,
            'title' => $title,
            'desc' => $prog->desc ?? ''
        ];
    }
    return $epgs;
}

function getChannelsIqilu(): array
{
    return [
        ['id' => '24', 'name' => '山东卫视'],
        ['id' => '25', 'name' => '山东齐鲁'],
        ['id' => '26', 'name' => '山东体育休闲'],
        ['id' => '27', 'name' => '山东文旅'],
        ['id' => '28', 'name' => '山东综艺'],
        ['id' => '29', 'name' => '山东生活'],
        ['id' => '30', 'name' => '山东农科'],
        ['id' => '31', 'name' => '山东新闻'],
        ['id' => '32', 'name' => '山东少儿'],
    ];
}

function buildXmlTvFull(int $pastDays, int $futureDays): string
{
    $dom = new DOMDocument('1.0', 'UTF-8');
    $dom->formatOutput = true;
    $dom->substituteEntities = false;

    $tv = $dom->createElement('tv');
    $tv->setAttribute('source-info-name', 'iqilu.com');
    $tv->setAttribute('generator-info-name', 'PHP-Iqilu-EPG');
    $dom->appendChild($tv);

    $channels = getChannelsIqilu();
    $channelMap = [];

    foreach ($channels as $ch) {
        $cid = 'iqilu_' . $ch['id'];
        $channelMap[$ch['id']] = $cid;

        $nodeCh = $dom->createElement('channel');
        $nodeCh->setAttribute('id', $cid);
        $dn = $dom->createElement('display-name', htmlspecialchars($ch['name'], ENT_XML1));
        $nodeCh->appendChild($dn);
        $tv->appendChild($nodeCh);
    }

    $baseDay = new DateTime();
    $fetchDates = [];
    for ($d = -$pastDays; $d <= 0; $d++) {
        $dt = (clone $baseDay)->modify("$d day");
        $fetchDates[] = $dt;
    }
    for ($d = 1; $d <= $futureDays; $d++) {
        $dt = (clone $baseDay)->modify("+$d day");
        $fetchDates[] = $dt;
    }

    foreach ($channels as $ch) {
        logMsg("\n[Channel] {$ch['name']} start fetch ...");
        $allPrograms = [];
        foreach ($fetchDates as $day) {
            try {
                $list = getEpgIqilu($ch['id'], $day);
                $allPrograms = array_merge($allPrograms, $list);
            } catch (Throwable $e) {
                logMsg("[ERR] Channel:{$ch['id']} Date:".$day->format('Y-m-d')." 抓取跳过：" . $e->getMessage());
                continue;
            }
        }

        foreach ($allPrograms as $e) {
            $nodeProg = $dom->createElement('programme');
            $nodeProg->setAttribute('channel', $channelMap[$ch['id']]);

            $startUtc = (clone $e['start'])->setTimezone(new DateTimeZone('UTC'));
            $stopUtc  = (clone $e['stop'])->setTimezone(new DateTimeZone('UTC'));
            $startStr = $startUtc->format('YmdHis') . ' +0000';
            $stopStr  = $stopUtc->format('YmdHis')  . ' +0000';

            $nodeProg->setAttribute('start', $startStr);
            $nodeProg->setAttribute('stop', $stopStr);

            $titleNode = $dom->createElement('title', htmlspecialchars($e['title'], ENT_XML1));
            $nodeProg->appendChild($titleNode);

            if (!empty($e['desc'])) {
                $descNode = $dom->createElement('desc', htmlspecialchars($e['desc'], ENT_XML1));
                $nodeProg->appendChild($descNode);
            }
            $tv->appendChild($nodeProg);
        }
        logMsg("[Channel] {$ch['name']} done");
    }

    $xml = $dom->saveXML();
    $xml = ltrim($xml, "\r\n");
    return $xml;
}

// ===================== 程序入口 =====================
$lockFp = acquireLock();
if (!$lockFp) {
    echo "任务正在运行，禁止并发！";
    exit;
}

try {
    $past = PAST_DAYS;
    $future = FUTURE_DAYS;
    if (isset($_GET['days'])) {
        $reqDays = max(0, min(1, (int)$_GET['days']));
        $past = 0;
        $future = $reqDays;
    }

    $xmlContent = buildXmlTvFull($past, $future);

    prepareFilePath(OUTPUT_FILE);
    file_put_contents(OUTPUT_FILE, $xmlContent);

    if (OUTPUT_GZ && function_exists('gzencode')) {
        $gzPath = OUTPUT_FILE . '.gz';
        prepareFilePath($gzPath);
        $gzData = gzencode($xmlContent, 6);
        file_put_contents($gzPath, $gzData);
    }

    if (php_sapi_name() === 'cli') {
        logMsg("\n✅ 文件已保存至：" . OUTPUT_FILE);
    } else {
        header('Content-Type: application/xml; charset=utf-8');
        echo $xmlContent;
    }

} catch (Throwable $ex) {
    logMsg("[FATAL] 全局异常：" . $ex->getMessage());
    echo "异常：" . $ex->getMessage();
} finally {
    releaseLock($lockFp);
}
