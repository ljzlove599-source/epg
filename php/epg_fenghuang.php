<?php
/**
 * 凤凰秀 EPG 多源合并采集器【单文件优化版】
 * 优化：最终仅输出 1 个 epg_fenghuang.xml.gz，本地采集中间文件自动清理
 * 整合能力：
 * 1. 本地API直采：从 api.fengshows.cn 抓取节目单，支持7天、节目简介、末尾节目自动+1小时、繁转简
 * 2. 多远程源合并：支持多个远程EPG XML源，XMLReader流式解析防内存溢出，自动UTC转北京时间
 * 3. 频道管控：黑名单优先 + 白名单双重过滤，支持频道名称一键替换统一命名
 * 4. 工程特性：进程锁、日志自动切割、节目去重、时间范围过滤、GZIP压缩输出、自动建目录
 * 5. 全环境兼容：群晖Docker / 宝塔 / Linux / Windows 通用
 * 运行方式：CLI命令行执行 php 文件名.php
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');
set_time_limit(600);

// ==============================================
// ⚙️ 【配置区 - 按需修改即可】
// ==============================================
$app_config = [
    // 基础工作目录（结尾无需斜杠）
    // 群晖示例：'/volume1/web/epg'；Windows示例：'D:/epg'；相对路径：__DIR__
    'base_path'         => __DIR__,
    
    // ---------- 本地API采集配置 ----------
    'local_fetch' => [
        'enable'        => true,         // 是否启用本地API采集 true/false
        'fetch_days'    => 7,            // 向前采集天数
        'channels'      => [
            // 格式：频道LiveID => 频道名称（繁体，脚本会自动转简体）
            '7c96b084-60e1-40a9-89c5-682b994fb680' => '凤凰資訊',
            'f7f48462-9b13-485b-8101-7b54716411ec' => '凤凰中文',
            '15e02d92-1698-416c-af2f-3e9a872b4d78' => '凤凰香港',
        ],
    ],
    
    // ---------- 远程EPG源列表 ----------
    'remote_epg'        => [
        'http://192.168.25.200:30008/epg/fengshows',
        'https://gh-proxy.org/https://raw.githubusercontent.com/ApexTom/CharmingEPG/main/public/platforms/fengshows.xml',
        'https://gh-proxy.org/https://raw.githubusercontent.com/ljzlove599-source/CharmingEPG/main/public/platforms/fengshows.xml',
    ],
    
    // 繁转简字典文件路径（默认同目录 t2s.json，支持带//和/* */注释的JSON）
    't2s_json_path'     => __DIR__ . '/t2s.json',
    
    // 调试开关：true=打印全部频道清单（排查用），正式采集改为false
    'debug_print_channels' => false,
    
    // 频道白名单：填频道ID或display-name；空数组[]代表不启用白名单，保留所有频道
    'channel_whitelist' => [],
    // 频道黑名单：优先级高于白名单，命中直接丢弃
    'channel_blacklist' => [
        "测试频道A", "垃圾频道",
    ],
    // 频道名称替换映射：旧名称 => 新名称，用于统一不同源的频道命名
    'channel_replace'   => [
        '凤凰资讯台' => '凤凰资讯',
        '凤凰中文台' => '凤凰中文',
        '凤凰香港台' => '凤凰香港',
    ],
    
    // 网络请求参数
    'timeout'           => 60,       // 请求超时时间（秒）
    'retry_times'       => 2,        // 失败重试次数
    'cache_ttl'         => 300,      // 缓存有效期（秒）
    
    // 节目时间范围过滤
    'keep_past_days'    => 2,        // 保留过去几天的节目
    'keep_future_days'  => 7,        // 保留未来几天的节目
    
    // 日志与系统配置
    'max_log_size'      => 2097152,  // 单日志文件最大大小（字节），默认2MB自动切割
    'log_bak_suffix'    => '_bak',   // 日志备份文件名后缀
    'clean_days'        => 2,        // 缓存文件自动清理周期（天）
    
    // 最终输出文件路径（相对base_path，仅此一个最终输出）
    'output_gz'         => 'epg_sources/epg_fenghuang.xml.gz',
    'output_tmp'        => 'epg_sources/epg_fenghuang.tmp.xml',
    'log_file'          => 'logs/epg_fenghuang.log',
    'lock_file'         => 'logs/epg_fenghuang.lock',
    'cache_dir'         => 'logs/cache/',
    'tmp_dir'           => 'logs/tmp/',
];
// ==============================================

// 初始化全局路径
$base = rtrim($app_config['base_path'], '/\\') . DIRECTORY_SEPARATOR;
$app_config['output_dir']    = $base . 'epg_sources/';
$app_config['log_dir']       = $base . 'logs/';
$app_config['output_gz']     = $base . $app_config['output_gz'];
$app_config['output_tmp']    = $base . $app_config['output_tmp'];
$app_config['log_file']      = $base . $app_config['log_file'];
$app_config['lock_file']     = $base . $app_config['lock_file'];
$app_config['cache_dir']     = $base . $app_config['cache_dir'];
$app_config['tmp_dir']       = $base . $app_config['tmp_dir'];

// ===================== 通用工具函数 =====================

function strip_json_comments(string $json): string
{
    $json = preg_replace('#/\*[\s\S]*?\*/#', '', $json);
    $json = preg_replace('#(?<!:)//.*$#m', '', $json);
    return trim($json);
}

function tra2sim($text)
{
    static $table = null;
    global $app_config;

    if ($table === null) {
        $table = [];
        $jsonPath = $app_config['t2s_json_path'] ?? __DIR__ . '/t2s.json';
        if (!file_exists($jsonPath)) {
            return $text;
        }
        $raw = file_get_contents($jsonPath);
        if ($raw === false) {
            return $text;
        }
        $cleanJson = strip_json_comments($raw);
        $decoded = json_decode($cleanJson, true);
        if (is_array($decoded)) {
            $table = $decoded;
        }
    }
    if (empty($table)) {
        return $text;
    }
    return strtr($text, $table);
}

function convertUtcXmltvToCst(string $xmltvTime): string
{
    $dt = DateTime::createFromFormat('YmdHis O', $xmltvTime);
    if (!$dt) {
        $dt = DateTime::createFromFormat('YmdHis', substr($xmltvTime, 0, 14), new DateTimeZone('UTC'));
    }
    if (!$dt) {
        return $xmltvTime;
    }
    $dt->setTimezone(new DateTimeZone('Asia/Shanghai'));
    return $dt->format('YmdHis') . ' +0800';
}

if (!function_exists('str_ends_with')) {
    function str_ends_with(string $haystack, string $needle): bool {
        $needleLen = strlen($needle);
        if ($needleLen === 0) return true;
        return substr($haystack, -$needleLen) === $needle;
    }
}
if (!function_exists('str_starts_with')) {
    function str_starts_with(string $haystack, string $needle): bool {
        $needleLen = strlen($needle);
        return substr($haystack, 0, $needleLen) === $needle;
    }
}

function clean_xml_string($str) {
    return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $str);
}

function get_programme_timestamp($start_str) {
    $dateObj = DateTime::createFromFormat('YmdHis O', $start_str);
    if ($dateObj) return $dateObj->getTimestamp();
    $dateObj = DateTime::createFromFormat('YmdHis', substr($start_str, 0, 14));
    return $dateObj ? $dateObj->getTimestamp() : 0;
}

function get_remote_file_info($url, $timeout = 30) {
    $info = ['content_length' => 0, 'last_modified' => '', 'etag' => ''];
    $ctx = stream_context_create(['http' => ['method' => 'HEAD','timeout' => $timeout,'user_agent' => 'Mozilla/5.0']]);
    $headers = @get_headers($url, 1, $ctx);
    if (!$headers) return $info;
    if(isset($headers['Content-Length'])) $info['content_length'] = (int)$headers['Content-Length'];
    if(isset($headers['Last-Modified'])) $info['last_modified'] = trim($headers['Last-Modified']);
    if(isset($headers['Etag'])) $info['etag'] = trim($headers['Etag']);
    return $info;
}

function is_gz_data($data) {
    if (strlen($data) < 2) return false;
    $head = unpack('C2', $data);
    return ($head[1] === 0x1f && $head[2] === 0x8b);
}

function download_remote_file($url, $timeout = 60, $retry = 2) {
    $ctx = stream_context_create([
        'http' => [
            'timeout' => $timeout,
            'user_agent' => 'Mozilla/5.0'
        ]
    ]);
    $attempt = 0;
    while ($attempt <= $retry) {
        $stream = @fopen($url, 'r', false, $ctx);
        if ($stream) {
            $rawData = '';
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                $rawData .= $chunk;
            }
            fclose($stream);
            return $rawData;
        }
        $attempt++;
        sleep(1);
    }
    return false;
}

function prepare_output_path($filePath) {
    $filePath = str_replace('\\', '/', $filePath);
    $dir = dirname($filePath);
    if (!is_dir($dir)) {
        $ok = mkdir($dir, 0755, true);
        if (!$ok) {
            die("ERROR：无法创建目录【{$dir}】，请检查读写权限！\n");
        }
    }
    return $filePath;
}

function epg_compare_time($a, $b) {
    if ($a['startTs'] == $b['startTs']) return 0;
    return ($a['startTs'] < $b['startTs']) ? -1 : 1;
}

// ===================== 核心处理类 =====================

class EpgProcessor
{
    private $config;
    private $channelReplace;
    private $collectedChannelIds = [];
    private $programRecords = [];
    private $whiteNameSet = [];
    private $blackNameSet = [];
    private $tmpLocalFile = null; // 本地采集临时文件路径

    private $stat = [
        'total_channel' => 0,
        'pass_channel' => 0,
        'total_prog' => 0,
        'skip_chan_not_match' => 0,
        'skip_time_invalid' => 0,
        'skip_time_out_range' => 0,
        'skip_duplicate' => 0,
        'write_prog' => 0,
    ];

    public function __construct($config) {
        $this->config = $config;
        $this->channelReplace = $config['channel_replace'] ?? [];

        $rawWhite = $config['channel_whitelist'] ?? [];
        foreach($rawWhite as $item){
            $s = trim(tra2sim($item));
            $this->whiteNameSet[$s] = true;
        }

        $rawBlack = $config['channel_blacklist'] ?? [];
        foreach($rawBlack as $item){
            $s = trim(tra2sim($item));
            $this->blackNameSet[$s] = true;
        }

        $this->initEnvironment();
    }

    private function initEnvironment() {
        date_default_timezone_set('Asia/Shanghai');
        ini_set('default_socket_timeout', (string)($this->config['timeout'] ?? 60));
        ini_set('default_charset', 'UTF-8');
        libxml_use_internal_errors(true);
        $this->checkDirs();
    }

    private function checkDirs() {
        foreach ([
            $this->config['output_dir'],
            $this->config['log_dir'],
            $this->config['cache_dir'],
            $this->config['tmp_dir']
        ] as $dir) {
            if (!is_dir($dir)) mkdir($dir, 0755, true);
        }
    }

    public function log($msg, $level = 'INFO') {
        $log = $this->config['log_file'];
        if (file_exists($log) && filesize($log) > ($this->config['max_log_size'] ?? 2097152)) {
            rename($log, $log . ($this->config['log_bak_suffix'] ?? '_bak') . '_' . date('YmdHis'));
        }
        $line = sprintf("[%s] [%s] %s\n", date('Y-m-d H:i:s'), $level, $msg);
        file_put_contents($log, $line, FILE_APPEND | LOCK_EX);
        echo $line;
    }

    private function lock() {
        $lock = $this->config['lock_file'];
        $fp = fopen($lock, 'c');
        if (!$fp) {
            $this->log("无法创建锁文件", "ERROR");
            exit;
        }
        if (!flock($fp, LOCK_EX | LOCK_NB)) {
            $this->log("已有进程运行，获取锁失败，退出", "WARN");
            fclose($fp);
            exit;
        }
        fwrite($fp, (string)getmypid());
        $GLOBALS['epg_lock_fp'] = $fp;
    }

    private function cleanOldCache() {
        $days = $this->config['clean_days'] ?? 2;
        $cutoff = time() - ($days * 86400);
        $files = glob($this->config['cache_dir'] . '*');
        foreach ($files as $f) {
            if (is_file($f) && filemtime($f) < $cutoff) {
                @unlink($f);
            }
        }
        $tmpFiles = glob($this->config['tmp_dir'] . '*.tmpxml');
        foreach ($tmpFiles as $f) @unlink($f);
    }

    /**
     * 本地API采集：生成临时XML文件，合并后自动删除
     */
    private function generateLocalEpg() {
        $localConfig = $this->config['local_fetch'];
        // 临时文件放在 tmp_dir，用完即删
        $tmpFile = $this->config['tmp_dir'] . 'local_fengshows_' . uniqid() . '.xml';
        $this->tmpLocalFile = $tmpFile;
        prepare_output_path($tmpFile);

        // 扩展检查
        if (!function_exists('curl_init')) {
            $this->log("本地采集失败：当前PHP缺少curl扩展", "ERROR");
            return false;
        }
        if (!function_exists('json_decode')) {
            $this->log("本地采集失败：当前PHP缺少json扩展", "ERROR");
            return false;
        }

        // 生成采集日期列表
        $nowUtc   = time();
        $nowBj    = $nowUtc + 8 * 3600;
        $dates = [];
        for ($i = 0; $i < $localConfig['fetch_days']; $i++) {
            $ts = $nowBj + $i * 86400;
            $dates[] = gmdate('Ymd', $ts);
        }
        $this->log("本地采集日期范围: " . implode(' / ', $dates));

        // 初始化XML DOM
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;
        $tv = $dom->createElement('tv');
        $tv->setAttribute('generator-info-name', 'EPG Generator - Local Fengshows API');
        $dom->appendChild($tv);

        $channelIdMap = [];
        foreach ($localConfig['channels'] as $liveId => $displayNameTw) {
            $channel = $dom->createElement('channel');
            $displayNameCn = tra2sim($displayNameTw);
            $channel->setAttribute('id', $displayNameCn);
            $nameNode = $dom->createElement('display-name', $displayNameCn);
            $channel->appendChild($nameNode);
            $tv->appendChild($channel);
            $channelIdMap[$liveId] = $displayNameCn;
        }

        // 循环抓取节目
        $allPrograms = [];
        foreach ($localConfig['channels'] as $liveId => $displayNameTw) {
            $channelId = $channelIdMap[$liveId];
            $displayNameCn = tra2sim($displayNameTw);
            $this->log("正在采集频道: {$displayNameCn}");

            foreach ($dates as $date) {
                $data = $this->fetchEpgApi($liveId, $date);
                if ($data === null) {
                    $this->log("  日期 {$date} 采集失败", "WARN");
                    continue;
                }

                $count = 0;
                foreach ($data as $item) {
                    if (empty($item['event_time']) || empty($item['title'])) {
                        continue;
                    }
                    $utcStr = substr($item['event_time'], 0, 19);
                    $utcTs  = strtotime($utcStr . ' UTC');
                    if ($utcTs === false) {
                        continue;
                    }
                    $bjTs = $utcTs + 8 * 3600;
                    $titleCn = tra2sim($item['title']);
                    $descRaw = !empty($item['desc']) ? $item['desc'] : '暂无简介';
                    $descCn = tra2sim($descRaw);

                    $allPrograms[] = [
                        'channelId' => $channelId,
                        'startTs'   => $bjTs,
                        'title'     => $titleCn,
                        'desc'      => $descCn,
                    ];
                    $count++;
                }
                $this->log("  日期 {$date} 采集完成，共 {$count} 条节目");
            }
        }

        if (empty($allPrograms)) {
            $this->log("本地采集未获取到任何节目数据", "ERROR");
            return false;
        }

        // 按频道分组 + 时间排序 + 补齐结束时间
        $grouped = [];
        foreach ($allPrograms as $prog) {
            $grouped[$prog['channelId']][] = $prog;
        }

        foreach ($grouped as $cid => &$programs) {
            usort($programs, 'epg_compare_time');
            $count = count($programs);
            for ($i = 0; $i < $count; $i++) {
                if ($i < $count - 1) {
                    $endTs = $programs[$i + 1]['startTs'];
                } else {
                    // 末尾节目自动延长1小时
                    $endTs = $programs[$i]['startTs'] + 3600;
                }
                $programs[$i]['endTs'] = $endTs;
            }
        }
        unset($programs);

        // 写入节目节点（含简介）
        $total = 0;
        foreach ($grouped as $channelId => $programs) {
            foreach ($programs as $prog) {
                $programme = $dom->createElement('programme');
                $programme->setAttribute('start', gmdate('YmdHis', $prog['startTs']) . ' +0800');
                $programme->setAttribute('stop',  gmdate('YmdHis', $prog['endTs'])   . ' +0800');
                $programme->setAttribute('channel', $channelId);

                $title = $dom->createElement('title', htmlspecialchars($prog['title'], ENT_QUOTES, 'UTF-8'));
                $programme->appendChild($title);

                $descNode = $dom->createElement('desc', htmlspecialchars($prog['desc'], ENT_QUOTES, 'UTF-8'));
                $programme->appendChild($descNode);

                $tv->appendChild($programme);
                $total++;
            }
        }

        // 保存临时XML文件
        $xmlString = $dom->saveXML();
        $bytes = file_put_contents($tmpFile, $xmlString);
        if ($bytes === false) {
            $this->log("本地临时XML文件写入失败", "ERROR");
            return false;
        }

        $this->log("本地采集完成，共生成 {$total} 条节目（临时文件）");
        return $tmpFile;
    }

    /**
     * 调用凤凰秀单频道单日EPG接口
     */
    private function fetchEpgApi($liveId, $date) {
        $url = "https://api.fengshows.cn/live/{$liveId}/resources?dir=asc&date={$date}&page=1&page_size=99";
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_HTTPHEADER     => [
                'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                'fengshows-client: app(fs-web,1000000);',
                'Origin: https://www.fengshows.com',
                'Referer: https://www.fengshows.com/',
                'Accept: application/json, text/plain, */*',
                'Accept-Language: zh-CN,zh;q=0.9,en;q=0.8',
                'Connection: close',
            ],
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno    = curl_errno($ch);
        $error    = curl_error($ch);
        curl_close($ch);

        if ($response === false || $errno) {
            $this->log("  API请求错误 ({$errno}): {$error}", "WARN");
            return null;
        }
        if ($httpCode !== 200) {
            $this->log("  API返回HTTP {$httpCode}", "WARN");
            return null;
        }

        // GZIP自动解压
        if (strlen($response) >= 2 && substr($response, 0, 2) === "\x1f\x8b") {
            if (function_exists('gzdecode')) {
                $decoded = @gzdecode($response);
            } else {
                $decoded = @gzinflate(substr($response, 10));
            }
            if ($decoded === false) {
                $this->log("  GZIP解压失败", "WARN");
                return null;
            }
            $response = $decoded;
        }

        // JSON解析 + 非法字符清洗
        $data = json_decode($response, true);
        if ($data === null) {
            $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $response);
            $data = json_decode($cleaned, true);
        }
        if (!is_array($data)) {
            $this->log("  JSON解析失败", "WARN");
            return null;
        }
        return $data;
    }

    private function downloadAllSources() {
        $files = [];
        foreach ($this->config['remote_epg'] as $index => $url) {
            $url = trim($url);
            if (!$url) continue;

            $cacheFile = $this->config['cache_dir'] . 'source_' . $index . '.cache';
            $infoFile = $this->config['cache_dir'] . 'source_' . $index . '.json';

            $this->log("正在下载远程源 " . ($index+1) . "：" . $url);
            $data = download_remote_file($url, $this->config['timeout'], $this->config['retry_times']);

            if ($data && strlen($data) > 1000) {
                file_put_contents($cacheFile, $data);
                $remoteInfo = get_remote_file_info($url, $this->config['timeout']);
                file_put_contents($infoFile, json_encode($remoteInfo));
                $this->log("远程源 " . ($index+1) . " 下载成功，大小：".strlen($data)." 字节");
                $files[] = $cacheFile;
            } else {
                $this->log("远程源 " . ($index+1) . " 下载失败", "ERROR");
            }
        }
        return $files;
    }

    private function replaceChannelXml($xmlStr) {
        $search = array_keys($this->channelReplace);
        $replace = array_values($this->channelReplace);
        return str_replace($search, $replace, $xmlStr);
    }

    private function getXmlReader($filePath)
    {
        $fh = fopen($filePath, 'rb');
        $header = fread($fh, 2);
        fclose($fh);

        $tmpFile = null;
        $reader = new XMLReader();

        if (is_gz_data($header)) {
            $tmpFile = $this->config['tmp_dir'] . uniqid('epg_', true) . '.tmpxml';
            $gzFp = gzopen($filePath, 'r');
            $outFp = fopen($tmpFile, 'wb');
            while (!gzeof($gzFp)) {
                fwrite($outFp, gzread($gzFp, 65536));
            }
            gzclose($gzFp);
            fclose($outFp);
            $openOk = $reader->open($tmpFile, 'UTF-8');
        } else {
            $openOk = $reader->open($filePath, 'UTF-8');
        }

        if(!$openOk){
            $this->log("XMLReader打开失败：{$filePath}", 'ERROR');
            if($tmpFile) @unlink($tmpFile);
            return false;
        }
        return [$reader, $tmpFile];
    }

    private function getChannelDisplayNames(\XMLReader $reader):array
    {
        $names = [];
        $nodeXml = $reader->readOuterXml();
        $dom = new DOMDocument();
        @$dom->loadXML($nodeXml);
        $dnList = $dom->getElementsByTagName('display-name');
        foreach($dnList as $dn){
            $txt = trim($dn->nodeValue);
            if($txt){
                $names[] = tra2sim($txt);
            }
        }
        return $names;
    }

    private function isChannelBlackList(\XMLReader $reader):bool
    {
        $cid = $reader->getAttribute('id');
        $cidSim = trim(tra2sim($cid));
        if(isset($this->blackNameSet[$cidSim])){
            return true;
        }
        $dnArr = $this->getChannelDisplayNames($reader);
        foreach($dnArr as $n){
            if(isset($this->blackNameSet[$n])){
                return true;
            }
        }
        return false;
    }

    private function isChannelMatchWhiteList(\XMLReader $reader):bool
    {
        if(empty($this->whiteNameSet)){
            return true;
        }
        $cid = $reader->getAttribute('id');
        $cidSim = trim(tra2sim($cid));
        if(isset($this->whiteNameSet[$cidSim])){
            return true;
        }
        $dnArr = $this->getChannelDisplayNames($reader);
        foreach($dnArr as $n){
            if(isset($this->whiteNameSet[$n])){
                return true;
            }
        }
        return false;
    }

    public function processAllXml($files) {
        $out = fopen($this->config['output_tmp'], 'w');
        fwrite($out, '<?xml version="1.0" encoding="UTF-8"?>'."\n<tv>\n");

        $this->collectedChannelIds = [];
        $this->programRecords = [];
        $now = time();
        $pastDays = $this->config['keep_past_days'] ?? 2;
        $futureDays = $this->config['keep_future_days'] ?? 7;
        $startTime = $now - ($pastDays * 86400);
        $endTime   = $now + ($futureDays * 86400);

        $this->log("节目时间过滤范围：过去 {$pastDays} 天 ~ 未来 {$futureDays} 天");
        $this->log("起始时间戳：{$startTime}，结束时间戳：{$endTime}");

        $debug = $this->config['debug_print_channels'];
        if($debug){
            echo "\n=====【DEBUG：全部频道列表】=====\n";
        }

        // 第一遍：遍历所有源，收集去重后的频道
        foreach ($files as $fileIdx => $file) {
            if (!file_exists($file) || filesize($file) < 1000) continue;
            $ret = $this->getXmlReader($file);
            if(!$ret) continue;
            list($reader, $tmpFile) = $ret;

            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->name === 'channel') {
                    $this->stat['total_channel']++;
                    $chanId = $reader->getAttribute('id');
                    $dnArr = $this->getChannelDisplayNames($reader);

                    if($debug){
                        echo "ID:【{$chanId}】 | 名称: ".implode(' | ',$dnArr)."\n";
                    }

                    if(isset($this->collectedChannelIds[$chanId])){
                        continue;
                    }

                    if($this->isChannelBlackList($reader)){
                        continue;
                    }
                    if(!$this->isChannelMatchWhiteList($reader)){
                        continue;
                    }

                    $nodeXml = $reader->readOuterXml();
                    $nodeXml = clean_xml_string($nodeXml);
                    $nodeXml = tra2sim($nodeXml);
                    $nodeXml = $this->replaceChannelXml($nodeXml);

                    fwrite($out, $nodeXml."\n");
                    $this->collectedChannelIds[$chanId] = true;
                    $this->stat['pass_channel']++;
                }
            }
            $reader->close();
            if($tmpFile) @unlink($tmpFile);
            libxml_clear_errors();
        }

        $this->log("频道统计：所有源共 {$this->stat['total_channel']} 个，筛选通过 {$this->stat['pass_channel']} 个");
        if($debug) echo "================================\n\n";

        // 第二遍：遍历所有源，收集并过滤节目
        foreach ($files as $fileIdx => $file) {
            if (!file_exists($file) || filesize($file) < 1000) continue;
            $ret = $this->getXmlReader($file);
            if(!$ret) continue;
            list($reader, $tmpFile) = $ret;

            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->name === 'programme') {
                    $this->stat['total_prog']++;
                    $chan = $reader->getAttribute('channel');
                    $start = $reader->getAttribute('start');
                    $stop  = $reader->getAttribute('stop');

                    // 频道匹配校验
                    if (!$chan || !isset($this->collectedChannelIds[$chan])) {
                        $this->stat['skip_chan_not_match']++;
                        continue;
                    }
                    if (!$start || !$stop) {
                        $this->stat['skip_time_invalid']++;
                        continue;
                    }

                    // 时间有效性校验
                    $tsStart = get_programme_timestamp($start);
                    $tsStop  = get_programme_timestamp($stop);
                    if ($tsStart <=0 || $tsStop <=0 || $tsStart >= $tsStop) {
                        $this->stat['skip_time_invalid']++;
                        continue;
                    }

                    // 时间范围校验
                    if ($tsStart < $startTime || $tsStart > $endTime) {
                        $this->stat['skip_time_out_range']++;
                        continue;
                    }

                    // 节目去重校验
                    $key = $chan . '|' . $start . '|' . $stop;
                    if (isset($this->programRecords[$key])) {
                        $this->stat['skip_duplicate']++;
                        continue;
                    }
                    $this->programRecords[$key] = true;

                    // 读取节目XML并做字段转换
                    $progXml = $reader->readOuterXml();

                    // 时区统一转换为东八区
                    $startCst = convertUtcXmltvToCst($start);
                    $stopCst  = convertUtcXmltvToCst($stop);
                    $progXml = preg_replace('#start\s*=\s*["\']'.preg_quote($start, '#').'["\']#', 'start="'.$startCst.'"', $progXml);
                    $progXml = preg_replace('#stop\s*=\s*["\']'.preg_quote($stop, '#').'["\']#', 'stop="'.$stopCst.'"', $progXml);

                    // 频道名称替换，与频道ID保持一致
                    $chanReplaced = isset($this->channelReplace[$chan]) ? $this->channelReplace[$chan] : $chan;
                    $progXml = preg_replace('#channel\s*=\s*["\']'.preg_quote($chan, '#').'["\']#', 'channel="'.$chanReplaced.'"', $progXml);

                    $progXml = clean_xml_string($progXml);
                    $progXml = tra2sim($progXml);
                    fwrite($out, $progXml."\n");
                    $this->stat['write_prog']++;
                }
            }
            $reader->close();
            if($tmpFile) @unlink($tmpFile);
            libxml_clear_errors();
        }

        fwrite($out, "</tv>\n");
        fclose($out);

        // 节目统计日志
        $this->log("节目统计：所有源共 {$this->stat['total_prog']} 个");
        $this->log(" - 频道不匹配跳过：{$this->stat['skip_chan_not_match']}");
        $this->log(" - 时间无效跳过：{$this->stat['skip_time_invalid']}");
        $this->log(" - 超出时间范围：{$this->stat['skip_time_out_range']}");
        $this->log(" - 重复节目跳过：{$this->stat['skip_duplicate']}");
        $this->log(" - 实际写入节目：{$this->stat['write_prog']}");

        // XML合法性校验
        $testDom = new DOMDocument();
        $loadOk = @$testDom->load($this->config['output_tmp'], LIBXML_NOERROR | LIBXML_NOWARNING);
        if (!$loadOk) {
            $this->log("临时XML文件校验失败，放弃压缩输出", "ERROR");
            unlink($this->config['output_tmp']);
            return false;
        }

        // GZIP压缩输出最终文件
        $gzFp = gzopen($this->config['output_gz'], 'wb9');
        $srcFp = fopen($this->config['output_tmp'], 'rb');
        while (!feof($srcFp)) {
            gzwrite($gzFp, fread($srcFp, 65536));
        }
        fclose($srcFp);
        gzclose($gzFp);
        unlink($this->config['output_tmp']);

        // 清理本地采集临时文件
        if ($this->tmpLocalFile && file_exists($this->tmpLocalFile)) {
            @unlink($this->tmpLocalFile);
        }

        $this->log("多源合并完成，最终输出文件：" . $this->config['output_gz']);
        return true;
    }

    public function run() {
        try {
            $this->lock();
            $this->cleanOldCache();
            
            $files = [];
            
            // 步骤1：执行本地API采集（生成临时文件）
            if (!empty($this->config['local_fetch']['enable'])) {
                $localFile = $this->generateLocalEpg();
                if ($localFile) {
                    $files[] = $localFile;
                }
            }
            
            // 步骤2：下载所有远程EPG源
            $remoteFiles = $this->downloadAllSources();
            $files = array_merge($files, $remoteFiles);
            
            if (empty($files)) {
                $this->log("没有任何可用的EPG源文件，任务退出", "ERROR");
                return;
            }
            
            // 步骤3：合并处理所有源，完成后自动清理临时文件
            $this->processAllXml($files);
            $this->log("✅ 全部任务执行完成，最终仅保留 1 个输出文件");
        } catch (Exception $e) {
            $this->log("运行异常：".$e->getMessage(), "ERROR");
        }
    }
}

// ===================== 入口 =====================
if (php_sapi_name() !== 'cli') {
    echo "本脚本仅支持CLI命令行运行！";
    exit;
}

$proc = new EpgProcessor($app_config);
$proc->run();
echo "✅ EPG任务执行结束\n";
?>
