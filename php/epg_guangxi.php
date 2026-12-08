<?php
// ===================== 常量定义（统一魔法数字） =====================
define('MEM_LIMIT', '1024M');
define('SOCKET_TIMEOUT', 120);
define('CHUNK_READ_SIZE', 2048);
define('XML_CHUNK_WRITE', 500);
define('MAX_RETRY', 3);
define('RETRY_DELAY_BASE', 2);
define('LOCK_TIMEOUT', 300);
define('LOG_MAX_SIZE', 1024 * 1024);
define('LOG_BAK_SUFFIX', '_bak');

// ===================== 全局配置区（相对路径，脚本目录为基准） =====================
$baseDir = __DIR__;
$outputDir = $baseDir . '/epg_sources/';
$logDir = $baseDir . '/logs/';
$outputXmlFile = $outputDir . 'epg_guangxi.xml';
$outputGzFile = $outputDir . 'epg_guangxi.xml.gz';
$logFile = $logDir . 'epg_guangxi.log';
$scriptLockFile = $logDir . 'epg_guangxi.lock';

// 官方API采集参数
$collectConfig = [
    'days_past' => 0,
    'days_future' => 1,
    'sleep_sec' => 1,
    'debug' => false,
    'skip_empty_channel' => true,
    'default_duration' => 3600,
    'deptId' => "0a509685ba1a11e884e55cf3fc49331c",
    'platformId' => "bd7d620a502d43c09b35469b3cd8c211",
];

// 统一频道别名映射（所有源名称 -> 标准名称）
$channelAliasMap = [
    // 官方API原始名称
    '广西卫视' => '广西卫视',
    '都市频道' => '广西都市频道',
    '新闻频道' => '广西新闻频道',
    '综艺旅游频道' => '广西综艺旅游频道',
    '科教频道' => '广西科教频道',
    '体育频道' => '广西体育频道',
    '影视频道' => '广西影视频道',
    '国际频道' => '广西国际频道',
    // 第三方源常见简称
    '广西都市' => '广西都市频道',
    '广西国际' => '广西国际频道',
    '广西新闻' => '广西新闻频道',
    '广西影视' => '广西影视频道',
    '广西综艺旅游' => '广西综艺旅游频道',
];

// 多数据源配置（priority数字越小，频道信息优先级越高）
$sourceList = [
    [
        'name' => 'Official-API',
        'type' => 'local_api',
        'priority' => 1,
        'matchKeywords' => ['广西卫视', '广西都市频道', '广西国际频道', '广西新闻频道', '广西影视频道', '广西综艺旅游频道']
    ],
    [
        'name' => 'Source-CDN-GZ',
        'url' => 'https://cdn.jsdelivr.net/gh/zzq1234567890/epg@main/swepg.xml.gz',
        'type' => 'gz',
        'priority' => 2,
        'matchKeywords' => ['广西卫视', '广西都市频道','广西国际频道','广西新闻频道','广西影视频道','广西综艺旅游频道']
    ],
    [
        'name' => 'mxdyeah-GZ',
        'url' => 'shturl.cc/OzcFoIcA0sUBnadbSc78jK6RCIQ4TDrUJ',
        'type' => 'gz',
        'priority' => 3,
        'matchKeywords' => ['广西卫视', '广西都市','广西国际','广西新闻','广西影视','广西综艺旅游']
    ]
];

// --------------- 环境初始化 ---------------
error_reporting(E_ALL & ~E_WARNING);
ini_set('display_errors', '0');
ini_set('default_socket_timeout', SOCKET_TIMEOUT);
ini_set('default_charset', 'UTF-8');
ini_set('memory_limit', MEM_LIMIT);
date_default_timezone_set('Asia/Shanghai');
libxml_use_internal_errors(true);

// --------------- 通用工具函数 ---------------
/**
 * 日志写入，自动切割超大日志
 */
function writeLog(string $message, string $level = 'INFO'): void
{
    global $logFile;
    if (file_exists($logFile) && filesize($logFile) > LOG_MAX_SIZE) {
        $bakName = $logFile . LOG_BAK_SUFFIX . '_' . date('YmdHis');
        rename($logFile, $bakName);
    }
    $timestamp = date('Y-m-d H:i:s');
    $memUsed = round(memory_get_usage(true) / 1024 / 1024, 2);
    $memPeak = round(memory_get_peak_usage(true) / 1024 / 1024, 2);
    $logContent = "[$timestamp] [$level] [当前内存:{$memUsed}MB|峰值:{$memPeak}MB] $message" . PHP_EOL;
    file_put_contents($logFile, $logContent, FILE_APPEND | LOCK_EX);
}

/**
 * 目录创建+权限校验
 */
function checkDirWritable(string $dir): bool
{
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
        writeLog("自动创建目录: $dir");
    }
    if (!is_writable($dir)) {
        writeLog("目录不可写: $dir，请检查权限", 'ERROR');
        exit(1);
    }
    return true;
}

/**
 * 进程锁校验，超时自动清理死锁
 */
function checkScriptLock(): void
{
    global $scriptLockFile;
    if (file_exists($scriptLockFile)) {
        $lockContent = file_get_contents($scriptLockFile);
        [$pid, $lockTime] = array_pad(explode('|', $lockContent), 2, 0);
        $pid = (int)$pid;
        $lockTime = (int)$lockTime;
        $now = time();

        if ($now - $lockTime > LOCK_TIMEOUT) {
            @unlink($scriptLockFile);
            writeLog("锁文件超时失效，自动清理死锁");
        } elseif (function_exists('posix_kill')) {
            if (posix_kill($pid, 0)) {
                writeLog("脚本正在运行(PID:$pid)，终止本次执行", 'ERROR');
                exit(1);
            } else {
                @unlink($scriptLockFile);
                writeLog("清理残留无效锁文件");
            }
        } else {
            writeLog("当前环境无posix扩展，无法校验PID，强制覆盖锁", 'WARNING');
            @unlink($scriptLockFile);
        }
    }
    file_put_contents($scriptLockFile, getmypid() . '|' . time());
    register_shutdown_function(function() use ($scriptLockFile) {
        @unlink($scriptLockFile);
    });
}

/**
 * HTTP请求上下文
 */
function getHttpCtx(): array
{
    $uaList = [
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/118 Safari/537.36',
        'Mozilla/5.0 (X11; Linux x86_64) Firefox/115.0'
    ];
    $randomUa = $uaList[array_rand($uaList)];
    return [
        'http' => [
            'timeout' => SOCKET_TIMEOUT,
            'user_agent' => $randomUa,
            'follow_location' => 1,
            'max_redirects' => 5
        ],
        'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false
        ]
    ];
}

/**
 * 带指数退避重试的远程文件获取
 */
function fetchRemoteContent(string $url): string
{
    $ctx = stream_context_create(getHttpCtx());
    $retry = 0;
    while ($retry < MAX_RETRY) {
        $retry++;
        try {
            $handle = fopen($url, 'rb', false, $ctx);
            if (!$handle) throw new Exception("流打开失败");
            $meta = stream_get_meta_data($handle);
            $statusCode = isset($meta['wrapper_data'][0]) ? (int)explode(' ', $meta['wrapper_data'][0])[1] : 200;
            if ($statusCode < 200 || $statusCode >= 400) {
                fclose($handle);
                throw new Exception("HTTP错误码: $statusCode");
            }
            $buffer = '';
            while (!feof($handle)) {
                $buffer .= fread($handle, CHUNK_READ_SIZE);
            }
            fclose($handle);
            return $buffer;
        } catch (Exception $e) {
            $delay = RETRY_DELAY_BASE * $retry;
            writeLog("第{$retry}次请求失败({$e->getMessage()})，{$delay}秒后重试");
            sleep($delay);
        }
    }
    writeLog("远程地址请求全部重试失败: $url", 'ERROR');
    return '';
}

/**
 * GZ远程流式下载解压，自动清理临时文件
 */
function streamDownloadAndUncompressGz(string $url): string
{
    $tmpGzPath = tempnam(sys_get_temp_dir(), 'epg_gz_');
    try {
        $gzRaw = fetchRemoteContent($url);
        if (empty($gzRaw)) throw new Exception("远程GZ下载为空");
        file_put_contents($tmpGzPath, $gzRaw);
        $gzHandle = gzopen($tmpGzPath, 'rb');
        if (!$gzHandle) throw new Exception("临时GZ文件打开失败");
        $xmlRaw = '';
        while (!gzeof($gzHandle)) {
            $xmlRaw .= gzgets($gzHandle, 4096);
            gc_collect_cycles();
        }
        gzclose($gzHandle);
        unset($gzRaw);
        return $xmlRaw;
    } catch (Exception $e) {
        writeLog("GZ流式解压异常：" . $e->getMessage(), 'ERROR');
        return '';
    } finally {
        @unlink($tmpGzPath);
        gc_collect_cycles();
    }
}

/**
 * 完整克隆SimpleXMLElement节点
 */
function cloneSimpleXmlNode(SimpleXMLElement $node): SimpleXMLElement
{
    return simplexml_load_string($node->asXML());
}

/**
 * 标准化频道名称，统一别名
 */
function getStandardChannelName(string $displayName): string
{
    global $channelAliasMap;
    foreach ($channelAliasMap as $raw => $std) {
        if (mb_strpos($displayName, $raw, 0, 'UTF-8') !== false) {
            return $std;
        }
    }
    return $displayName;
}

/**
 * 完整复制XMLTV节点所有子节点与属性
 */
function copyAllXmlNodes(SimpleXMLElement $sourceNode, SimpleXMLElement $targetNode): void
{
    foreach ($sourceNode->attributes() as $attrKey => $attrVal) {
        $targetNode->addAttribute(
            $attrKey,
            htmlspecialchars((string)$attrVal, ENT_XML1, 'UTF-8')
        );
    }
    $srcText = trim((string)$sourceNode);
    if ($srcText !== '') {
        $targetNode[0] = htmlspecialchars($srcText, ENT_XML1, 'UTF-8');
    }
    foreach ($sourceNode->children() as $child) {
        $newChild = $targetNode->addChild($child->getName());
        copyAllXmlNodes($child, $newChild);
    }
}

// ===================== 官方API采集类 =====================
class GxTvEpg
{
    private string $baseUrl = 'https://api2019.gxtv.cn/memberApi';
    private array $headers = [
        "Accept: */*",
        "Accept-Language: zh,en;q=0.9,zh-CN;q=0.8",
        "Authorization: ",
        "Connection: keep-alive",
        "Content-Type: application/x-www-form-urlencoded; charset=UTF-8",
        "Origin: https://tv.gxtv.cn",
        "Referer: https://tv.gxtv.cn/",
        "Sec-Fetch-Dest: empty",
        "Sec-Fetch-Mode: cors",
        "Sec-Fetch-Site: same-site",
        "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/134.0.0.0 Safari/537.36",
        "sec-ch-ua: \"Chromium\";v=\"134\", \"Not:A-Brand\";v=\"24\", \"Google Chrome\";v=\"134\"",
        "sec-ch-ua-mobile: ?0",
        "sec-ch-ua-platform: \"Windows\"",
    ];
    private string $cookies = '';
    private array $cfg;

    public function __construct(array $cfg)
    {
        $this->cfg = $cfg;
    }

    private function extractCookies(string $headerStr): void
    {
        $lines = explode("\r\n", $headerStr);
        foreach ($lines as $line) {
            if (stripos($line, 'Set-Cookie:') === 0) {
                $line = substr($line, 11);
                $parts = explode(';', $line, 2);
                $kv = trim($parts[0]);
                if (!empty($kv)) {
                    $this->cookies .= $kv . '; ';
                }
            }
        }
    }

    private function curlGet(string $url): array
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $this->headers,
            CURLOPT_COOKIE => $this->cookies,
            CURLOPT_HEADER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0
        ]);
        $resp = curl_exec($ch);
        $errno = curl_errno($ch);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $headerStr = substr($resp,0,$headerSize);
        $body = substr($resp,$headerSize);
        curl_close($ch);

        $this->extractCookies($headerStr);

        if ($errno !==0){
            return ['code'=>-1,'msg'=>"curl错误".$errno,'raw'=>$body];
        }
        $json = json_decode($body,true);
        if(!is_array($json)){
            return ['code'=>-2,'raw'=>$body];
        }
        return $json;
    }

    private function curlPostForm(string $url, array $postData): array
    {
        $ch = curl_init();
        $formBody = http_build_query($postData);
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $formBody,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $this->headers,
            CURLOPT_COOKIE => $this->cookies,
            CURLOPT_HEADER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0
        ]);
        $resp = curl_exec($ch);
        $errno = curl_errno($ch);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $headerStr = substr($resp,0,$headerSize);
        $body = substr($resp,$headerSize);
        curl_close($ch);

        $this->extractCookies($headerStr);

        if ($errno !==0){
            return ['code'=>-1,'msg'=>"curl错误".$errno,'raw'=>$body];
        }
        $json = json_decode($body,true);
        if(!is_array($json)){
            return ['code'=>-2,'raw'=>$body];
        }
        return $json;
    }

    public function getChannels(): array
    {
        $url = $this->baseUrl."/channel/channelList";
        return $this->curlGet($url);
    }

    public function getEpgByCid(string $cid, string $cname, string $dateStr): array
    {
        $url = $this->baseUrl."/programList/selectListByChannelId";
        $postData = [
            'channelId' => $cid,
            'channelName' => $cname,
            'dateStr' => $dateStr,
            'deptId' => $this->cfg['deptId'],
            'platformId' => $this->cfg['platformId']
        ];
        return $this->curlPostForm($url, $postData);
    }

    /**
     * 全量采集多日频道与节目数据
     * @return array [频道列表, 节目二维数组]
     */
    public function collectAllData(): array
    {
        $chanRes = $this->getChannels();
        if(!isset($chanRes['successful']) || !$chanRes['successful']){
            writeLog("官方API获取频道列表失败：".json_encode($chanRes, JSON_UNESCAPED_UNICODE), 'ERROR');
            return [[], []];
        }
        $channelRows = $chanRes['data']['rows'] ?? [];
        if (empty($channelRows)) {
            writeLog("官方API返回频道列表为空", 'ERROR');
            return [[], []];
        }

        $allEpgData = [];
        $startOffset = -1 * $this->cfg['days_past'];
        $endOffset = $this->cfg['days_future'];

        for($offset = $startOffset; $offset <= $endOffset; $offset++){
            $timePoint = strtotime(sprintf("%+d day", $offset));
            $dateStr = date('Y-n-j', $timePoint);
            writeLog("官方API采集日期：{$dateStr}");

            foreach ($channelRows as $ch){
                $cid = $ch['id'];
                $cname = $ch['name'];
                $progRes = $this->getEpgByCid($cid, $cname, $dateStr);

                if(isset($progRes['successful']) && $progRes['successful']){
                    $progs = $progRes['data'] ?? [];
                    $cnt = is_array($progs) ? count($progs) : 0;
                    if($cnt > 0){
                        foreach($progs as $p){
                            $allEpgData[$cid][] = $p;
                        }
                    }
                } else {
                    writeLog("频道【{$cname}】当日采集失败", 'WARNING');
                }
                sleep($this->cfg['sleep_sec']);
            }
        }
        return [$channelRows, $allEpgData];
    }
}

// --------------- 数据源处理函数 ---------------
/**
 * 处理本地官方API数据源，输出格式与远程源完全一致
 */
function processLocalApiSource(array $source): array
{
    global $collectConfig;
    $srcName = $source['name'];
    $priority = $source['priority'];
    $matchKeywords = $source['matchKeywords'];

    writeLog("===== 开始处理数据源【{$srcName}】优先级:$priority =====");

    $epgObj = new GxTvEpg($collectConfig);
    list($channelRows, $allEpgData) = $epgObj->collectAllData();

    if (empty($channelRows)) {
        writeLog("【{$srcName}】采集失败，无有效频道数据", 'ERROR');
        return [[], []];
    }

    $channelPool = [];
    $programmePool = [];
    $foundChannelNames = [];

    // 整理频道节点
    foreach ($channelRows as $ch) {
        $cid = trim($ch['id'] ?? '');
        $cname = trim($ch['name'] ?? '');
        if (empty($cid) || empty($cname)) continue;

        // 关键词匹配（兼容原始名称与标准化名称）
        $matched = false;
        $stdName = getStandardChannelName($cname);
        foreach ($matchKeywords as $kw) {
            if (mb_strpos($cname, $kw, 0, 'UTF-8') !== false || mb_strpos($stdName, $kw, 0, 'UTF-8') !== false) {
                $matched = true;
                break;
            }
        }
        if (!$matched) continue;

        // 构造统一格式的XML频道节点
        $chanXml = '<channel id="' . htmlspecialchars($cid, ENT_XML1, 'UTF-8') . '">';
        $chanXml .= '<display-name>' . htmlspecialchars($stdName, ENT_XML1, 'UTF-8') . '</display-name>';
        if (!empty($ch['logo'])) {
            $chanXml .= '<icon src="' . htmlspecialchars($ch['logo'], ENT_XML1, 'UTF-8') . '"/>';
        }
        $chanXml .= '</channel>';
        $channelNode = simplexml_load_string($chanXml);

        $channelPool[$cid] = [
            'node' => $channelNode,
            'std_name' => $stdName,
            'priority' => $priority
        ];
        $foundChannelNames[] = "{$cname}(ID:{$cid})";
    }

    writeLog("【{$srcName}】匹配频道总数：" . count($channelPool));
    if (!empty($foundChannelNames)) {
        writeLog("【{$srcName}】匹配频道列表: " . implode(' | ', array_unique($foundChannelNames)));
    }

    // 整理节目节点
    foreach ($allEpgData as $cid => $programList) {
        if (!isset($channelPool[$cid])) continue;

        foreach ($programList as $prog) {
            $start = $prog['programTime'] ?? '';
            $dur = intval($prog['programmeLength'] ?? 0);
            if (empty($start)) continue;
            if ($dur <= 0) $dur = $collectConfig['default_duration'];

            $startTs = strtotime($start);
            $endTs = $startTs + $dur;
            if (!$startTs) continue;

            $startStr = date("YmdHis +0800", $startTs);
            $endStr = date("YmdHis +0800", $endTs);

            // 构造统一格式的XML节目节点
            $progXml = '<programme channel="' . htmlspecialchars($cid, ENT_XML1, 'UTF-8') . '" ';
            $progXml .= 'start="' . $startStr . '" stop="' . $endStr . '">';
            $progXml .= '<title>' . htmlspecialchars($prog['programName'] ?? '', ENT_XML1, 'UTF-8') . '</title>';
            if (!empty($prog['description'])) {
                $progXml .= '<desc>' . htmlspecialchars($prog['description'], ENT_XML1, 'UTF-8') . '</desc>';
            }
            $progXml .= '</programme>';
            $progNode = simplexml_load_string($progXml);

            $uniqueKey = md5($cid . '|' . $startStr);
            $programmePool[$uniqueKey] = $progNode;
        }
    }

    $progCount = count($programmePool);
    writeLog("【{$srcName}】提取节目数量：$progCount");
    writeLog("===== 数据源【{$srcName}】处理完成 ====" . PHP_EOL);

    return [$channelPool, $programmePool];
}

/**
 * 单数据源统一处理入口
 */
function processSingleSource(array $source): array
{
    // 本地API源走专属采集逻辑
    if ($source['type'] === 'local_api') {
        return processLocalApiSource($source);
    }

    $srcName = trim($source['name']);
    $srcUrl = $source['url'];
    $srcType = $source['type'];
    $matchKeywords = $source['matchKeywords'];
    $priority = $source['priority'];

    writeLog("===== 开始处理数据源【{$srcName}】优先级:$priority =====");
    $xmlText = '';
    if ($srcType === 'gz') {
        writeLog("【{$srcName}】流式远程读取+解压GZ");
        $xmlText = streamDownloadAndUncompressGz($srcUrl);
    } else {
        writeLog("【{$srcName}】下载XML源: {$srcUrl}");
        $xmlText = fetchRemoteContent($srcUrl);
    }
    if (empty($xmlText)) {
        writeLog("【{$srcName}】数据源读取失败，跳过", 'ERROR');
        return [[], []];
    }

    $xml = simplexml_load_string($xmlText);
    unset($xmlText);
    gc_collect_cycles();
    if ($xml === false) {
        $errs = libxml_get_errors();
        writeLog("【{$srcName}】XML解析失败", 'ERROR');
        foreach ($errs as $e) writeLog("行{$e->line}: {$e->message}", 'ERROR');
        return [[], []];
    }

    $channelPool = [];
    $programmePool = [];
    $foundChannelNames = [];

    // 筛选目标频道
    foreach ($xml->channel ?? [] as $ch) {
        $cid = trim((string)($ch['id'] ?? ''));
        $displayName = trim((string)($ch->{'display-name'}[0] ?? ''));
        if (empty($cid) || empty($displayName)) continue;

        $stdName = getStandardChannelName($displayName);
        foreach ($matchKeywords as $kw) {
            if (mb_strpos($displayName, $kw, 0, 'UTF-8') !== false) {
                $channelPool[$cid] = [
                    'node' => cloneSimpleXmlNode($ch),
                    'std_name' => $stdName,
                    'priority' => $priority
                ];
                $foundChannelNames[] = "$displayName(ID:$cid)";
                break;
            }
        }
    }

    writeLog("【{$srcName}】匹配频道总数：" . count($channelPool));
    if (!empty($foundChannelNames)) {
        writeLog("【{$srcName}】匹配频道列表: " . implode(' | ', array_unique($foundChannelNames)));
    } else {
        writeLog("【{$srcName}】未匹配到目标频道", 'WARNING');
    }

    // 提取对应节目
    $progCount = 0;
    foreach ($xml->programme ?? [] as $prog) {
        $cid = trim((string)($prog['channel'] ?? ''));
        if (!isset($channelPool[$cid])) continue;
        $start = (string)($prog['start'] ?? '');
        $uniqueKey = md5($cid . '|' . $start);
        $programmePool[$uniqueKey] = cloneSimpleXmlNode($prog);
        $progCount++;
        if ($progCount % XML_CHUNK_WRITE === 0) gc_collect_cycles();
    }

    writeLog("【{$srcName}】提取节目数量：$progCount");
    unset($xml);
    gc_collect_cycles();
    writeLog("===== 数据源【{$srcName}】处理完成 ====" . PHP_EOL);
    return [$channelPool, $programmePool];
}

// --------------- 主程序入口 ---------------
// 初始化环境与进程锁
checkScriptLock();
checkDirWritable($outputDir);
checkDirWritable($logDir);
writeLog('=== 广西多源EPG采集合并脚本启动 ===');

// 遍历处理所有数据源
$mergedChannels = [];
$mergedPrograms = [];
foreach ($sourceList as $source) {
    list($srcCh, $srcProg) = processSingleSource($source);
    // 合并频道：同ID保留高优先级（数字越小优先级越高）
    foreach ($srcCh as $cid => $chData) {
        if (!isset($mergedChannels[$cid]) || $chData['priority'] < $mergedChannels[$cid]['priority']) {
            $mergedChannels[$cid] = $chData;
        }
    }
    // 合并节目：MD5唯一键自动去重
    $mergedPrograms = array_merge($mergedPrograms, $srcProg);
    gc_collect_cycles();
}

$totalChannel = count($mergedChannels);
$totalProg = count($mergedPrograms);
writeLog("全局合并汇总：有效频道 {$totalChannel} 个，去重后节目 {$totalProg} 条");

if ($totalChannel === 0 || $totalProg === 0) {
    writeLog("所有数据源均无有效数据，终止执行", 'ERROR');
    exit(1);
}

// 构建标准XMLTV根节点
$newXml = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><tv></tv>');
$newXml->addAttribute('generator-info-name', 'GuangXi EPG Collect & Merge Script');
$newXml->addChild('generator')->addChild('name', 'PHP Multi-Source EPG Merger');
$newXml->addChild('source-name', 'Merged GuangXi TV EPG (Official + 3rd Party)');

// 写入频道节点
writeLog("组装频道节点");
foreach ($mergedChannels as $cid => $chData) {
    $srcChNode = $chData['node'];
    $newCh = $newXml->addChild('channel');
    $newCh->addAttribute('id', htmlspecialchars($cid, ENT_XML1, 'UTF-8'));
    copyAllXmlNodes($srcChNode, $newCh);
}
unset($mergedChannels);
gc_collect_cycles();

// 写入节目节点
writeLog("组装节目节点");
foreach ($mergedPrograms as $progNode) {
    $newProg = $newXml->addChild('programme');
    copyAllXmlNodes($progNode, $newProg);
}
unset($mergedPrograms);
gc_collect_cycles();

// 生成最终XML文本
$xmlOutput = $newXml->asXML();
if (empty($xmlOutput)) {
    writeLog("生成XML内容为空，终止", 'ERROR');
    exit(1);
}

// 清理BOM、统一UTF-8编码
$xmlOutput = preg_replace('/^\xEF\xBB\xBF/', '', $xmlOutput);
$xmlOutput = mb_convert_encoding($xmlOutput, 'UTF-8', 'auto');

// 最终XML格式校验
$xmlCheck = simplexml_load_string($xmlOutput);
if ($xmlCheck === false) {
    writeLog("输出XML格式损坏，放弃覆盖文件", 'ERROR');
    exit(1);
}

// 写入原始XML文件
$writeSize = file_put_contents($outputXmlFile, $xmlOutput, LOCK_EX);
if ($writeSize === false) {
    writeLog("写入原始XML失败，权限不足", 'WARNING');
} else {
    writeLog("原始XML写入完成，大小: {$writeSize} 字节");
}

// 生成并写入GZ压缩包
$gzHandle = gzopen($outputGzFile, 'wb9');
gzwrite($gzHandle, $xmlOutput);
gzclose($gzHandle);
$gzSize = filesize($outputGzFile);

writeLog("脚本执行成功！");
writeLog("GZ压缩包大小: {$gzSize} 字节");
writeLog("频道总数: {$totalChannel} | 去重节目总数: {$totalProg}");
writeLog('=== EPG采集合并脚本全部执行完毕 ===');
exit(0);
?>
