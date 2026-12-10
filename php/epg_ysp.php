<?php
// ====================== 配置区（按需修改） ======================
define('EPG_API', 'https://capi.yangshipin.cn/api/yspepg/program/');
define('LOGO_BASE', 'https://resources.yangshipin.cn/assets/oms/image/');
define('DAYS', 3);
define('TIMEZONE_OFFSET', 8 * 3600);
define('SAVE_XML_PATH', __DIR__ . '/epg_sources/epg_ysp.xml');
define('LOG_FILE', __DIR__ . '/logs/epg_cctv.log');
define('LOG_MAX_SIZE', 512 * 1024);   // 日志最大 512KB
define('XML_MIN_SIZE', 200);         // xml最小字节，小于判定为空数据告警
$proxy = ''; // 'socks5://127.0.0.1:7891'
// ==============================================================

error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

/**
 * 日志写入函数
 * @param string $msg 日志内容
 * @param bool $isAlert 是否告警：true=同时输出stdout给计划任务面板
 */
function writeLog(string $msg, bool $isAlert = false): void
{
    $time = date('Y-m-d H:i:s');
    $line = "[{$time}] {$msg}" . PHP_EOL;

    // 日志超限裁剪，保留后60%日志，避免日志无限膨胀
    if (file_exists(LOG_FILE) && filesize(LOG_FILE) > LOG_MAX_SIZE) {
        $raw = file_get_contents(LOG_FILE);
        $keep = substr($raw, -(int)(LOG_MAX_SIZE * 0.6));
        file_put_contents(LOG_FILE, "...[日志自动截断]..." . PHP_EOL . $keep);
    }

    file_put_contents(LOG_FILE, $line, FILE_APPEND | LOCK_EX);
    // 仅告警才输出到标准输出，正常采集不打印
    if ($isAlert) {
        echo $line;
    }
}

// 全局致命错误兜底捕获
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        $errMsg = "【致命错误】{$err['message']} | 文件:{$err['file']} 行:{$err['line']}";
        writeLog($errMsg, true);
    }
});

/**
 * 原版JS readVarint 复刻：scale *=128，不使用位运算
 */
function readVarint(string $buf, int $pos): array
{
    $value = 0;
    $scale = 1;
    $len = strlen($buf);
    for (;;) {
        if ($pos >= $len) {
            throw new Exception("央视频节目单数据被截断");
        }
        $byte = ord($buf[$pos++]);
        $value += ($byte & 0x7f) * $scale;
        if (!($byte & 0x80)) {
            return [$value, $pos];
        }
        $scale *= 128;
        if ($scale > 2 ** 56) {
            throw new Exception("央视频节目单数据格式异常");
        }
    }
}

/**
 * 逐个读出一层 protobuf 字段：[字段号, 值]
 */
function readFields(string $buf): array
{
    $fields = [];
    $pos = 0;
    $len = strlen($buf);
    while ($pos < $len) {
        [$tag, $pos] = readVarint($buf, $pos);
        $field = (int)floor($tag / 8);
        $wire = $tag % 8;
        if ($wire === 0) {
            [$value, $pos] = readVarint($buf, $pos);
            $fields[] = [$field, $value];
        } elseif ($wire === 2) {
            [$length, $pos] = readVarint($buf, $pos);
            if ($pos + $length > $len) {
                throw new Exception("央视频节目单数据被截断");
            }
            $fields[] = [$field, substr($buf, $pos, $length)];
            $pos += $length;
        } elseif ($wire === 1) {
            $pos += 8;
        } elseif ($wire === 5) {
            $pos += 4;
        } else {
            throw new Exception("央视频节目单数据格式异常");
        }
    }
    return $fields;
}

/**
 * 解码节目列表，和JS decodeProgrammes 完全对齐
 */
function decodeProgrammes(string $buf): array
{
    $programmes = [];
    $fields = readFields($buf);
    foreach ($fields as $item) {
        [$field, $value] = $item;
        if ($field !== 2 || !is_string($value)) continue;
        $title = '';
        $start = 0;
        $stop = 0;
        $innerFields = readFields($value);
        foreach ($innerFields as $iv) {
            [$inner, $v] = $iv;
            if ($inner === 2 && is_string($v)) {
                $title = trim(mb_convert_encoding($v, 'UTF-8', 'UTF-8'));
                // ========== 新增：移除版权提示文字 ==========
                $title = preg_replace('/\s*[\(\)（）\[\]【】]{0,2}\s*版权原因不可回看\s*[\(\)（）\[\]【】]{0,2}\s*/u', '', $title);
                $title = preg_replace('/\s*[\(\)（）\[\]【】]{0,2}\s*版权原因 不可回看\s*[\(\)（）\[\]【】]{0,2}\s*/u', '', $title);
                $title = preg_replace('/\s*[\(\)（）\[\]【】]{0,2}\s*版权不可回看\s*[\(\)（）\[\]【】]{0,2}\s*/u', '', $title);
                $title = trim($title);
            } elseif ($inner === 3 && is_numeric($v)) {
                $start = (int)$v;
            } elseif ($inner === 4 && is_numeric($v)) {
                $stop = (int)$v;
            }
        }
        if ($title && $start > 0 && $stop > $start) {
            $programmes[] = [
                'title' => $title,
                'start' => $start * 1000,
                'stop'  => $stop * 1000,
            ];
        }
    }
    usort($programmes, function ($a, $b) {
        return $a['start'] - $b['start'];
    });
    return $programmes;
}

/**
 * 时间格式化：毫秒 → XMLTV YmdHis +0800
 */
function msToXmltv(int $ms): string
{
    $sec = intdiv($ms, 1000);
    return gmdate('YmdHis', $sec + 8 * 3600) . ' +0800';
}

/**
 * 获取北京时间 Ymd 日期数组
 */
function getBeijingDateList(int $days): array
{
    $list = [];
    $now = time();
    for ($i = 0; $i < $days; $i++) {
        $t = $now + $i * 86400;
        $list[] = gmdate('Ymd', $t + 8 * 3600);
    }
    return $list;
}

/**
 * 请求单频道单日节目单
 */
function fetchProgramme(string $livePid, string $day, string $api, int $maxBytes, string $proxy = ''): array
{
    $url = $api . $livePid . '/' . $day;
    $ch = curl_init($url);
    $opt = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
    ];
    if (!empty($proxy)) {
        $opt[CURLOPT_PROXY] = $proxy;
    }
    curl_setopt_array($ch, $opt);
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($err) {
        throw new Exception("curl error: {$err}");
    }
    if ($code === 404) {
        return [];
    }
    if ($code !== 200) {
        throw new Exception("HTTP {$code}");
    }
    if (strlen($raw) > $maxBytes) {
        throw new Exception("响应过大");
    }
    return decodeProgrammes($raw);
}

// ========== 频道表，原样从JS搬运 ==========
$CHANNELS_RAW = [
    ['cctv1', 'CCTV1综合', '2024078201', '600001859', 'fhd'],
    ['cctv2', 'CCTV2财经', '2024075401', '600001800', 'fhd'],
    ['cctv3', 'CCTV3综艺', '2024068501', '600001801', 'fhd'],
    ['cctv4', 'CCTV4中文国际', '2029797101', '600001814', 'fhd'],
    ['cctv5', 'CCTV5体育', '2024078401', '600001818', 'fhd'],
    ['cctv5p', 'CCTV5+体育赛事', '2024078001', '600001817', 'fhd'],
    ['cctv6', 'CCTV6电影', '2013693901', '600108442', 'fhd'],
    ['cctv7', 'CCTV7国防军事', '2024072001', '600004092', 'fhd'],
    ['cctv8', 'CCTV8电视剧', '2029793001', '600001803', 'fhd'],
    ['cctv9', 'CCTV9纪录', '2024078601', '600004078', 'fhd'],
    ['cctv10', 'CCTV10科教', '2024078701', '600001805', 'fhd'],
    ['cctv11', 'CCTV11戏曲', '2027248701', '600001806', 'fhd'],
    ['cctv12', 'CCTV12社会与法', '2027248801', '600001807', 'fhd'],
    ['cctv13', 'CCTV13新闻', '2029797201', '600001811', 'fhd'],
    ['cctv14', 'CCTV14少儿', '2027248901', '600001809', 'fhd'],
    ['cctv15', 'CCTV15音乐', '2027249001', '600001815', 'fhd'],
    ['cctv16', 'CCTV16奥林匹克', '2027249101', '600098637', 'fhd'],
    ['cctv164k', 'CCTV16 4K', '2027249301', '600099502', 'fhd'],
    ['cctv17', 'CCTV17农业农村', '2027249401', '600001810', 'fhd'],
    ['cctv4k', 'CCTV4K超高清', '2029810301', '600002264', 'fhd'],
    ['cctv8k', 'CCTV8K超高清', '2026774101', '600156816', 'fhd'],
    ['cgtn', 'CGTN', '2024181701', '600014550', 'fhd'],
    ['cgtnfy', 'CGTN法语', '2024181801', '600084704', 'fhd'],
    ['cgtney', 'CGTN俄语', '2024181901', '600084758', 'fhd'],
    ['cgtnalby', 'CGTN阿拉伯语', '2024182001', '600084782', 'fhd'],
    ['cgtnxby', 'CGTN西班牙语', '2024182101', '600084744', 'fhd'],
    ['cgtnwyjl', 'CGTN纪录', '2024182301', '600084781', 'fhd'],
    ['cctvfyjc', 'CCTV风云剧场', '2025637103', '600099658', 'shd'],
    ['cctvdyjc', 'CCTV第一剧场', '2026874203', '600099655', 'shd'],
    ['cctvhjjc', 'CCTV怀旧剧场', '2026874303', '600099620', 'shd'],
    ['bjws', '北京卫视', '2024052703', '600002309', 'fhd'],
    ['jsws', '江苏卫视', '2024171103', '600002521', 'fhd'],
    ['dfws', '东方卫视', '2024054503', '600002483', 'fhd'],
    ['zjws', '浙江卫视', '2024054703', '600002520', 'fhd'],
    ['hnws', '湖南卫视', '2024054803', '600002475', 'fhd'],
    ['hbws', '湖北卫视', '2024171203', '600002508', 'fhd'],
    ['gdws', '广东卫视', '2024060903', '600002485', 'fhd'],
    ['gxws', '广西卫视', '2024060703', '600002509', 'fhd'],
    ['hljws', '黑龙江卫视', '2029797003', '600002498', 'fhd'],
    ['hnws2', '海南卫视', '2024055603', '600002506', 'fhd'],
    ['cqws', '重庆卫视', '2024061103', '600002531', 'fhd'],
    ['szws', '深圳卫视', '2024061303', '600002481', 'fhd'],
    ['scws', '四川卫视', '2024061403', '600002516', 'fhd'],
    ['henanws', '河南卫视', '2029797303', '600002525', 'fhd'],
    ['fjdnhz', '东南卫视', '2024061503', '600002484', 'fhd'],
    ['gzhws', '贵州卫视', '2024061603', '600002490', 'fhd'],
    ['jxws', '江西卫视', '2024061703', '600002503', 'fhd'],
    ['lnws', '辽宁卫视', '2024171303', '600002505', 'fhd'],
    ['ahws', '安徽卫视', '2024171403', '600002532', 'fhd'],
    ['hbws2', '河北卫视', '2024171503', '600002493', 'fhd'],
    ['sdws', '山东卫视', '2029787903', '600002513', 'fhd'],
    ['tjws', '天津卫视', '2019927003', '600152137', 'fhd'],
    ['jlws', '吉林卫视', '2025561503', '600190405', 'fhd'],
    ['shanxiws', '陕西卫视', '2029795103', '600190400', 'fhd'],
    ['nxws', '宁夏卫视', '2025608503', '600190737', 'fhd'],
    ['nmgws', '内蒙古卫视', '2025561203', '600190401', 'fhd'],
    ['ynws', '云南卫视', '2025561303', '600190402', 'fhd'],
    ['shanxiws2', '山西卫视', '2025560803', '600190407', 'fhd'],
    ['qhws', '青海卫视', '2025559103', '600190406', 'fhd'],
    ['xzws', '西藏卫视', '2025558003', '600190403', 'fhd'],
    ['xjws', '新疆卫视', '2019927403', '600152138', 'fhd'],
    ['cetv1', 'CETV1', '2022823801', '600171827', 'fhd'],
];
$AUTH_CHANNELS_RAW = [
    ['cctvsjdl', 'CCTV世界地理', '2026874403', '600099637', 'fhd', 'CCTV世界地理频道'],
    ['cctvfyyl', 'CCTV风云音乐', '2026874503', '600099660', 'fhd', 'CCTV风云音乐频道'],
    ['cctvbqkj', 'CCTV兵器科技', '2026874603', '600099649', 'fhd', 'CCTV兵器科技频道'],
    ['cctvfyzq', 'CCTV风云足球', '2026966203', '600099636', 'fhd', 'CCTV风云足球频道'],
    ['cctvgfew', 'CCTV高尔夫·网球', '2026874703', '600099659', 'fhd', 'CCTV高尔夫·网球频道'],
    ['cctvnxss', 'CCTV女性时尚', '2026874803', '600099650', 'fhd', 'CCTV女性时尚频道'],
    ['cctvwhjp', 'CCTV央视文化精品', '2026874903', '600099653', 'fhd', 'CCTV央视文化精品频道'],
    ['cctvtq', 'CCTV央视台球', '2026875003', '600099652', 'fhd', 'CCTV央视台球频道'],
    ['cctvdszn', 'CCTV电视指南', '2026875103', '600099656', 'fhd', 'CCTV电视指南频道'],
    ['cctvwsjk', 'CCTV卫生健康', '2025637003', '600099651', 'fhd', 'CCTV卫生健康频道'],
];

// LOGO 映射
$LOGOS = [
    '600001859' => '202306/d57905b93540bd15f0c48230dbbbff7ee0d645ff539e38866e2d15c8b9f7dfcd',
    '600001800' => '202306/20115388de0207131af17eac86c33049b95d69eaff064e55653a1b941810a006',
    '600001801' => '202306/7b7a65c712450da3deb6ca66fbacf4f9aee00d3f20bd80eafb5ada01ec63eb3a',
    '600001814' => '202306/f357e58fdbcc076a3d65e1f958c942b2e14f14342c60736ceed98b092d35356a',
    '600001818' => '202306/0a6a7138952675983a3d854df7688557b286d59aa06166edae51506f9204d655',
    '600001817' => '202306/649ad76a90bfef55b05db9fe52e006487280f619089099d5dc971e387fc6eff0',
    '600108442' => '202306/741515efda91f03f455df8a7da4ee11fa9329139c276435cf0a9e2af398d5bf2',
    '600004092' => '202306/b29af94e295ebdf646cefb68122c429b9cd921f498ca20d2d8070252536f9ff9',
    '600001803' => '202306/ad51de94426a0ba039e6dd6a8534ea98ecc813a6176bde87b4f18cc34d6d7590',
    '600004078' => '202306/2ed1b4deeca179d5db806bb941790f82eb92a1b7299c1c38fe027f95a5caee5e',
    '600001805' => '202306/aa6157ec65188cd41826e5a2f088c3d6d153205f5f6428258d12c59999e221aa',
    '600001806' => '202306/ed12ed7c7a1034dae4350011fe039284c5d5a836506b28c9e32e3c75299625c0',
    '600001807' => '202306/484083cffaa40df7e659565e8cb4d1cc740158a185512114167aa21fa0c59240',
    '600001811' => '202306/266da7b43c03e2312186b4a999e0f060e8f15b10d2cc2c9aa32171819254cf1a',
    '600001809' => '202306/af6b603896938dc346fbb16abfc63c12cba54b0ec9d18770a15d347d115f12d5',
    '600001815' => '202306/2ceee92188ef684efe0d8b90839c4f3ad450d179dc64d59beff417059453af47',
    '600098637' => '202306/53793fa7bacd3a93ff6dc5d2758418985e1f952a316c335d663b572d8bdcd74d',
    '600099502' => '202306/53793fa7bacd3a93ff6dc5d2758418985e1f952a316c335d663b572d8bdcd74d',
    '600001810' => '202306/ddef563072f8bad2bea5b9e52674cb7b4ed50efb20c26e61994dfbdf05c1e3c0',
    '600002264' => '202306/3e9d06fd7244d950df5838750f1c6ac3456e172b51caca2c16d2282125b111e8',
    '600156816' => '202503/df543dd2e337be8bf6aa06342d8d790992f7ae47b89403606253436e40409031',
    '600014550' => '202306/a72dff758ca1c17cd0ecc8cedc11b893d208f409d5e6302faa0e9d298848abc3',
    '600084704' => '202306/a8d0046a47433d952bf6ed17062deb8bd2184ba9aec0f7781df6bf9487a3ffcf',
    '600084758' => '202306/bf0a820893cbaf20dd0333e27042e1ef9c8806e5b602b6a8c95af399db0bc77a',
    '600084782' => '202306/2e44e2aa3e7a1cedf07fd0ae59fe69e86a60a2632660a006e3e9e7397b2d107e',
    '600084744' => '202309/7c337e3dbe64402ec7e4678a619a4a6d95144e42f35161181ff78e143b7cf67a',
    '600084781' => '202309/74d3ac436a7e374879578de1d87a941fbf566d39d5632b027c5097891ed32bd5',
    '600099658' => '202306/4d549e53e6d0f632d5a633d1945280797b153e588f919221a07faa869812cc89',
    '600099655' => '202306/a556bd7d93ce65e18f243a8892b5604f4faa994a4897315914216a710a706208',
    '600099620' => '202306/5661bd04fecdb6e899f801147a22ab5d3a475bf2b62e30aec2c0023190ebc9b1',
    '600002309' => '202306/f4f23633c578beea49a3841d88d3490100f029ee349059fa532869db889872c5',
    '600002521' => '202306/380ad685c0c1d5b2c902246b8d2df6d3f9b45e2837abcfe493075bbded597a31',
    '600002483' => '202306/9bd372ca292a82ce3aa08772b07efc4af1f85c21d1f268ea33440c49e9a0a488',
    '600002520' => '202306/a66c836bd98ba3e41a2e9a570d4b9c50dedc6839e9de333e2e78212ad505f37e',
    '600002475' => '202306/4120e89d3079d08aa17d382f69a2308ec70839b278367763c34a34666c75cb88',
    '600002508' => '202306/7a6be5a2bb1dc53a945c016ff1f525dc4a84c51db371c15c89aa55404b0ba784',
    '600002485' => '202306/28886880a4dc0f06fb7e0a528a1def0591d61a65870e29176ede0cc92033bbfd',
    '600002509' => '202306/54b7e97cb816bb223fe05f3fc44da2c7820eb66e8550c19d23100f2c414ecc38',
    '600002498' => '202306/d8273ae9be698ce2db21f5b886ecac95a73429593f93713c60ed8c12c38bf0d3',
    '600002506' => '202306/6e060391fde0469801fc3d84dbf204b4f8d650d251f17d7595a6964c0bb99e81',
    '600002531' => '202306/657651f411de2673d1770d9a78b44c1265704f7468cc41d4be7f51d630768494',
    '600002481' => '202306/d59fec04c902e3581c617136d02d4b9b8c4cbe64272781ddd3525e80c823edb7',
    '600002516' => '202306/3276a414ae0eaa0f116f2045cd913367967d0c7c1e978e8621ac3879436c6ed7',
    '600002525' => '202306/74925962148a6d31c85808b6cd4e444c2a54bab393d2c5fc85e960b50e22fa86',
    '600002484' => '202306/3208fe6564a293c21b711333fb3edb05bb5b406cff840573c9a8d839680a1579',
    '600002490' => '202306/4eb45f4781d33d872af027dc01c941559aab55667dd99cc5c22bef7037807b13',
    '600002503' => '202306/3c760d0d00463855890e8a1864ea4a6b6dd66b90c29b4ac714a4b17c16519871',
    '600002505' => '202306/ac4ed6058a87c101ae7147ebc38905d0cae047fb73fd277ee5049b84f52bda36',
    '600002532' => '202306/f35fa04b51b1ee4984b03578b65403570868ebca03c6c01e11b097f999a58d9b',
    '600002493' => '202306/d545becdc81c60197b08c7f47380705e4665ed3fe55efc8b855e486f6e655378',
    '600002513' => '202306/22d403f07a7cf5410b3ad3ddb65a11aa229a32475fac213f5344c9f0ec330ca1',
    '600152137' => '202411/2642bf96eaf49fdc6b08db2cf6a3d8a7c30824bbcc199985e70e8b8846c5d14d',
    '600190405' => '202411/cfe6b0f01c7e381471b774f5a9f615e1bb70b946ad658da9ed6fcae28d752881',
    '600190400' => '202411/b63ce6fd91a92076273ea2d4679bfbe367ece51a114b54b79a66bc8de5831fa0',
    '600190737' => '202411/8392c1ee75dca2a13f6dc0efa37519be4284764fecd65415a1a9f55b11534c5b',
    '600190401' => '202411/fe60396ae9ead3125d763146d8bc1e9b51ed8e19e8dc61600e28cc0b2f2d28c7',
    '600190402' => '202411/907600c544719ffdaa6b6fa177d91b530dc9ce38e3dfd43a14ea7c805a7df97d',
    '600190407' => '202411/d9fe4441f6adcfe9fd7ee2e45bf46d2a355b0fa48ff10dbba12978d2f8cf9780',
    '600190406' => '202411/182e779878c85642049514a6e033f6be41aa8bf5f489fadc6f63dfc50863c36d',
    '600190403' => '202411/37f9668cded5cc19848cfe7dcaf717de4acc47667dde656ba2646aba372eebbe',
    '600171827' => '202412/2b9301a4795c7f23b7ec7ed651d8c7df002ce8c608168970485999b03d29f783',
    '600152138' => '202412/005fd504f809ab28ec8cdd5d34d3886f0611ddefa20ebcc0f3f7dc176ad528c7',
    '600099637' => '202306/bb3c6c9e145d698137f5bb64a582021a01b51344b929003630eb769ea65832a9',
    '600099660' => '202306/bbf1d024c5228b8dd128b0e3cb1717d173fab4ee84c3a4c8a57b1a215362ca3b',
    '600099649' => '202306/4c6b6a6d3839889f34d33db3c2f80233b26b74d3489b393487635f8704e70796',
    '600099636' => '202306/cd1e2bb52b06a991de168733e5ff0f1d85adc8042d40c8f393f723543e5dd08a',
    '600099659' => '202306/cdd1b31ede7a5ad049ed53d9a072422f829e72dd062ed2c19e077fdd01699071',
    '600099650' => '202306/fa28955ce8b2539d728bf4c6a13a46ff57ad76eae46627f7bcfb1ed8a613d3fc',
    '600099653' => '202306/14ac5ce40482cacd3d4b37435222bfe86af2b452a2f04ecbfc1d13d76edd7c57',
    '600099652' => '202306/10e14a92478011aa6c3c8562e62127f3b1908e29fcd78e4b2b24b9e6d3ec2fbc',
    '600099656' => '202306/244d72c0eb1615ed7d51c2f5db5a67f306aa3f58c05bc2d34de3aa7e956dc8c9',
    '600099651' => '202306/54a6863656fdfd8f803be193ddf22441c5000a108833889816fd2d8911715ce8',
];

// 合并全部频道
$allChannels = [];
foreach ($CHANNELS_RAW as $v) {
    $allChannels[] = [
        'id' => $v[0],
        'name' => $v[1],
        'channelId' => $v[2],
        'livePid' => $v[3],
        'defn' => $v[4] ?? 'fhd',
    ];
}
foreach ($AUTH_CHANNELS_RAW as $v) {
    $allChannels[] = [
        'id' => $v[0],
        'name' => $v[1],
        'channelId' => $v[2],
        'livePid' => $v[3],
        'defn' => $v[4] ?? 'fhd',
    ];
}

// ========== 主逻辑 ==========
$dateList = getBeijingDateList(DAYS);
$xmlChannel = '';
$xmlProgram = '';
$errorList = [];

writeLog("===== 开始采集 =====");
foreach ($allChannels as $ch) {
    $cid = $ch['id'];
    $cname = $ch['name'];
    $livePid = $ch['livePid'];
    $logoUrl = '';
    if (isset($LOGOS[$livePid])) {
        $logoUrl = LOGO_BASE . $LOGOS[$livePid] . '.png';
    }
    $xmlChannel .= '  <channel id="' . htmlspecialchars($cid) . "\">\n";
    $xmlChannel .= '    <display-name lang="zh">' . htmlspecialchars($cname) . "</display-name>\n";
    if ($logoUrl) {
        $xmlChannel .= '    <icon src="' . htmlspecialchars($logoUrl) . "\" />\n";
    }
    $xmlChannel .= "  </channel>\n";

    foreach ($dateList as $day) {
        try {
            $progs = fetchProgramme($livePid, $day, EPG_API, 512 * 1024, $proxy);
            foreach ($progs as $p) {
                $s = msToXmltv($p['start']);
                $e = msToXmltv($p['stop']);
                $xmlProgram .= '  <programme channel="' . htmlspecialchars($cid) . '" start="' . $s . '" stop="' . $e . "\">\n";
                $xmlProgram .= '    <title lang="zh">' . htmlspecialchars($p['title']) . "</title>\n";
                $xmlProgram .= "  </programme>\n";
            }
        } catch (Exception $ex) {
            $errMsg = "【{$cname} {$day}】" . $ex->getMessage();
            $errorList[] = $errMsg;
            writeLog($errMsg, true);
            continue;
        }
    }
}

$xml = '<?xml version="1.0" encoding="UTF-8"?>
<tv generator-info-name="yangshipin-php-epg">
' . $xmlChannel . $xmlProgram . '</tv>';

$isCli = php_sapi_name() === 'cli';
if ($isCli) {
    // CLI计划任务模式：写入文件，默认不输出stdout
    $ok = file_put_contents(SAVE_XML_PATH, $xml, LOCK_EX);
    if (!$ok) {
        writeLog("❌ 写入xml失败，权限不足", true);
        exit(1);
    }
    // 校验xml文件大小
    if (!file_exists(SAVE_XML_PATH)) {
        writeLog("【告警】采集标记成功，但xml文件不存在！", true);
        exit(1);
    } elseif (filesize(SAVE_XML_PATH) < XML_MIN_SIZE) {
        writeLog("【告警】xml文件过小(" . filesize(SAVE_XML_PATH) . "字节)，可能返回空节目数据", true);
        exit(1);
    }
    writeLog("✅ 采集完成，已写入：" . SAVE_XML_PATH);
    exit(0);
} else {
    // Web访问模式：直接输出xml给浏览器
    header('Content-Type: application/xml; charset=utf-8');
    echo $xml;
    // 同时打印错误列表，方便web端排错
    if (!empty($errorList)) {
        echo "\n<!-- 采集异常：\n" . implode("\n", $errorList) . "\n -->";
    }
}
