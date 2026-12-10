<?php
error_reporting(0);
ini_set('display_errors', 0);

// ===================== 配置 =====================
$channelId = "绵阳新闻综合频道";
$channelName = "绵阳新闻综合频道";
$saveFileName = "epg_mianyang.xml";
$saveSubDir = "epg_sources"; // 脚本同级子目录

$debug = false;          // 调试开关
$filterAds = false;     // 是否过滤广告：true=过滤，false=保留所有公益广告段

// 以脚本所在目录为基准
$saveDir = __DIR__ . DIRECTORY_SEPARATOR . $saveSubDir . DIRECTORY_SEPARATOR;
$savePath = $saveDir . $saveFileName;

// ===================== 抓取页面（增强版，带重试 + 全套头） =====================
$url = 'http://www.myntv.cn/html/zb/jmd.asp';

$maxRetry = 2;
$html = '';
$httpCode = 0;
for ($retry = 0; $retry <= $maxRetry; $retry++) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
        CURLOPT_HTTPHEADER => [
            'Referer: http://www.myntv.cn/html/zb/jmd.asp',
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
            'Accept-Language: zh-CN,zh;q=0.9',
            'Accept-Encoding: gzip, deflate',
            'Connection: keep-alive',
            'Upgrade-Insecure-Requests: 1',
            'DNT: 1'
        ],
        CURLOPT_ENCODING => 'gzip, deflate',
        CURLOPT_COOKIEJAR => '/tmp/myntv_cookie.txt',
        CURLOPT_COOKIEFILE => '/tmp/myntv_cookie.txt',
    ]);
    $html = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($httpCode === 200 && !empty($html)) {
        break;
    }
    echo "⚠️ 第 {$retry} 次请求失败，code: {$httpCode}, err: {$curlErr}\n";
    sleep(1 + rand(0,2));
}

if ($httpCode != 200 || empty($html)) {
    echo "❌ 页面抓取最终失败，HTTP状态码：{$httpCode}，GitHub 公网 IP 大概率被站点拦截\n";
    exit(1);
}

// 转码：GBK全兼容
$html = mb_convert_encoding($html, 'UTF-8', 'GBK,GB2312,CP936,ASCII');

// ===================== 步骤1：提取7天日期标签 =====================
preg_match_all('/(\d{1,2})月(\d{1,2})日（星期.+?）/', $html, $dateMatches);
$dateList = [];
$year = date('Y');
foreach ($dateMatches[0] as $k => $v) {
    $month = intval($dateMatches[1][$k]);
    $day = intval($dateMatches[2][$k]);
    $dateList[] = DateTime::createFromFormat('Y-m-d', "{$year}-{$month}-{$day}");
}
$dateList = array_slice($dateList, 0, 7);

if ($debug) {
    echo "=== 调试：识别到 " . count($dateList) . " 个日期标签 ===\n";
    foreach ($dateList as $k => $dt) {
        echo "  第" . ($k+1) . "天：" . $dt->format('Y-m-d') . "\n";
    }
    echo "\n";
}

// ===================== 步骤2：HTML转纯文本行 =====================
$html = preg_replace('/<br\s*\/?>/i', "\n", $html);
$html = preg_replace('/<\/p>|<\/div>|<\/li>/i', "\n", $html);

$text = strip_tags($html);
$text = preg_replace("/\r\n|\r/", "\n", $text);
$text = preg_replace("/&nbsp;/", ' ', $text);

$lines = explode("\n", $text);
$lines = array_map('trim', $lines);
$lines = array_filter($lines, function($v){ return $v !== ''; });
$lines = array_values($lines);

// ===================== 步骤3：按天分隔节目块 =====================
$allBlocks = [];
$currentBlock = [];

foreach ($lines as $line) {
    if (preg_match('/^07:00/u', $line) && mb_strpos($line, '绵阳新闻') !== false) {
        if (!empty($currentBlock)) {
            $allBlocks[] = $currentBlock;
        }
        $currentBlock = [$line];
    } else {
        $currentBlock[] = $line;
    }
}
if (!empty($currentBlock)) {
    $allBlocks[] = $currentBlock;
}

// 过滤无效块
$dayBlocks = [];
foreach ($allBlocks as $block) {
    $hasProgram = false;
    foreach ($block as $line) {
        if (preg_match('/^\d{1,2}:\d{2}/u', $line)) {
            $hasProgram = true;
            break;
        }
    }
    if ($hasProgram) {
        $dayBlocks[] = $block;
    }
}
$dayBlocks = array_slice($dayBlocks, 0, 7);

if ($debug) {
    echo "=== 调试：有效节目块 " . count($dayBlocks) . " 个 ===\n";
    foreach ($dayBlocks as $k => $block) {
        echo "  第" . ($k+1) . "天：" . count($block) . " 行\n";
    }
    echo "\n";
}

// ===================== 标题清理函数 =====================
function cleanTitle($title) {
    // 移除页面UI垃圾文字
    $title = str_replace(['上箭头', '拖动条', '下箭头'], '', $title);
    // 合并多余空格
    $title = trim(preg_replace('/\s+/u', ' ', $title));
    return $title;
}

// ===================== 步骤4：逐天解析节目 =====================
$programs = [];

foreach ($dayBlocks as $dayIndex => $dayLines) {
    if (!isset($dateList[$dayIndex])) break;
    $curDate = $dateList[$dayIndex];

    $timeList = [];
    $lastTitle = '';
    $lastStart = null;

    foreach ($dayLines as $line) {
        if (preg_match('/^(\d{1,2}):(\d{2})\s*(.+)$/u', $line, $mat)) {
            // 保存上一个节目
            if ($lastStart !== null && !empty($lastTitle)) {
                $lastTitle = cleanTitle($lastTitle);
                $skip = false;
                if ($filterAds && mb_strpos($lastTitle, '广告') !== false) {
                    $skip = true;
                }
                if (!$skip && !empty($lastTitle)) {
                    $timeList[] = [
                        'start' => $lastStart,
                        'title' => $lastTitle
                    ];
                }
            }

            $hour = intval($mat[1]);
            $minute = intval($mat[2]);
            $lastTitle = trim($mat[3]);

            // 跨天判断
            if ($lastStart !== null) {
                $lastHour = intval($lastStart->format('H'));
                if ($hour < $lastHour) {
                    $itemDate = (clone $curDate)->modify('+1 day');
                } else {
                    $itemDate = clone $curDate;
                }
            } else {
                $itemDate = clone $curDate;
            }

            $lastStart = DateTime::createFromFormat(
                'Y-m-d H:i',
                $itemDate->format('Y-m-d') . sprintf(" %02d:%02d", $hour, $minute)
            );
        } else {
            // 无时间行：合并到上一个标题
            if (!empty($line) && $lastTitle !== '') {
                $lastTitle .= ' ' . $line;
            }
        }
    }

    // 保存当天最后一个节目
    if ($lastStart !== null && !empty($lastTitle)) {
        $lastTitle = cleanTitle($lastTitle);
        $skip = false;
        if ($filterAds && mb_strpos($lastTitle, '广告') !== false) {
            $skip = true;
        }
        if (!$skip && !empty($lastTitle)) {
            $timeList[] = [
                'start' => $lastStart,
                'title' => $lastTitle
            ];
        }
    }

    // 计算结束时间
    $itemCount = count($timeList);
    for ($i = 0; $i < $itemCount; $i++) {
        if ($i < $itemCount - 1) {
            $stopDt = $timeList[$i + 1]['start'];
        } else {
            $stopDt = (clone $timeList[$i]['start'])->modify('+30 minutes');
        }

        $programs[] = [
            'start' => $timeList[$i]['start']->format('YmdHis'),
            'stop'  => $stopDt->format('YmdHis'),
            'title' => $timeList[$i]['title']
        ];
    }

    if ($debug) {
        echo "=== 第" . ($dayIndex+1) . "天（" . $curDate->format('Y-m-d') . "）解析完成：" . count($timeList) . " 条 ===\n";
    }
}

if ($debug) {
    echo "\n=== 调试：总计 " . count($programs) . " 条节目 ===\n";
    echo "=== 凌晨节目预览 ===\n";
    foreach ($programs as $p) {
        $hourStr = substr($p['start'], 8, 2);
        if ($hourStr === '01') {
            echo "  {$p['start']} - {$p['stop']} | {$p['title']}\n";
        }
    }
    echo "\n=== 早间节目预览 ===\n";
    $count = 0;
    foreach ($programs as $p) {
        $hourStr = substr($p['start'], 8, 2);
        if ($hourStr >= '07' && $hourStr <= '09') {
            echo "  {$p['start']} - {$p['stop']} | {$p['title']}\n";
            if (++$count >= 8) break;
        }
    }
    echo "\n";
}

// ===================== 生成XML =====================
$xml = '<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE tv SYSTEM "xmltv.dtd">
<tv generator-info-name="myntv-epg-php" generator-info-url="http://www.myntv.cn/">
  <channel id="'.$channelId.'">
    <display-name lang="zh">'.$channelName.'</display-name>
  </channel>
';

foreach ($programs as $p) {
    $xml .= "  <programme start=\"{$p['start']} +0800\" stop=\"{$p['stop']} +0800\" channel=\"{$channelId}\">
    <title lang=\"zh\">".htmlspecialchars($p['title'], ENT_QUOTES, 'UTF-8')."</title>
  </programme>
";
}

$xml .= '</tv>';

// ===================== 写入文件 =====================
if (!is_dir($saveDir)) {
    mkdir($saveDir, 0755, true);
}

$writeResult = file_put_contents($savePath, $xml);

// ===================== 最终输出 =====================
header('Content-Type: text/plain; charset=utf-8');

if ($debug) {
    echo "\n========== 最终结果 ==========\n";
}

if ($writeResult && count($programs) > 0) {
    echo "✅ EPG 抓取完成！\n";
    echo "📅 共抓取 " . count($dayBlocks) . " 天节目，合计 " . count($programs) . " 条\n";
    echo "📁 文件路径：" . $savePath . "\n";
} else {
    echo "❌ 抓取失败或无节目数据\n";
    echo "   天数：" . count($dayBlocks) . "，节目数：" . count($programs) . "\n";
    if (!$writeResult) echo "   文件写入失败，请检查目录权限\n";
}
?>
