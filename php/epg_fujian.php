<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Shanghai');
/**
 * FJTV福建电视台+广播电台 EPG爬虫 + 直播源M3U生成 v1.7.1
 * 修复：广播EPG接口Referer路径不匹配问题，现已正常抓取节目单
 * PHP7全兼容 / SSL证书修复 / Windows/群晖/宝塔多环境适配
 */
class FJTV_EPG
{
    // ========== 电视频道配置 ==========
    public const CHANNELS = [
        "zhpd" => [
            "id" => "665248990102917120",
            "name" => "福建综合频道",
            "xml_id" => "fjtv-zhpd",
            "path" => "zhpd"
        ],
        "xwpd" => [
            "id" => "665248914378952704",
            "name" => "福建新闻频道",
            "xml_id" => "fjtv-xwpd",
            "path" => "xwpd"
        ],
        "dspd" => [
            "id" => "665248752898248704",
            "name" => "福建文旅·体育频道",
            "xml_id" => "fjtv-wlty",
            "path" => "dspd"
        ],
        "sepd" => [
            "id" => "665248553475870720",
            "name" => "福建少儿频道",
            "xml_id" => "fjtv-sepd",
            "path" => "sepd"
        ],
        "setv" => [
            "id" => "665248966136664064",
            "name" => "东南卫视",
            "xml_id" => "fjtv-setv",
            "path" => "setv"
        ],
        "hxws" => [
            "id" => "665248523855695872",
            "name" => "海峡卫视",
            "xml_id" => "fjtv-hxws",
            "path" => "hxws"
        ]
    ];

    // ========== 广播频道配置（path对应真实页面路径） ==========
    public const RADIO_CHANNELS = [
        "xwgb" => [
            "id" => "665247887399424000",
            "name" => "福建新闻广播",
            "freq" => "FM103.6",
            "xml_id" => "fjtv-radio-xwgb",
            "path" => "fm1036"
        ],
        "dngb" => [
            "id" => "665247519068229632",
            "name" => "东南广播",
            "freq" => "AM585",
            "xml_id" => "fjtv-radio-dngb",
            "path" => "am585"
        ],
        "jjgb" => [
            "id" => "665247815009931264",
            "name" => "福建经济广播",
            "freq" => "FM96.1",
            "xml_id" => "fjtv-radio-jjgb",
            "path" => "fm961"
        ],
        "jtgb" => [
            "id" => "665247838078603264",
            "name" => "福建交通广播",
            "freq" => "FM100.7",
            "xml_id" => "fjtv-radio-jtgb",
            "path" => "fm1007"
        ],
        "dsgb" => [
            "id" => "665247862439120896",
            "name" => "福建都市广播",
            "freq" => "FM98.7",
            "xml_id" => "fjtv-radio-dsgb",
            "path" => "fm987"
        ]
    ];

    // ========== 全局基础配置 ==========
    public const API_KEY = "877a9ba7a98f75b90a9d49f53f15a858";
    public const BASE64_KEY = "NjhhMDRiODE3N2JkYzllNWUxNmE4OWU2Nzc3YTdiNjY=";
    public const VERSION = "1.7.1-RADIO-EPG-FIX";
    public const BASE_URL = "https://live.fjtv.net";
    public const RADIO_BASE_URL = "https://radio.fjtv.net";

    // ========== 输出路径独立配置 ==========
    public const DEFAULT_OUTPUT_DIR = __DIR__ . DIRECTORY_SEPARATOR . "epg_sources";

    // 电视输出配置
    public const XML_OUTPUT_DIR = '';// XML专属输出目录，相对目录__DIR__ . DIRECTORY_SEPARATOR . 'xml';绝对路径'/volume1/iptv/m3u';留空则使用公共目录
    public const XML_OUTPUT_FILENAME = "epg_fujian_tv.xml";
    public const TV_M3U_OUTPUT_DIR = __DIR__ . DIRECTORY_SEPARATOR . 'm3u';  // M3U专属输出目录，留空则使用公共目录
    public const TV_M3U_OUTPUT_FILENAME = "fjtv_tv.m3u";

    // 广播输出配置
    public const RADIO_M3U_OUTPUT_DIR = __DIR__ . DIRECTORY_SEPARATOR . 'm3u';  // M3U专属输出目录，留空则使用公共目录
    public const RADIO_M3U_OUTPUT_FILENAME = "fjtv_fm.m3u";
    public const RADIO_XML_OUTPUT_DIR = __DIR__ . DIRECTORY_SEPARATOR . 'xml';
    public const RADIO_XML_OUTPUT_FILENAME = "epg_fujian_fm.xml";

    // ========== 日期范围配置 ==========
    public const DEFAULT_PAST_DAYS = 1;      // 默认抓取过去N天（不含今天）
    public const DEFAULT_FUTURE_DAYS = 0;    // 默认抓取未来N天（不含今天）
    public const MAX_PAST_DAYS = 7;          // 最大允许抓取过去天数
    public const MAX_FUTURE_DAYS = 7;        // 最大允许抓取未来天数
    public const MAX_ALLOW_DAYS = 7;         // 旧模式单批次最大天数

    // ========== EPG解析配置 ==========
    public const HTML_SCHEDULE_NODE_ID = "liveSchedule";
    public const DEFAULT_PROGRAM_END_MIN = 5;
    public const TIME_ZONE_OFFSET = "+0800";
    public const XML_CATEGORY = "综合";
    public const RADIO_CATEGORY = "广播";
    public const GENERATOR_NAME = "久久";
    public const TITLE_BLACKLIST = ["当前直播", "广告", "导视", "预告片", "稍后播出", "滚动字幕"];

    // ========== 请求配置 ==========
    public const UA = "Mozilla/120.0.0.0 Chrome/120.0";
    public const MAX_RETRY = 3;
    public const CONNECT_TIMEOUT = 5;
    public const TOTAL_TIMEOUT = 12;
    public const DEBUG = false;

    // ========== 内部属性 ==========
    private string $cookieJar;
    private string $lockFile;
    private bool $skipSslVerify;
    private bool $quietMode;
    private ?DOMXPath $xpathCache = null;
    private array $stat = [
        'total_channel' => 0,
        'total_program' => 0,
        'fetch_fail_channel' => 0,
        'start_time' => 0
    ];

    public function __construct(array $config = [])
    {
        date_default_timezone_set('Asia/Shanghai');
        $this->skipSslVerify = $config['skip_ssl_verify'] ?? false;
        $this->quietMode = $config['quiet'] ?? false;
        $pid = getmypid();
        $randStr = bin2hex(random_bytes(4));
        $this->cookieJar = tempnam(sys_get_temp_dir(), 'fjtv_' . $pid . '_' . $randStr . '_cookie');
        chmod($this->cookieJar, 0600);
        $this->lockFile = sys_get_temp_dir() . "/fjtv_epg_lock.pid";

        register_shutdown_function(function () {
            if (file_exists($this->cookieJar)) unlink($this->cookieJar);
            if (file_exists($this->lockFile) && file_get_contents($this->lockFile) == getmypid()) unlink($this->lockFile);
            $this->xpathCache = null;
            gc_collect_cycles();
        });

        // 初始化电视和广播站点Cookie
        $this->curlRequest(self::BASE_URL . "/dspd/", [], 'GET', [], 1, 0);
        $this->curlRequest(self::RADIO_BASE_URL . "/fm1036/", [], 'GET', [], 1, 0);
        $this->stat['start_time'] = microtime(true);
    }

    public function checkLock(): bool
    {
        if (!file_exists($this->lockFile)) {
            file_put_contents($this->lockFile, getmypid());
            return true;
        }
        $lockPid = (int)file_get_contents($this->lockFile);
        if ($lockPid > 0 && function_exists('posix_kill') && posix_kill($lockPid, 0)) {
            $this->log("error", "检测到已有爬虫进程(PID:{$lockPid})正在运行，禁止并发执行");
            return false;
        }
        file_put_contents($this->lockFile, getmypid());
        return true;
    }

    private function getSignHeaders(): array
    {
        $ts = (int)time();
        $raw = self::API_KEY . "&" . self::BASE64_KEY . "&" . self::VERSION . "&" . $ts;
        $sign = md5($raw);
        if (self::DEBUG) $this->log("debug", "签名原始串:{$raw} | MD5:{$sign}");
        return [
            "X-API-TIMESTAMP" => (string)$ts,
            "X-API-KEY" => self::API_KEY,
            "X-AUTH-TYPE" => "md5",
            "X-API-VERSION" => self::VERSION,
            "X-API-SIGNATURE" => $sign,
        ];
    }

    /**
     * 通用CURL请求，PHP7兼容，SSL可配置
     */
    private function curlRequest(string $url, array $headers = [], string $method = 'GET', array $query = [], int $retry = self::MAX_RETRY, int $minContentLen = 50): string
    {
        $fullHeaders = array_merge([
            "User-Agent: " . self::UA,
            "Accept-Language: zh-CN,zh;q=0.9",
            "Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8",
            "Connection: keep-alive"
        ], $headers);

        if (!empty($query)) {
            $queryStr = http_build_query($query);
            $url .= (strpos($url, '?') !== false ? '&' : '?') . $queryStr;
        }

        $delay = 1;
        for ($i = 0; $i < $retry; $i++) {
            $ch = curl_init();
            $curlOpts = [
                CURLOPT_URL => $url,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $fullHeaders,
                CURLOPT_COOKIEJAR => $this->cookieJar,
                CURLOPT_COOKIEFILE => $this->cookieJar,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
                CURLOPT_TIMEOUT => self::TOTAL_TIMEOUT,
                CURLOPT_RETURNTRANSFER => true,
            ];

            if ($this->skipSslVerify) {
                $curlOpts[CURLOPT_SSL_VERIFYPEER] = false;
                $curlOpts[CURLOPT_SSL_VERIFYHOST] = 0;
            } else {
                $curlOpts[CURLOPT_SSL_VERIFYPEER] = true;
                $curlOpts[CURLOPT_SSL_VERIFYHOST] = 2;
            }

            curl_setopt_array($ch, $curlOpts);
            if (self::DEBUG) $this->log("debug", "请求地址: {$url}");

            $resp = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            $downLen = curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
            curl_close($ch);

            if ($err || $code >= 400 || ($minContentLen > 0 && $downLen > 0 && $downLen < $minContentLen)) {
                if ($i >= $retry - 1) {
                    throw new Exception(sprintf("请求失败，重试%d次用尽，错误：%s 状态码：%d 响应长度：%d", $retry, $err, $code, $downLen));
                }
                $this->log("warn", "请求异常，{$delay}s后重试，剩余：" . (self::MAX_RETRY - $i - 1));
                sleep($delay);
                $delay *= 2;
                continue;
            }
            return (string)$resp;
        }
        throw new Exception("超出最大重试次数");
    }

    private function parseHtml(string $html): DOMDocument
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $loadOpts = LIBXML_COMPACT | LIBXML_NOBLANKS;
        $dom->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'), $loadOpts);
        libxml_clear_errors();
        if (!$dom->documentElement) {
            throw new Exception("HTML解析失败，页面为空或损坏");
        }
        return $dom;
    }

    private function getXPath(DOMDocument $dom): DOMXPath
    {
        if (!$this->xpathCache || $this->xpathCache->document !== $dom) {
            $this->xpathCache = new DOMXPath($dom);
        }
        return $this->xpathCache;
    }

    private function getElementById(DOMDocument $dom, string $id): ?DOMElement
    {
        $node = $dom->getElementById($id);
        return $node instanceof DOMElement ? $node : null;
    }

    private function findLiByTimeClass(DOMElement $parent): array
    {
        $list = [];
        $xpath = $this->getXPath($parent->ownerDocument);
        $liNodes = $xpath->query(".//li", $parent);
        foreach ($liNodes as $node) {
            if ($node instanceof DOMElement) $list[] = $node;
        }
        return $list;
    }

    private function validateDate(string $date): bool
    {
        return DateTime::createFromFormat('Y-m-d', $date) !== false;
    }

    // ==================== 电视EPG抓取 ====================
    public function fetch(string $channelCode, string $dateStr): array
    {
        if (!array_key_exists($channelCode, self::CHANNELS)) throw new Exception("无效电视频道编码：{$channelCode}");
        if (!$this->validateDate($dateStr)) throw new Exception("日期格式错误，必须 Y-m-d");

        $chConf = self::CHANNELS[$channelCode];
        $apiUrl = self::BASE_URL . "/m2o/program_switch.php";
        $signHeaders = $this->getSignHeaders();
        $reqHeaders = [
            "Referer: " . self::BASE_URL . "/" . $chConf['path'] . "/",
            "X-Requested-With: XMLHttpRequest"
        ];
        foreach ($signHeaders as $k => $v) $reqHeaders[] = "{$k}: {$v}";

        $queryParams = [
            "channel_id" => $chConf["id"],
            "dates" => $dateStr,
            "shownums" => "7"
        ];

        $html = $this->curlRequest($apiUrl, $reqHeaders, 'GET', $queryParams);
        $dom = $this->parseHtml($html);
        $programs = [];
        $schedNode = $this->getElementById($dom, self::HTML_SCHEDULE_NODE_ID);

        if (!$schedNode) {
            $this->log("warn", "频道{$chConf['name']}未找到节目列表节点");
            return [
                "channel" => $chConf["name"],
                "xml_id" => $chConf["xml_id"],
                "date" => $dateStr,
                "programs" => []
            ];
        }

        $liList = $this->findLiByTimeClass($schedNode);
        $xpath = $this->getXPath($dom);
        foreach ($liList as $li) {
            $timeSpan = $xpath->query(".//span[contains(@class, 'time')]", $li)->item(0);
            if (!$timeSpan) continue;

            $timeText = trim($timeSpan->textContent);
            $fullText = trim($li->textContent);
            $title = str_replace($timeText, "", $fullText);
            $title = trim($title);

            $skip = false;
            foreach (self::TITLE_BLACKLIST as $word) {
                if (strpos($title, $word) !== false) {
                    $skip = true;
                    break;
                }
            }
            if ($skip || mb_strlen($title) < 2) continue;

            $programs[] = [$timeText, $title];
        }
        $this->stat['total_channel']++;
        $this->stat['total_program'] += count($programs);
        return [
            "channel" => $chConf["name"],
            "xml_id" => $chConf["xml_id"],
            "date" => $dateStr,
            "programs" => $programs
        ];
    }

    // ==================== 电视直播源抓取 ====================
    public function fetchTvStream(string $channelCode): array
    {
        if (!array_key_exists($channelCode, self::CHANNELS)) throw new Exception("无效电视频道编码：{$channelCode}");
        $chConf = self::CHANNELS[$channelCode];
        $apiUrl = self::BASE_URL . "/m2o/channel/channel_info.php";

        $signHeaders = $this->getSignHeaders();
        $reqHeaders = [
            "Referer: " . self::BASE_URL . "/" . $chConf['path'] . "/",
            "X-Requested-With: XMLHttpRequest"
        ];
        foreach ($signHeaders as $k => $v) $reqHeaders[] = "{$k}: {$v}";

        $queryParams = ["channel_id" => $chConf["id"]];
        $resp = $this->curlRequest($apiUrl, $reqHeaders, 'GET', $queryParams, self::MAX_RETRY, 10);
        $data = json_decode($resp, true);

        if (!is_array($data) || empty($data[0]) || !is_array($data[0])) {
            throw new Exception("频道{$chConf['name']}直播源接口返回格式异常");
        }

        $info = $data[0];
        $streamUrl = isset($info['m3u8']) ? trim($info['m3u8']) : '';
        $logoUrl = isset($info['logo_url']) ? trim($info['logo_url']) : '';
        $channelName = isset($info['name']) ? trim($info['name']) : $chConf['name'];

        if (empty($streamUrl)) {
            throw new Exception("频道{$chConf['name']}未获取到有效直播地址");
        }

        return [
            "code" => $channelCode,
            "name" => $channelName,
            "xml_id" => $chConf['xml_id'],
            "logo" => $logoUrl,
            "m3u8" => $streamUrl,
            "type" => "tv"
        ];
    }

    // ==================== 广播直播源抓取 ====================
    public function fetchRadioStream(string $radioCode): array
    {
        if (!array_key_exists($radioCode, self::RADIO_CHANNELS)) throw new Exception("无效广播频道编码：{$radioCode}");
        $chConf = self::RADIO_CHANNELS[$radioCode];
        $apiUrl = self::RADIO_BASE_URL . "/m2o/channel/channel_info.php";

        $signHeaders = $this->getSignHeaders();
        $reqHeaders = [
            "Referer: " . self::RADIO_BASE_URL . "/" . $chConf['path'] . "/",
            "X-Requested-With: XMLHttpRequest"
        ];
        foreach ($signHeaders as $k => $v) $reqHeaders[] = "{$k}: {$v}";

        $queryParams = ["channel_id" => $chConf["id"]];
        $resp = $this->curlRequest($apiUrl, $reqHeaders, 'GET', $queryParams, self::MAX_RETRY, 10);
        $data = json_decode($resp, true);

        if (!is_array($data) || empty($data[0]) || !is_array($data[0])) {
            throw new Exception("广播{$chConf['name']}直播源接口返回格式异常");
        }

        $info = $data[0];
        $streamUrl = isset($info['m3u8']) ? trim($info['m3u8']) : '';
        $logoUrl = isset($info['logo_url']) ? trim($info['logo_url']) : '';
        $channelName = isset($info['name']) ? trim($info['name']) : $chConf['name'];

        if (empty($streamUrl)) {
            throw new Exception("广播{$chConf['name']}未获取到有效直播地址");
        }

        return [
            "code" => $radioCode,
            "name" => $channelName . (isset($chConf['freq']) ? " " . $chConf['freq'] : ""),
            "xml_id" => $chConf['xml_id'],
            "logo" => $logoUrl,
            "m3u8" => $streamUrl,
            "type" => "radio"
        ];
    }

    // ==================== 广播EPG抓取（已修复Referer路径） ====================
    public function fetchRadioEpg(string $radioCode, string $dateStr): array
    {
        if (!array_key_exists($radioCode, self::RADIO_CHANNELS)) throw new Exception("无效广播频道编码：{$radioCode}");
        if (!$this->validateDate($dateStr)) throw new Exception("日期格式错误，必须 Y-m-d");

        $chConf = self::RADIO_CHANNELS[$radioCode];
        $apiUrl = self::RADIO_BASE_URL . "/m2o/program_switch.php";
        $signHeaders = $this->getSignHeaders();
        $reqHeaders = [
            "Referer: " . self::RADIO_BASE_URL . "/" . $chConf['path'] . "/",
            "X-Requested-With: XMLHttpRequest"
        ];
        foreach ($signHeaders as $k => $v) $reqHeaders[] = "{$k}: {$v}";

        $queryParams = [
            "channel_id" => $chConf["id"],
            "dates" => $dateStr,
            "shownums" => "7"
        ];

        $html = $this->curlRequest($apiUrl, $reqHeaders, 'GET', $queryParams);
        $dom = $this->parseHtml($html);
        $programs = [];
        $schedNode = $this->getElementById($dom, self::HTML_SCHEDULE_NODE_ID);

        if (!$schedNode) {
            $this->log("warn", "广播{$chConf['name']}未找到节目列表节点");
            return [
                "channel" => $chConf["name"],
                "xml_id" => $chConf["xml_id"],
                "date" => $dateStr,
                "programs" => []
            ];
        }

        $liList = $this->findLiByTimeClass($schedNode);
        $xpath = $this->getXPath($dom);
        foreach ($liList as $li) {
            $timeSpan = $xpath->query(".//span[contains(@class, 'time')]", $li)->item(0);
            if (!$timeSpan) continue;

            $timeText = trim($timeSpan->textContent);
            $fullText = trim($li->textContent);
            $title = str_replace($timeText, "", $fullText);
            $title = trim($title);

            $skip = false;
            foreach (self::TITLE_BLACKLIST as $word) {
                if (strpos($title, $word) !== false) {
                    $skip = true;
                    break;
                }
            }
            if ($skip || mb_strlen($title) < 2) continue;

            $programs[] = [$timeText, $title];
        }

        return [
            "channel" => $chConf["name"],
            "xml_id" => $chConf["xml_id"],
            "date" => $dateStr,
            "programs" => $programs
        ];
    }

    // ==================== XML EPG 通用写入方法 ====================
    public function xmlOpenStream(string $savePath, array $channelList, string $sourceName): mixed
    {
        $saveDir = dirname($savePath);
        if (!is_dir($saveDir)) {
            mkdir($saveDir, 0755, true);
            chmod($saveDir, 0755);
        }
        if (!is_writable($saveDir)) throw new Exception("输出目录无写入权限：{$saveDir}");
        $handle = fopen($savePath, 'wb');
        if (!$handle) throw new Exception("文件打开失败：{$savePath}");

        fwrite($handle, '<?xml version="1.0" encoding="UTF-8"?>' . PHP_EOL);
        fwrite($handle, sprintf('<tv generator-info-name="%s" source-info-name="%s">' . PHP_EOL,
            htmlspecialchars(self::GENERATOR_NAME, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($sourceName, ENT_QUOTES, 'UTF-8')));

        $written = [];
        foreach ($channelList as $info) {
            $xmlId = $info['xml_id'];
            if (isset($written[$xmlId])) continue;
            $written[$xmlId] = true;
            fwrite($handle, sprintf('  <channel id="%s">' . PHP_EOL, htmlspecialchars($xmlId, ENT_QUOTES, 'UTF-8')));
            fwrite($handle, sprintf('    <display-name lang="zh">%s</display-name>' . PHP_EOL, htmlspecialchars($info['name'], ENT_QUOTES, 'UTF-8')));
            fwrite($handle, '  </channel>' . PHP_EOL);
        }
        return $handle;
    }

    public function xmlWriteProgram(mixed $handle, array $epg, string $category): void
    {
        $xmlChannelId = $epg["xml_id"];
        $channelName = $epg["channel"];
        $programList = $epg["programs"];
        $progTotal = count($programList);
        if ($progTotal === 0) return;

        $baseDate = DateTime::createFromFormat('Y-m-d', $epg["date"]);
        foreach ($programList as $idx => $item) {
            [$timeStr, $title] = $item;
            if (!preg_match('/^(\d{1,2}):(\d{1,2})(:\d{1,2})?$/', $timeStr, $match)) continue;
            $h = (int)$match[1];
            $m = (int)$match[2];
            $s = isset($match[3]) ? (int)ltrim($match[3], ':') : 0;

            $startDt = (clone $baseDate);
            if ($h >= 24) {
                $startDt->modify("+1 day");
                $h -= 24;
            }
            $startDt->setTime($h, $m, $s);

            if ($idx + 1 < $progTotal) {
                [$nextTime] = $programList[$idx + 1];
                preg_match('/^(\d{1,2}):(\d{1,2})/', $nextTime, $nextMatch);
                $nh = (int)$nextMatch[1];
                $nm = (int)$nextMatch[2];

                $stopDt = (clone $baseDate);
                if ($nh * 60 + $nm < $h * 60 + $m || $nh >= 24) {
                    $stopDt->modify("+1 day");
                }
                if ($nh >= 24) $nh -= 24;
                $stopDt->setTime($nh, $nm, 0);
            } else {
                $stopDt = (clone $startDt);
                $stopDt->modify(sprintf("+%d minutes", self::DEFAULT_PROGRAM_END_MIN));
            }

            $fmt = 'YmdHis ' . self::TIME_ZONE_OFFSET;
            $startStr = $startDt->format($fmt);
            $stopStr = $stopDt->format($fmt);
            $safeTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
            $safeDesc = htmlspecialchars("{$channelName} - {$title}", ENT_QUOTES, 'UTF-8');
            $safeCat = htmlspecialchars($category, ENT_QUOTES, 'UTF-8');
            $safeCid = htmlspecialchars($xmlChannelId, ENT_QUOTES, 'UTF-8');

            $progXml = sprintf(
                '  <programme start="%s" stop="%s" channel="%s">' . PHP_EOL .
                '    <title lang="zh">%s</title>' . PHP_EOL .
                '    <desc lang="zh">%s</desc>' . PHP_EOL .
                '    <category lang="zh">%s</category>' . PHP_EOL .
                '  </programme>' . PHP_EOL,
                $startStr, $stopStr, $safeCid, $safeTitle, $safeDesc, $safeCat
            );
            fwrite($handle, $progXml);
        }
    }

    public function xmlCloseStream(mixed $handle): void
    {
        fwrite($handle, '</tv>' . PHP_EOL);
        fclose($handle);
    }

    // ==================== M3U 通用写入方法 ====================
    public function m3uOpenStream(string $savePath): mixed
    {
        $saveDir = dirname($savePath);
        if (!is_dir($saveDir)) {
            mkdir($saveDir, 0755, true);
            chmod($saveDir, 0755);
        }
        if (!is_writable($saveDir)) throw new Exception("M3U输出目录无写入权限：{$saveDir}");
        $handle = fopen($savePath, 'wb');
        if (!$handle) throw new Exception("M3U文件打开失败：{$savePath}");
        fwrite($handle, '#EXTM3U' . PHP_EOL . PHP_EOL);
        return $handle;
    }

    public function m3uWriteChannel(mixed $handle, array $channelInfo): void
    {
        if (empty($channelInfo['m3u8'])) return;
        $name = htmlspecialchars($channelInfo['name'], ENT_QUOTES, 'UTF-8');
        $logo = htmlspecialchars($channelInfo['logo'], ENT_QUOTES, 'UTF-8');
        $xmlId = htmlspecialchars($channelInfo['xml_id'], ENT_QUOTES, 'UTF-8');
        $isRadio = isset($channelInfo['type']) && $channelInfo['type'] === 'radio';

        $extinf = sprintf(
            '#EXTINF:-1 tvg-id="%s" tvg-name="%s" tvg-logo="%s"%s,%s' . PHP_EOL,
            $xmlId, $name, $logo,
            $isRadio ? ' radio="true"' : '',
            $name
        );
        fwrite($handle, $extinf);
        fwrite($handle, $channelInfo['m3u8'] . PHP_EOL . PHP_EOL);
    }

    public function m3uCloseStream(mixed $handle): void
    {
        fclose($handle);
    }

    /** PHP7兼容日志 */
    public function log(string $level, string $msg): void
    {
        if ($this->quietMode && $level !== 'error') return;
        if (!self::DEBUG && $level === 'debug') return;

        $icon = 'ℹ️';
        if ($level === 'info') $icon = '✅';
        elseif ($level === 'warn') $icon = '⚠️';
        elseif ($level === 'error') $icon = '❌';
        elseif ($level === 'debug') $icon = '🔍';

        $time = date('Y-m-d H:i:s');
        echo sprintf("[%s][%s] %s %s" . PHP_EOL, $time, strtoupper($level), $icon, $msg);
    }

    public function printStat(): void
    {
        if ($this->quietMode) return;
        $cost = round(microtime(true) - $this->stat['start_time'], 2);
        $this->log("info", "==================== 抓取统计 ====================");
        $this->log("info", "总抓取频道数：{$this->stat['total_channel']}");
        $this->log("info", "有效节目总数：{$this->stat['total_program']}");
        $this->log("info", "抓取失败频道：{$this->stat['fetch_fail_channel']}");
        $this->log("info", "总耗时：{$cost} 秒");
        $this->log("info", "==================================================");
    }

    public function __destruct()
    {
        $this->xpathCache = null;
        gc_collect_cycles();
    }

    /**
     * 路径标准化（PHP7兼容）
     */
    public static function resolveOutputPath(string $fullPath, string $customDir, string $baseDir, string $defaultFilename): string
    {
        if (!empty($fullPath)) {
            return self::normalizePath($fullPath);
        }
        if (!empty($customDir)) {
            $dir = self::normalizeDir($customDir);
            return $dir . DIRECTORY_SEPARATOR . $defaultFilename;
        }
        $baseDir = self::normalizeDir($baseDir);
        return $baseDir . DIRECTORY_SEPARATOR . $defaultFilename;
    }

    private static function normalizePath(string $inputPath): string
    {
        if (self::isAbsolutePath($inputPath)) {
            $dir = dirname($inputPath);
            $realDir = realpath($dir) ?: $dir;
            return $realDir . DIRECTORY_SEPARATOR . basename($inputPath);
        }
        $realDir = realpath(dirname($inputPath)) ?: dirname($inputPath);
        return $realDir . DIRECTORY_SEPARATOR . basename($inputPath);
    }

    private static function normalizeDir(string $dir): string
    {
        if (self::isAbsolutePath($dir)) {
            return realpath($dir) ?: rtrim($dir, '/\\');
        }
        return realpath($dir) ?: rtrim($dir, '/\\');
    }

    private static function isAbsolutePath(string $path): bool
    {
        return strpos($path, '/') === 0 || preg_match('/^[A-Za-z]:\\\\/', $path);
    }

    public static function parseStartDate(string $input): string
    {
        if (preg_match('/^-?\d+$/', $input)) {
            $offset = (int)$input;
            return date('Y-m-d', strtotime("{$offset} day"));
        }
        if (self::validateDateStatic($input)) {
            return $input;
        }
        throw new Exception("日期参数格式错误：支持 -1/-2/0 或 Y-m-d 格式");
    }

    public static function validateDateStatic(string $date): bool
    {
        return DateTime::createFromFormat('Y-m-d', $date) !== false;
    }
}

// ==================== CLI 入口 ====================
try {
    $opts = getopt('', [
        'date:',
        'days::',
        'past::',
        'future::',
        'channel::',
        'radio-channel::',
        'output::',
        'output-dir::',
        'xml-output::',
        'xml-output-dir::',
        'tv-m3u-output::',
        'tv-m3u-output-dir::',
        'radio-m3u-output::',
        'radio-m3u-output-dir::',
        'radio-xml-output::',
        'radio-xml-output-dir::',
        'ssl-skip',
        'tv-only',
        'radio-only',
        'no-tv',
        'no-radio',
        'no-m3u',
        'help',
        'quiet'
    ]);

    if (isset($opts['help'])) {
        echo <<<HELP
FJTV 福建电视台+广播电台 EPG爬虫 + 直播源M3U生成 v1.7.1
广播EPG接口已修复，可正常抓取节目单

===== 日期范围参数 =====
  --past N         抓取过去N天（不含今天，最大7天）
  --future N       抓取未来N天（不含今天，最大7天）
  --date val       指定起始日期 0=今天 -1=昨天 / 2026-07-27
  --days [1-7]     配合--date使用，连续抓取天数

===== 输出路径参数 =====
  --output-dir             公共输出根目录
  --xml-output             电视EPG XML完整路径
  --xml-output-dir         电视EPG XML专属目录
  --tv-m3u-output          电视M3U完整路径
  --tv-m3u-output-dir      电视M3U专属目录
  --radio-xml-output       广播EPG XML完整路径
  --radio-xml-output-dir   广播EPG XML专属目录
  --radio-m3u-output       广播M3U完整路径
  --radio-m3u-output-dir   广播M3U专属目录

===== 功能开关 =====
  --channel code   仅抓取指定电视频道
  --radio-channel code 仅抓取指定广播频道
  --tv-only        仅处理电视频道
  --radio-only     仅处理广播频道
  --no-tv          不处理电视频道
  --no-radio       不处理广播频道
  --no-m3u         不生成M3U直播源
  --quiet          静默模式
  --help           查看帮助

===== 示例 =====
  # 全量抓取（电视+广播 EPG+M3U）
  php fjtv_epg.php

  # 仅广播频道：EPG+M3U
  php fjtv_epg.php --radio-only

  # 仅电视EPG，过去3天+未来1天
  php fjtv_epg.php --past 3 --future 1 --no-radio --no-m3u
HELP;
        exit(0);
    }

    // 初始化爬虫
    $runConfig = [
        'skip_ssl_verify' => true,
        'quiet' => isset($opts['quiet'])
    ];
    $scraper = new FJTV_EPG($runConfig);

    if (!$scraper->checkLock()) exit(2);

    // 公共输出目录
    $baseOutputDir = isset($opts['output-dir']) ? $opts['output-dir'] : FJTV_EPG::DEFAULT_OUTPUT_DIR;
    if (!is_dir($baseOutputDir)) {
        mkdir($baseOutputDir, 0755, true);
        chmod($baseOutputDir, 0755);
    }
    $baseOutputDir = realpath($baseOutputDir);

    // 运行模式
    $processTv = !isset($opts['no-tv']) && !isset($opts['radio-only']);
    $processRadio = !isset($opts['no-radio']) && !isset($opts['tv-only']);
    $generateM3u = !isset($opts['no-m3u']);

    // 频道过滤
    $targetTvChannels = FJTV_EPG::CHANNELS;
    if (isset($opts['channel'])) {
        $filterTv = trim($opts['channel']);
        if (isset($targetTvChannels[$filterTv])) {
            $targetTvChannels = [$filterTv => $targetTvChannels[$filterTv]];
        } else {
            $scraper->log("error", "无效电视频道编码");
            exit(1);
        }
    }

    $targetRadioChannels = FJTV_EPG::RADIO_CHANNELS;
    if (isset($opts['radio-channel'])) {
        $filterRadio = trim($opts['radio-channel']);
        if (isset($targetRadioChannels[$filterRadio])) {
            $targetRadioChannels = [$filterRadio => $targetRadioChannels[$filterRadio]];
        } else {
            $scraper->log("error", "无效广播频道编码");
            exit(1);
        }
    }

    // 生成日期列表
    $dateList = [];
    if (isset($opts['date'])) {
        $dateInput = $opts['date'];
        $targetDate = FJTV_EPG::parseStartDate($dateInput);
        $inputDays = isset($opts['days']) ? (int)$opts['days'] : 1;
        $fetchDays = min($inputDays, FJTV_EPG::MAX_ALLOW_DAYS);
        for ($d = 0; $d < $fetchDays; $d++) {
            $dateList[] = date('Y-m-d', strtotime("{$targetDate} +{$d} day"));
        }
        $scraper->log("info", "日期模式：起始{$targetDate}，共{$fetchDays}天");
    } else {
        $pastDays = isset($opts['past']) ? (int)$opts['past'] : FJTV_EPG::DEFAULT_PAST_DAYS;
        $futureDays = isset($opts['future']) ? (int)$opts['future'] : FJTV_EPG::DEFAULT_FUTURE_DAYS;
        $pastDays = max(0, min($pastDays, FJTV_EPG::MAX_PAST_DAYS));
        $futureDays = max(0, min($futureDays, FJTV_EPG::MAX_FUTURE_DAYS));
        for ($i = -$pastDays; $i <= $futureDays; $i++) {
            $dateList[] = date('Y-m-d', strtotime("{$i} day"));
        }
        $totalDays = count($dateList);
        $scraper->log("info", "日期范围：过去{$pastDays}天 + 今天 + 未来{$futureDays}天，共{$totalDays}天");
    }

    // ==================== 电视模块 ====================
    if ($processTv) {
        $scraper->log("info", "===== 开始处理电视频道 =====");

        // 电视EPG
        $xmlFullPath = isset($opts['xml-output']) ? $opts['xml-output'] : (isset($opts['output']) ? $opts['output'] : '');
        $xmlCustomDir = isset($opts['xml-output-dir']) ? $opts['xml-output-dir'] : FJTV_EPG::XML_OUTPUT_DIR;
        $xmlOutputFile = FJTV_EPG::resolveOutputPath($xmlFullPath, $xmlCustomDir, $baseOutputDir, FJTV_EPG::XML_OUTPUT_FILENAME);
        $scraper->log("info", "电视EPG输出路径：{$xmlOutputFile}");

        $xmlHandle = $scraper->xmlOpenStream($xmlOutputFile, $targetTvChannels, "福建电视台");
        $hasTvEpg = false;

        foreach ($dateList as $loopDate) {
            $scraper->log("info", "--- 抓取日期：{$loopDate} ---");
            foreach ($targetTvChannels as $code => $conf) {
                try {
                    $epgItem = $scraper->fetch($code, $loopDate);
                    if (!empty($epgItem['programs'])) {
                        $scraper->xmlWriteProgram($xmlHandle, $epgItem, FJTV_EPG::XML_CATEGORY);
                        $hasTvEpg = true;
                        $scraper->log("info", sprintf("%-14s | %2d 个节目", $epgItem["channel"], count($epgItem["programs"])));
                    } else {
                        $scraper->log("warn", sprintf("%-14s | 当日无节目", $epgItem["channel"]));
                    }
                } catch (Exception $e) {
                    $scraper->log("error", "频道 {$code} EPG抓取失败：" . $e->getMessage());
                    $scraper->stat['fetch_fail_channel']++;
                }
            }
        }
        $scraper->xmlCloseStream($xmlHandle);

        if ($hasTvEpg) {
            $fileSize = filesize($xmlOutputFile);
            $scraper->log("info", "电视EPG XML保存成功，大小：{$fileSize}字节");
        } else {
            @unlink($xmlOutputFile);
            $scraper->log("warn", "无电视EPG数据，已删除空文件");
        }

        // 电视M3U
        if ($generateM3u) {
            $tvM3uFull = isset($opts['tv-m3u-output']) ? $opts['tv-m3u-output'] : '';
            $tvM3uDir = isset($opts['tv-m3u-output-dir']) ? $opts['tv-m3u-output-dir'] : FJTV_EPG::TV_M3U_OUTPUT_DIR;
            $tvM3uFile = FJTV_EPG::resolveOutputPath($tvM3uFull, $tvM3uDir, $baseOutputDir, FJTV_EPG::TV_M3U_OUTPUT_FILENAME);
            $scraper->log("info", "电视M3U输出路径：{$tvM3uFile}");

            $m3uHandle = $scraper->m3uOpenStream($tvM3uFile);
            $tvCount = 0;
            foreach ($targetTvChannels as $code => $conf) {
                try {
                    $streamInfo = $scraper->fetchTvStream($code);
                    $scraper->m3uWriteChannel($m3uHandle, $streamInfo);
                    $tvCount++;
                    $scraper->log("info", sprintf("%-14s | 直播源获取成功", $streamInfo["name"]));
                } catch (Exception $e) {
                    $scraper->log("error", "频道 {$code} 直播源获取失败：" . $e->getMessage());
                }
            }
            $scraper->m3uCloseStream($m3uHandle);

            if ($tvCount > 0) {
                $scraper->log("info", "电视M3U生成成功，共 {$tvCount} 个频道");
            } else {
                @unlink($tvM3uFile);
                $scraper->log("warn", "无有效电视直播源，已删除空文件");
            }
        }
    }

    // ==================== 广播模块 ====================
    if ($processRadio) {
        $scraper->log("info", "===== 开始处理广播频道 =====");

        // 广播EPG
        $radioXmlFull = isset($opts['radio-xml-output']) ? $opts['radio-xml-output'] : '';
        $radioXmlDir = isset($opts['radio-xml-output-dir']) ? $opts['radio-xml-output-dir'] : FJTV_EPG::RADIO_XML_OUTPUT_DIR;
        $radioXmlFile = FJTV_EPG::resolveOutputPath($radioXmlFull, $radioXmlDir, $baseOutputDir, FJTV_EPG::RADIO_XML_OUTPUT_FILENAME);
        $scraper->log("info", "广播EPG输出路径：{$radioXmlFile}");

        $xmlHandle = $scraper->xmlOpenStream($radioXmlFile, $targetRadioChannels, "福建广播电台");
        $hasRadioEpg = false;

        foreach ($dateList as $loopDate) {
            $scraper->log("info", "--- 抓取日期：{$loopDate} ---");
            foreach ($targetRadioChannels as $code => $conf) {
                try {
                    $epgItem = $scraper->fetchRadioEpg($code, $loopDate);
                    if (!empty($epgItem['programs'])) {
                        $scraper->xmlWriteProgram($xmlHandle, $epgItem, FJTV_EPG::RADIO_CATEGORY);
                        $hasRadioEpg = true;
                        $scraper->log("info", sprintf("%-14s | %2d 个节目", $epgItem["channel"], count($epgItem["programs"])));
                    } else {
                        $scraper->log("warn", sprintf("%-14s | 当日无节目", $epgItem["channel"]));
                    }
                } catch (Exception $e) {
                    $scraper->log("error", "广播 {$code} EPG抓取失败：" . $e->getMessage());
                }
            }
        }
        $scraper->xmlCloseStream($xmlHandle);

        if ($hasRadioEpg) {
            $fileSize = filesize($radioXmlFile);
            $scraper->log("info", "广播EPG XML保存成功，大小：{$fileSize}字节");
        } else {
            @unlink($radioXmlFile);
            $scraper->log("warn", "无广播EPG数据，已删除空文件");
        }

        // 广播M3U
        if ($generateM3u) {
            $radioM3uFull = isset($opts['radio-m3u-output']) ? $opts['radio-m3u-output'] : '';
            $radioM3uDir = isset($opts['radio-m3u-output-dir']) ? $opts['radio-m3u-output-dir'] : FJTV_EPG::RADIO_M3U_OUTPUT_DIR;
            $radioM3uFile = FJTV_EPG::resolveOutputPath($radioM3uFull, $radioM3uDir, $baseOutputDir, FJTV_EPG::RADIO_M3U_OUTPUT_FILENAME);
            $scraper->log("info", "广播M3U输出路径：{$radioM3uFile}");

            $m3uHandle = $scraper->m3uOpenStream($radioM3uFile);
            $radioCount = 0;
            foreach ($targetRadioChannels as $code => $conf) {
                try {
                    $streamInfo = $scraper->fetchRadioStream($code);
                    $scraper->m3uWriteChannel($m3uHandle, $streamInfo);
                    $radioCount++;
                    $scraper->log("info", sprintf("%-14s | 直播源获取成功", $streamInfo["name"]));
                } catch (Exception $e) {
                    $scraper->log("error", "广播 {$code} 直播源获取失败：" . $e->getMessage());
                }
            }
            $scraper->m3uCloseStream($m3uHandle);

            if ($radioCount > 0) {
                $scraper->log("info", "广播M3U生成成功，共 {$radioCount} 个频率");
            } else {
                @unlink($radioM3uFile);
                $scraper->log("warn", "无有效广播直播源，已删除空文件");
            }
        }
    }

    if ($processTv) {
        $scraper->printStat();
    }
    gc_collect_cycles();
} catch (Throwable $globalErr) {
    echo PHP_EOL . "【全局致命错误】" . $globalErr->getMessage() . PHP_EOL;
    exit(1);
}
?>
