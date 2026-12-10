<?php
date_default_timezone_set('Asia/Shanghai');

class JstvEpg
{
    const APP_ID     = '3b93c452b851431c8b3a076789ab1e14';
    const APP_SECRET = '9dd4b0400f6e4d558f2b3497d734c2b4';
    const PLATFORM   = '41';
    const BASE_URL   = 'https://live-lizhi.jstv.com';
    const AUTH_HOST  = 'https://api-auth-lizhi.jstv.com';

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
        try {
            return bin2hex(random_bytes(16));
        } catch (Exception $e) {
            return bin2hex(openssl_random_pseudo_bytes(16));
        }
    }

    public function getAccessToken(): string
    {
        if (file_exists($this->cacheFile)) {
            $data = json_decode(file_get_contents($this->cacheFile), true);
            if (!empty($data['token']) && $data['expire'] > time()) {
                echo "[CACHE] 复用缓存Token\n";
                return $data['token'];
            }
            @unlink($this->cacheFile);
        }

        $maxRetry = 2;
        for ($r = 0; $r <= $maxRetry; $r++) {
            try {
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
            } catch (Exception $e) {
                echo "[WARN] 鉴权尝试 {$r} 失败：" . $e->getMessage() . "\n";
                sleep(1);
            }
        }
        throw new Exception("多次重试获取 accessToken 失败");
    }

    protected function httpPost(string $url, string $body, array $headers = []): string
    {
        $maxRetry = 2;
        for ($r = 0; $r <= $maxRetry; $r++) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
            ]);
            $res = curl_exec($ch);
            $err = curl_error($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if (!$err && $code >= 200 && $code < 300 && $res !== false) {
                return $res;
            }
            echo "[WARN] POST 重试 {$r}, code:{$code}, err:{$err}\n";
            sleep(1);
        }
        throw new Exception("curl POST 多次失败");
    }

    protected function httpGet(string $url, array $headers = []): string
    {
        $maxRetry = 2;
        for ($r = 0; $r <= $maxRetry; $r++) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
            ]);
            $res = curl_exec($ch);
            $err = curl_error($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if (!$err && $code >= 200 && $code < 300 && $res !== false) {
                return $res;
            }
            echo "[WARN] GET 重试 {$r}, code:{$code}, err:{$err}\n";
            sleep(1);
        }
        throw new Exception("curl GET 多次失败");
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
        try {
            $token = $this->getAccessToken();
        } catch (Exception $e) {
            echo "[FATAL] 获取 token 失败：" . $e->getMessage() . "\n";
            return [];
        }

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

    public function buildXml(array $programs, string $outputPath): bool
    {
        if (empty($programs)) {
            echo "[WARN] 节目列表为空，跳过写入 XML\n";
            return false;
        }
        $outputPath = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $outputPath);
        $saveDir = dirname($outputPath);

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

        $ok = $dom->save($outputPath);
        if ($ok) {
            echo "\n📁 XML已生成：{$outputPath}\n";
        } else {
            echo "[ERROR] DOM save 写入失败：{$outputPath}\n";
        }
        return $ok;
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

// PHP7 兼容替代 str_starts_with
function php7_starts_with($str, $prefix)
{
    return substr($str, 0, strlen($prefix)) === $prefix;
}

// ===================== 入口启动逻辑 =====================
$client = new JstvEpg();
$outputFile = $client->getDefaultOutputPath();

if (!empty($argv)) {
    foreach ($argv as $arg) {
        if (php7_starts_with($arg, '--out=')) {
            $outputFile = substr($arg, 6);
            break;
        }
    }
}

$programList = $client->buildProgramList();
$writeOk = $client->buildXml($programList, $outputFile);

if ($writeOk) {
    exit(0);
} else {
    exit(1);
}

