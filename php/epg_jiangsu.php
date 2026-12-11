<?php
date_default_timezone_set('Asia/Shanghai');

class JstvEpg
{
    const APP_ID     = '3b93c452b851431c8b3a076789ab1e14';
    const APP_SECRET = '9dd4b0400f6e4d558f2b3497d734c2b4';
    const PLATFORM   = '41';
    const BASE_URL   = 'https://live-lizhi.jstv.com';
    const AUTH_HOST  = 'https://api-auth-lizhi.jstv.com';
    const UA         = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';

    private string $defaultOutputPath = __DIR__ . DIRECTORY_SEPARATOR . 'epg_sources/epg_jiangsu.xml';
    private bool $debug;

    public array $channels = [
        ['id' => '670', 'name' => '江苏卫视'],
        ['id' => '676', 'name' => '江苏卫视4K'],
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

    public function __construct(bool $debug = false)
    {
        $this->debug = $debug;
        $this->cacheFile = __DIR__ . DIRECTORY_SEPARATOR . 'jstv_token.cache';
    }

    protected function logDebug(string $msg): void
    {
        if ($this->debug) {
            echo $msg . "\n";
        }
    }

    protected function flattenForSign($value): string
    {
        if (is_array($value)) {
            if (array_keys($value) !== range(0, count($value) - 1)) {
                ksort($value);
            }
            $out = '';
            foreach ($value as $k => $v) {
                if (!is_int($k)) {
                    $out .= $k;
                }
                $out .= $this->flattenForSign($v);
            }
            return $out;
        }
        return (string)$value;
    }

    protected function encodeTimestamp(int $seconds): string
    {
        $bytes = [
            $seconds & 0xff,
            ($seconds >> 8) & 0xff,
            ($seconds >> 16) & 0xff,
            ($seconds >> 24) & 0xff,
        ];
        foreach ($bytes as &$b) {
            $b = (($b & 0xf0) ^ 0xf0) | ((($b & 0x0f) + 1) & 0x0f);
        }
        unset($b);
        $finalUint = $bytes[3] | ($bytes[2] << 8) | ($bytes[1] << 16) | ($bytes[0] << 24);
        $finalInt32 = $finalUint & 0xFFFFFFFF;
        if ($finalInt32 >= 0x80000000) {
            $finalInt32 -= 0x100000000;
        }
        return (string)$finalInt32;
    }

    protected function random32(): string
    {
        return bin2hex(random_bytes(16));
    }

    protected function getTokenExpiry(string $token): int
    {
        $parts = explode('.', $token);
        if (count($parts) < 2) return 0;
        $payloadRaw = $parts[1];
        $payloadRaw = strtr($payloadRaw, '-_', '+/');
        $payloadRaw = base64_decode($payloadRaw, true);
        if ($payloadRaw === false) return 0;
        $payload = json_decode($payloadRaw, true);
        if (!$payload || !isset($payload['exp'])) return 0;
        return (int)$payload['exp'] * 1000;
    }

    protected function httpPost(string $url, string $body, array $headers = []): array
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
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($err) throw new Exception("curl错误: {$err}");
        return ['body' => $res, 'httpCode' => $httpCode];
    }

    public function getAccessToken(): string
    {
        $nowMs = (int)(microtime(true) * 1000);
        $skewMs = 2 * 60 * 1000;

        if (file_exists($this->cacheFile)) {
            $data = json_decode(file_get_contents($this->cacheFile), true);
            if (!empty($data['token']) && isset($data['expiresAt']) && $data['expiresAt'] > ($nowMs + $skewMs)) {
                $this->logDebug("[CACHE] 复用缓存Token");
                return $data['token'];
            }
            unlink($this->cacheFile);
        }

        $uuid = $this->random32();
        $seconds = (int)floor($nowMs / 1000);
        $body = [
            'platform' => self::PLATFORM,
            'uuid'     => $uuid,
            'appId'    => self::APP_ID,
        ];
        $path = "/JwtAuth/GetWebToken?AppID=" . self::APP_ID;
        $signSource = self::APP_SECRET . $path . $this->flattenForSign($body) . $seconds;
        $sign = md5($signSource);
        $tt = $this->encodeTimestamp($seconds);
        $url = self::AUTH_HOST . $path . "&TT={$tt}&Sign={$sign}";

        $this->logDebug("\n[DEBUG REQ] URL={$url}");
        $this->logDebug("[DEBUG REQ] signSource={$signSource}");
        $this->logDebug("[DEBUG REQ] TT={$tt}, sign={$sign}");

        $respRet = $this->httpPost($url, json_encode($body), [
            'Content-Type: application/json;charset=utf-8',
            'User-Agent: ' . self::UA,
        ]);
        $resp = $respRet['body'];
        $httpCode = $respRet['httpCode'];
        $this->logDebug("[DEBUG RESP] HTTP_CODE={$httpCode}, RAW_BODY={$resp}");

        $json = json_decode($resp, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception("返回不是合法JSON，原始响应：" . var_export($resp, true));
        }

        if (!isset($json['code']) || $json['code'] !== 200) {
            $msg = isset($json['message']) ? $json['message'] : 'unknown';
            throw new Exception("鉴权失败 code=" . var_export($json['code'] ?? null, true) . " msg:{$msg}");
        }

        $token = $json['data']['accessToken'];
        $expiresAt = $this->getTokenExpiry($token);
        if ($expiresAt <= 0) {
            $expiresAt = $nowMs + 8 * 60 * 1000;
        }
        file_put_contents($this->cacheFile, json_encode([
            'token'      => $token,
            'expiresAt'  => $expiresAt,
        ]));
        $this->logDebug("[GET NEW TOKEN] 获取成功");
        return $token;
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
            "User-Agent: " . self::UA,
            "Accept: application/json",
            "Authorization: Bearer {$token}"
        ];
        $query = http_build_query([
            'channelId'      => $chanId,
            'days'           => '6',
            'isNeedTomorrow' => '0',
        ]);
        $url = self::BASE_URL . "/api/Channel/Epg?{$query}";
        $resp = $this->httpGet($url, $headers);

        $json = json_decode($resp, true);
        if (!$json || (isset($json['code']) && $json['code'] !== 200)) {
            throw new Exception("频道接口异常 code=" . (isset($json['code']) ? $json['code'] : 'null') . " msg=" . (isset($json['message']) ? $json['message'] : ''));
        }
        $epgData = isset($json['data']['epg']) ? $json['data']['epg'] : [];
        $this->logDebug("[DEBUG] channel {$chanId} epg数组长度：" . count($epgData));
        return $epgData;
    }

    public function fetchChannelEpgWithRetry(string $chanId, string &$token): array
    {
        try {
            return $this->fetchChannelEpg($chanId, $token);
        } catch (Exception $e) {
            if (strpos($e->getMessage(), '401') !== false) {
                $this->logDebug("[RETRY] 令牌401失效，重新获取token");
                unlink($this->cacheFile);
                $token = $this->getAccessToken();
                return $this->fetchChannelEpg($chanId, $token);
            }
            throw $e;
        }
    }

    public function buildProgramList(): array
    {
        $allPrograms = [];
        $token = $this->getAccessToken();

        foreach ($this->channels as $ch) {
            $cid = $ch['id'];
            $cname = $ch['name'];
            $this->logDebug("\n正在抓取：{$cname}");
            try {
                $epgDays = $this->fetchChannelEpgWithRetry($cid, $token);
                $addCount = 0;
                foreach ($epgDays as $dayItem) {
                    $dayPrograms = isset($dayItem['data']) ? $dayItem['data'] : [];
                    foreach ($dayPrograms as $p) {
                        $startRaw = isset($p['startTime']) ? $p['startTime'] : '';
                        $endRaw   = isset($p['endTime']) ? $p['endTime'] : '';

                        $startDt = DateTime::createFromFormat('Y-m-d H:i:s', $startRaw, new DateTimeZone('Asia/Shanghai'));
                        $endDt   = DateTime::createFromFormat('Y-m-d H:i:s', $endRaw, new DateTimeZone('Asia/Shanghai'));
                        if (!$startDt || !$endDt) {
                            $this->logDebug("[WARN] 时间解析失败：start={$startRaw} end={$endRaw}");
                            continue;
                        }

                        $allPrograms[] = [
                            'channel_id'   => $cid,
                            'channel_name' => $cname,
                            'title'        => isset($p['programName']) ? $p['programName'] : '',
                            'start'        => $startDt,
                            'stop'         => $endDt,
                        ];
                        $addCount++;
                    }
                }
                $this->logDebug("✅ {$cname} 抓取完成，本次新增节目：{$addCount} 条");
            } catch (Throwable $e) {
                echo "【异常】{$cname}: " . $e->getMessage() . "\n";
            }
            usleep(300000);
        }
        $this->logDebug("\n【汇总】总共采集节目数量：" . count($allPrograms));
        return $allPrograms;
    }

    public function buildXml(array $programs, string $outputPath)
    {
        $outputPath = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $outputPath);
        $saveDir = dirname($outputPath);

        if (!is_dir($saveDir)) {
            mkdir($saveDir, 0755, true);
            $this->logDebug("[INFO] 自动创建目录：{$saveDir}");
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
            if (trim($pg['title']) === '') continue;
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
        $this->logDebug("\n📁 XML已生成：{$outputPath}");
    }

    public function getDefaultOutputPath(): string
    {
        return $this->defaultOutputPath;
    }
}

if (!function_exists('str_starts_with')) {
    function str_starts_with($haystack, $needle)
    {
        return (string)$needle !== '' && strpos($haystack, $needle) === 0;
    }
}

// ========== 配置区 ==========
$debug = false; // true=输出调试日志，false=静默定时任务模式
// ============================

$client = new JstvEpg($debug);
$outputFile = $client->getDefaultOutputPath();

if (!empty($argv)) {
    foreach ($argv as $arg) {
        if (str_starts_with($arg, '--out=')) {
            $outputFile = substr($arg, 6);
            break;
        }
        if ($arg === '--debug') {
            $debug = true;
            $client = new JstvEpg(true);
        }
    }
}

try {
    $programList = $client->buildProgramList();
    $client->buildXml($programList, $outputFile);
} catch (Exception $e) {
    echo "\n【致命错误】" . $e->getMessage() . "\n";
    exit(1);
}


