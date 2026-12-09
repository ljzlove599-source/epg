<?php
date_default_timezone_set('Asia/Shanghai');
error_reporting(E_ALL);
ini_set('display_errors', 1);

// ====================== 【顶部全局配置区 - 所有设置集中在这里】 ======================
$base = rtrim(__DIR__, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
define('CFG_COOKIE_PATH',    $base . 'epg_cache' . DIRECTORY_SEPARATOR . 'cookie' . DIRECTORY_SEPARATOR);
define('CFG_LOG_PATH',       $base . 'epg_cache' . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR);
define('CFG_XML_OUTPUT_PATH',$base . 'epg_sources' . DIRECTORY_SEPARATOR);

// 采集接口基础地址
define('CFG_API_HOST', 'https://yntv-api.yntv.cn');

// 需要采集的频道ID列表
$config_channel_ids = [
    'yunnanweishi',
    'yunnandushi',
    'yunnangonggong',
    'yunnanguoji'
];

// 频道名称映射
$config_channel_map = [
    'yunnanweishi'   => '云南卫视',
    'yunnandushi'    => '云南都市',
    'yunnangonggong' => '康旅频道',
    'yunnanguoji'    => '澜湄国际'
];

// 网络请求配置
$config_curl_retry = 3;        // 失败重试次数
$config_channel_sleep = 3;     // 每个频道采集间隔秒数
$config_request_timeout = 25;  // 请求超时
$config_connect_timeout = 12;  // 连接超时
// =================================================================================

class YntvRealEpgCollector
{
    private string $apiHost;
    private string $cookieDir;
    private string $logDir;
    private string $xmlOutputDir;
    private string $cookieFile;
    private string $logFile;
    public array $channelMap;
    private int $retryMax;
    private int $channelSleep;
    private int $reqTimeout;
    private int $connTimeout;

    public function __construct(array $cfg)
    {
        // 读取全局传入配置
        $this->apiHost = $cfg['api_host'];
        $this->channelMap = $cfg['channel_map'];
        $this->retryMax = $cfg['curl_retry'];
        $this->channelSleep = $cfg['channel_sleep'];
        $this->reqTimeout = $cfg['req_timeout'];
        $this->connTimeout = $cfg['conn_timeout'];

        $this->cookieDir    = rtrim(CFG_COOKIE_PATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $this->logDir       = rtrim(CFG_LOG_PATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $this->xmlOutputDir = rtrim(CFG_XML_OUTPUT_PATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        // 自动创建全部目录并修复权限
        $this->makeDirSafe($this->cookieDir);
        $this->makeDirSafe($this->logDir);
        $this->makeDirSafe($this->xmlOutputDir);

        // 拼接完整文件路径
        $this->cookieFile = $this->cookieDir . 'cookie.tmp';
        $this->logFile    = $this->logDir . 'yntv_epg_log.txt';

        // 初始化浏览器Cookie会话
        $this->initBrowserSession();
    }

    // 对外获取Cookie目录
    public function getCookieDir(): string
    {
        return $this->cookieDir;
    }

    // 对外获取日志目录
    public function getLogDir(): string
    {
        return $this->logDir;
    }

    // 获取XML输出目录
    public function getXmlOutputDir(): string
    {
        return $this->xmlOutputDir;
    }

    /**
     * 安全创建目录，兼容群晖Linux权限 0777
     */
    private function makeDirSafe(string $path): void
    {
        if (!is_dir($path)) {
            mkdir($path, 0777, true);
            chmod($path, 0777);
        }
        if (!is_writable($path)) {
            throw new Exception("目录无写入权限：{$path}");
        }
    }

    private function initBrowserSession(): void
    {
        $ch = curl_init("https://www.yntv.cn/live/");
        $header = [
            "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/126.0.0.0 Safari/537.36",
            "Accept-Language: zh-CN,zh;q=0.9",
            "Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8"
        ];
        $opt = [
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_HTTPHEADER => $header,
            CURLOPT_TIMEOUT => 15
        ];
        curl_setopt_array($ch, $opt);
        curl_exec($ch);
        curl_close($ch);
        echo "✅ Cookie会话初始化完成\n";
        sleep(2);
    }

    private function getAjaxHeaders(): array
    {
        return [
            "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/126.0.0.0 Safari/537.36",
            "Referer: https://www.yntv.cn/live/",
            "Origin: https://www.yntv.cn",
            "X-Requested-With: XMLHttpRequest",
            "Accept: application/json, text/javascript, */*; q=0.01",
            "Accept-Language: zh-CN,zh;q=0.9",
            "Sec-Fetch-Site: same-origin",
            "Sec-Fetch-Mode: cors",
            "Sec-Fetch-Dest: empty"
        ];
    }

    /**
     * 通用API请求，支持顶部配置重试次数
     */
    private function request(string $path, array $params = [], int $retry = null): array
    {
        if ($retry === null) $retry = $this->retryMax;
        $url = $this->apiHost . $path . '?' . http_build_query($params);
        echo "\n【请求】{$url}\n";
        $this->writeLog("发起请求：{$url}");

        $ch = curl_init($url);
        $curlOpt = [
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_TIMEOUT => $this->reqTimeout,
            CURLOPT_CONNECTTIMEOUT => $this->connTimeout,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $this->getAjaxHeaders(),
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
        ];
        curl_setopt_array($ch, $curlOpt);
        $resp = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errMsg = curl_error($ch);
        curl_close($ch);

        echo "【HTTP状态码】{$httpCode}\n";
        if (($errMsg || $httpCode === 403 || $httpCode >= 500) && $retry > 0) {
            $tip = "请求拦截，等待4秒重试，剩余次数：{$retry}";
            echo $tip . "\n";
            $this->writeLog($tip);
            sleep(4);
            return $this->request($path, $params, $retry - 1);
        }

        if ($errMsg || $httpCode !== 200) {
            $this->writeLog("接口失败 HTTP:{$httpCode} | ERR:{$errMsg} | URL:{$url}");
            return [];
        }

        $json = json_decode($resp, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->writeLog("JSON解析失败，原始返回：" . substr($resp, 0, 500));
            return [];
        }
        return $json;
    }

    /**
     * 单频道EPG采集，清理标题时间前缀
     */
    public function getChannelFullEpg(string $cid): array
    {
        $cnName = $this->channelMap[$cid];
        echo "\n===== 采集频道：{$cnName} (ID:{$cid}) =====\n";
        $res = $this->request('/index/jmd/getRq', ['name' => $cid]);
        if (!isset($res['jmd']) || empty($res['jmd'])) {
            echo "❌ 频道无EPG节目数据\n";
            $this->writeLog("频道 {$cid} getRq 无jmd节目列表");
            return [];
        }

        $epgList = [];
        $nowTs = time();
        foreach ($res['jmd'] as $item) {
            $realStartTs = (int)$item['start'];
            $durSec = (int)$item['duration'];
            $realEndTs = $realStartTs + $durSec;

            $rawTitle = trim($item['name'] ?? '');
            $cleanTitle = empty($rawTitle) ? "当日时段节目" : preg_replace('/^\d{1,2}:\d{1,2}\s+/', '', $rawTitle);

            $epgList[] = [
                'title' => $cleanTitle,
                'start_ts' => $realStartTs,
                'end_ts' => $realEndTs,
                'duration' => $durSec,
                'look_type' => $item['look'] ?? 0,
                'is_live' => ($nowTs >= $realStartTs && $nowTs < $realEndTs)
            ];
        }
        echo "✅ 频道真实节目总数：" . count($epgList) . "\n";
        return $epgList;
    }

    /**
     * 写入日志到独立日志目录
     */
    private function writeLog(string $msg): void
    {
        $line = date('Y-m-d H:i:s') . " | " . $msg . PHP_EOL;
        file_put_contents($this->logFile, $line, FILE_APPEND);
    }

    /**
     * 流式生成标准XMLTV文件
     */
    public function buildStandardXmlTv(array $cidList, string $savePath): void
    {
        $outputDir = dirname($savePath);
        $this->makeDirSafe($outputDir);

        $fp = fopen($savePath, 'wb');
        if (!$fp) throw new Exception("文件写入失败：{$savePath}，目录无权限");

        $xmlHeader = '<?xml version="1.0" encoding="UTF-8"?>
<tv generator-info-name="YNTV-GETRQ-EPG-FIX" generator-info-version="6.2" date="' . date('YmdHis') . '">
';
        fwrite($fp, $xmlHeader);

        foreach ($cidList as $cid) {
            $chCnName = $this->channelMap[$cid];
            $cidSafe = htmlspecialchars($cid, ENT_XML1);
            $nameSafe = htmlspecialchars($chCnName, ENT_XML1);
            $channelNode = <<<CHANNEL
<channel id="{$cidSafe}">
  <display-name lang="zh">{$nameSafe}</display-name>
</channel>
CHANNEL;
            fwrite($fp, $channelNode . PHP_EOL);
        }

        $totalProgramCount = 0;
        foreach ($cidList as $cid) {
            $epgData = $this->getChannelFullEpg($cid);
            if (empty($epgData)) continue;
            $cidSafe = htmlspecialchars($cid, ENT_XML1);

            foreach ($epgData as $program) {
                $startXmlTime = date('YmdHis', $program['start_ts']) . " +0800";
                $stopXmlTime = date('YmdHis', $program['end_ts']) . " +0800";
                $titleSafe = htmlspecialchars($program['title'], ENT_XML1);

                $programNode = <<<PROG
<programme start="{$startXmlTime}" stop="{$stopXmlTime}" channel="{$cidSafe}">
  <title lang="zh">{$titleSafe}</title>
</programme>
PROG;
                fwrite($fp, $programNode . PHP_EOL);
                $totalProgramCount++;
            }
            sleep($this->channelSleep);
        }

        fwrite($fp, "</tv>" . PHP_EOL);
        fclose($fp);
        echo "\n===== 全部采集完成，总真实节目条数：{$totalProgramCount} =====\n";
        $this->writeLog("XMLTV文件生成完毕，总节目：{$totalProgramCount} | 路径：{$savePath}");
    }
}

// ====================== 程序入口执行 ======================
// 组装全局配置传入类
$initConfig = [
    'api_host'       => CFG_API_HOST,
    'channel_map'    => $config_channel_map,
    'curl_retry'     => $config_curl_retry,
    'channel_sleep'  => $config_channel_sleep,
    'req_timeout'    => $config_request_timeout,
    'conn_timeout'   => $config_connect_timeout
];

$crawler = new YntvRealEpgCollector($initConfig);

// 最终XML完整路径
$xmlFullPath = $crawler->getXmlOutputDir() . 'epg_yunnan.xml';

try {
    $crawler->buildStandardXmlTv($config_channel_ids, $xmlFullPath);
    echo "\n📁 Cookie目录：" . $crawler->getCookieDir() . "\n";
    echo "📁 日志目录：" . $crawler->getLogDir() . "\n";
    echo "📁 XML输出文件：" . $xmlFullPath . "\n";
} catch (Exception $e) {
    echo "❌ 采集错误：" . $e->getMessage() . "\n";
    $crawler->writeLog("致命异常：" . $e->getMessage());
}
?>
