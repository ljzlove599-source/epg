<?php
header("Content-Type:text/plain;charset=utf-8");
date_default_timezone_set('Asia/Shanghai');
/**
 * ====================== 默认配置区（CLI参数会覆盖此处） ======================
 */
$CONFIG = [
    // 节目单抓取范围
    'days_before' => 2,   // 过去N天
    'days_after'  => 0,   // 未来N天
    // 输出文件路径（优先级低于CLI --output-dir）
    'output' => [
        'xmltv_tv'    => __DIR__ . '/epg_sources/epg_shaanxi_tv.xml',
        'xmltv_radio' => __DIR__ . '/xml/epg_shaanxi_fm.xml',
        'm3u_tv'      => __DIR__ . '/m3u/shaanxi_tv.m3u',
        'm3u_radio'   => __DIR__ . '/m3u/shaanxi_fm.m3u',
    ],
    // 生成类型：all / tv / radio
    'generate_type' => 'all',
    // 频道名称别名映射：原始名称 => 自定义新名称，未配置保持原名
    'channel_alias' => [
        '新闻资讯'   => '陕西新闻资讯',
        '都市青春'   => '陕西都市青春',
        '银龄频道'   => '陕西银龄',
        '秦腔频道'   => '陕西秦腔',
        '体育休闲'   => '陕西体育休闲',
        '移动电视'   => '陕西移动电视',
        '影视频道'   => '陕西影视',
        '新闻广播 FM106.6'   => '陕西新闻广播',
        '经济广播-汽车调频 FM89.6'   => '陕西经济广播',
        '交通广播 FM91.6'   => '陕西交通广播',
        '音乐广播 FM98.8'   => '陕西音乐广播',
        '农村广播 AM900'   => '陕西农村广播',
        '青少广播 FM105.5'   => '陕西青少广播',
        '故事广播 FM87.8'   => '陕西故事广播',
        '秦腔广播 FM101.1'   => '陕西秦腔广播',
    ],
    // M3U中远程EPG地址
    'xmltv_remote_url' => '',
    // 请求间隔（微秒）
    'request_interval' => 300000,
];
/** ========================================================================== */
/**
 * CLI 参数解析
 */
if (php_sapi_name() === 'cli') {
    $opts = getopt('hb:a:o:t:', ['help', 'days-before:', 'days-after:', 'output-dir:', 'type:']);
    // 帮助信息
    if (isset($opts['h']) || isset($opts['help'])) {
        echo <<<HELP
陕西广电EPG爬虫 使用说明
========================
用法：php snrtv_epg.php [选项]
选项：
  -h, --help              显示此帮助信息
  -b, --days-before <数字>   抓取过去N天节目单（默认：2）
  -a, --days-after  <数字>   抓取未来N天节目单（默认：0）
  -o, --output-dir   <路径>   指定输出目录（4个生成文件全部放此目录）
  -t, --type         <类型>   生成类型：all（全部）/ tv（仅电视）/ radio（仅广播），默认all
示例：
  # 使用默认配置运行
  php snrtv_epg.php
  # 仅抓取当天，输出到指定目录
  php snrtv_epg.php -b 0 -a 0 -o /www/wwwroot/epg/
  # 只生成电视频道，过去1天+未来7天
  php snrtv_epg.php --type tv --days-before 1 --days-after 7
  # 群晖Docker定时任务示例
  php /app/snrtv_epg.php -o /app/output/ -t all -b 1 -a 3
HELP;
        exit(0);
    }
    // 解析天数
    if (isset($opts['b']) || isset($opts['days-before'])) {
        $val = $opts['b'] ?? $opts['days-before'];
        if (is_numeric($val) && $val >= 0) {
            $CONFIG['days_before'] = intval($val);
        } else {
            fwrite(STDERR, "❌ 参数错误：days-before 必须是非负整数\n");
            exit(1);
        }
    }
    if (isset($opts['a']) || isset($opts['days-after'])) {
        $val = $opts['a'] ?? $opts['days-after'];
        if (is_numeric($val) && $val >= 0) {
            $CONFIG['days_after'] = intval($val);
        } else {
            fwrite(STDERR, "❌ 参数错误：days-after 必须是非负整数\n");
            exit(1);
        }
    }
    // 解析输出目录，覆盖4个输出文件
    if (isset($opts['o']) || isset($opts['output-dir'])) {
        $dir = rtrim($opts['o'] ?? $opts['output-dir'], '/\\');
        $CONFIG['output']['xmltv_tv']    = $dir . '/epg_shaanxi_tv.xml';
        $CONFIG['output']['xmltv_radio'] = $dir . '/epg_shaanxi_fm.xml';
        $CONFIG['output']['m3u_tv']      = $dir . '/shaanxi_tv.m3u';
        $CONFIG['output']['m3u_radio']   = $dir . '/shaanxi_fm.m3u';
    }
    // 解析生成类型
    if (isset($opts['t']) || isset($opts['type'])) {
        $type = strtolower($opts['t'] ?? $opts['type']);
        if (!in_array($type, ['all', 'tv', 'radio'])) {
            fwrite(STDERR, "❌ 参数错误：type 只能是 all / tv / radio\n");
            exit(1);
        }
        $CONFIG['generate_type'] = $type;
    }
}
class SnrtvEpgCrawler
{
    private $config;
    private $cookieJar;
    private $allChannels = [];
    public function __construct(array $config)
    {
        $this->config = $config;
        $this->cookieJar = tempnam(sys_get_temp_dir(), 'snrtv_cookie');
        // 自动创建所有需要的输出目录
        $this->ensureDirectory(dirname($this->config['output']['xmltv_tv']));
        $this->ensureDirectory(dirname($this->config['output']['xmltv_radio']));
        $this->ensureDirectory(dirname($this->config['output']['m3u_tv']));
        $this->ensureDirectory(dirname($this->config['output']['m3u_radio']));
    }
    /**
     * 递归创建目录并校验写入权限
     */
    private function ensureDirectory(string $dir): bool
    {
        if (is_dir($dir)) {
            if (!is_writable($dir)) {
                throw new Exception("目录无写入权限：{$dir}");
            }
            return true;
        }
        if (!mkdir($dir, 0755, true)) {
            throw new Exception("目录创建失败：{$dir}，请检查权限");
        }
        return true;
    }
    private function curlGet(string $url, $referer = ''): string
    {
        $ch = curl_init($url);
        $headers = ['Accept: application/json, text/javascript, */*; q=0.01'];
        if (!empty($referer)) {
            $headers[] = "Referer: {$referer}";
        }
        curl_setopt_array($ch, [
            CURLOPT_TIMEOUT        => 25,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEJAR      => $this->cookieJar,
            CURLOPT_COOKIEFILE     => $this->cookieJar,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36',
            CURLOPT_HTTPHEADER     => $headers
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);
        return $resp ?: '';
    }
    /**
     * AES-CBC ZeroPadding 解密
     */
    private function Undress(string $keyStr, string $ivStr, string $b64Cipher): array
    {
        $cipherRaw = base64_decode($b64Cipher, true);
        if (!$cipherRaw) throw new Exception("Base64解码失败");
        $dec = openssl_decrypt(
            $cipherRaw,
            'aes-128-cbc',
            $keyStr,
            OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
            $ivStr
        );
        if ($dec === false) throw new Exception("AES解密失败：" . openssl_error_string());
        $plainText = rtrim($dec, "\0");
        $data = json_decode($plainText, true);
        if (!is_array($data)) throw new Exception("解密后JSON解析失败");
        return $data;
    }
    /**
     * 应用频道别名映射
     */
    private function applyChannelAlias(string $originName): string
    {
        if (isset($this->config['channel_alias'][$originName])) {
            return $this->config['channel_alias'][$originName];
        }
        return $originName;
    }
    /**
     * 获取电视+广播频道列表，并按生成类型过滤
     */
    public function fetchChannelList()
    {
        $streamJsUrl = "http://toutiao.cnwest.com/static/v1/group/stream.js";
        echo "正在抓取stream.js：{$streamJsUrl}\n";
        $streamCode = $this->curlGet($streamJsUrl, "http://live.snrtv.com/");
        preg_match('/var\s+sTV\s*=\s*"([^"]+)"/', $streamCode, $mTv);
        preg_match('/var\s+sRadio\s*=\s*"([^"]+)"/', $streamCode, $mRadio);
        if (empty($mTv[1]) || empty($mRadio[1])) throw new Exception("无法提取sTV/sRadio");
        $key = substr($mTv[1], 0, 16);
        $iv  = substr($mRadio[1], 0, 16);
        $tvChannels = [];
        $radioChannels = [];
        // 电视频道
        if (in_array($this->config['generate_type'], ['all', 'tv'])) {
            $mapTV = $this->Undress($key, $iv, substr($mTv[1], 16));
            $tvChannels = $mapTV['sxbc'] ?? [];
            echo "✅ 获取电视频道，共 " . count($tvChannels) . " 个\n";
        }
        // 广播频道
        if (in_array($this->config['generate_type'], ['all', 'radio'])) {
            $mapRadio = $this->Undress($key, $iv, substr($mRadio[1], 16));
            $radioGroupKey = isset($mapRadio['sxgb']) ? 'sxgb' : array_key_first($mapRadio);
            $radioChannels = $mapRadio[$radioGroupKey] ?? [];
            echo "✅ 获取广播频道，共 " . count($radioChannels) . " 个\n";
        }
        echo "\n";
        // 统一格式化 + 应用别名
        foreach ($tvChannels as $tag => $ch) {
            $id = "snrtv-tv-{$tag}";
            $displayName = $this->applyChannelAlias($ch['name']);
            $this->allChannels[$id] = [
                'id'       => $id,
                'type'     => 'tv',
                'name'     => $displayName,
                'origin_name' => $ch['name'],
                'm3u8'     => $ch['m3u8'] ?? '',
                'logo'     => $ch['logo'] ?? '',
                'playlist' => $ch['playlist'] ?? '',
                'epg'      => []
            ];
        }
        foreach ($radioChannels as $tag => $ch) {
            $id = "snrtv-radio-{$tag}";
            $displayName = $this->applyChannelAlias($ch['name']);
            $this->allChannels[$id] = [
                'id'       => $id,
                'type'     => 'radio',
                'name'     => $displayName,
                'origin_name' => $ch['name'],
                'm3u8'     => $ch['m3u8'] ?? '',
                'logo'     => $ch['logo'] ?? '',
                'playlist' => $ch['playlist'] ?? '',
                'epg'      => []
            ];
        }
        if (empty($this->allChannels)) {
            throw new Exception("未匹配到任何频道，请检查type参数");
        }
    }
    /**
     * 拉取单频道单日节目
     */
    private function fetchDayEpg($chInfo, string $date): array
    {
        if (empty($chInfo['playlist'])) return [];
        $url = $chInfo['playlist'] . (strpos($chInfo['playlist'], '?') === false ? '?' : '&') . 'date=' . $date;
        $resp = $this->curlGet($url, "http://live.snrtv.com/");
        if (empty($resp)) return [];
        $data = json_decode($resp, true);
        if (!is_array($data)) {
            if (preg_match('/snr_Playlist\s*=\s*(\[[\s\S]*?\]);/', $resp, $match)) {
                $data = json_decode($match[1], true);
            }
        }
        if (!is_array($data)) return [];
        $list = $data;
        if (isset($data['data']) && is_array($data['data'])) $list = $data['data'];
        if (isset($data['list']) && is_array($data['list'])) $list = $data['list'];
        if (!is_array($list) || empty($list)) return [];
        $result = [];
        $prevTs = null;
        foreach ($list as $item) {
            $hm = $item['start'] ?? $item['time'] ?? '';
            $title = trim($item['name'] ?? $item['title'] ?? '');
            if (empty($hm) || empty($title)) continue;
            [$h, $m] = array_map('intval', explode(':', $hm));
            $ts = strtotime("{$date} {$h}:{$m}:00");
            if ($prevTs !== null && $ts < $prevTs) $ts = strtotime("+1 day", $ts);
            $result[] = ['start_ts' => $ts, 'name' => $title];
            $prevTs = $ts;
        }
        $count = count($result);
        for ($i = 0; $i < $count; $i++) {
            $result[$i]['stop_ts'] = isset($result[$i+1]) ? $result[$i+1]['start_ts'] : $result[$i]['start_ts'] + 3600;
        }
        return $result;
    }
    /**
     * 批量抓取多日节目
     */
    public function batchFetchEpg()
    {
        $dates = [];
        for ($i = -$this->config['days_before']; $i <= $this->config['days_after']; $i++) {
            $dates[] = date('Y-m-d', strtotime("{$i} day"));
        }
        echo "📅 抓取日期范围：" . reset($dates) . " 至 " . end($dates) . "（共 " . count($dates) . " 天）\n";
        echo "🎯 生成类型：{$this->config['generate_type']}\n\n";
        foreach ($this->allChannels as $id => &$ch) {
            echo "📡【{$ch['name']}】拉取节目单\n";
            $allEpg = [];
            foreach ($dates as $date) {
                $dayEpg = $this->fetchDayEpg($ch, $date);
                if ($dayEpg) $allEpg = array_merge($allEpg, $dayEpg);
            }
            usort($allEpg, fn($a,$b) => $a['start_ts'] - $b['start_ts']);
            $ch['epg'] = $allEpg;
            echo "   ✅ 共 " . count($allEpg) . " 档节目\n";
            usleep($this->config['request_interval']);
        }
        unset($ch);
        echo "\n";
    }
    /**
     * 生成分开的 XMLTV 文件：tv / radio
     */
    public function buildSeparateXmltv()
    {
        // 电视XML
        $tvPath = $this->config['output']['xmltv_tv'];
        $tvXml = '<?xml version="1.0" encoding="UTF-8"?>
<tv generator-info-name="PHP-SNRTV-EPG-Crawler">';
        // 广播XML
        $radioPath = $this->config['output']['xmltv_radio'];
        $radioXml = '<?xml version="1.0" encoding="UTF-8"?>
<tv generator-info-name="PHP-SNRTV-EPG-Crawler">';

        foreach ($this->allChannels as $id => $ch) {
            $cName = htmlspecialchars($ch['name'], ENT_QUOTES);
            $logo = htmlspecialchars($ch['logo'], ENT_QUOTES);
            $node = "\n<channel id=\"{$id}\">
  <display-name>{$cName}</display-name>
  <icon src=\"{$logo}\"/>
</channel>";
            if ($ch['type'] === 'tv') {
                $tvXml .= $node;
            } else {
                $radioXml .= $node;
            }
        }
        foreach ($this->allChannels as $id => $ch) {
            foreach ($ch['epg'] as $prog) {
                $start = date('YmdHis +0800', $prog['start_ts']);
                $stop  = date('YmdHis +0800', $prog['stop_ts']);
                $title = htmlspecialchars($prog['name'], ENT_QUOTES);
                $node = "\n<programme channel=\"{$id}\" start=\"{$start}\" stop=\"{$stop}\">
  <title>{$title}</title>
</programme>";
                if ($ch['type'] === 'tv') {
                    $tvXml .= $node;
                } else {
                    $radioXml .= $node;
                }
            }
        }
        $tvXml .= "\n</tv>";
        $radioXml .= "\n</tv>";

        if(in_array($this->config['generate_type'],['all','tv'])){
            if (file_put_contents($tvPath, $tvXml) === false) {
                throw new Exception("电视XMLTV写入失败：{$tvPath}");
            }
            echo "✅ 电视XMLTV节目单生成：{$tvPath}\n";
        }
        if(in_array($this->config['generate_type'],['all','radio'])){
            if (file_put_contents($radioPath, $radioXml) === false) {
                throw new Exception("广播XMLTV写入失败：{$radioPath}");
            }
            echo "✅ 广播(FM)XMLTV节目单生成：{$radioPath}\n";
        }
    }
    /**
     * 生成分开 M3U 文件：tv / radio
     */
    public function buildSeparateM3u()
    {
        $tvPath = $this->config['output']['m3u_tv'];
        $radioPath = $this->config['output']['m3u_radio'];

        // 电视m3u
        $tvM3u = "#EXTM3U";
        if (!empty($this->config['xmltv_remote_url'])) {
            $tvM3u .= ' url-tvg="' . htmlspecialchars($this->config['xmltv_remote_url']) . '"';
        }
        $tvM3u .= "\n";
        // 广播m3u
        $radioM3u = "#EXTM3U";
        if (!empty($this->config['xmltv_remote_url'])) {
            $radioM3u .= ' url-tvg="' . htmlspecialchars($this->config['xmltv_remote_url']) . '"';
        }
        $radioM3u .= "\n";

        foreach ($this->allChannels as $id => $ch) {
            if (empty($ch['m3u8'])) continue;
            $name = htmlspecialchars($ch['name']);
            $logo = htmlspecialchars($ch['logo']);
            if ($ch['type'] === 'tv') {
                $tvM3u .= "#EXTINF:-1 tvg-id=\"{$id}\" tvg-name=\"{$name}\" tvg-logo=\"{$logo}\" group-title=\"陕西电视频道\",{$name}\n";
                $tvM3u .= $ch['m3u8'] . "\n\n";
            } else {
                $radioM3u .= "#EXTINF:-1 tvg-id=\"{$id}\" tvg-name=\"{$name}\" tvg-logo=\"{$logo}\" group-title=\"陕西广播电台\",{$name}\n";
                $radioM3u .= $ch['m3u8'] . "\n\n";
            }
        }

        if(in_array($this->config['generate_type'],['all','tv'])){
            if (file_put_contents($tvPath, $tvM3u) === false) {
                throw new Exception("电视M3U写入失败：{$tvPath}");
            }
            echo "✅ 电视M3U播放列表生成：{$tvPath}\n";
        }
        if(in_array($this->config['generate_type'],['all','radio'])){
            if (file_put_contents($radioPath, $radioM3u) === false) {
                throw new Exception("广播(FM)M3U播放列表生成：{$radioPath}");
            }
            echo "✅ 广播(FM)M3U播放列表生成：{$radioPath}\n";
        }
    }
    public function run()
    {
        try {
            $this->fetchChannelList();
            $this->batchFetchEpg();
            $this->buildSeparateXmltv();
            $this->buildSeparateM3u();
            echo "\n🎉 全部任务执行完成！\n";
        } catch (Throwable $e) {
            echo "\n❌ 运行异常：" . $e->getMessage() . "\n";
            exit(1);
        }
    }
}
// 启动
$crawler = new SnrtvEpgCrawler($CONFIG);
$crawler->run();
