<?php
/**
 * 江西今视频 JSP EPG采集 PHP版
 * 适配：群晖Docker / 宝塔 / Windows / Linux
 * 特性：
 * 1. 自定义 过去N天 + 未来N天 采集
 * 2. 输出路径支持【绝对路径 / 相对路径 / 子目录】自动创建文件夹
 * 3. CLI参数覆盖配置，灵活定时调用
 * 4. curl兼容各种服务器环境，关闭多余ssl限制
 * 5. 进程防并发简易锁、标准XMLTV、实体安全转义 ENT_XML1
 */
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('memory_limit', '256M');
date_default_timezone_set('Asia/Shanghai');

// ===================== 基础配置区 =====================
$cfg = [
    'base_url'    => 'https://app.jxgdw.com',
    'timeout'     => 10,
    'max_retries' => 2,
    'rate_sleep'  => 5,          // 频道之间请求间隔(秒)
    'days_past'   => 2,          // 采集过去几天
    'days_future' => 2,          // 采集未来几天
    'output_path' => __DIR__ . '/epg_sources/epg_jiangxi.xml', // 可改成绝对路径 /volume1/share/epg/epg_jsp.xml
    'lock_file'   => __DIR__ . '/jiangxi_epg.lock',
];

// 频道列表 和GO源码严格保持一致
$channelList = [
    ['pid' => '87', 'name' => '江西卫视'],
    ['pid' => '86', 'name' => '江西都市'],
    ['pid' => '153', 'name' => '江西经济生活'],
    ['pid' => '83', 'name' => '江西公共农业'],
    ['pid' => '82', 'name' => '江西少儿'],
    ['pid' => '81', 'name' => '江西新闻'],
];

$userAgent = "GVideo/5.10.04 (com.sobey.JiangXiTV; build:5.10.031; iOS 26.1.0) Alamofire/5.7.1";

// ===================== CLI参数解析（命令行可动态覆盖配置） =====================
$cliOptions = getopt('', ['past::','future::','output::']);
if (!empty($cliOptions['past'])) {
    $cfg['days_past'] = (int)$cliOptions['past'];
}
if (!empty($cliOptions['future'])) {
    $cfg['days_future'] = (int)$cliOptions['future'];
}
if (!empty($cliOptions['output'])) {
    $cfg['output_path'] = $cliOptions['output'];
}

// ===================== 工具函数 =====================

/**
 * 创建目录（兼容群晖、宝塔权限）
 */
function prepareDirectory(string $filePath): void
{
    $dir = dirname($filePath);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
}

/**
 * 简易进程锁，防止并发重复抓取
 */
function acquireLock(string $lockFile): bool
{
    if (file_exists($lockFile)) {
        $mtime = filemtime($lockFile);
        // 超过15分钟自动释放死锁
        if (time() - $mtime < 900) {
            echo "[INFO] 脚本正在运行，退出\n";
            return false;
        }
        unlink($lockFile);
    }
    file_put_contents($lockFile, (string)getmypid());
    return true;
}

function releaseLock(string $lockFile): void
{
    if (file_exists($lockFile)) {
        unlink($lockFile);
    }
}

/**
 * HTTP GET 带重试
 */
function httpGet(string $url, array $query = [], int $timeout = 10, int $maxRetries = 2): ?array
{
    global $userAgent;
    $retry = 0;
    while ($retry <= $maxRetries) {
        $fullUrl = $url . '?' . http_build_query($query);
        $ch = curl_init($fullUrl);
        curl_setopt_array($ch, [
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_USERAGENT     => $userAgent,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($resp !== false && $code === 200) {
            $json = json_decode($resp, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $json;
            }
        }
        $retry++;
        echo "[WARN] 请求重试 {$retry}/{$maxRetries} | HTTP:{$code} ERR:{$err}\n";
        usleep(800000);
    }
    return null;
}

/**
 * 获取单频道单日原始节目
 */
function fetchChannelRaw(string $pid, string $date, array $cfg): array
{
    $url = $cfg['base_url'] . "/api/tv/channel/{$pid}/menus";
    $data = httpGet($url, ['playDate' => $date], $cfg['timeout'], $cfg['max_retries']);
    if (!$data || !isset($data['code'])) {
        return [];
    }
    if ($data['code'] !== 0) {
        echo "[API ERR] code:{$data['code']} msg:{$data['message']}\n";
        return [];
    }
    return $data['result'] ?? [];
}

/**
 * 解析节目（严格复刻GO逻辑：倒序推算结束时间）
 */
function parsePrograms(array $rawList): array
{
    $programs = [];
    $nextEnd = null;

    for ($i = count($rawList) - 1; $i >= 0; $i--) {
        $item = $rawList[$i];
        $playTime = trim($item['playTime'] ?? '');
        $title = trim($item['programName'] ?? '');
        if ($title === '' || $playTime === '') continue;

        $startTs = strtotime($playTime);
        if (!$startTs) {
            echo "[WARN] 无法解析时间: {$playTime}\n";
            continue;
        }

        if ($nextEnd === null) {
            // 当日最后节目结束时间 = 次日 00:00:00
            $nextEnd = strtotime(date('Y-m-d 23:59:59', $startTs)) + 1;
        }

        $programs[] = [
            'title' => $title,
            'start' => $startTs,
            'end'   => $nextEnd
        ];
        $nextEnd = $startTs;
    }
    return array_reverse($programs);
}

/**
 * 时间戳转 XMLTV 标准格式 YmdHis +0800
 */
function tsToXmlTv(int $ts): string
{
    return date('YmdHis +0800', $ts);
}

/**
 * XML安全转义
 */
function xmlEscape(string $str): string
{
    return htmlspecialchars($str, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/**
 * 生成需要抓取的日期列表
 */
function buildDateList(int $pastDays, int $futureDays): array
{
    $dates = [];
    $base = time();
    for ($d = -$pastDays; $d <= $futureDays; $d++) {
        $dates[] = date('Y-m-d', strtotime("{$d} day", $base));
    }
    return $dates;
}

// ===================== 主流程 =====================
echo "========== 江西今视频(JSP) EPG采集启动 ==========\n";
echo "输出路径: {$cfg['output_path']}\n";
echo "抓取范围: 过去{$cfg['days_past']}天 ~ 未来{$cfg['days_future']}天\n\n";

// 初始化目录
prepareDirectory($cfg['output_path']);

// 进程锁判断
if (!acquireLock($cfg['lock_file'])) {
    exit(1);
}

try {
    $dateList = buildDateList($cfg['days_past'], $cfg['days_future']);
    $channelXmlBuf = '';
    $programXmlBuf = '';

    foreach ($channelList as $ch) {
        $pid = $ch['pid'];
        $chName = $ch['name'];
        $cid = "jsp_{$pid}";

        echo ">> 开始采集频道【{$chName}】PID:{$pid}\n";
        // channel节点
        $channelXmlBuf .= <<<XML
<channel id="{$cid}">
  <display-name>{$chName}</display-name>
</channel>
XML . "\n";

        foreach ($dateList as $day) {
            echo "  - 日期 {$day} ... ";
            $raw = fetchChannelRaw($pid, $day, $cfg);
            if (empty($raw)) {
                echo "无数据\n";
                continue;
            }
            $progs = parsePrograms($raw);
            echo "共" . count($progs) . "条节目\n";

            foreach ($progs as $p) {
                $title = xmlEscape($p['title']);
                $start = tsToXmlTv($p['start']);
                $stop  = tsToXmlTv($p['end']);
                $programXmlBuf .= <<<XML
<programme start="{$start}" stop="{$stop}" channel="{$cid}">
  <title>{$title}</title>
</programme>
XML . "\n";
            }
        }
        sleep($cfg['rate_sleep']);
    }

    // 组装完整XMLTV
    $fullXml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE tv SYSTEM "xmltv.dtd">
<tv source-info-name="jsp-江西今视频" generator-info-name="PHP-EPG-SYNC">
{$channelXmlBuf}
{$programXmlBuf}
</tv>
XML;

    file_put_contents($cfg['output_path'], $fullXml);
    echo "\n========== 采集完成 ==========\n文件已保存至：{$cfg['output_path']}\n";

} catch (Throwable $e) {
    echo "[FATAL] 异常：" . $e->getMessage() . "\n";
} finally {
    releaseLock($cfg['lock_file']);
}
