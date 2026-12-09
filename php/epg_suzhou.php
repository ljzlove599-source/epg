<?php
/**
 * 苏州 电视 + 广播 EPG 爬虫（PHP优化版 - 一周完整节目，电视广播分开输出）
 */
error_reporting(E_ALL);
ini_set('display_errors', 1);
date_default_timezone_set('Asia/Shanghai');

// ==============================================
// 🎯 【全局配置区 - 全部放在顶部，方便修改】
// ==============================================
$baseDir = __DIR__;
// 输出配置（相对脚本目录）
define('OUTPUT_FILE_TV',    $baseDir . '/epg_sources/epg_suzhou_tv.xml');
define('OUTPUT_FILE_RADIO', $baseDir . '/xml/epg_suzhou_radio.xml');
define('SOURCE_URL', 'https://www.csztv.cn/');

// 请求配置
define('CURL_TIMEOUT', 30);     // 请求超时
define('MAX_RETRIES', 2);       // 重试次数
define('USER_AGENT', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');

// 电视配置
define('TV_URL', 'https://www.csztv.cn/dspd/jmsjb/index.shtml');
$TV_MAPPING = [
    "苏州新闻综合"    => ["id" => "苏州1新闻综合", "display" => "苏州新闻综合"],
    "苏州社会经济"    => ["id" => "苏州2社会经济", "display" => "苏州社会经济"],
    "苏州文化生活"    => ["id" => "苏州3文化生活", "display" => "苏州文化生活"],
    "苏州电影娱乐"    => ["id" => "苏州4电影娱乐", "display" => "苏州电影娱乐"],
    "苏州生活资讯"    => ["id" => "苏州5生活资讯", "display" => "苏州生活资讯"],
];

// 广播配置
define('RADIO_URL', 'https://www.csztv.cn/gbpl/jmsjb/index.shtml');
$RADIO_MAPPING = [
    "FM91.1"  => ["id" => "苏州FM91.1", "display" => "苏州新闻广播"],
    "AM1080"  => ["id" => "苏州AM1080", "display" => "苏州综合广播"],
    "FM96.5"  => ["id" => "苏州FM96.5", "display" => "苏州生活广播"],
    "AM1521"  => ["id" => "苏州AM1521", "display" => "苏州老年广播"],
    "FM104.8" => ["id" => "苏州FM104.8", "display" => "苏州交通广播"],
    "FM102.8" => ["id" => "苏州FM102.8", "display" => "苏州音乐广播"],
    "FM95.7"  => ["id" => "苏州FM95.7", "display" => "苏州儿童广播"],
    "AM846"   => ["id" => "苏州AM846", "display" => "苏州戏曲广播"],
];

// ==============================================
// 🔧 工具函数
// ==============================================
/**
 * 解析时间字符串
 */
function parse_time($time_str, $base_date) {
    $time_str = trim(str_replace('：', ':', $time_str));
    if (preg_match('/(\d{1,2}):(\d{2})/', $time_str, $match)) {
        $hour = (int)$match[1];
        $minute = (int)$match[2];
        
        $date = DateTime::createFromFormat('Y-m-d', $base_date);
        if ($hour >= 24) {
            $hour -= 24;
            $date->modify('+1 day');
        }
        if ($hour < 0 || $hour > 23) return null;
        
        $date->setTime($hour, $minute);
        return $date;
    }
    return null;
}

/**
 * 抓取页面（带重试）
 */
function fetch_page($url) {
    $headers = [
        'User-Agent: ' . USER_AGENT
    ];
    
    for ($i = 1; $i <= MAX_RETRIES; $i++) {
        try {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, CURL_TIMEOUT);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true); // 自动跳转
            $html = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            
            if ($html && $httpCode == 200) return $html;
            echo "第 {$i} 次请求失败，HTTP状态：{$httpCode}\n";
        } catch (Exception $e) {
            echo "第 {$i} 次请求 {$url} 失败: {$e->getMessage()}\n";
        }
        
        if ($i < MAX_RETRIES) sleep(2);
    }
    echo "❌ 请求最终失败：{$url}\n";
    return '';
}

/**
 * 获取本周一到周日日期
 */
function get_week_dates() {
    $today = new DateTime();
    $monday = (clone $today)->modify('monday this week');
    $dates = [];
    for ($i = 0; $i < 7; $i++) {
        $dates[] = (clone $monday)->modify("+{$i} days")->format('Y-m-d');
    }
    return $dates;
}

/**
 * 解析节目表格
 */
function parse_table($table_html, $base_date) {
    $programs = [];
    $dom = new DOMDocument();
    @$dom->loadHTML(mb_convert_encoding($table_html, 'HTML-ENTITIES', 'UTF-8'));
    $xpath = new DOMXPath($dom);
    $rows = $xpath->query('.//tr');
    
    foreach ($rows as $index => $row) {
        if ($index === 0) continue;
        $tds = $xpath->query('.//td', $row);
        if ($tds->length < 2) continue;
        
        $time_str = trim($tds->item(0)->nodeValue);
        $title = trim($tds->item(1)->nodeValue);
        if (!$time_str || !$title) continue;
        
        $start_dt = parse_time($time_str, $base_date);
        if ($start_dt) $programs[] = [$start_dt, $title];
    }
    
    usort($programs, fn($a, $b) => $a[0] <=> $b[0]);
    return $programs;
}

/**
 * 为节目添加结束时间
 */
function add_end_times($programs) {
    $result = [];
    $count = count($programs);
    for ($i = 0; $i < $count; $i++) {
        [$start, $title] = $programs[$i];
        $end = ($i < $count - 1) ? $programs[$i+1][0] : (clone $start)->modify('+30 minutes');
        $result[] = [
            'start_dt' => $start,
            'end_dt' => $end,
            'title' => $title
        ];
    }
    return $result;
}

/**
 * 清理广播标题
 */
function refine_title($title, $weekday) {
    $title = trim($title);
    if (strpos($title, '、') !== false && (strpos($title, '（周六周日）') !== false || strpos($title, '（周末）') !== false)) {
        $parts = explode('、', $title, 2);
        $left = trim($parts[0]);
        $right = trim(preg_replace('/（(周六周日|周末)）$/', '', $parts[1]));
        return ($weekday === 5 || $weekday === 6) ? $right : $left;
    }
    return preg_replace('/（周末）$/', '', $title);
}

// ==============================================
// 📺 电视/广播解析
// ==============================================
/**
 * 提取电视一周完整节目
 */
function extract_tv_programs_week($html, $channel_index, $week_dates) {
    $dom = new DOMDocument();
    @$dom->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'));
    $xpath = new DOMXPath($dom);
    
    $tablist = $xpath->query("//div[@id='tablist" . ($channel_index + 1) . "']");
    if ($tablist->length === 0) {
        $tablist = $xpath->query("//div[@class='tablist']");
        if ($channel_index >= $tablist->length) return [];
    }
    
    $picScroll = $xpath->query(".//div[@class='picScroll']", $tablist->item($channel_index));
    if ($picScroll->length === 0) return [];
    
    $days = $xpath->query(".//li", $picScroll->item(0));
    $weekday_map = [
        '星期一' => 0, '周一' => 0,
        '星期二' => 1, '周二' => 1,
        '星期三' => 2, '周三' => 2,
        '星期四' => 3, '周四' => 3,
        '星期五' => 4, '周五' => 4,
        '星期六' => 5, '周六' => 5,
        '星期日' => 6, '周日' => 6
    ];
    
    $all_programs = [];
    foreach ($days as $day_li) {
        $table = $xpath->query(".//table[@class='table_solid']", $day_li);
        if ($table->length === 0) continue;
        
        $th = $xpath->query(".//th", $table->item(0));
        if ($th->length === 0) continue;
        $week_text = trim($th->item(0)->nodeValue);
        
        $target_week = null;
        foreach ($weekday_map as $key => $val) {
            if (str_contains($week_text, $key)) {
                $target_week = $val;
                break;
            }
        }
        if ($target_week === null || $target_week >= count($week_dates)) continue;
        
        $base_date = $week_dates[$target_week];
        $programs = parse_table($dom->saveHTML($table->item(0)), $base_date);
        $all_programs = array_merge($all_programs, $programs);
    }
    
    usort($all_programs, fn($a, $b) => $a[0] <=> $b[0]);
    return add_end_times($all_programs);
}

/**
 * 解析广播节目
 */
function parse_radio_programs($html) {
    $dom = new DOMDocument();
    @$dom->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'));
    $xpath = new DOMXPath($dom);
    
    $event_list = $xpath->query("//ul[@class='event_list']");
    if ($event_list->length === 0) return [[], []];
    
    $radio_divs = $xpath->query("./div", $event_list->item(0));
    $base_date = date('Y-m-d');
    $weekday = (int)date('w');
    $weekday = $weekday === 0 ? 6 : $weekday - 1;
    
    $all_programs = [];
    $channel_order = [];
    global $RADIO_MAPPING;
    
    foreach ($radio_divs as $div) {
        $h3 = $xpath->query(".//h3", $div)->item(0);
        if (!$h3) continue;
        $raw = trim($h3->nodeValue);
        
        if (preg_match('/(FM|AM)\d+(\.\d+)?/', $raw, $match)) {
            $raw_id = $match[0];
            $map = $RADIO_MAPPING[$raw_id] ?? null;
            
            if ($map) {
                $ch_id = $map['id'];
                $display = $map['display'];
            } else {
                $ch_id = "苏州" . $raw_id;
                $display = $raw_id;
            }
            
            if (!isset($all_programs[$ch_id])) $channel_order[] = $ch_id;
            $programs = [];
            
            $lis = $xpath->query(".//li", $div);
            foreach ($lis as $li) {
                $span = $xpath->query(".//span", $li)->item(0);
                if (!$span) continue;
                $time_str = trim($span->nodeValue);
                $title = trim($xpath->query(".//p", $li)->item(0)?->nodeValue ?? str_replace($time_str, '', $li->nodeValue));
                if (!$title) continue;
                
                $title = refine_title($title, $weekday);
                $start_dt = parse_time($time_str, $base_date);
                if ($start_dt) $programs[] = ['title' => $title, 'start_dt' => $start_dt];
            }
            
            if (empty($programs)) continue;
            usort($programs, fn($a, $b) => $a['start_dt'] <=> $b['start_dt']);
            $enriched = [];
            $cnt = count($programs);
            
            for ($i = 0; $i < $cnt; $i++) {
                $prog = $programs[$i];
                $end = ($i < $cnt - 1) ? $programs[$i+1]['start_dt'] : (clone $prog['start_dt'])->modify('+30 minutes');
                $enriched[] = [
                    'title' => $prog['title'],
                    'start_dt' => $prog['start_dt'],
                    'end_dt' => $end
                ];
            }
            
            $all_programs[$ch_id] = $enriched;
            echo "  正在解析 {$display} ...\n";
            echo "    获取到 " . count($enriched) . " 个节目\n";
        }
    }
    return [$all_programs, $channel_order];
}

// ==============================================
// 📄 XML 输出
// ==============================================
/**
 * 生成标准XMLTV格式
 */
function merge_and_write($file, $channels, $programs) {
    // 自动创建目录
    $dir = dirname($file);
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    
    $dom = new DOMDocument('1.0', 'UTF-8');
    $dom->formatOutput = true;
    $root = $dom->createElement('tv');
    $root->setAttribute('source-info-url', SOURCE_URL);
    $dom->appendChild($root);
    
    // 写入频道
    foreach ($channels as [$id, $name]) {
        $ch = $dom->createElement('channel');
        $ch->setAttribute('id', $id);
        $disp = $dom->createElement('display-name', htmlspecialchars($name));
        $ch->appendChild($disp);
        $root->appendChild($ch);
    }
    
    // 写入节目
    foreach ($programs as $prog) {
        $p = $dom->createElement('programme');
        $p->setAttribute('start', $prog['start']);
        $p->setAttribute('stop', $prog['stop']);
        $p->setAttribute('channel', $prog['channel']);
        
        $title = $dom->createElement('title', htmlspecialchars($prog['title']));
        $title->setAttribute('lang', 'zh');
        $p->appendChild($title);
        $root->appendChild($p);
    }
    
    file_put_contents($file, $dom->saveXML());
}

// ==============================================
// 🚀 主程序
// ==============================================
function main() {
    global $TV_MAPPING, $RADIO_MAPPING;
    
    echo "\n==================================================\n";
    echo "        开始执行时间： " . date('Y-m-d H:i:s') . "\n";
    echo "          抓取范围：【周一 ~ 周日 一周完整节目】\n";
    echo "==================================================\n";
    
    $start_time = microtime(true);
    
    // 抓取电视（一周）
    echo "\n抓取苏州电视一周节目单...\n";
    $tv_html = fetch_page(TV_URL);
    $week_dates = get_week_dates();
    $tv_channels = [];
    $tv_programs = [];
    $tv_list = array_values($TV_MAPPING);
    
    foreach ($tv_list as $idx => $cfg) {
        $ch_id = $cfg['id'];
        $display = $cfg['display'];
        echo "  正在解析 {$display} ...\n";
        
        $programs = extract_tv_programs_week($tv_html, $idx, $week_dates);
        
        if (!empty($programs)) {
            $tv_channels[] = [$ch_id, $display];
            foreach ($programs as $prog) {
                $tv_programs[] = [
                    'start' => $prog['start_dt']->format('YmdHis O'),
                    'stop' => $prog['end_dt']->format('YmdHis O'),
                    'channel' => $ch_id,
                    'title' => $prog['title']
                ];
            }
            echo "    获取到 " . count($programs) . " 个一周节目\n";
        }
    }
    // 单独输出电视xml
    if (!empty($tv_programs)) {
        merge_and_write(OUTPUT_FILE_TV, $tv_channels, $tv_programs);
        echo "\n✅ 电视EPG已输出：" . OUTPUT_FILE_TV . "\n";
    } else {
        echo "\n⚠️ 电视未抓取到任何数据，不生成电视xml\n";
    }

    // 抓取广播
    echo "\n抓取苏州广播节目单...\n";
    $radio_html = fetch_page(RADIO_URL);
    [$radio_epg, $radio_order] = parse_radio_programs($radio_html);
    $radio_channels = [];
    $radio_programs = [];
    
    foreach ($radio_order as $ch_id) {
        if (isset($radio_epg[$ch_id])) {
            $raw_id = str_replace('苏州', '', $ch_id);
            $display = $RADIO_MAPPING[$raw_id]['display'] ?? $raw_id;
            $radio_channels[] = [$ch_id, $display];
            
            foreach ($radio_epg[$ch_id] as $prog) {
                $radio_programs[] = [
                    'start' => $prog['start_dt']->format('YmdHis O'),
                    'stop' => $prog['end_dt']->format('YmdHis O'),
                    'channel' => $ch_id,
                    'title' => $prog['title']
                ];
            }
        }
    }
    // 单独输出广播xml
    if (!empty($radio_programs)) {
        merge_and_write(OUTPUT_FILE_RADIO, $radio_channels, $radio_programs);
        echo "\n✅ 广播EPG已输出：" . OUTPUT_FILE_RADIO . "\n";
    } else {
        echo "\n⚠️ 广播未抓取到任何数据，不生成广播xml\n";
    }
    
    $elapsed = microtime(true) - $start_time;
    echo "\n🎉 全部抓取完成！总耗时: " . number_format($elapsed, 2) . " 秒\n";
    echo "📺 电视频道：".count($tv_channels)." 个 | 📻 广播频道：".count($radio_channels)." 个\n";
    echo "📝 电视节目：".count($tv_programs)." 条 | 广播节目：".count($radio_programs)." 条\n";
}

// 执行
main();
?>
