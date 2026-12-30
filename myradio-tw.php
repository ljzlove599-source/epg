<?php
// ==========================================
// myradio‑tw 优化版｜台湾电台批量采集工具
// ✅ 配置区（直接在这里修改，无需命令行传参）
// ==========================================
$CFG_OUT_M3U_PATH   = './m3u/tw_radio.m3u'; // 相对路径，以本脚本所在目录为基准
$CFG_ONLY_PROBE_OK  = false;                           // true=只保留探测成功的电台
$CFG_PROXY          = '';                              // 代理，例如 '127.0.0.1:7890'

define('MYRADIO_BASE', 'https://myradio-dev.zeabur.app');
define('MYRADIO_TIMEOUT', 15);
define('MYRADIO_CONNECT_TIMEOUT', 8);
define('MYRADIO_MAX_CONCURRENCY', 8);  // 同时并发请求数
define('MYRADIO_MAX_RETRY', 2);        // 单个请求最大重试次数
define('MYRADIO_BATCH_DELAY', 300);    // 批次间延迟(毫秒)，防限流
define('MYRADIO_CACHE_ENABLE', true);  // 是否开启缓存断点续采
define('MYRADIO_CACHE_FILE', __DIR__ . '/twradio_cache.json');
define('MYRADIO_LOCK_FILE', __DIR__ . '/twradio.lock');
define('MYRADIO_WEB_TOKEN', '');       // Web访问密钥，为空则禁用Web模式

// 第三方流媒体接口常量
define('POP_API_URL', 'http://pop.olis.com.tw:8080/pop_api/index.php/Basic/GetHLS');
define('BEST_API_URL', 'http://best.olis.com.tw:8080/best_api/index.php/Basic/GetHLS');
define('ALINE_PLAYER_URL', 'https://ipget.apple-line.com/alinePlayer.php');
define('ALINE_YOUNG_URL', 'https://ipget.apple-line.com/youngPlayer.php');

$GLOBALS['MYRADIO_DEBUG'] = false;
$proxy = $CFG_PROXY; // 全局代理变量

// ===================== 公共工具函数 =====================
/** 繁转简映射表（已去重） */
$tradToSimpMap = [
    '後' => '后', '裏' => '里', '麼' => '么', '醬' => '酱', '發' => '发', '葉' => '叶',
            '體' => '体', '衆' => '众', '電' => '电', '腦' => '脑', '習' => '习', '鄉' => '乡',
            '臺' => '台', '風' => '风', '雲' => '云', '層' => '层', '際' => '际', '勝' => '胜',
            '華' => '华', '語' => '语', '龍' => '龙', '視' => '视', '劇' => '剧', '藝' => '艺',
            '樂' => '乐', '廣' => '广', '衛' => '卫', '頻' => '频', '道' => '道', '綜' => '综',
            '合' => '合', '娛' => '娱', '動' => '动', '畫' => '画', '兒' => '儿', '童' => '童',
            '財' => '财', '經' => '经', '資' => '资', '訊' => '讯', '灣' => '湾', '國' => '国',
            '亞' => '亚', '東' => '东', '來' => '来', '說' => '说', '樣' => '样', '們' => '们',
            '爲' => '为', '無' => '无', '當' => '当', '這' => '这', '個' => '个', '與' => '与',
            '對' => '对', '會' => '会', '能' => '能', '多' => '多', '然' => '然', '酈' => '丽',
            '沒' => '没', '進' => '进', '著' => '着', '過' => '过', '點' => '点', '愛' => '爱',
            '實' => '实', '場' => '场', '車' => '车', '讓' => '让', '觀' => '观', '變' => '变',
            '覺' => '觉', '長' => '长', '聽' => '听', '邊' => '边', '親' => '亲', '書' => '书',
            '錢' => '钱', '紅' => '红', '曆' => '历', '厲' => '厉', '歡' => '欢', '雙' => '双',
            '壞' => '坏', '靈' => '灵', '積' => '积', '纖' => '纤', '標' => '标', '廠' => '厂',
            '穩' => '稳', '難' => '难', '認' => '认', '護' => '护', '蟲' => '虫', '鐵' => '铁',
            '鹽' => '盐', '關' => '关', '寶' => '宝', '寵' => '宠', '審' => '审', '寧' => '宁',
            '窩' => '窝', '碼' => '码', '碩' => '硕', '禦' => '御', '濁' => '浊', '謀' => '谋',
            '壺' => '壶', '壟' => '垄', '齋' => '斋', '癡' => '痴', '癲' => '癫', '癱' => '瘫',
            '癢' => '痒', '癬' => '癣', '癩' => '癞', '皺' => '皱', '矇' => '蒙', '矓' => '胧',
            '矚' => '瞩', '磚' => '砖', '礦' => '矿', '礙' => '碍', '禮' => '礼', '禱' => '祷',
            '禍' => '祸', '禪' => '禅', '類' => '类', '顆' => '颗', '顏' => '颜', '顛' => '颠',
            '願' => '愿', '驕' => '骄', '驚' => '惊', '驗' => '验', '驅' => '驱', '驛' => '驿',
            '驢' => '驴', '騾' => '骡', '騷' => '骚', '騰' => '腾', '驥' => '骥', '驪' => '骊',
            '髮' => '发', '鬢' => '鬓', '鬍' => '胡', '鬆' => '松', '鬧' => '闹', '鬥' => '斗',
            '鬱' => '郁', '鬚' => '须', '讚' => '赞', '譽' => '誉', '譚' => '谭', '譜' => '谱',
            '譯' => '译', '誠' => '诚', '誥' => '诰', '誦' => '诵', '誼' => '谊', '誌' => '志',
            '誕' => '诞', '誹' => '诽', '諒' => '谅', '談' => '谈', '諾' => '诺', '諭' => '谕',
            '諫' => '谏', '謙' => '谦', '謹' => '谨', '謫' => '谪', '謝' => '谢', '謠' => '谣',
            '錄' => '录', '隸' => '隶', '隱' => '隐', '隻' => '只', '霧' => '雾', '霜' => '霜',
            '霞' => '霞', '露' => '露', '霸' => '霸', '震' => '震', '靜' => '静', '頭' => '头',
            '頂' => '顶', '頒' => '颁', '頓' => '顿', '頑' => '顽', '顧' => '顾', '顯' => '显',
            '裡' => '里', '纔' => '才', '齣' => '出', '韃' => '鞑', '韌' => '韧', '韙' => '韪',
            '韜' => '韬', '頌' => '颂', '頡' => '颉', '颳' => '刮', '颶' => '飓', '颱' => '台',
            '飢' => '饥', '飽' => '饱', '飾' => '饰', '飯' => '饭', '飲' => '饮', '飼' => '饲',
            '餃' => '饺', '餅' => '饼', '餌' => '饵', '餉' => '饷', '餞' => '饯', '餚' => '肴',
            '餛' => '馄', '餡' => '馅', '餵' => '喂', '餽' => '馈', '餿' => '馊', '饅' => '馒',
            '饒' => '饶', '饑' => '饥', '饗' => '飨', '馬' => '马', '馮' => '冯', '馭' => '驭',
            '馳' => '驰', '駁' => '驳', '駝' => '驼', '駐' => '驻', '駕' => '驾', '駒' => '驹',
            '騎' => '骑', '髏' => '髅', '髒' => '脏', '恆' => '恒', '啓' => '启', '錡' => '锜',
            '週' => '周', '噁' => '恶', '麵' => '面', '乾' => '干', '佈' => '布', '迴' => '回',
            '徵' => '征', '穫' => '获', '穀' => '谷', '閒' => '闲', '姦' => '奸', '製' => '制',
            '馀' => '余', '嚮' => '向', '繫' => '系', '罎' => '坛', '檯' => '台', '捨' => '舍',
            '籤' => '签', '僕' => '仆', '闢' => '辟', '衊' => '蔑', '濛' => '蒙', '儘' => '尽',
            '薑' => '姜', '噹' => '当', '衝' => '冲', '彆' => '别', '瀏' => '浏', '號' => '号',
            '產' => '产', '紘' => '纮',
            '皚'=>'皑','藹'=>'蔼','礙'=>'碍','愛'=>'爱','翺'=>'翱','襖'=>'袄','奧'=>'奥','壩'=>'坝','罷'=>'罢','擺'=>'摆','敗'=>'败','頒'=>'颁','辦'=>'办','絆'=>'绊','幫'=>'帮','綁'=>'绑','鎊'=>'镑','謗'=>'谤','剝'=>'剥','飽'=>'饱','寶'=>'宝','報'=>'报','鮑'=>'鲍','輩'=>'辈','貝'=>'be','鋇'=>'钡','狽'=>'狈','備'=>'备','憊'=>'惫','繃'=>'绷','筆'=>'笔','畢'=>'毕','斃'=>'毙','閉'=>'闭','邊'=>'边','編'=>'编','貶'=>'贬','變'=>'变','辯'=>'辩','辮'=>'辫','鼈'=>'鳖','癟'=>'瘪','瀕'=>'濒','濱'=>'滨','賓'=>'宾','擯'=>'摈','餅'=>'饼','撥'=>'拨','缽'=>'钵','鉑'=>'铂','駁'=>'bó','蔔'=>'卜','補'=>'补','參'=>'参','蠶'=>'蚕','殘'=>'残','慚'=>'惭','慘'=>'惨','燦'=>'灿','蒼'=>'苍','艙'=>'舱','倉'=>'仓','滄'=>'沧','廁'=>'厕','側'=>'侧','冊'=>'册','測'=>'测','層'=>'层','詫'=>'诧','攙'=>'搀','摻'=>'掺','蟬'=>'蝉','饞'=>'馋','讒'=>'谗','纏'=>'缠','鏟'=>'铲','産'=>'产','闡'=>'阐','顫'=>'颤','場'=>'场','嘗'=>'尝','長'=>'长','償'=>'偿','腸'=>'肠','廠'=>'厂','暢'=>'畅','鈔'=>'钞','車'=>'车','徹'=>'彻','塵'=>'尘','陳'=>'陈','襯'=>'衬','撐'=>'撑','稱'=>'称','懲'=>'惩','誠'=>'诚','騁'=>'骋','癡'=>'痴','遲'=>'迟','馳'=>'驰','恥'=>'耻','齒'=>'齿','熾'=>'炽','沖'=>'冲','蟲'=>'虫','寵'=>'pet','疇'=>'畴','躊'=>'踌','籌'=>'筹','綢'=>'绸','醜'=>'丑','櫥'=>'橱','廚'=>'厨','鋤'=>'锄','雛'=>'雏','礎'=>'础','儲'=>'储','觸'=>'觸','處'=>'处','傳'=>'传','瘡'=>'疮','闖'=>'闯','創'=>'创','錘'=>'锤','純'=>'纯','綽'=>'绰','辭'=>'辞','詞'=>'词','賜'=>'赐','聰'=>'聪','蔥'=>'葱','囪'=>'囱','從'=>'从','叢'=>'丛','湊'=>'凑','竄'=>'窜','錯'=>'错','達'=>'达','帶'=>'带','貸'=>'贷','擔'=>'担','單'=>'单','鄲'=>'郸','撣'=>'掸','膽'=>'胆','憚'=>'惮','誕'=>'诞','彈'=>'弹','當'=>'当','擋'=>'挡','黨'=>'党','蕩'=>'荡','檔'=>'档','搗'=>'捣','島'=>'岛','禱'=>'祷','導'=>'导','盜'=>'盗','燈'=>'灯','鄧'=>'邓','敵'=>'敌','滌'=>'涤','遞'=>'递','締'=>'缔','點'=>'点','墊'=>'垫','電'=>'电','澱'=>'淀','釣'=>'钓','調'=>'调','疊'=>'叠','諜'=>'谍','釘'=>'钉','頂'=>'顶','錠'=>'锭','訂'=>'订','東'=>'东','動'=>'动','棟'=>'栋','凍'=>'冻','鬥'=>'斗','犢'=>'犊','獨'=>'独','讀'=>'读','賭'=>'赌','鍍'=>'镀','鍛'=>'锻','斷'=>'断','緞'=>'缎','兌'=>'兑','隊'=>'队','對'=>'对','噸'=>'吨','頓'=>'顿','鈍'=>'钝','奪'=>'夺','鵝'=>'鹅','額'=>'额','訛'=>'讹','惡'=>'恶','餓'=>'饿','兒'=>'儿','爾'=>'尔','餌'=>'饵','貳'=>'贰','發'=>'发','罰'=>'罰','閥'=>'阀','琺'=>'珐','礬'=>'矾','釩'=>'van','煩'=>'烦','範'=>'范','販'=>'贩','飯'=>'饭','訪'=>'訪','紡'=>'纺','飛'=>'飞','廢'=>'废','費'=>'费','紛'=>'纷','墳'=>'坟','奮'=>'奋','憤'=>'愤','糞'=>'糞','豐'=>'丰','楓'=>'枫','鋒'=>'锋','風'=>'风','瘋'=>'疯','馮'=>'冯','縫'=>'缝','諷'=>'讽','鳳'=>'凤','膚'=>'肤','輻'=>'辐','撫'=>'抚','輔'=>'辅','賦'=>'赋','複'=>'复','負'=>'负','訃'=>'讣','婦'=>'妇','縛'=>'缚','該'=>'该','鈣'=>'钙','蓋'=>'盖','幹'=>'干','趕'=>'赶','稈'=>'秆','贛'=>'赣','岡'=>'冈','剛'=>'刚','鋼'=>'钢','綱'=>'纲','崗'=>'岗','臯'=>'皋','鎬'=>'镐','擱'=>'搁','鴿'=>'鸽','閣'=>'阁','鉻'=>'铬','個'=>'个','給'=>'给','龔'=>'龚','宮'=>'宫','鞏'=>'巩','貢'=>'贡','鈎'=>'钩','溝'=>'沟','構'=>'构','購'=>'购','夠'=>'够','蠱'=>'蛊','顧'=>'顾','剮'=>'剐','關'=>'关','觀'=>'观','館'=>'馆','慣'=>'惯','貫'=>'贯','廣'=>'广','規'=>'规','矽'=>'硅','歸'=>'归','龜'=>'龟','閨'=>'闺','軌'=>'轨','詭'=>'诡','櫃'=>'柜','貴'=>'贵','劊'=>'刽','輥'=>'辊','滾'=>'滚','鍋'=>'锅','國'=>'国','過'=>'过','駭'=>'骇','韓'=>'韩','漢'=>'汉','閡'=>'阂','鶴'=>'鹤','賀'=>'贺','橫'=>'横','轟'=>'轰','鴻'=>'鸿','紅'=>'红','壺'=>'壶','護'=>'护','滬'=>'沪','戶'=>'户','嘩'=>'哗','華'=>'华','畫'=>'画','劃'=>'划','話'=>'话','懷'=>'怀','壞'=>'坏','歡'=>'欢','環'=>'环','還'=>'还','緩'=>'缓','換'=>'换','喚'=>'唤','瘓'=>'痪','煥'=>'焕','渙'=>'涣','黃'=>'黄','謊'=>'谎','揮'=>'挥','輝'=>'辉','毀'=>'毁','賄'=>'贿','穢'=>'秽','會'=>'会','燴'=>'烩','彙'=>'汇','諱'=>'讳','誨'=>'诲','繪'=>'绘','葷'=>'荤','渾'=>'浑','夥'=>'伙','獲'=>'获','貨'=>'货','禍'=>'祸','擊'=>'击','機'=>'机','積'=>'积','饑'=>'饥','譏'=>'讥','雞'=>'鸡','績'=>'绩','緝'=>'缉','極'=>'极','輯'=>'辑','級'=>'级','擠'=>'挤','幾'=>'几','薊'=>'蓟','劑'=>'剂','濟'=>'济','計'=>'计','記'=>'记','際'=>'际','繼'=>'继','紀'=>'纪','夾'=>'夹','莢'=>'荚','頰'=>'颊','賈'=>'贾','鉀'=>'钾','價'=>'价','駕'=>'驾','殲'=>'歼','監'=>'监','堅'=>'坚','箋'=>'笺','間'=>'间','艱'=>'艰','緘'=>'缄','繭'=>'茧','檢'=>'检','堿'=>'碱','鹼'=>'硷','揀'=>'拣','撿'=>'捡','簡'=>'简','儉'=>'俭','減'=>'减','薦'=>'荐','檻'=>'槛','鑒'=>'鉴','踐'=>'践','賤'=>'贱','見'=>'见','鍵'=>'键','艦'=>'舰','劍'=>'剑','餞'=>'饯','漸'=>'渐','濺'=>'溅','澗'=>'涧','漿'=>'浆','蔣'=>'蒋','槳'=>'桨','獎'=>'奖','講'=>'讲','醬'=>'酱','膠'=>'胶','澆'=>'浇','驕'=>'骄','嬌'=>'娇','攪'=>'搅','鉸'=>'铰','矯'=>'矫','僥'=>'侥','腳'=>'脚','餃'=>'饺','繳'=>'缴','絞'=>'绞','轎'=>'轿','較'=>'较','稭'=>'秸','階'=>'阶','節'=>'节','莖'=>'茎','驚'=>'惊','經'=>'经','頸'=>'颈','靜'=>'静','鏡'=>'镜','徑'=>'径','痙'=>'痉','競'=>'竞','淨'=>'净','糾'=>'纠','廄'=>'厩','舊'=>'旧','駒'=>'驹','舉'=>'举','據'=>'据','鋸'=>'锯','懼'=>'惧','劇'=>'剧','鵑'=>'鹃','絹'=>'绢','傑'=>'杰','潔'=>'洁','結'=>'结','誡'=>'诫','屆'=>'届','緊'=>'紧','錦'=>'锦','僅'=>'仅','謹'=>'謹','進'=>'进','晉'=>'晋','燼'=>'烬','盡'=>'尽','勁'=>'劲','荊'=>'荆','覺'=>'觉','決'=>'决','訣'=>'诀','絕'=>'绝','鈞'=>'钧','軍'=>'军','駿'=>'骏','開'=>'开','凱'=>'凯','顆'=>'颗','殼'=>'壳','課'=>'课','墾'=>'垦','懇'=>'恳','摳'=>'抠','庫'=>'库','褲'=>'裤','誇'=>'夸','塊'=>'块','儈'=>'侩','寬'=>'宽','礦'=>'矿','曠'=>'旷','況'=>'况','虧'=>'亏','巋'=>'岿','窺'=>'窥','饋'=>'馈','潰'=>'溃','擴'=>'扩','闊'=>'阔','蠟'=>'蜡','臘'=>'腊','萊'=>'莱','賴'=>'赖','藍'=>'蓝','欄'=>'栏','欄'=>'拦','籃'=>'篮','闌'=>'阑','蘭'=>'兰','瀾'=>'澜','讕'=>'谰','攬'=>'揽','覽'=>'览','懶'=>'懒','纜'=>'缆','爛'=>'烂','濫'=>'濫','撈'=>'捞','勞'=>'劳','澇'=>'涝','樂'=>'乐','鐳'=>'镭','壘'=>'垒','類'=>'类','淚'=>'泪','籬'=>'篱','離'=>'离','鯉'=>'鲤','禮'=>'礼','麗'=>'丽','厲'=>'厉','勵'=>'励','礫'=>'砾','曆'=>'历','瀝'=>'沥','隸'=>'隶','倆'=>'俩','聯'=>'联','蓮'=>'莲','連'=>'连','鐮'=>'镰','憐'=>'怜','漣'=>'涟','簾'=>'帘','斂'=>'敛','臉'=>'脸','鏈'=>'链','戀'=>'恋','煉'=>'炼','練'=>'练','糧'=>'粮','涼'=>'凉','兩'=>'两','輛'=>'辆','諒'=>'谅','療'=>'疗','遼'=>'辽','鐐'=>'镣','獵'=>'猎','臨'=>'临','鄰'=>'邻','鱗'=>'鳞','凜'=>'凛','賃'=>'赁','齡'=>'龄','鈴'=>'铃','淩'=>'凌','靈'=>'灵','嶺'=>'岭','領'=>'领','餾'=>'馏','劉'=>'刘','龍'=>'龙','聾'=>'聋','嚨'=>'咙','籠'=>'笼','壟'=>'垄','攏'=>'拢','隴'=>'陇','樓'=>'楼','婁'=>'娄','摟'=>'搂','簍'=>'篓','蘆'=>'芦','盧'=>'卢','顱'=>'颅','廬'=>'庐','爐'=>'炉','擄'=>'掳','鹵'=>'卤','虜'=>'虏','魯'=>'鲁','賂'=>'赂','祿'=>'禄','錄'=>'录','陸'=>'陆','驢'=>'驴','呂'=>'吕','鋁'=>'铝','侶'=>'侣','屢'=>'屡','縷'=>'缕','慮'=>'虑','濾'=>'滤','綠'=>'绿','巒'=>'峦','攣'=>'挛','孿'=>'孪','灤'=>'滦','亂'=>'乱','掄'=>'抡','輪'=>'轮','倫'=>'伦','侖'=>'仑','淪'=>'沦','綸'=>'纶','論'=>'论','蘿'=>'萝','羅'=>'罗','邏'=>'逻','鑼'=>'锣','籮'=>'箩','騾'=>'骡','駱'=>'骆','絡'=>'络','媽'=>'妈','瑪'=>'玛','碼'=>'码','螞'=>'蚂','馬'=>'马','罵'=>'骂','嗎'=>'吗','買'=>'买','麥'=>'麦','賣'=>'卖','邁'=>'迈','脈'=>'脉','瞞'=>'瞒','饅'=>'馒','蠻'=>'蛮','滿'=>'满','謾'=>'谩','貓'=>'猫','錨'=>'锚','鉚'=>'铆','貿'=>'贸','黴'=>'霉','鎂'=>'镁','門'=>'门','悶'=>'闷','錳'=>'锰','謎'=>'谜','彌'=>'弥','覓'=>'觅','綿'=>'绵','緬'=>'缅','廟'=>'庙','滅'=>'灭','憫'=>'悯','閩'=>'闽','鳴'=>'鸣','銘'=>'铭','謬'=>'谬','畝'=>'亩','鈉'=>'钠','納'=>'纳','撓'=>'挠','腦'=>'脑','惱'=>'恼','鬧'=>'闹','餒'=>'馁','膩'=>'腻','攆'=>'撵','撚'=>'捻','釀'=>'酿','鳥'=>'鸟','聶'=>'聂','齧'=>'啮','鑷'=>'镊','鎳'=>'镍','檸'=>'柠','獰'=>'狞','甯'=>'宁','擰'=>'拧','濘'=>'泞','鈕'=>'钮','紐'=>'纽','膿'=>'脓','濃'=>'浓','農'=>'农','瘧'=>'疟','諾'=>'诺','歐'=>'欧','鷗'=>'鸥','毆'=>'殴','嘔'=>'呕','漚'=>'沤','盤'=>'盘','龐'=>'庞','賠'=>'赔','噴'=>'喷','鵬'=>'鹏','騙'=>'骗','飄'=>'飘','頻'=>'频','貧'=>'贫','蘋'=>'苹','憑'=>'凭','評'=>'评','潑'=>'泼','頗'=>'颇','撲'=>'扑','鋪'=>'铺','樸'=>'朴','譜'=>'谱','臍'=>'脐','齊'=>'齐','騎'=>'騎','豈'=>'岂','啓'=>'启','氣'=>'气','棄'=>'弃','訖'=>'讫','牽'=>'牵','扡'=>'扦','釺'=>'钎','鉛'=>'铅','遷'=>'迁','簽'=>'签','謙'=>'谦','錢'=>'钱','鉗'=>'钳','潛'=>'潜','淺'=>'浅','譴'=>'谴','塹'=>'堑','槍'=>'枪','嗆'=>'呛','牆'=>'墙','薔'=>'蔷','強'=>'强','搶'=>'抢','鍬'=>'锹','橋'=>'桥','喬'=>'乔','僑'=>'侨','翹'=>'翘','竅'=>'窍','竊'=>'窃','欽'=>'欽','親'=>'亲','輕'=>'轻','氫'=>'氢','傾'=>'倾','頃'=>'顷','請'=>'请','慶'=>'庆','瓊'=>'琼','窮'=>'穷','趨'=>'趋','區'=>'区','軀'=>'躯','驅'=>'驱','齲'=>'龋','顴'=>'颧','權'=>'权','勸'=>'劝','卻'=>'却','鵲'=>'鹊','讓'=>'让','饒'=>'饶','擾'=>'扰','繞'=>'绕','熱'=>'热','韌'=>'韧','認'=>'认','紉'=>'纫','榮'=>'荣','絨'=>'绒','軟'=>'软','銳'=>'锐','閏'=>'闰','潤'=>'润','灑'=>'洒','薩'=>'萨','鰓'=>'鳃','賽'=>'赛','傘'=>'伞','喪'=>'丧','騷'=>'骚','掃'=>'扫','澀'=>'涩','殺'=>'杀','紗'=>'纱','篩'=>'筛','曬'=>'晒','閃'=>'闪','陝'=>'陕','贍'=>'赡','繕'=>'缮','傷'=>'伤','賞'=>'赏','燒'=>'烧','紹'=>'绍','賒'=>'赊','攝'=>'摄','懾'=>'慑','設'=>'设','紳'=>'绅','審'=>'审','嬸'=>'婶','腎'=>'肾','滲'=>'渗','聲'=>'声','繩'=>'绳','勝'=>'胜','聖'=>'圣','師'=>'师','獅'=>'狮','濕'=>'湿','詩'=>'诗','屍'=>'尸','時'=>'时','蝕'=>'蚀','實'=>'实','識'=>'识','駛'=>'驶','勢'=>'势','釋'=>'释','飾'=>'饰','視'=>'视','試'=>'试','壽'=>'寿','獸'=>'兽','樞'=>'枢','輸'=>'输','書'=>'书','贖'=>'赎','屬'=>'属','術'=>'术','樹'=>'树','豎'=>'竖','數'=>'数','帥'=>'帅','雙'=>'双','誰'=>'谁','稅'=>'税','順'=>'顺','碩'=>'硕','爍'=>'烁','絲'=>'丝','飼'=>'饲','聳'=>'耸','慫'=>'怂','頌'=>'颂','訟'=>'讼','誦'=>'诵','擻'=>'擞','蘇'=>'苏','訴'=>'诉','肅'=>'肃','雖'=>'虽','綏'=>'绥','歲'=>'岁','孫'=>'孙','損'=>'损','筍'=>'笋','縮'=>'缩','瑣'=>'琐','鎖'=>'锁','獺'=>'獭','撻'=>'挞','攤'=>'摊','貪'=>'贪','癱'=>'瘫','灘'=>'滩','壇'=>'坛','譚'=>'谭','談'=>'談','歎'=>'叹','湯'=>'汤','燙'=>'烫','濤'=>'涛','縧'=>'绦','騰'=>'腾','謄'=>'誊','銻'=>'锑','題'=>'题','屜'=>'屉','條'=>'条','貼'=>'贴','鐵'=>'铁','廳'=>'厅','聽'=>'听','烴'=>'烃','銅'=>'铜','統'=>'统','頭'=>'头','圖'=>'图','塗'=>'涂','團'=>'团','頹'=>'颓','蛻'=>'蜕','脫'=>'脱','鴕'=>'鸵','馱'=>'驮','駝'=>'驼','橢'=>'椭','窪'=>'洼','襪'=>'袜','彎'=>'弯','灣'=>'湾','頑'=>'顽','萬'=>'万','網'=>'网','韋'=>'韦','違'=>'违','圍'=>'围','爲'=>'为','濰'=>'潍','維'=>'维','葦'=>'苇','偉'=>'伟','僞'=>'伪','緯'=>'纬','謂'=>'谓','衛'=>'卫','溫'=>'温','聞'=>'闻','紋'=>'纹','穩'=>'稳','問'=>'问','甕'=>'瓮','撾'=>'挝','蝸'=>'蜗','渦'=>'涡','窩'=>'窝','嗚'=>'呜','鎢'=>'钨','烏'=>'乌','誣'=>'诬','無'=>'无','蕪'=>'芜','吳'=>'吴','塢'=>'坞','霧'=>'雾','務'=>'务','誤'=>'误','錫'=>'锡','犧'=>'牺','襲'=>'袭','習'=>'习','銑'=>'铣','戲'=>'戏','細'=>'细','蝦'=>'虾','轄'=>'辖','峽'=>'峡','俠'=>'侠','狹'=>'狹','廈'=>'厦','鍁'=>'锨','鮮'=>'鲜','纖'=>'纤','鹹'=>'咸','賢'=>'贤','銜'=>'衔','閑'=>'闲','顯'=>'显','險'=>'险','現'=>'现','獻'=>'献','縣'=>'县','餡'=>'馅','羨'=>'羡','憲'=>'宪','線'=>'线','廂'=>'厢','鑲'=>'镶','鄉'=>'乡','詳'=>'详','響'=>'响','項'=>'项','蕭'=>'萧','銷'=>'销','曉'=>'晓','嘯'=>'啸','蠍'=>'蝎','協'=>'协','挾'=>'挟','攜'=>'携','脅'=>'胁','諧'=>'谐','寫'=>'写','瀉'=>'泻','謝'=>'谢','鋅'=>'锌','釁'=>'衅','興'=>'兴','洶'=>'汹','鏽'=>'锈','繡'=>'绣','虛'=>'虚','噓'=>'嘘','須'=>'须','許'=>'许','緒'=>'绪','續'=>'续','軒'=>'轩','懸'=>'悬','選'=>'选','癬'=>'癣','絢'=>'绚','學'=>'学','勳'=>'勋','詢'=>'询','尋'=>'寻','馴'=>'驯','訓'=>'训','訊'=>'讯','遜'=>'逊','壓'=>'压','鴉'=>'鸦','鴨'=>'鸭','啞'=>'哑','亞'=>'亚','訝'=>'讶','閹'=>'阉','煙'=>'烟','鹽'=>'盐','嚴'=>'严','顏'=>'颜','閻'=>'阎','豔'=>'艳','厭'=>'厌','硯'=>'砚','彥'=>'彦','諺'=>'谚','驗'=>'验','鴦'=>'鸯','楊'=>'杨','揚'=>'扬','瘍'=>'疡','陽'=>'阳','癢'=>'痒','養'=>'养','樣'=>'样','瑤'=>'瑶','搖'=>'摇','堯'=>'尧','遙'=>'遥','窯'=>'窑','謠'=>'谣','藥'=>'药','爺'=>'爷','頁'=>'页','業'=>'业','醫'=>'医','銥'=>'铱','頤'=>'颐','遺'=>'遗','儀'=>'仪','彜'=>'彝','蟻'=>'蚁','藝'=>'艺','億'=>'亿','憶'=>'忆','義'=>'义','詣'=>'诣','議'=>'议','誼'=>'谊','譯'=>'译','異'=>'异','繹'=>'绎','蔭'=>'荫','陰'=>'阴','銀'=>'银','飲'=>'飲','櫻'=>'樱','嬰'=>'婴','鷹'=>'鹰','應'=>'应','纓'=>'缨','瑩'=>'莹','螢'=>'萤','營'=>'营','熒'=>'荧','蠅'=>'蝇','穎'=>'颖','喲'=>'哟','擁'=>'拥','傭'=>'佣','癰'=>'痈','踴'=>'踊','詠'=>'咏','湧'=>'涌','優'=>'优','憂'=>'忧','郵'=>'邮','鈾'=>'铀','猶'=>'犹','遊'=>'游','誘'=>'诱','輿'=>'舆','魚'=>'鱼','漁'=>'渔','娛'=>'娱','與'=>'与','嶼'=>'屿','語'=>'语','籲'=>'吁','禦'=>'御','獄'=>'狱','譽'=>'誉','預'=>'预','馭'=>'驭','鴛'=>'鸳','淵'=>'渊','轅'=>'辕','園'=>'园','員'=>'员','圓'=>'圆','緣'=>'缘','遠'=>'远','願'=>'愿','約'=>'约','躍'=>'跃','鑰'=>'钥','嶽'=>'岳','粵'=>'粤','悅'=>'悦','閱'=>'阅','雲'=>'云','鄖'=>'郧','勻'=>'匀','隕'=>'陨','運'=>'运','蘊'=>'蕴','醞'=>'酝','暈'=>'晕','韻'=>'韵','雜'=>'杂','災'=>'灾','載'=>'载','攢'=>'攒','暫'=>'暂','贊'=>'赞','贓'=>'赃','髒'=>'脏','鑿'=>'凿','棗'=>'枣','竈'=>'灶','責'=>'责','擇'=>'择','則'=>'则','澤'=>'泽','賊'=>'贼','贈'=>'赠','紮'=>'扎','劄'=>'札','軋'=>'轧','鍘'=>'铡','閘'=>'闸','詐'=>'诈','債'=>'债','氈'=>'毡','盞'=>'盏','斬'=>'斩','輾'=>'辗','嶄'=>'崭','棧'=>'栈','戰'=>'战','綻'=>'绽','張'=>'张','漲'=>'涨','帳'=>'帐','賬'=>'账','脹'=>'胀','趙'=>'赵','蟄'=>'蛰','轍'=>'辙','鍺'=>'锗','這'=>'这','貞'=>'贞','針'=>'针','偵'=>'侦','診'=>'诊','鎮'=>'镇','陣'=>'阵','掙'=>'挣','睜'=>'睁','猙'=>'狰','幀'=>'帧','鄭'=>'郑','證'=>'证','織'=>'织','職'=>'职','執'=>'执','紙'=>'纸','摯'=>'挚','擲'=>'掷','幟'=>'帜','質'=>'质','鍾'=>'钟','終'=>'终','種'=>'种','腫'=>'肿','謅'=>'诌','軸'=>'轴','皺'=>'皱','晝'=>'昼','驟'=>'骤','豬'=>'猪','諸'=>'诸','誅'=>'诛','燭'=>'烛','矚'=>'瞩','囑'=>'嘱','貯'=>'贮','鑄'=>'铸','築'=>'筑','駐'=>'驻','專'=>'专','磚'=>'砖','轉'=>'转','賺'=>'赚','樁'=>'桩','莊'=>'庄','裝'=>'装','妝'=>'妆','壯'=>'壮','狀'=>'状','錐'=>'锥','贅'=>'赘','墜'=>'坠','綴'=>'缀','諄'=>'谆','濁'=>'浊','茲'=>'兹','資'=>'资','漬'=>'渍','蹤'=>'踪','綜'=>'综','總'=>'总','縱'=>'纵','鄒'=>'邹','詛'=>'诅','組'=>'组','鑽'=>'钻','緻'=>'致','兇'=>'凶','準'=>'准','闆'=>'板','靂'=>'雳','餘'=>'余','鍊'=>'链','洩'=>'泄'
];
function tradToSimp(string $str): string
{
    global $tradToSimpMap;
    return strtr($str, $tradToSimpMap);
}
/**
 * Curl初始化
 * @param array $extraOpts 额外配置
 * @return resource
 */
function mr_curl_init(array $extraOpts = [])
{
    global $proxy;
    $ch = curl_init();
    $defaults = [
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => MYRADIO_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => MYRADIO_CONNECT_TIMEOUT,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_DNS_CACHE_TIMEOUT => 120,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
        CURLOPT_HTTPHEADER => [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Referer: ' . MYRADIO_BASE . '/zh-TW'
        ]
    ];
    $opts = $extraOpts + $defaults;
    if (!empty($proxy)) {
        $opts[CURLOPT_PROXY] = $proxy;
        $opts[CURLOPT_PROXYTYPE] = CURLPROXY_HTTP;
    }
    curl_setopt_array($ch, $opts);
    return $ch;
}
/**
 * 指数退避重试封装
 * 回调可返回 ['stop'=>true, 'data'=>xxx] 强制终止重试
 * @param callable $cb
 * @param int $maxRetry
 * @return mixed
 */
function mr_retry_call(callable $cb, int $maxRetry = MYRADIO_MAX_RETRY)
{
    $attempt = 0;
    while ($attempt <= $maxRetry) {
        $ret = $cb();
        if (is_array($ret) && isset($ret['stop']) && $ret['stop']) {
            return $ret['data'] ?? false;
        }
        if ($ret !== false) {
            return $ret;
        }
        $attempt++;
        if ($attempt > $maxRetry) break;
        $sleepMs = (int)(pow(2, $attempt) * 200);
        usleep($sleepMs * 1000);
    }
    return false;
}
/**
 * 并发批量获取电台详情页HTML
 * @param array $sids 电台ID数组
 * @return array sid => ['code'=>int, 'body'=>string, 'error'=>string]
 */
function mr_multi_fetch_radios(array $sids): array
{
    $handles = [];
    $mh = curl_multi_init();
    $results = [];
    foreach ($sids as $sid) {
        $url = sprintf("%s/radios/%s", MYRADIO_BASE, $sid);
        $ch = mr_curl_init([CURLOPT_URL => $url]);
        $handles[$sid] = $ch;
        curl_multi_add_handle($mh, $ch);
    }
    $active = null;
    do {
        $status = curl_multi_exec($mh, $active);
        if ($status !== CURLM_OK) {
            mr_log('warn', "curl_multi exec error: %s", curl_multi_strerror($status));
            break;
        }
        if (curl_multi_select($mh) === -1) {
            usleep(1000);
        }
    } while ($active > 0);
    foreach ($handles as $sid => $ch) {
        $results[$sid] = [
            'code'  => curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'body'  => curl_multi_getcontent($ch),
            'error' => curl_error($ch),
        ];
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    return $results;
}
/**
 * 解析自定义协议 myPop / myBest / myAline
 * @param string $url
 * @return string 真实流媒体地址
 */
function resolve_myradio_url(string $url): string
{
    if (stripos($url, 'http://') === 0 || stripos($url, 'https://') === 0) {
        return $url;
    }
    try {
        // myPop 协议
        if (strpos($url, 'myPop') === 0) {
            $parts = explode(':', $url);
            $station = $parts[1] ?? '';
            $resp = mr_retry_call(function () use ($station) {
                $ch = mr_curl_init([
                    CURLOPT_URL => POP_API_URL,
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => http_build_query(['station' => $station])
                ]);
                $body = curl_exec($ch);
                $err = curl_error($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                if ($err !== '' || $body === false || $code < 200 || $code >= 300) {
                    return $code >= 400 && $code < 500 ? ['stop' => true, 'data' => false] : false;
                }
                $json = json_decode($body, true);
                if (is_array($json) && isset($json['data']['hlsurl'][$station])) {
                    return $json['data']['hlsurl'][$station];
                }
                return false;
            });
            if (!empty($resp)) return $resp;
            mr_log('warn', "myPop resolve fail station=%s", $station);
        }
        // myBest 协议
        if (strpos($url, 'myBest') === 0) {
            $parts = explode(':', $url);
            $station = $parts[1] ?? '';
            $resp = mr_retry_call(function () use ($station) {
                $ch = mr_curl_init([
                    CURLOPT_URL => BEST_API_URL,
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => http_build_query(['station' => $station])
                ]);
                $body = curl_exec($ch);
                $err = curl_error($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                if ($err !== '' || $body === false || $code < 200 || $code >= 300) {
                    return $code >= 400 && $code < 500 ? ['stop' => true, 'data' => false] : false;
                }
                $json = json_decode($body, true);
                if (is_array($json) && isset($json['data']['hlsurl'])) {
                    $hlsUrl = $json['data']['hlsurl'];
                    if (strpos($hlsUrl, 'http://') === 0) {
                        $hlsUrl = preg_replace('/^http:\/\//', 'https://', $hlsUrl, 1);
                    }
                    return $hlsUrl;
                }
                return false;
            });
            if (!empty($resp)) return $resp;
            mr_log('warn', "myBest resolve fail station=%s", $station);
        }
        // myAline 协议
        if (strpos($url, 'myAline') === 0) {
            $parts = explode(':', $url);
            $station = $parts[1] ?? '';
            $targetUrl = ($station === '1') ? ALINE_PLAYER_URL : ALINE_YOUNG_URL;
            $resp = mr_retry_call(function () use ($targetUrl) {
                $ch = mr_curl_init([CURLOPT_URL => $targetUrl]);
                $body = curl_exec($ch);
                $err = curl_error($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                if ($err !== '' || $body === false || $code < 200 || $code >= 300) {
                    return $code >= 400 && $code < 500 ? ['stop' => true, 'data' => false] : false;
                }
                return trim($body);
            });
            if (!empty($resp)) return $resp;
            mr_log('warn', "myAline resolve fail station=%s", $station);
        }
    } catch (Exception $e) {
        mr_log('warn', "resolve_myradio_url exception url=%s msg=%s", $url, $e->getMessage());
    }
    return '';
}
/**
 * 解析电台详情页HTML，提取结构化信息
 * @param string $sid
 * @param string $html
 * @return array|null
 */
function parse_radio_html(string $sid, string $html): ?array
{
    try {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();
        $xp = new DOMXPath($dom);
        // 提取 NEXT_DATA
        $scriptNode = $xp->query('//script[@id="__NEXT_DATA__"]')->item(0);
        if (!$scriptNode) {
            mr_log('error', "myradio %s cannot find __NEXT_DATA__", $sid);
            return null;
        }
        $rawJson = $scriptNode->nodeValue;
        $json = json_decode($rawJson, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            mr_log('error', "myradio %s json decode error: %s", $sid, json_last_error_msg());
            return null;
        }
        if (!is_array($json) || !isset($json['props']['pageProps']['radio'])) {
            mr_log('error', "myradio %s pageProps parse invalid", $sid);
            return null;
        }
        $radio = $json['props']['pageProps']['radio'];
        $rawUrl = $radio['url'] ?? '';
        $realUrl = resolve_myradio_url($rawUrl);
        mr_log('debug', "myradio %s raw=%s real=%s", $sid, $rawUrl, $realUrl);
        if (empty($realUrl)) {
            mr_log('warn', "myradio %s resolved stream url empty, skip", $sid);
            return null;
        }
        $name = $radio['name'] ?? '';
        if (function_exists('cleanStationName')) {
            $name = cleanStationName($name);
        } else {
            $name = trim($name);
        }
        $name = tradToSimp($name);
        $logo = '';
        if (!empty($radio['id'])) {
            $logo = "https://images.myradio.com.tw/images/{$radio['id']}.jpg";
        }
        return [
            'id'       => $radio['id'] ?? $sid,
            'name'     => $name,
            'url'      => $realUrl,
            'logo'     => $logo,
            'freq'     => tradToSimp($radio['des'] ?? ''),
            'tag'      => tradToSimp($radio['tag'] ?? ''),
            'official' => $radio['officialLink'] ?? '',
            'country'  => 'TW',
            'probe_ok' => null
        ];
    } catch (Exception $e) {
        mr_log('error', "parse_radio_html exception sid=%s msg=%s", $sid, $e->getMessage());
        return null;
    }
}
/**
 * 单个电台详情抓取（带重试，用于补采失败项）
 * @param string $sid
 * @return array|null
 */
function _fetch_myradio_one(string $sid): ?array
{
    global $MYRADIO_DEBUG;
    try {
        $url = sprintf("%s/radios/%s", MYRADIO_BASE, $sid);
        $result = mr_retry_call(function () use ($url, $sid, $MYRADIO_DEBUG) {
            $ch = mr_curl_init([CURLOPT_URL => $url]);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $cerr = curl_error($ch);
            curl_close($ch);
            if ($MYRADIO_DEBUG) {
                mr_log('debug', "sid=%s http_code=%s", $sid, $code);
            }
            if ($cerr !== '' || $body === false || $code < 200 || $code >= 300) {
                // 4xx错误直接终止重试
                if ($code >= 400 && $code < 500) {
                    return ['stop' => true, 'data' => false];
                }
                return false;
            }
            return $body;
        });
        if ($result === false) {
            mr_log('error', "myradio %s fetch html failed after retry", $sid);
            return null;
        }
        return parse_radio_html($sid, $result);
    } catch (Exception $e) {
        mr_log('error', "_fetch_myradio_one exception sid=%s msg=%s", $sid, $e->getMessage());
        return null;
    }
}
/**
 * 获取全部电台ID列表（DOM+XPath 提取）
 * @return array
 */
function fetch_myradio_id_list(): array
{
    $sampleUrl = MYRADIO_BASE . '/radios/A0801';
    $result = mr_retry_call(function () use ($sampleUrl) {
        $ch = mr_curl_init([CURLOPT_URL => $sampleUrl]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($err !== '' || $body === false || $code < 200 || $code >= 300) {
            if ($code >= 400 && $code < 500) {
                return ['stop' => true, 'data' => false];
            }
            return false;
        }
        return $body;
    });
    if ($result === false) {
        mr_log('error', "myradio sample radio page fetch failed, check network/proxy");
        return [];
    }
    // DOM+XPath 提取电台ID，兼容单双引号
    $ids = [];
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML($result);
    libxml_clear_errors();
    $xp = new DOMXPath($dom);
    $links = $xp->query('//a[starts-with(@href, "/radios/A")]/@href');
    foreach ($links as $link) {
        $href = $link->nodeValue;
        if (preg_match('#^/radios/(A\d+)$#', $href, $m)) {
            $ids[] = $m[1];
        }
    }
    $ids = array_unique($ids);
    sort($ids);
    mr_log('info', "myradio parse total %d radio ids from other-radio list", count($ids));
    return $ids;
}
// ===================== 缓存相关 =====================
function mr_load_cache(): array
{
    if (!MYRADIO_CACHE_ENABLE || !is_file(MYRADIO_CACHE_FILE)) {
        return [];
    }
    $content = @file_get_contents(MYRADIO_CACHE_FILE);
    if (!$content) return [];
    $data = json_decode($content, true);
    return is_array($data) ? $data : [];
}
function mr_save_cache(array $data): bool
{
    if (!MYRADIO_CACHE_ENABLE) return false;
    $content = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    return myradio_safe_write_file(MYRADIO_CACHE_FILE, $content);
}
/**
 * 采集全部电台（并发+缓存断点续采）
 * @return array
 */
function fetch_myradio_all(): array
{
    global $probe_mode, $streamProbeTimeout, $proxy;
    $ids = fetch_myradio_id_list();
    if (empty($ids)) return [];
    // 加载缓存，过滤已成功项
    $cache = mr_load_cache();
    $allResult = [];
    foreach ($cache as $item) {
        $allResult[$item['id']] = $item;
    }
    $processedIds = array_keys($allResult);
    $pendingIds = array_values(array_diff($ids, $processedIds));
    mr_log('info', "缓存命中 %d 个，待采集 %d 个", count($processedIds), count($pendingIds));
    if (empty($pendingIds)) {
        mr_log('info', "所有电台已在缓存中，无需重新采集");
        ksort($allResult);
        return array_values($allResult);
    }
    $doProbe = false;
    if (function_exists('isAllowProbe')) {
        $doProbe = isAllowProbe($probe_mode);
    }
    // 分批并发采集
    $chunks = array_chunk($pendingIds, MYRADIO_MAX_CONCURRENCY);
    $failIds = [];
    foreach ($chunks as $chunkIndex => $chunk) {
        mr_log('info', "处理第 %d/%d 批，数量 %d", $chunkIndex + 1, count($chunks), count($chunk));
        $batchResults = mr_multi_fetch_radios($chunk);
        foreach ($chunk as $sid) {
            $result = $batchResults[$sid] ?? null;
            if (!$result) {
                $failIds[] = $sid;
                continue;
            }
            if (!empty($result['error']) || $result['code'] < 200 || $result['code'] >= 300) {
                // 5xx和网络错误加入失败列表，后续重试
                if ($result['code'] >= 500 || !empty($result['error'])) {
                    $failIds[] = $sid;
                }
                mr_log('warn', "sid=%s 请求失败 code=%d error=%s", $sid, $result['code'], $result['error']);
                continue;
            }
            $item = parse_radio_html($sid, $result['body']);
            if ($item !== null) {
                if ($doProbe && function_exists('probeStreamUrl')) {
                    $item['probe_ok'] = probeStreamUrl($item['url'], $streamProbeTimeout, $proxy);
                }
                $allResult[$item['id']] = $item;
            } else {
                $failIds[] = $sid;
            }
        }
        // 每批保存缓存
        mr_save_cache($allResult);
        // 批次间延迟
        if ($chunkIndex < count($chunks) - 1) {
            usleep(MYRADIO_BATCH_DELAY * 1000);
        }
    }
    // 失败项逐个带重试补采
    if (!empty($failIds)) {
        mr_log('info', "开始补采 %d 个失败项", count($failIds));
        foreach ($failIds as $sid) {
            $item = _fetch_myradio_one($sid);
            if ($item !== null) {
                if ($doProbe && function_exists('probeStreamUrl')) {
                    $item['probe_ok'] = probeStreamUrl($item['url'], $streamProbeTimeout, $proxy);
                }
                $allResult[$item['id']] = $item;
            }
        }
        mr_save_cache($allResult);
    }
    ksort($allResult);
    return array_values($allResult);
}
// ===================== 输出生成 =====================
/**
 * 生成M3U播放列表（修复逗号解析bug）
 * @param array $stations
 * @param bool $onlyProbeOk
 * @return string
 */
function buildMyradioM3U(array $stations, bool $onlyProbeOk = false): string
{
    $lines = ['#EXTM3U'];
    $groupTitle = "中国台湾-电台";
    foreach ($stations as $st) {
        if ($onlyProbeOk && $st['probe_ok'] === false) {
            continue;
        }
        // 修复逗号bug：英文逗号转中文逗号，避免EXTINF格式损坏
        $name = str_replace(["\n", "\r", ','], ['', '', '，'], $st['name']);
        $url = $st['url'];
        $logo = $st['logo'] ?? '';
        if (!empty($logo)) {
            $lines[] = sprintf('#EXTINF:-1 group-title="%s",tvg-logo="%s",%s', $groupTitle, $logo, $name);
        } else {
            $lines[] = sprintf('#EXTINF:-1 group-title="%s",%s', $groupTitle, $name);
        }
        $lines[] = $url;
    }
    return implode("\n", $lines);
}
/**
 * 生成XMLTV频道片段
 * @param array $stations
 * @return string
 */
function buildMyradioXmltv(array $stations): string
{
    $out = '';
    foreach ($stations as $s) {
        $id = htmlspecialchars($s['id'], ENT_XML1);
        $name = htmlspecialchars($s['name'], ENT_XML1);
        $logo = htmlspecialchars($s['logo'] ?? '', ENT_XML1);
        $out .= "  <channel id=\"{$id}\">\n";
        $out .= "    <display-name>{$name}</display-name>\n";
        if (!empty($logo)) {
            $out .= "    <icon src=\"{$logo}\"/>\n";
        }
        $out .= "  </channel>\n";
    }
    return $out;
}
// ===================== 工具函数 =====================
/**
 * 日志输出
 */
function mr_log(string $level, string $fmt)
{
    $args = array_slice(func_get_args(), 2);
    $msg = vsprintf($fmt, $args);
    $now = date('Y-m-d H:i:s');
    $line = "[{$now}][MYRADIO-{$level}] {$msg}";
    if (php_sapi_name() === 'cli') {
        echo $line . "\n";
    } else {
        echo htmlspecialchars($line) . "<br />\n";
    }
}
/**
 * 原子安全写入文件
 */
function myradio_safe_write_file(string $filePath, string $content): bool
{
    $dir = dirname($filePath);
    if (!is_dir($dir)) {
        if (!@mkdir($dir, 0755, true)) {
            return false;
        }
    }
    $tmpFile = $filePath . '.tmp.' . uniqid();
    if (@file_put_contents($tmpFile, $content) === false) {
        @unlink($tmpFile);
        return false;
    }
    if (is_file($filePath)) {
        @unlink($filePath);
    }
    $ok = @rename($tmpFile, $filePath);
    if (!$ok) {
        @unlink($tmpFile);
    }
    return $ok;
}
// ==========================================
// 统一入口：CLI + Web
// ==========================================
$isCli = php_sapi_name() === 'cli';
$argv = $isCli ? $_SERVER['argv'] : [];

if ($isCli) {
    @set_time_limit(0);
    @ini_set('memory_limit', '512M');

    // 清空缓存命令
    if (isset($argv[1]) && $argv[1] === 'clear-cache') {
        @unlink(MYRADIO_CACHE_FILE);
        echo "✅ 缓存文件已清空\n";
        exit(0);
    }

    // 强制不缓存
    if (isset($argv[1]) && $argv[1] === '--no-cache') {
        $GLOBALS['MYRADIO_CACHE_ENABLE'] = false;
        @unlink(MYRADIO_CACHE_FILE);
        mr_log('info', "已禁用缓存，全量重新采集");
    }

    // 直接运行 php myradio.php 就执行采集
    $list = fetch_myradio_all();
    $m3uText = buildMyradioM3U($list, $CFG_ONLY_PROBE_OK);
    $ok = myradio_safe_write_file($CFG_OUT_M3U_PATH, $m3uText);

    if (!$ok) {
        mr_log('warn', "文件写入失败 {$CFG_OUT_M3U_PATH}，直接输出M3U内容：");
        echo "\n" . $m3uText . "\n";
    } else {
        mr_log('info', "✅ 采集完成，有效电台总数:" . count($list) . "，输出:{$CFG_OUT_M3U_PATH}");
    }
    exit(0);
}

// Web 模式（安全加固）
if (!$isCli) {
    $token = $_GET['token'] ?? '';
    if (empty(MYRADIO_WEB_TOKEN) || $token !== MYRADIO_WEB_TOKEN) {
        echo "Web访问已禁用，请在CLI命令行下运行脚本，或配置正确的访问密钥。";
        exit;
    }
    // 文件锁防止并发执行
    $lockFp = @fopen(MYRADIO_LOCK_FILE, 'w');
    if (!$lockFp || !@flock($lockFp, LOCK_EX | LOCK_NB)) {
        echo "已有采集任务正在运行，请稍后再试。";
        exit;
    }
    @set_time_limit(0);
    $proxy = $CFG_PROXY;
    $list = fetch_myradio_all();
    $m3uTextRaw = buildMyradioM3U($list, $CFG_ONLY_PROBE_OK);
    echo "<h3>采集完成，有效电台总数：" . count($list) . "</h3>";
    echo "<hr><pre>" . htmlspecialchars($m3uTextRaw) . "</pre>";
    @flock($lockFp, LOCK_UN);
    @fclose($lockFp);
    exit;
}
