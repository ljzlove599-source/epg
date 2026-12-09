<?php
/**
 * 苏州4K EPG采集生成XMLTV
 * 运行环境：群晖、宝塔、Windows、Docker PHP
 * CLI运行示例：
 * php epg_suzhou.php
 * 自定义输出路径示例：修改 $outputPath
 */

date_default_timezone_set('Asia/Shanghai');

// ====================== 配置区【可自行修改】======================
$config = [
    'base_url'    => 'https://kszapi1.kan0512.com',
    'api_path'    => '/api/app/channel/live4kprogramlist',
    'timeout'     => 10,
    'max_retries' => 2,
    'user_agent'  => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',

    // 输出XML路径配置
    // 示例1：相对目录(脚本同级子文件夹) 'output/suzhou4k.xml'
    // 示例2：群晖绝对路径 '/volume1/web/epg/suzhou4k.xml'
    // 示例3：宝塔绝对路径 '/www/wwwroot/epgdata/suzhou4k.xml'
    'output_path' => __DIR__ . DIRECTORY_SEPARATOR . 'epg_sources' . DIRECTORY_SEPARATOR . 'epg_sz4k.xml',
];
// =================================================================

class SuzhouEPGGenerator
{
    private array $cfg;
    private DateTimeZone $tz;

    public function __construct(array $config)
    {
        $this->cfg = $config;
        $this->tz  = new DateTimeZone('Asia/Shanghai');
    }

   /**
 * HTTP GET 带重试【修复版】
 */
private function httpGet(string $url): string
{
    echo date('Y-m-d H:i:s') . " [DEBUG] 准备请求地址：{$url}" . PHP_EOL;
    $attempt = 0;
    while ($attempt <= $this->cfg['max_retries']) {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_CONNECTTIMEOUT => 5,   // 新增：连接超时（必须！防止DNS阻塞卡死）
            CURLOPT_TIMEOUT        => $this->cfg['timeout'],
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_USERAGENT     => $this->cfg['user_agent'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING       => '', // 兼容gzip压缩返回
        ]);

        $resp    = curl_exec($ch);
        $errno   = curl_errno($ch);
        $errmsg  = curl_error($ch);
        $httpCd  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        echo date('Y-m-d H:i:s') . " [DEBUG] 尝试{$attempt}：errno={$errno}, http_code={$httpCd}" . PHP_EOL;

        if ($errno === 0 && $httpCd === 200 && $resp !== false) {
            echo date('Y-m-d H:i:s') . " [DEBUG] 请求成功，返回长度：" . strlen($resp) . PHP_EOL;
            return $resp;
        }
        echo date('Y-m-d H:i:s') . " [WARN] 请求失败，错误信息：{$errmsg}" . PHP_EOL;
        $attempt++;
        usleep(300000);
    }
    throw new Exception("请求多次失败: {$url}");
}


    /**
     * 获取原始接口数据
     */
    public function fetchRawData(): array
    {
        $url = rtrim($this->cfg['base_url'], '/') . $this->cfg['api_path'];
        $raw = $this->httpGet($url);
        $json = json_decode($raw, true);

        if (!is_array($json)) {
            throw new Exception("JSON解析失败，响应片段：" . mb_substr($raw, 0, 600));
        }
        if (($json['code'] ?? -1) !== 0) {
            $msg = $json['message'] ?? '未知API错误';
            throw new Exception("API错误 code:{$json['code']}, msg:{$msg}");
        }
        return $json;
    }

    /**
     * 解析节目列表
     */
    public function parsePrograms(array $raw): array
    {
        $programList = $raw['data']['program_list'] ?? [];
        $channelId   = '苏州4K';
        $programs    = [];

        foreach ($programList as $group) {
            $childList = $group['child_list'] ?? [];
            foreach ($childList as $item) {
                $title  = trim($item['program_name'] ?? '');
                $startTs= (int)($item['start_time'] ?? 0);
                $endTs  = (int)($item['end_time'] ?? 0);

                if ($startTs <= 0 || $endTs <= $startTs || $title === '') {
                    continue;
                }

                $start = (new DateTime("@{$startTs}"))->setTimezone($this->tz);
                $end   = (new DateTime("@{$endTs}"))->setTimezone($this->tz);

                $programs[] = [
                    'channel_id' => $channelId,
                    'title'      => $title,
                    'start_dt'   => $start,
                    'end_dt'     => $end,
                ];
            }
        }
        return $programs;
    }

    /**
     * 构建标准XMLTV文本
     */
    public function buildXmlTv(array $programs): string
    {
        $xmlStr = '<?xml version="1.0" encoding="UTF-8"?>
<tv generator-info-name="SuzhouEPG-PHP" generator-info-version="1.0">
  <channel id="苏州4K">
    <display-name>苏州4K</display-name>
  </channel>
';
        foreach ($programs as $p) {
            $startAttr = $p['start_dt']->format('YmdHis O');
            $stopAttr  = $p['end_dt']->format('YmdHis O');
            $title     = htmlspecialchars($p['title'], ENT_XML1, 'UTF-8');

            $xmlStr .= <<<PROG
  <programme channel="苏州4K" start="{$startAttr}" stop="{$stopAttr}">
    <title>{$title}</title>
  </programme>

PROG;
        }
        $xmlStr .= '</tv>' . PHP_EOL;

        // 美化格式化输出
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->preserveWhiteSpace = false;
        $dom->formatOutput = true;
        $dom->loadXML($xmlStr);
        return $dom->saveXML();
    }

    /**
     * 写入文件，自动创建目录
     */
    public function saveFile(string $xmlContent, string $filePath): void
    {
        $dir = dirname($filePath);
        if (!is_dir($dir)) {
            if (!mkdir($dir, 0755, true)) {
                throw new Exception("目录创建失败：{$dir}，检查权限");
            }
        }
        if (file_put_contents($filePath, $xmlContent) === false) {
            throw new Exception("写入文件失败：{$filePath}，权限不足");
        }
    }

    /**
     * 一键执行主流程
     */
    public function run(string $outPath): void
    {
        echo date('Y-m-d H:i:s') . " 开始采集苏州4K EPG" . PHP_EOL;

        $raw = $this->fetchRawData();
        echo date('Y-m-d H:i:s') . " 接口数据拉取成功" . PHP_EOL;

        $programs = $this->parsePrograms($raw);
        echo date('Y-m-d H:i:s') . " 解析节目数量：" . count($programs) . PHP_EOL;

        $xmlText = $this->buildXmlTv($programs);
        $this->saveFile($xmlText, $outPath);

        echo date('Y-m-d H:i:s') . " ✅ XMLTV已保存至：{$outPath}" . PHP_EOL;
    }
}

// ============== 程序入口 ==============
try {
    $generator = new SuzhouEPGGenerator($config);
    $generator->run($config['output_path']);
} catch (Throwable $e) {
    echo date('Y-m-d H:i:s') . " ❌ 异常：" . $e->getMessage() . PHP_EOL;
    exit(1);
}
