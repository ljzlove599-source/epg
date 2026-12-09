<?php
date_default_timezone_set('Asia/Shanghai');

class MiguEpg
{
    /**
     * 输出channel id模式
     * name = 使用频道中文名称（适配旧项目m3u，tvg-id=中文）
     * pid  = 使用咪咕数字pID（新项目）
     */
    private string $channelIdMode = 'pid';

    // 咪咕接口基础域名
    private string $baseUrl = 'https://program-sc.miguvideo.com';
    private int $timeout = 10;
    private int $rateLimit = 5;          // EPG请求限速：每秒最多5次
    private int $maxRetries = 2;

    private bool $filterHotCategory = true;
    private bool $topCctvCategory = true;

    /**
     * 忽略分类名称数组；动态拉取频道后，这些分类下全部频道跳过EPG采集
     * 可自行修改，例如 ['体育','点播']
     */
    private array $ignoreCategories = [];

    // 动态拉取的完整频道列表，运行时填充
    private array $channelList = [];
    // 存储全部节目数据
    private array $allPrograms = [];

    /**
     * 清洗XML非法控制字符，解决DOMDocument Invalid Character Error
     * XML1.0 禁止: 0x00‑0x08,0x0B,0x0C,0x0E‑0x1F
     */
    public static function cleanXmlString(string $str): string
    {
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $str);
    }

    /**
     * CURL GET 请求通用封装（融合B方案：Referer头 + 指数退避重试）
     */
    private function httpGet(string $path): ?array
    {
        $url = $this->baseUrl . $path;
        $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

        for ($i = 0; $i <= $this->maxRetries; $i++) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_TIMEOUT        => $this->timeout,
                CURLOPT_CONNECTTIMEOUT => $this->timeout,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_USERAGENT      => $ua,
                CURLOPT_HTTPHEADER     => [
                    'Accept: application/json, text/plain, */*',
                    'Referer: https://www.miguvideo.com/',
                ],
            ]);
            $resp = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = curl_error($ch);
            curl_close($ch);

            if (!empty($err) || $code != 200) {
                echo "[WARN] 请求失败 {$url} HTTP:{$code} Err:{$err} 重试" . ($i + 1) . "/{$this->maxRetries}\n";
                usleep(500000 * ($i + 1));
                continue;
            }

            $json = json_decode($resp, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                echo "[WARN] JSON解析错误 url={$url}\n";
                usleep(500000 * ($i + 1));
                continue;
            }
            return $json;
        }
        return null;
    }

    /**
     * 步骤1：动态拉取咪咕TV一级分类列表
     */
    public function fetchCategoryList(): array
    {
        $path = '/live/v2/tv-data/1ff892f2b5ab4a79be6e25b69d2f5d05';
        $resp = $this->httpGet($path);
        if (!$resp || !isset($resp['body']['liveList'])) {
            echo "[ERROR] 获取咪咕分类列表失败\n";
            return [];
        }
        $liveList = $resp['body']['liveList'];

        if ($this->filterHotCategory) {
            $liveList = array_filter($liveList, function ($item) {
                return $item['name'] != '热门';
            });
            $liveList = array_values($liveList);
        }

        if ($this->topCctvCategory) {
            usort($liveList, function ($a, $b) {
                if ($a['name'] === '央视') return -1;
                if ($b['name'] === '央视') return 1;
                return 0;
            });
        }
        return $liveList;
    }

    /**
     * 步骤2：根据分类vomsID拉取该分类下全部频道
     */
    public function fetchChannelByCategory(string $vomsID): array
    {
        $path = '/live/v2/tv-data/' . $vomsID;
        $resp = $this->httpGet($path);
        if (!$resp || !isset($resp['body']['dataList'])) {
            return [];
        }
        return $resp['body']['dataList'];
    }

    /**
     * 步骤3：全量动态拉取【分类+频道】，PID唯一去重，保留categoryName
     * 输出格式：[ ['id' => pID, 'name' => 频道名, 'categoryName' =>分类名, 'aliases'=>[]], ... ]
     */
    public function buildDynamicChannelList(): bool
    {
        echo PHP_EOL . "===== 开始动态拉取咪咕全部直播频道列表 =====\n";
        $categories = $this->fetchCategoryList();
        if (empty($categories)) {
            echo "[ERROR] 分类列表为空，无法继续采集EPG\n";
            return false;
        }
        echo "获取到一级分类数量：" . count($categories) . "\n";

        $uniqueMap = [];
        $this->channelList = [];

        foreach ($categories as $cate) {
            $cateName = $cate['name'];
            $vomsID = $cate['vomsID'] ?? '';
            if (empty($vomsID)) {
                echo "[WARN] 分类 {$cateName} vomsID为空，跳过\n";
                continue;
            }
            // 跳过忽略分类
            if (in_array($cateName, $this->ignoreCategories)) {
                echo "[INFO] 分类【{$cateName}】在忽略列表，跳过该分类全部频道\n";
                continue;
            }

            $channels = $this->fetchChannelByCategory($vomsID);
            echo "分类【{$cateName}】获取频道数：" . count($channels) . "\n";

            foreach ($channels as $ch) {
                $pid = trim($ch['pID'] ?? '');
                $name = trim($ch['name'] ?? '');
                if (empty($pid) || empty($name)) {
                    continue;
                }
                // 【优化】仅PID唯一去重，不再用名称+pid
                if (!isset($uniqueMap[$pid])) {
                    $uniqueMap[$pid] = true;
                    $this->channelList[] = [
                        'id'           => $pid,
                        'name'         => self::cleanXmlString($name),
                        'categoryName' => $cateName,
                        'aliases'      => [],
                    ];
                }
            }
            usleep((int)(1000000 / $this->rateLimit));
        }

        echo "===== 动态频道列表构建完成，有效频道总数：" . count($this->channelList) . " =====\n\n";
        return count($this->channelList) > 0;
    }

    /**
     * 抓取单个频道单日EPG节目
     * @param string $provChannelId 咪咕pID
     * @param string $dateStr Ymd
     * @return array
     */
    public function fetchChannelEpg(string $provChannelId, string $dateStr): array
    {
        $path = "/live/v2/tv-programs-data/{$provChannelId}/{$dateStr}";
        $data = $this->httpGet($path);
        if (!$data || !isset($data['code'])) return [];

        if ($data['code'] !== 200) {
            echo "[ERR] EPG API错误 code:{$data['code']} msg:" . ($data['message'] ?? '') . " pid={$provChannelId}\n";
            // 412日期错误直接抛出异常，终止本轮采集
            if ((int)$data['code'] === 412) {
                throw new RuntimeException("咪咕EPG返回412 date is error，传入日期:{$dateStr}，日期非法，请检查脚本日期参数");
            }
            return [];
        }

        if (empty($data['body']['program'])) return [];
        $contentList = $data['body']['program'][0]['content'] ?? [];
        $programs = [];
        foreach ($contentList as $item) {
            $rawTitle = trim($item['contName'] ?? '');
            $title = self::cleanXmlString($rawTitle);
            $startTs = (int)($item['startTime'] / 1000);
            $endTs = (int)($item['endTime'] / 1000);
            if ($startTs <= 0 || $endTs <= $startTs || empty($title)) continue;
            $programs[] = [
                'title' => $title,
                'start' => $startTs,
                'end'   => $endTs,
            ];
        }
        return $programs;
    }

    /**
     * 采集某一天全部频道EPG
     * @param string $targetDate Y-m-d
     */
    public function fetchSingleDate(string $targetDate)
    {
        $ymd = date('Ymd', strtotime($targetDate));
        echo PHP_EOL . "===== 开始采集日期：{$targetDate} ({$ymd}) =====\n";
        foreach ($this->channelList as $ch) {
            $cid = $ch['id'];
            $chName = $ch['name'];
            $cateName = $ch['categoryName'];
            echo "[{$cateName}] {$chName} [pid:{$cid}] ";
            $progs = $this->fetchChannelEpg($cid, $ymd);
            if (!empty($progs)) {
                if (!isset($this->allPrograms[$cid])) {
                    $this->allPrograms[$cid] = [
                        'name'     => $chName,
                        'category' => $cateName,
                        'programs' => [],
                    ];
                }
                $this->allPrograms[$cid]['programs'] = array_merge($this->allPrograms[$cid]['programs'], $progs);
                echo "=> " . count($progs) . "条节目\n";
            } else {
                echo "=> 无节目数据\n";
            }
            // EPG请求限速
            usleep((int)(1000000 / $this->rateLimit));
        }
    }

    /**
     * 批量连续多天采集
     */
    public function batchFetchDays(string $startDate, int $days)
    {
        for ($d = 0; $d < $days; $d++) {
            $current = date('Y-m-d', strtotime("{$startDate} +{$d} day"));
            $this->fetchSingleDate($current);
        }
    }

    /**
     * 时间窗口过滤，裁剪过期节目，控制xml体积
     */
    public function filterByTimeWindow(int $pastDays = 1, int $futureDays = 1): void
    {
        $today = strtotime(date('Y-m-d'));
        $startThreshold = $today - $pastDays * 86400;
        $endThreshold = $today + ($futureDays + 1) * 86400;
        foreach ($this->allPrograms as $cid => &$info) {
            $filtered = [];
            foreach ($info['programs'] as $p) {
                // 节目和窗口有重叠即保留整条节目
                if ($p['end'] > $startThreshold && $p['start'] < $endThreshold) {
                    $filtered[] = $p;
                }
            }
            $info['programs'] = $filtered;
        }
        unset($info);
    }

    /**
     * 获取channel输出id（支持name/pid两种模式）
     */
    private function getOutputChannelId(array $channelInfo): string
    {
        if ($this->channelIdMode === 'pid') {
            return $channelInfo['id'];
        }
        // name模式：输出中文频道名，对齐旧版playback.php
        return $channelInfo['name'];
    }

    /**
     * DOM构建标准XMLTV（双重清洗 cleanXmlString + htmlspecialchars ENT_XML1）
     */
    public function buildXml(): string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;
        $tv = $dom->createElement('tv');
        $tv->setAttribute('generator-info', 'migu_dynamic_epg PHP CLI, dynamic fetch channel list');
        $dom->appendChild($tv);

        // 输出全部channel节点
        foreach ($this->allPrograms as $pid => $info) {
            $chNode = $dom->createElement('channel');
            $outChId = $this->getOutputChannelId([
                'id'   => $pid,
                'name' => $info['name']
            ]);
            $chNode->setAttribute('id', $outChId);
            $safeDisp = htmlspecialchars(self::cleanXmlString($info['name']), ENT_XML1, 'UTF-8');
            $dispName = $dom->createElement('display-name', $safeDisp);
            $chNode->appendChild($dispName);
            $tv->appendChild($chNode);
        }

        // 输出全部programme节目
        foreach ($this->allPrograms as $pid => $info) {
            $outChId = $this->getOutputChannelId([
                'id'   => $pid,
                'name' => $info['name']
            ]);
            foreach ($info['programs'] as $p) {
                $start = date('YmdHis O', $p['start']);
                $stop  = date('YmdHis O', $p['end']);
                $progNode = $dom->createElement('programme');
                $progNode->setAttribute('channel', $outChId);
                $progNode->setAttribute('start', $start);
                $progNode->setAttribute('stop', $stop);
                $safeTitle = htmlspecialchars(self::cleanXmlString($p['title']), ENT_XML1, 'UTF-8');
                $titleNode = $dom->createElement('title', $safeTitle);
                $progNode->appendChild($titleNode);
                $tv->appendChild($progNode);
            }
        }

        $xml = $dom->saveXML();
        // 校验生成xml能否再次解析成功
        $testDom = new DOMDocument();
        if (!$testDom->loadXML($xml)) {
            throw new RuntimeException("生成的XML文档校验失败，文档损坏");
        }
        return $xml;
    }

    /**
     * 原子写入文件：先写临时文件，全部完成rename覆盖正式文件；防止中途崩溃损坏正式xml
     */
    public function saveXmlAtomic(string $filePath): bool
    {
        $filePath = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $filePath);
        $dir = dirname($filePath);
        if (!is_dir($dir)) {
            echo "目录不存在，正在创建：{$dir}\n";
            if (!mkdir($dir, 0755, true)) {
                echo "[ERROR] 创建目录失败: {$dir}\n";
                return false;
            }
        }
        $tmpPath = $filePath . '.tmp';
        try {
            // 判断是否存在有效节目
            $hasAnyProgram = false;
            foreach ($this->allPrograms as $ch) {
                if (!empty($ch['programs'])) {
                    $hasAnyProgram = true;
                    break;
                }
            }
            if (!$hasAnyProgram) {
                throw new RuntimeException("采集结果没有任何EPG节目，拒绝生成空XML文件，防止播放器加载异常");
            }
            $xml = $this->buildXml();
            if (file_put_contents($tmpPath, $xml) === false) {
                throw new RuntimeException("写入临时文件失败：{$tmpPath}");
            }
            // 原子重命名覆盖正式文件
            if (!rename($tmpPath, $filePath)) {
                @unlink($tmpPath);
                throw new RuntimeException("rename临时文件到正式文件失败：{$filePath}");
            }
            echo "\n✅ XML EPG 文件成功输出：{$filePath}\n";
            return true;
        } catch (Throwable $e) {
            @unlink($tmpPath);
            echo "[ERROR] 生成/写入EPG异常：" . $e->getMessage() . "\n";
            return false;
        }
    }

    /**
     * 设置输出channel id模式 name | pid
     */
    public function setChannelIdMode(string $mode): void
    {
        $mode = strtolower(trim($mode));
        if (!in_array($mode, ['name', 'pid'])) {
            throw new InvalidArgumentException("channelIdMode 只能为 name 或 pid");
        }
        $this->channelIdMode = $mode;
    }

    /**
     * 设置需要忽略的分类名称数组
     */
    public function setIgnoreCategories(array $cats): void
    {
        $this->ignoreCategories = array_map('trim', $cats);
    }

    /**
     * 设置EPG请求限速（每秒多少次）
     */
    public function setRateLimit(int $rate): void
    {
        if ($rate <= 0) {
            throw new InvalidArgumentException("rateLimit必须大于0");
        }
        $this->rateLimit = $rate;
    }

    /**
     * 校验目标采集日期是否在合理范围（前后7天），防止传入1970这种无效日期
     */
    public static function validateCrawlDate(string $dateYmd): bool
    {
        $ts = strtotime($dateYmd);
        if ($ts === false) {
            echo "[FATAL] 日期解析失败 strtotime 返回 false，输入={$dateYmd}\n";
            return false;
        }
        $now = time();
        $minTs = $now - 7 * 86400;
        $maxTs = $now + 7 * 86400;
        if ($ts < $minTs || $ts > $maxTs) {
            echo "[FATAL] 采集日期超出允许范围(今天前后7天)，date={$dateYmd} ts={$ts}\n";
            return false;
        }
        return true;
    }

    /**
     * 手动设置频道列表（兼容旧用法）
     */
    public function setChannelList(array $channelList): void
    {
        $this->channelList = $channelList;
    }
}

// ==================== CLI 参数解析 ====================
$options = getopt('', [
    'date::',
    'output::',
    'days::',
    'past::',
    'future::',
    'channel-id-mode::',
    'ignore-cate::',
    'rate-limit::'
]);

// 默认采集3天：昨天、今天、明天
$crawlDays  = isset($options['days']) ? (int)$options['days'] : 3;
$pastDays   = isset($options['past']) ? (int)$options['past'] : 1;
$futureDays = isset($options['future']) ? (int)$options['future'] : 1;

// channel-id-mode: name(默认，适配旧项目) / pid
$channelIdMode = isset($options['channel-id-mode']) ? strtolower(trim($options['channel-id-mode'])) : 'name';

// 忽略分类，多个逗号分割，例：--ignore-cate=体育,点播
$ignoreCateArr = [];
if (!empty($options['ignore-cate'])) {
    $ignoreCateArr = array_map('trim', explode(',', $options['ignore-cate']));
}

// EPG每秒请求限速
$rateLimit = isset($options['rate-limit']) ? (int)$options['rate-limit'] : 5;

// 采集起始日期
if (isset($options['date'])) {
    $crawlDate = $options['date'];
} else {
    $crawlDate = date('Y-m-d', strtotime("-{$pastDays} day"));
}

echo "[DEBUG] 解析得到起始采集日期: {$crawlDate}\n";

// 日期合法性校验，失败直接退出
if (!MiguEpg::validateCrawlDate($crawlDate)) {
    exit(1);
}

// 默认输出路径：项目根目录下 data/xml/epg_migu.xml
$outPath = $options['output'] ?? __DIR__ . DIRECTORY_SEPARATOR . 'epg_sources' . DIRECTORY_SEPARATOR . 'epg_migu.xml';

// 实例化
try {
    $epg = new MiguEpg();
    $epg->setChannelIdMode($channelIdMode);
    $epg->setIgnoreCategories($ignoreCateArr);
    $epg->setRateLimit($rateLimit);

    // 【核心】动态拉取咪咕全部分类与频道列表
    if (!$epg->buildDynamicChannelList()) {
        echo "[FATAL] 动态拉取频道列表失败，程序终止\n";
        exit(1);
    }

    // 开始批量采集EPG
    if ($crawlDays > 1) {
        $epg->batchFetchDays($crawlDate, $crawlDays);
    } else {
        $epg->fetchSingleDate($crawlDate);
    }

    // 时间窗口过滤
    $epg->filterByTimeWindow($pastDays, $futureDays);

    // 原子保存xml
    if (!$epg->saveXmlAtomic($outPath)) {
        exit(1);
    }
    exit(0);
} catch (Throwable $e) {
    echo "[FATAL] 程序异常终止：" . $e->getMessage() . "\n";
    exit(1);
}
