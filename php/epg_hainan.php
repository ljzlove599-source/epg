<?php
date_default_timezone_set('Asia/Shanghai');
ini_set('memory_limit', '512M');
ini_set('max_execution_time', '1800');

// ==============================================
// 【顶部可视化配置区 所有参数在这里修改】
// CLI命令行传入参数会覆盖下面配置！
// ==============================================

// 采集基础设置
$cfg_crawlRadio      = true;        // 是否采集广播电台
$cfg_sleepMs         = 300;         // 请求间隔 毫秒
$cfg_maxRetry        = 2;           // 接口失败最大重试次数
$cfg_enableGzOutput  = false;       // 是否生成 .gz 压缩包，false=关闭

// ====== 输出路径配置区（重点）======
$cfg_outRootDir      = '';          // 输出根目录；空=脚本当前目录 __DIR__
// 示例群晖: $cfg_outRootDir = '/volume1/share/epg';
// 示例Windows: $cfg_outRootDir = 'E:/EServer-data/hnntv';

$cfg_xmlTvSubFolder  = 'epg_sources';  // 电视XML存放子文件夹
$cfg_xmlFmSubFolder  = 'xml';          // 广播XML存放子文件夹
// 最终电视XML路径 = 根目录 / epg_sources / epg_hainan_tv.xml
// 最终广播XML路径 = 根目录 / xml / epg_hainan_fm.xml

// 输出文件名
$cfg_fileNameTvXml   = 'epg_hainan_tv.xml';
$cfg_fileNameFmXml   = 'epg_hainan_fm.xml';

// 日志文件路径；空=不写日志文件
$cfg_logFile         = '';
// $cfg_logFile = '/volume1/share/epg/epg_hainan.log';

// API 接口固定参数（一般不用改）
define('API_BASE',         "https://www.hnntv.cn/api/");
define('BUSINESS_SUCCESS', "00000");

// ==============================================
// 【以下代码无需修改】
// ==============================================

class HnntvEpgCrawl
{
    public bool $crawlRadio;
    public bool $enableGzOutput;
    public int $sleepMs;
    public int $maxRetry;
    public string $outDir;
    public string $xmlTvSubFolder;
    public string $xmlFmSubFolder;
    public string $logFile;
    public string $fileNameTvXml;
    public string $fileNameFmXml;

    private array $header = [
        "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36",
        "Referer: https://www.hnntv.cn/programme/index.html"
    ];

    private array $stat = [
        'channel_total' => 0,
        'channel_success' => 0,
        'channel_failed' => [],
        'program_total' => 0
    ];

    public function clearLogFile(): void
    {
        if (empty($this->logFile)) {
            return;
        }
        $logDir = dirname($this->logFile);
        if (!is_dir($logDir)) {
            mkdir($logDir, 0755, true);
        }
        file_put_contents($this->logFile, '');
        $this->log("✅ 旧日志已清空，开始本次采集任务");
    }

    private function log(string $msg, string $level = 'INFO'): void
    {
        $timeStr = date('Y-m-d H:i:s');
        $line = "{$timeStr} [{$level}] {$msg}" . PHP_EOL;
        echo $line;
        if (!empty($this->logFile)) {
            file_put_contents($this->logFile, $line, FILE_APPEND | LOCK_EX);
        }
    }

    private function httpGet(string $url, array $query = []): array
    {
        $attempt = 0;
        $maxRetry = $this->maxRetry;
        while ($attempt <= $maxRetry) {
            $fullUrl = $url . (!empty($query) ? "?" . http_build_query($query) : "");
            $ch = curl_init($fullUrl);
            curl_setopt_array($ch, [
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT        => 20,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTPHEADER     => $this->header
            ]);
            $resp = curl_exec($ch);
            $curlErr = curl_error($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if (!empty($curlErr)) {
                $attempt++;
                $this->log("请求异常({$attempt}/{$maxRetry}) {$curlErr} | {$fullUrl}", 'WARN');
                usleep($this->sleepMs * 1000);
                continue;
            }
            if ($httpCode !== 200) {
                $attempt++;
                $this->log("HTTP {$httpCode} ({$attempt}/{$maxRetry}) {$fullUrl}", 'WARN');
                usleep($this->sleepMs * 1000);
                continue;
            }
            $data = json_decode($resp, true);
            if (!is_array($data)) {
                $attempt++;
                $this->log("JSON解析失败({$attempt}/{$maxRetry}) {$fullUrl}", 'WARN');
                usleep($this->sleepMs * 1000);
                continue;
            }
            return $data;
        }
        $this->log("最终请求失败: {$fullUrl}", 'ERROR');
        return [];
    }

    public function getChannelList(int $type): array
    {
        $data = $this->httpGet(API_BASE . "channel", ['type' => $type]);
        if (($data['businessCode'] ?? '') !== BUSINESS_SUCCESS || empty($data['resultSet'])) {
            $this->log("【type={$type}】频道列表获取失败", 'ERROR');
            return [];
        }
        return $data['resultSet'];
    }

    public function getChannelProgram(string $cid): array
    {
        $data = $this->httpGet(API_BASE . "schedule/byDay", ['channelId' => $cid]);
        if (($data['businessCode'] ?? '') !== BUSINESS_SUCCESS || empty($data['resultSet'])) {
            return [];
        }
        $programs = [];
        foreach ($data['resultSet'] as $dayItem) {
            if (!isset($dayItem['schedules']) || !is_array($dayItem['schedules'])) continue;
            $validSchedules = array_filter($dayItem['schedules'], fn($s) => intval($s['status'] ?? 0) > 0);
            foreach ($validSchedules as $sch) {
                $startRaw = $sch['startDatetime'] ?? '';
                $stopRaw = $sch['endDatetime'] ?? '';
                $title = trim($sch['showName'] ?? '');
                if ($title === '' || $startRaw === '' || $stopRaw === '') continue;
                $startTs = strtotime($startRaw);
                $stopTs = strtotime($stopRaw);
                if (!$startTs || !$stopTs || $startTs >= $stopTs) {
                    $this->log("跳过异常时段节目: {$title} [{$startRaw} ~ {$stopRaw}]", 'WARN');
                    continue;
                }
                $programs[] = [
                    "start_ts" => $startTs,
                    "stop_ts"  => $stopTs,
                    "title"    => $title
                ];
            }
        }
        return $programs;
    }

    private function fetchSingleGroup(int $type, string $typeName): array
    {
        $list = [];
        $this->log("\n===== 开始采集 {$typeName} =====");
        $channels = $this->getChannelList($type);
        if (empty($channels)) {
            return $list;
        }
        foreach ($channels as $ch) {
            $chId = $ch['id'] ?? '';
            $chCode = trim($ch['code'] ?? '');
            $chName = trim($ch['name'] ?? '');
            $this->stat['channel_total']++;
            if ($chId === '' || $chCode === '' || $chName === '') {
                $this->log("频道基础信息缺失，跳过", 'WARN');
                $this->stat['channel_failed'][] = $chName ?: $chId;
                continue;
            }
            $this->log("正在采集：{$chName} | ID:{$chId} CODE:{$chCode}");
            $progs = $this->getChannelProgram($chId);
            if (empty($progs)) {
                $this->log(">> 频道【{$chName}】暂无有效节目", 'WARN');
                $this->stat['channel_failed'][] = $chName;
                usleep($this->sleepMs * 1000);
                gc_collect_cycles();
                continue;
            }
            $this->stat['channel_success']++;
            $this->stat['program_total'] += count($progs);
            $list[] = [
                "tvg_id"   => $chCode,
                "name"     => $chName,
                "programs" => $progs
            ];
            usleep($this->sleepMs * 1000);
            gc_collect_cycles();
        }
        return $list;
    }

    private function buildXmlFromChannelArray(array $channelList): string
    {
        if (empty($channelList)) {
            throw new RuntimeException("本组没有采集到任何有效频道节目");
        }
        $buf = [];
        $buf[] = '<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE tv SYSTEM "xmltv.dtd">
<tv generator-info-name="HNNTV EPG采集器" generator-url="https://www.hnntv.cn">';
        foreach ($channelList as $item) {
            $tvgId = htmlspecialchars($item['tvg_id'], ENT_XML1, 'UTF-8');
            $cName = htmlspecialchars($item['name'], ENT_XML1, 'UTF-8');
            $buf[] = "\n<channel id=\"{$tvgId}\">
  <display-name>{$cName}</display-name>
</channel>";
        }
        foreach ($channelList as $item) {
            $tvgId = htmlspecialchars($item['tvg_id'], ENT_XML1, 'UTF-8');
            foreach ($item['programs'] as $p) {
                $start = date("YmdHis +0800", $p['start_ts']);
                $stop  = date("YmdHis +0800", $p['stop_ts']);
                $title = htmlspecialchars($p['title'], ENT_XML1, 'UTF-8');
                $buf[] = "\n<programme start=\"{$start}\" stop=\"{$stop}\" channel=\"{$tvgId}\">
  <title>{$title}</title>
</programme>";
            }
        }
        $buf[] = "\n</tv>";
        return implode('', $buf);
    }

    public function saveXml(string $fileName, string $xml, string $subFolder): string
    {
        $baseDir = !empty($this->outDir) ? rtrim($this->outDir, DIRECTORY_SEPARATOR) : __DIR__;
        $xmlDir = $baseDir . DIRECTORY_SEPARATOR . $subFolder;
        if (!is_dir($xmlDir)) {
            mkdir($xmlDir, 0755, true);
        }
        $savePath = $xmlDir . DIRECTORY_SEPARATOR . $fileName;
        $tmpFile = $savePath . '.tmp';
        if (file_put_contents($tmpFile, $xml) === false) {
            throw new RuntimeException("写入临时文件失败: {$tmpFile}");
        }
        rename($tmpFile, $savePath);
        $this->log("✅ XML文件已保存：{$savePath}");
        if ($this->enableGzOutput) {
            $gzPath = $savePath . '.gz';
            $gzFp = gzopen($gzPath, 'w9');
            gzwrite($gzFp, $xml);
            gzclose($gzFp);
            $this->log("✅ 压缩包已保存：{$gzPath}");
        }
        return $savePath;
    }

    public function printStat(): void
    {
        $this->log("\n==================== 采集统计 ====================");
        $this->log("频道总数: {$this->stat['channel_total']}");
        $this->log("成功频道: {$this->stat['channel_success']}");
        $this->log("节目总条数: {$this->stat['program_total']}");
        if (!empty($this->stat['channel_failed'])) {
            $this->log("采集失败频道列表: " . implode(', ', array_unique($this->stat['channel_failed'])), 'WARN');
        }
        $this->log("==================================================");
    }

    public function getLock()
    {
        $lockFile = __DIR__ . '/epg_hainan.lock';
        $fp = fopen($lockFile, 'w');
        if (!$fp) return false;
        if (!flock($fp, LOCK_EX | LOCK_NB)) {
            $this->log("已有采集进程正在运行，直接退出！", 'ERROR');
            fclose($fp);
            return false;
        }
        return $fp;
    }

    public function runSeparateOutput(string $runType): void
    {
        if ($runType === 'all' || $runType === 'tv') {
            $tvChannels = $this->fetchSingleGroup(1, "📺 电视频道");
            $tvXml = $this->buildXmlFromChannelArray($tvChannels);
            $this->saveXml($this->fileNameTvXml, $tvXml, $this->xmlTvSubFolder);
        }
        if (($runType === 'all' && $this->crawlRadio) || $runType === 'radio') {
            $fmChannels = $this->fetchSingleGroup(2, "📻 广播频道");
            $fmXml = $this->buildXmlFromChannelArray($fmChannels);
            $this->saveXml($this->fileNameFmXml, $fmXml, $this->xmlFmSubFolder);
        }
    }
}

function showHelp()
{
    $help = <<<HELP
用法: php hnntv_epg.php [参数]
可选参数：
  -h, --help              显示帮助
  --type=all|tv|radio     指定采集类型；all=电视+广播，tv=仅电视，radio=仅广播（默认all）
  --sleep=300             请求间隔毫秒（默认300）
  --retry=2               最大重试次数
  --nogz                  强制不生成 .gz 压缩包（覆盖顶部配置）
  --outdir=/xxx/path      自定义输出根目录（覆盖顶部配置）
  --log=/xxx/epg.log      日志写入文件路径（覆盖顶部配置）

输出文件位置（自动创建对应子文件夹）：
  epg_sources/epg_hainan_tv.xml      电视节目
  xml/epg_hainan_fm.xml              广播(FM)节目
示例：
# 仅采集电视，间隔500ms，输出到群晖共享文件夹
php hnntv_epg.php --type=tv --sleep=500 --outdir=/volume1/share/epg --log=/volume1/share/epg/epg.log
# 顶部配置已开启gz，临时强制关闭压缩
php hnntv_epg.php --nogz
HELP;
    echo $help . PHP_EOL;
    exit(0);
}

// ============ CLI参数解析 ============
$shortopts = "h";
$longopts = [
    "help",
    "type:",
    "sleep:",
    "retry:",
    "nogz",
    "outdir:",
    "log:"
];
$options = getopt($shortopts, $longopts);
if (isset($options['h']) || isset($options['help'])) {
    showHelp();
}

// 默认取自顶部配置区
$runType = $options['type'] ?? 'all';
$sleepMs = isset($options['sleep']) ? intval($options['sleep']) : $cfg_sleepMs;
$maxRetry = isset($options['retry']) ? intval($options['retry']) : $cfg_maxRetry;
$outDir = $options['outdir'] ?? $cfg_outRootDir;
$logPath = $options['log'] ?? $cfg_logFile;

// ✅ 修复：以顶部配置为默认，--nogz 仅作为强制关闭开关
$enableGz = $cfg_enableGzOutput;
if (isset($options['nogz'])) {
    $enableGz = false;
}

if (!in_array($runType, ['all','tv','radio'])) {
    echo "[ERROR] --type 参数只能填写 all / tv / radio" . PHP_EOL;
    exit(1);
}

try {
    $crawl = new HnntvEpgCrawl();
    // 注入配置
    $crawl->crawlRadio      = $cfg_crawlRadio;
    $crawl->sleepMs         = $sleepMs;
    $crawl->maxRetry        = $maxRetry;
    $crawl->enableGzOutput  = $enableGz; // ✅ 使用修复后的变量
    $crawl->outDir          = $outDir;
    $crawl->xmlTvSubFolder  = $cfg_xmlTvSubFolder;
    $crawl->xmlFmSubFolder  = $cfg_xmlFmSubFolder;
    $crawl->logFile         = $logPath;
    $crawl->fileNameTvXml   = $cfg_fileNameTvXml;
    $crawl->fileNameFmXml   = $cfg_fileNameFmXml;

    if ($runType === 'tv') {
        $crawl->crawlRadio = false;
    }

    $crawl->clearLogFile();
    $lockFp = $crawl->getLock();
    if (!$lockFp) exit(1);

    $crawl->runSeparateOutput($runType);

    $crawl->printStat();
    flock($lockFp, LOCK_UN);
    fclose($lockFp);
    echo "\n✅ 任务执行完毕\n";
} catch (Throwable $e) {
    echo date('Y-m-d H:i:s') . " [FATAL] 异常：" . $e->getMessage() . PHP_EOL;
    exit(1);
}
