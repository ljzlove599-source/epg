<?php
date_default_timezone_set('Asia/Shanghai');

class JstvEpg
{
    const APP_ID     = '3b93c452b851431c8b3a076789ab1e14';
    const APP_SECRET = '9dd4b0400f6e4d558f2b3497d734c2b4';
    const PLATFORM   = '41';
    const BASE_URL   = 'https://live-lizhi.jstv.com';
    const AUTH_HOST  = 'https://api-auth-lizhi.jstv.com';

    // ==========【默认输出路径配置区，可直接修改】==========
    // 示例写法：
    // Windows绝对路径：'D:/epg/jstv.xml'
    // 群晖Linux绝对路径：'/volume1/share/www/epg/jstv.xml'
    // 相对子目录：'epg_output/jstv.xml'
    private string $defaultOutputPath = __DIR__ . DIRECTORY_SEPARATOR . 'epg_sources/epg_jiangsu.xml';

    public array $channels = [
        ['id' => '670', 'name' => '江苏卫视'],
        ['id' => '669', 'name' => '江苏城市'],
        ['id' => '663', 'name' => '江苏综艺'],
        ['id' => '664', 'name' => '江苏影视'],
        ['id' => '668', 'name' => '江苏新闻'],
        ['id' => '666', 'name' => '江苏教育'],
        ['id' => '665', 'name' => '江苏体育休闲'],
        ['id' => '667', 'name' => '优漫卡通'],
        ['id' => '671', 'name' => '江苏国际'],
    ];

    private string $cacheFile;

    public function __construct()
    {
        // token缓存文件放在脚本同目录，跨系统自动分隔符
        $this->cacheFile = __DIR__ . DIRECTORY_SEPARATOR . 'jstv_token.cache';
    }

    protected function calculateTimeStamp(int $tm): string
    {
        $t = [
            255 & $tm,
            (65280 & $tm) >> 8,
            (16711680 & $tm) >> 16,
            (4278190080 & $tm) >> 24
        ];
        foreach ($t as &$v) {
            $v = ((240 & $v) ^ 240) | ((1 + (15 & $v)) & 15);
        }
        unset($v);

        $final = (int32($t[3]))
            | (int32($t[2]) << 8)
            | (int32($t[1]) << 16)
            | (int32($t[0]) << 24);

        return (string)$final;
    }

    protected function random32(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function getAccessToken(): string
    {
        if (file_exists($this->cacheFile)) {
            $data = json_decode(file_get_contents($this->cacheFile), true);
            if (!empty($data['token']) && $data['expire'] > time()) {
                echo "[CACHE] 复用缓存Token\n";
                return $data['token'];
            }
            unlink($this->cacheFile);
        }

        $uuid = $this->random32();
        $path = "/JwtAuth/GetWebToken?AppID=" . self::APP_ID;
        $paramsStr = "appId" . self::APP_ID . "platform" . self::PLATFORM . "uuid" . $uuid;
        $tm = time();
        $signRaw = self::APP_SECRET . $path . $paramsStr . $tm;
        $sign = md5($signRaw);
        $tt = $this->calculateTimeStamp($tm);

        $url = self::AUTH_HOST . $path . "&TT={$tt}&Sign={$sign}";

        $postData = json_encode([
            "appId"    => self::APP_ID,
            "platform" => self::PLATFORM,
            "uuid"     => $uuid
        ]);

        $resp = $this->httpPost($url, $postData, [
            'Content-Type: application/json;charset=utf-8',
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'
        ]);

        $json = json_decode($resp, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception("返回非JSON：" . $resp);
        }

        if (!isset($json['code']) || $json['code'] !== 200) {
            $msg = $json['message'] ?? 'unknown';
            throw new Exception("鉴权失败 code=" . ($json['code'] ?? 'null') . " msg:{$msg}");
        }

        $token = $json['data']['accessToken'];
        file_put_contents($this->cacheFile, json_encode([
            'token'  => $token,
            'expire' => time() + 3600
        ]));
        echo "[GET NEW TOKEN] 获取成功\n";
        return $token;
    }

    protected function httpPost(string $url, string $body, array $headers = []): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
        ]);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($err) throw new Exception("curl错误: {$err}");
        return $res;
    }

    protected function httpGet(string $url, array $headers = []): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
        ]);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($err) throw new Exception("curl error: {$err}");
        return $res;
    }

    public function fetchChannelEpg(string $chanId, string $token): array
    {
        $headers = [
            "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0.0.0 Safari/537.36",
            "Authorization: Bearer {$token}"
        ];
        $query = http_build_query([
            'channelId'      => $chanId,
            'days'           => '6',
            'isNeedTomorrow' => '1',
        ]);
        $url = self::BASE_URL . "/api/Channel/Epg?{$query}";
        $resp = $this->httpGet($url, $headers);

        $json = json_decode($resp, true);
        if (!$json || ($json['code'] ?? -1) !== 200) {
            throw new Exception("频道接口异常 code=" . ($json['code'] ?? 'null') . " msg=" . ($json['message'] ?? ''));
        }
        $epgData = $json['data']['epg'] ?? [];
        echo "[DEBUG] channel {$chanId} epg数组长度：" . count($epgData) . "\n";
        return $epgData;
    }

    public function buildProgramList(): array
    {
        $allPrograms = [];
        $token = $this->getAccessToken();

        foreach ($this->channels as $ch) {
            [$cid, $cname] = [$ch['id'], $ch['name']];
            echo "\n正在抓取：{$cname}\n";
            try {
                $epgDays = $this->fetchChannelEpg($cid, $token);
                $addCount = 0;
                foreach ($epgDays as $dayItem) {
                    $dayPrograms = $dayItem['data'] ?? [];
                    foreach ($dayPrograms as $p) {
                        $startRaw = $p['startTime'] ?? '';
                        $endRaw   = $p['endTime'] ?? '';

                        $startDt = DateTime::createFromFormat('Y-m-d H:i:s', $startRaw, new DateTimeZone('Asia/Shanghai'));
                        $endDt   = DateTime::createFromFormat('Y-m-d H:i:s', $endRaw, new DateTimeZone('Asia/Shanghai'));
                        if (!$startDt || !$endDt) {
                            echo "[WARN] 时间解析失败：start={$startRaw} end={$endRaw}\n";
                            continue;
                        }

                        $allPrograms[] = [
                            'channel_id'   => $cid,
                            'channel_name' => $cname,
                            'title'        => $p['programName'] ?? '',
                            'start'        => $startDt,
                            'stop'         => $endDt,
                        ];
                        $addCount++;
                    }
                }
                echo "✅ {$cname} 抓取完成，本次新增节目：{$addCount} 条\n";
            } catch (Throwable $e) {
                echo "【异常】{$cname}: " . $e->getMessage() . "\n";
            }
            usleep(300000);
        }
        echo "\n【汇总】总共采集节目数量：" . count($allPrograms) . "\n";
        return $allPrograms;
    }

    /**
     * 生成XML文件，自动创建目标目录
     */
    public function buildXml(array $programs, string $outputPath)
    {
        // 统一路径分隔符，兼容Windows/Linux
        $outputPath = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $outputPath);
        $saveDir = dirname($outputPath);

        // 目录不存在自动创建（递归）
        if (!is_dir($saveDir)) {
            mkdir($saveDir, 0755, true);
            echo "[INFO] 自动创建目录：{$saveDir}\n";
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;
        $tv = $dom->createElement('tv');
        $tv->setAttribute('source-info-name', 'JSTV');
        $dom->appendChild($tv);

        foreach ($this->channels as $c) {
            $cid = $c['id'];
            $chanNode = $dom->createElement('channel');
            $chanNode->setAttribute('id', $cid);
            $dispName = $dom->createElement('display-name', htmlspecialchars($c['name']));
            $chanNode->appendChild($dispName);
            $tv->appendChild($chanNode);
        }

        foreach ($programs as $pg) {
            if(trim($pg['title']) === '') continue;
            $progNode = $dom->createElement('programme');
            $progNode->setAttribute('channel', $pg['channel_id']);
            $startStr = $pg['start']->format('YmdHis') . ' +0800';
            $stopStr  = $pg['stop']->format('YmdHis') . ' +0800';
            $progNode->setAttribute('start', $startStr);
            $progNode->setAttribute('stop', $stopStr);
            $titleNode = $dom->createElement('title', htmlspecialchars($pg['title']));
            $progNode->appendChild($titleNode);
            $tv->appendChild($progNode);
        }

        $dom->save($outputPath);
        echo "\n📁 XML已生成：{$outputPath}\n";
    }

    public function getDefaultOutputPath(): string
    {
        return $this->defaultOutputPath;
    }
}

function int32(int $n): int
{
    $n = $n & 0xFFFFFFFF;
    if ($n >= 0x80000000) {
        $n -= 0x100000000;
    }
    return $n;
}

// ===================== 入口启动逻辑 =====================
$client = new JstvEpg();
$outputFile = $client->getDefaultOutputPath();

// 解析CLI启动参数 php jstv.php --out=/xxx/xxx.xml
if (!empty($argv)) {
    foreach ($argv as $arg) {
        if (str_starts_with($arg, '--out=')) {
            $outputFile = substr($arg, 6);
            break;
        }
    }
}

// 清理旧缓存
$cachePath = __DIR__ . DIRECTORY_SEPARATOR . 'jstv_token.cache';
if(file_exists($cachePath)){
    unlink($cachePath);
    echo "清除旧token缓存\n";
}

// 执行采集生成
$programList = $client->buildProgramList();
$client->buildXml($programList, $outputFile);
