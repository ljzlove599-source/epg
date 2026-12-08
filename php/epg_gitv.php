<?php
// gitv.php - 银河 GITV EPG 采集，输出 epg_sources/epg_gitv.xml.gz
declare(strict_types=1);

date_default_timezone_set('Asia/Shanghai');

// ========== 配置 ==========
define('REGION', 'JS_CMCC_CP');
define('CH_FILE', __DIR__ . '/config/gitv_ch.txt');
define('OUT_DIR', __DIR__ . '/epg_sources');
define('OUT_FILE', OUT_DIR . '/epg_gitv.xml.gz');
define('URL_TPL', 'http://live.epg.gitv.tv:29010/chnDayEpg/{region}/{b64}/{date}.json');
define('UA', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');

// 采集几天，例如 [-1,0,1,2] 昨天～后天
$fetchDays = [-1, 0, 1, 2, 3];

// ========== 工具函数 ==========
function mkdirIfNotExists(string $path): void
{
    if (!is_dir($path)) {
        mkdir($path, 0755, true);
    }
}

function normalizeText(string $s): string
{
    $s = trim($s);
    $s = preg_replace('/\s+/u', ' ', $s);
    return $s;
}

function msToBjTime($v): ?DateTime
{
    if (!is_numeric($v)) return null;
    $v = (int)$v;
    if ($v < 1000000000000) {
        $v *= 1000;
    }
    $ts = intdiv($v, 1000);
    try {
        $dt = new DateTime("@$ts", new DateTimeZone('UTC'));
        $dt->setTimezone(new DateTimeZone('Asia/Shanghai'));
        return $dt;
    } catch (Exception $e) {
        return null;
    }
}

function loadChannels(string $file): array
{
    $list = [];
    if (!file_exists($file)) {
        fwrite(STDERR, "频道文件不存在：$file\n");
        return $list;
    }
    $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) continue;
        $parts = explode('|', $line, 3);
        if (count($parts) < 3) continue;
        $tvgid = trim($parts[0]);
        $codeField = trim($parts[1]);
        $disp = trim($parts[2]);
        $list[] = [$tvgid, $codeField, $disp];
    }
    return $list;
}

function getEpgJson(string $region, string $chn, string $date): ?array
{
    $b64 = base64_encode($chn);
    $url = strtr(URL_TPL, [
        '{region}' => $region,
        '{b64}' => $b64,
        '{date}' => $date,
    ]);
    $ctx = stream_context_create([
        'http' => [
            'timeout' => 15,
            'header' => "User-Agent: " . UA . "\r\n",
        ]
    ]);
    try {
        $raw = @file_get_contents($url, false, $ctx);
        if ($raw === false) return null;
        $json = json_decode($raw, true);
        return is_array($json) ? $json : null;
    } catch (Exception $e) {
        fwrite(STDERR, "请求异常 $region:$chn $date: {$e->getMessage()}\n");
        return null;
    }
}

function parsePrograms(?array $json, string $date): array
{
    if (!$json || ($json['code'] ?? '') !== 'A000000') {
        return [];
    }
    $data = $json['data'] ?? [];
    $progs = [];
    foreach ($data as $it) {
        $title = normalizeText((string)($it['title'] ?? ''));
        $start = msToBjTime($it['startTime'] ?? null);
        $stop = msToBjTime($it['endTime'] ?? null);
        if ($title === '' || $start === null) continue;
        $progs[] = [
            'start' => $start,
            'stop' => $stop,
            'title' => $title,
            'cat' => normalizeText((string)($it['tag'] ?? '')),
        ];
    }
    usort($progs, fn($a, $b) => $a['start'] <=> $b['start']);
    $cnt = count($progs);
    for ($i = 0; $i < $cnt; $i++) {
        if ($progs[$i]['stop'] === null) {
            if ($i + 1 < $cnt) {
                $progs[$i]['stop'] = clone $progs[$i + 1]['start'];
            } else {
                $progs[$i]['stop'] = (clone $progs[$i]['start'])->setTime(23, 59, 59);
            }
        }
    }
    return $progs;
}

function formatXmlTvDate(DateTime $dt): string
{
    return $dt->format('YmdHis') . ' +0800';
}

// ========== 主采集 ==========
mkdirIfNotExists(OUT_DIR);
$channels = loadChannels(CH_FILE);
$allEpg = [];

foreach ($channels as [$tvgid, $codeField, $disp]) {
    $cands = [];
    $codeField = strtr($codeField, ['，' => ',']);
    $pieces = explode('/', $codeField);
    foreach ($pieces as $c) {
        $c = trim($c);
        if ($c === '') continue;
        if (str_contains($c, ':')) {
            [$r, $chn] = explode(':', $c, 2);
            $r = trim($r);
            $chn = trim($chn);
        } else {
            $r = REGION;
            $chn = $c;
        }
        $cands[] = [$r, $chn];
    }
    if (empty($cands)) continue;

    $working = null;
    $dayMap = [];
    foreach ($fetchDays as $offset) {
        $dObj = (new DateTime())->modify("$offset day");
        $dateStr = $dObj->format('Ymd');
        $progs = [];

        $order = [];
        if ($working !== null) {
            $order[] = $working;
        }
        foreach ($cands as $item) {
            if ($item !== $working) $order[] = $item;
        }

        foreach ($order as [$r, $chn]) {
            $json = getEpgJson($r, $chn, $dateStr);
            $p = parsePrograms($json, $dateStr);
            if (!empty($p)) {
                if ($working !== [$r, $chn]) {
                    echo "[gitv] $tvgid 命中码: $chn\n";
                    $working = [$r, $chn];
                }
                $progs = $p;
                break;
            }
        }
        $dayMap[$dateStr] = $progs;
    }
    $allEpg[$tvgid] = $dayMap;
}

// ========== 输出 XMLTV ==========
$xml = '<?xml version="1.0" encoding="UTF-8"?>
<tv generator-info-name="gitv-php-epg" generator-info-url="">';

foreach ($allEpg as $tvgid => $dayMap) {
    $xml .= "\n  <channel id=\"" . htmlspecialchars($tvgid) . "\">\n";
    $xml .= "    <display-name>" . htmlspecialchars($tvgid) . "</display-name>\n";
    $xml .= "  </channel>";
    foreach ($dayMap as $progs) {
        foreach ($progs as $prg) {
            $start = formatXmlTvDate($prg['start']);
            $stop = formatXmlTvDate($prg['stop']);
            $title = htmlspecialchars($prg['title']);
            $cat = htmlspecialchars($prg['cat']);
            $xml .= "\n  <programme start=\"$start\" stop=\"$stop\" channel=\"" . htmlspecialchars($tvgid) . "\">";
            $xml .= "\n    <title>$title</title>";
            if ($cat !== '') {
                $xml .= "\n    <category>$cat</category>";
            }
            $xml .= "\n  </programme>";
        }
    }
}
$xml .= "\n</tv>\n";

// gzip 写入
$gz = gzopen(OUT_FILE, 'wb9');
if ($gz === false) {
    fwrite(STDERR, "打开输出文件失败：" . OUT_FILE . "\n");
    exit(1);
}
gzwrite($gz, $xml);
gzclose($gz);
echo "完成，输出：" . OUT_FILE . "\n";
