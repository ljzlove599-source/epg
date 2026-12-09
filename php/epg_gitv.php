<?php
// gitv.php - 对齐 Python 版行为：逗号转斜杠、连续失败熔断、naive 北京时间
declare(strict_types=1);

date_default_timezone_set('Asia/Shanghai');

// ========== 配置 ==========
define('REGION', 'JS_CMCC_CP');
define('OUT_DIR', __DIR__ . '/epg_sources');
define('OUT_FILE', OUT_DIR . '/epg_gitv.xml.gz');
define('URL_TPL', 'http://live.epg.gitv.tv:29010/chnDayEpg/{region}/{b64}/{date}.json');
define('UA', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');
define('MAX_FAIL_STREAK', 5); // 连续失败阈值，和 Python 思路对齐

// 采集偏移天数
$fetchDays = [-1, 0, 1, 2];

// ========== 内置频道列表（原 gitv_ch.txt 全部内容） ==========
$channelList = [
    ["CCTV1", "G_CCTV-1-AVS-4K264, G_CCTV-1-MD, G_CCTV-1-CQ, G_CCTV-1-HD-265-8M", "CCTV-1 综合"],
    ["CCTV2", "G_CCTV-2-AVS-4K264, G_CCTV-2-MD, G_CCTV-2-CQ, G_CCTV-2-HD-265-8M", "CCTV-2 财经"],
    ["CCTV3", "G_CCTV-3-AVS-4K264, G_CCTV-3-CQ, G_CCTV-3-HD-265-8M", "CCTV-3 综艺"],
    ["CCTV4", "G_CCTV-4-MD, G_CCTV-4-CQ, G_CCTV-4-HD-265-8M,cctv-4", "CCTV-4 中文国际"],
    ["CCTV5", "G_CCTV-5-AVS-4K264, G_CCTV-5-MD, G_CCTV-5-CQ, G_CCTV-5-HD-265-8M", "CCTV-5 体育"],
    ["CCTV5+", "G_CCTV-5PLUS-MD, G_CCTV-5PLUS-CQ, G_CCTV-5PLUS-HD-265-8M", "CCTV-5+ 体育赛事"],
    ["CCTV6", "G_CCTV-6-AVS-4K264, G_CCTV-6-MD, G_CCTV-6-CQ, G_CCTV-6-HD-265-8M", "CCTV-6 电影"],
    ["CCTV7", "G_CCTV-7-HQ, G_CCTV-7-HD-265-8M", "CCTV-7 国防军事"],
    ["CCTV8", "G_CCTV-8-AVS-4K264, G_CCTV-8-CQ, G_CCTV-8-HD-265-8M, G_CCTV-8-HD-265-5M", "CCTV-8 电视剧"],
    ["CCTV9", "G_CCTV-9-HD-265-8M, G_CCTV-9-HD-265-5M", "CCTV-9 纪录"],
    ["CCTV10", "G_CCTV-10-HQ, G_CCTV-10-HD-265-8M", "CCTV-10 科教"],
    ["CCTV11", "G_CCTV-11-HQ", "CCTV-11 戏曲"],
    ["CCTV12", "G_CCTV-12-HD-265-8M, HD-8000K-1080P-CCTV12,cctv-12", "CCTV-12 社会与法"],
    ["CCTV13", "G_CCTV-13-HD-265-8M", "CCTV-13 新闻"],
    ["CCTV14", "G_CCTV-14-CQ, HD-8000K-1080P-CCTV14", "CCTV-14 少儿"],
    ["CCTV15", "G_CCTV-15-CQ, G_CCTV-15", "CCTV-15 音乐"],
    ["CCTV16", "G_CCTV-16-4K, G_CCTV-16-CQ", "CCTV-16 奥林匹克"],
    ["CCTV17", "G_CCTV-17-HD", "CCTV-17 农业农村"],
    ["CCTV4K", "G_CCTV-4K-HD", "CCTV-4K 超高清"],
    ["电视指南", "G_DIANSHIZN-CQ", "CCTV-电视指南"],
    ["风云剧场", "G_FENGYUNJC-CQ", "CCTV-风云剧场"],
    ["第一剧场", "G_DIYIJC-CQ", "CCTV-第一剧场"],
    ["怀旧剧场", "G_HUAIJIUJC-CQ", "CCTV-怀旧剧场"],
    ["风云音乐", "G_FENGYUNYY-CQ", "CCTV-风云音乐"],
    ["女性时尚", "G_NVXINGSS-CQ", "CCTV-女性时尚"],
    ["风云足球", "G_FENGSHANGZQ-CQ", "CCTV-风云足球"],
    ["高尔夫网球", "G_CCTV-GOLF-CQ", "CCTV-高尔夫·网球"],
    ["央视台球", "G_TAIQIU-CQ", "CCTV-央视台球"],
    ["兵器科技", "G_BINGQIKJ-CQ", "CCTV-兵器科技"],
    ["世界地理", "G_SHIJIEDL-CQ", "CCTV-世界地理"],
    ["央视文化精品", "G_CCTV-WENHUA-CQ", "CCTV-央视文化精品"],
    ["发现之旅", "G_FAXIANZL", "中央新影-发现之旅"],
    ["老故事", "G_LAOGUSHI", "中央新影-老故事"],
    ["中学生", "G_ZHONGXUESHENG", "中央新影-中学生"],
    ["CGTN", "G_CCTV-NEWS", "CGTN-英语"],
    ["早期教育", "G_CETV-ZQJY-CQ", "CETV 早期教育"],
    ["CETV1", "G_CETV-1", "CETV-1 综合教育"],
    ["CETV2", "G_CETV-2", "CETV-2 教育教学"],
    ["CETV3", "G_CETV-3", "CETV-3 北京地面"],
    ["CETV4", "G_CETV-4", "CETV-4 职业教育"],
    ["书画", "G_SHUHUA", "CCTV 书画频道"],
    ["环球奇观", "G_HUANGQIUQIGUAN", "环球奇观"],
    ["汽摩", "G_QIMO", "汽摩频道"],
    ["国学", "G_GUOXUE", "国学频道"],
    ["天元围棋", "G_TIANYUANWQ", "天元围棋"],
    ["安徽卫视", "G_ANHUI-MD, G_ANHUI-CQ, G_ANHUI-HD-265-8M", "安徽卫视"],
    ["北京卫视", "G_BEIJING-4K, G_BEIJING-CQ, G_BEIJING-HD-265-8M", "北京卫视"],
    ["重庆卫视", "G_CHONGQING-CQ", "重庆卫视"],
    ["东方卫视", "G_DONGFANG-4K, G_DONGFANG-CQ, G_DONGFANG-HD-265-8M", "东方卫视"],
    ["东南卫视", "DNWS", "东南卫视"],
    ["甘肃卫视", "G_GANSU-HD, G_GANSU", "甘肃卫视"],
    ["广东卫视", "G_GUANGDONG-4K, G_GUANGDONG-CQ, G_GUANGDONG-HD-265-8M", "广东卫视"],
    ["广西卫视", "GXWS", "广西卫视"],
    ["贵州卫视", "G_GUIZHOU-CQ", "贵州卫视"],
    ["海南卫视", "HD-8000k-1080P-lvyoustv", "海南卫视"],
    ["河北卫视", "G_HEBEI-CQ", "河北卫视"],
    ["河南卫视", "G_HENAN-CQ", "河南卫视"],
    ["黑龙江卫视", "G_HEILONGJIANG-CQ, G_HEILONGJIANG-HD-265-8M", "黑龙江卫视"],
    ["湖北卫视", "G_HUBEI-CQ, G_HUBEI-HD-265-8M", "湖北卫视"],
    ["湖南卫视", "G_HUNAN-4K, G_HUNAN-CQ, G_HUNAN-HD-265-8M", "湖南卫视"],
    ["吉林卫视", "G_JILIN-CQ", "吉林卫视"],
    ["江苏卫视", "G_JIANGSU-4K, G_JIANGSU-CQ, G_JIANGSU-HD-265-8M", "江苏卫视"],
    ["江西卫视", "G_JIANGXI-CQ", "江西卫视"],
    ["辽宁卫视", "G_LIAONING-CQ, G_LIAONING-HD-265-8M", "辽宁卫视"],
    ["内蒙古卫视", "G_NEIMENGGU", "内蒙古卫视"],
    ["宁夏卫视", "G_NINGXIA", "宁夏卫视"],
    ["青海卫视", "G_QINGHAI", "青海卫视"],
    ["山东卫视", "G_SHANDONG-4K, G_SHANDONG-CQ, G_SHANDONG-HD-265-8M", "山东卫视"],
    ["山西卫视", "SXWS", "山西卫视"],
    ["陕西卫视", "G_SHANXI", "陕西卫视"],
    ["四川卫视", "G_SICHUAN-4K, G_SICHUAN-CQ", "四川卫视"],
    ["天津卫视", "G_TIANJIN-CQ, G_TIANJIN-HD-265-8M", "天津卫视"],
    ["西藏卫视", "G_XIZANG", "西藏卫视"],
    ["新疆卫视", "G_XINJIANG-HD, G_XINJIANG", "新疆卫视"],
    ["云南卫视", "G_YUNNAN", "云南卫视"],
    ["浙江卫视", "G_ZHEJIANG-4K, G_ZHEJIANG-CQ, G_ZHEJIANG-HD-265-8M", "浙江卫视"],
    ["兵团卫视", "G_BINGTUAN", "兵团卫视"],
    ["山东教育卫视", "G_SDETV", "山东教育卫视"],
    ["三沙卫视", "G_SANSHA-HQ", "三沙卫视"],
    ["深圳卫视", "G_SHENZHEN-4K, G_SHENZHEN-CQ, G_SHENZHEN-HD-265-8M", "深圳卫视"],
    ["厦门卫视", "G_XIAMEN", "厦门卫视"],
    ["农林卫视", "G_NONGLIN", "农林卫视"],
    ["安多卫视", "G_ANDUO", "安多卫视"],
    ["康巴卫视", "G_KANGBA", "康巴卫视"],
    ["延边卫视", "G_YANBIAN", "延边卫视"],
    ["江苏城市", "G_JSCS", "江苏城市"],
    ["江苏新闻", "G_JSGG", "江苏新闻"],
    ["江苏综艺", "G_JSZY", "江苏综艺"],
    ["江苏影视", "G_JSYS", "江苏影视"],
    ["江苏教育", "G_JSJY", "江苏教育"],
    ["江苏体育休闲", "G_JSTY", "江苏体育·休闲"],
    ["优漫卡通", "G_YOUMAN", "优漫卡通"],
    ["南京新闻综合", "G_NJXW", "南京新闻综合"],
    ["南京十八生活", "G_NJSB", "南京十八·生活"],
    ["南京文旅纪录", "G_NJYL", "南京文旅纪录"],
    ["南京教科", "G_NJJK", "南京教科"],
    ["徐州新闻综合", "xzxwzh,xzgg", "徐州新闻综合"],
    ["徐州经济生活", "xzjjsh", "徐州经济生活"],
    ["徐州文艺影视", "xzwyys", "徐州文艺影视"],
    ["南通新闻综合", "jsntyitao", "南通新闻综合"],
    ["南通社教", "jsntertao", "南通社教"],
    ["南通公共崇川", "jsntsantao", "南通公共·崇川"],
    ["镇江新闻综合", "G_ZHENJIANGTV-1", "镇江新闻综合"],
    ["镇江教育民生", "G_ZHENJIANGTV-2", "镇江教育·民生"],
    ["宿迁综合", "G_SQZH", "宿迁综合"],
    ["宿迁公共", "G_SQGG", "宿迁公共"],
    ["邳州综合", "pzzonghe", "邳州综合"],
    ["赣榆新闻综合", "HD-2500k-1080P-ganyutv", "赣榆新闻综合"],
    ["东海综合", "jsdonghaixinwen", "东海综合"],
    ["东海文娱", "jsdonghaiwenyu", "东海文娱"],
    ["泰州新闻综合", "G_TAIZHOUTV-1", "泰州新闻综合"],
    ["泰州经济生活", "G_TAIZHOUTV-2", "泰州经济生活"],
    ["泰州影视娱乐", "G_TAIZHOUTV-3", "泰州影视娱乐"],
    ["淮安综合", "G_HUAIANXW-CQ", "淮安综合"],
    ["淮安影视娱乐", "G_HUAIANYS-CQ", "淮安影视娱乐"],
    ["淮安公共", "G_HUAIANGG-CQ", "淮安公共"],
    ["连云港新闻综合", "jslygxinwenzh", "连云港新闻综合"],
    ["连云港生活频道", "jslyggonggongpd", "连云港生活频道"],
    ["盐城新闻综合", "G_YANCHENGTV-1", "盐城新闻综合"],
    ["盐城教育民生", "G_YANCHENGTV-2", "盐城教育·民生"],
    ["扬州邗江", "G_YANGZHOUSH", "扬州邗江"],
    ["扬州江都", "G_YANGZHOUJD", "扬州江都"],
    ["纪实科教", "HD-8000k-1080P-beijingjishi", "纪实科教"],
    ["卡酷少儿", "G_KAKU", "卡酷少儿"],
    ["第一财经", "G_DIYICJ-HQ", "第一财经"],
    ["嘉佳卡通", "G_JIAJIA", "嘉佳卡通"],
    ["金鹰纪实", "SD-4000k-576P-jinyingjs", "金鹰纪实"],
    ["金鹰卡通", "G_JINYING", "金鹰卡通"],
    ["影视剧场", "GITV-JS-1", "影视剧场"],
    ["第一院线", "GITV-JS-2", "第一院线"],
    ["居家健身", "GITV-JS-4", "居家健身"],
    ["流行音乐", "GITV-JS-5", "流行音乐"],
    ["抖音热歌", "GITV-JS-6", "抖音热歌"],
    ["高分电影", "GITV-JS-14", "高分电影"],
    ["影综金曲", "GITV-JS-15", "影综金曲"],
    ["热门综艺", "GITV-JS-16", "热门综艺"],
    ["美食美味", "GITV-JS-17", "美食美味"],
    ["自然风景", "GITV-JS-18", "自然风景"],
    ["动物世界", "GITV-JS-19", "动物世界"],
    ["书籍解读", "GITV-JS-20", "书籍解读"],
    ["亲宝玩具", "GITV-JS-21", "亲宝玩具"],
    ["广场舞", "GITV-JS-22", "广场舞"],
    ["戏曲音乐", "GITV-JS-23", "戏曲音乐"],
    ["动漫星空", "GITV-JS-25", "动漫星空"],
    ["科幻世界", "GITV-JS-30", "科幻世界"],
    ["儿童天地", "GITV-JS-31", "儿童天地"],
    ["纪录片", "GITV-JS-32", "纪录片"],
    ["掼蛋频道", "GITV-JS-34", "掼蛋频道"],
    ["体坛同期声", "GITV-JS-35", "体坛同期声"],
    ["冰雪竞技场", "GITV-JS-45", "冰雪竞技场"],
    ["相声联欢", "GITV-JS-61", "相声联欢"],
    ["党史党建", "GITV-JS-62", "党史党建"],
    ["农业致富", "GITV-JS-63", "农业致富"],
    ["自然风景", "GITV-JS-64", "自然风景"],
    ["冰雪运动", "GITV-JS-65", "冰雪运动"],
    ["时尚美妆", "GITV-JS-66", "时尚美妆"],
    ["健康生活", "GITV-JS-67", "健康生活"],
    ["KTV热歌", "GITV-JS-69", "KTV热歌"],
    ["山花烂漫时", "GITV-JS-3", "山花烂漫时"],
    ["熊出没之探险日记", "GITV-JS-7", "熊出没之探险日记"],
    ["特利迦奥特曼", "GITV-JS-9", "特利迦奥特曼"],
    ["熊出没", "GITV-JS-10", "熊出没"],
    ["超级飞侠", "GITV-JS-11", "超级飞侠"],
    ["小猪佩奇", "GITV-JS-12", "小猪佩奇"],
    ["凡人修仙传", "GITV-JS-24", "凡人修仙传"],
    ["楚乔传", "GITV-JS-26", "楚乔传"],
    ["哈尔滨一九四四", "GITV-JS-28", "哈尔滨一九四四"],
    ["迷局1931", "GITV-JS-29", "迷局1931"],
    ["幸福到万家", "GITV-JS-33", "幸福到万家"],
    ["南来北往", "GITV-JS-39", "南来北往"],
    ["狗剩快跑", "GITV-JS-40", "狗剩快跑"],
    ["狂飙", "GITV-JS-41", "狂飙"],
    ["人世间", "GITV-JS-42", "人世间"],
    ["大江大河", "GITV-JS-43", "大江大河"],
    ["山海情", "GITV-JS-44", "山海情"],
    ["邪恶与疯狂", "GITV-JS-46", "邪恶与疯狂"],
    ["亲爱的小孩", "GITV-JS-47", "亲爱的小孩"],
    ["哦我的鬼神大人", "GITV-JS-48", "哦我的鬼神大人"],
    ["太阳的后裔", "GITV-JS-49", "太阳的后裔"],
    ["请回答1988", "GITV-JS-50", "请回答1988"],
    ["半城明媚半城雨", "GITV-JS-51", "半城明媚半城雨"],
    ["破局1950", "GITV-JS-53", "破局1950"],
    ["没关系，是青春啊！", "GITV-JS-54", "没关系，是青春啊！"],
    ["天使的眼睛", "GITV-JS-55", "天使的眼睛"],
    ["外滩警事", "GITV-JS-56", "外滩警事"],
    ["花千骨", "GITV-JS-57", "花千骨"],
    ["正道无敌", "GITV-JS-59", "正道无敌"],
    ["特种兵之霹雳火", "GITV-JS-60", "特种兵之霹雳火"],
    ["玫瑰的故事", "GITV-JS-68", "玫瑰的故事"],
    ["亮剑", "GITV-JS-70", "亮剑"],
    ["我的后半生", "GITV-JS-72", "我的后半生"],
    ["难哄", "GITV-JS-73", "难哄"],
    ["乡村爱情系列", "GITV-JS-74", "乡村爱情系列"],
    ["墨雨云间", "GITV-JS-75", "墨雨云间"],
    ["无间", "GITV-JS-76", "无间"],
];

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

/**
 * 对齐 Python _ms：毫秒时间戳 → naive 北京时间（不带 tz）
 */
function msToNaiveBj($v): ?DateTime
{
    if (!is_numeric($v)) return null;
    $v = (int)$v;
    if ($v < 1000000000000) {
        $v *= 1000;
    }
    $ts = intdiv($v, 1000);
    try {
        $dt = new DateTime("@$ts", new DateTimeZone('UTC'));
        $dt->modify('+8 hours');
        $dt->setTimezone(new DateTimeZone('UTC')); // 变成 naive 效果
        return $dt;
    } catch (Exception $e) {
        return null;
    }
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
        $start = msToNaiveBj($it['startTime'] ?? null);
        $stop = msToNaiveBj($it['endTime'] ?? null);
        if ($title === '' || $start === null) continue;
        $progs[] = [
            'start' => $start,
            'stop'  => $stop,
            'title' => $title,
            'cat'   => normalizeText((string)($it['tag'] ?? '')),
            'desc'  => '',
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

/**
 * 对齐 Python _cands：全部逗号（含中文）转为 / 再分割
 */
function buildCandidates(string $codeField): array
{
    $cands = [];
    $s = strtr($codeField, ['，' => '/', ',' => '/']);
    $pieces = explode('/', $s);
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
    return $cands;
}

// ========== 主采集 ==========
mkdirIfNotExists(OUT_DIR);
$allEpg = [];
$working = [];      // tvgid => [region, chn]
$failedList = [];
$failStreak = 0;

foreach ($channelList as [$tvgid, $codeField, $disp]) {
    $cands = buildCandidates($codeField);
    if (empty($cands)) continue;

    $dayMap = [];
    $anyOk = false;
    foreach ($fetchDays as $offset) {
        $dObj = (new DateTime())->modify("$offset day");
        $dateStr = $dObj->format('Ymd');
        $progs = [];

        $order = [];
        if (isset($working[$tvgid])) {
            $order[] = $working[$tvgid];
        }
        foreach ($cands as $item) {
            if (!isset($working[$tvgid]) || $item !== $working[$tvgid]) {
                $order[] = $item;
            }
        }

        foreach ($order as [$r, $chn]) {
            $json = getEpgJson($r, $chn, $dateStr);
            $p = parsePrograms($json, $dateStr);
            if (!empty($p)) {
                if (!isset($working[$tvgid]) || $working[$tvgid] !== [$r, $chn]) {
                    echo "[gitv] $tvgid 命中码: $chn\n";
                    $working[$tvgid] = [$r, $chn];
                }
                $progs = $p;
                break;
            }
        }
        $dayMap[$dateStr] = $progs;
        $anyOk = $anyOk || !empty($progs);
    }

    if ($anyOk) {
        $failStreak = 0;
        $allEpg[$tvgid] = $dayMap;
    } else {
        $failedList[] = $tvgid;
        $failStreak++;
        echo "[gitv] $tvgid 无数据\n";
        if ($failStreak >= MAX_FAIL_STREAK) {
            echo "[gitv] 连续 {$failStreak} 个频道无数据，判定接口不可用，提前结束\n";
            break;
        }
    }
}

if (!empty($failedList)) {
    $show = array_slice($failedList, 0, 20);
    echo "[gitv] 无数据频道 " . count($failedList) . " 个："
        . implode(', ', $show)
        . (count($failedList) > 20 ? '...' : '') . "\n";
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

$gz = gzopen(OUT_FILE, 'wb9');
if ($gz === false) {
    fwrite(STDERR, "打开输出文件失败：" . OUT_FILE . "\n");
    exit(1);
}
gzwrite($gz, $xml);
gzclose($gz);
echo "完成，输出：" . OUT_FILE . "\n";

