<?php
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') exit();

$config = [
    'timeout' => 30,
    'max_redirects' => 5,
    'cache_enabled' => true,
    'cache_dir' => __DIR__ . '/../cache',
    'log_enabled' => true,
    'log_file' => __DIR__ . '/../logs/proxy.log'
];

@mkdir($config['cache_dir'], 0755, true);
@mkdir(dirname($config['log_file']), 0755, true);

class ProxyHandler {
    private $config;
    private $blocked_domains = [];

    public function __construct($config) {
        $this->config = $config;
    }

    public function handleRequest() {
        try {
            $data = json_decode(file_get_contents('php://input'), true);
            
            if (!isset($data['url'])) {
                return $this->error('URL is required', 400);
            }

            $url = $data['url'];
            
            if (!filter_var($url, FILTER_VALIDATE_URL)) {
                return $this->error('Invalid URL', 400);
            }

            if ($this->isBlockedDomain($url)) {
                return $this->error('Domain is blocked', 403);
            }

            $options = [
                'block_cookies' => $data['blockCookies'] ?? false,
                'block_trackers' => $data['blockTrackers'] ?? true,
                'block_js' => $data['blockJS'] ?? false,
                'custom_agent' => $data['customAgent'] ?? $this->getDefaultAgent(),
                'timeout' => $data['timeout'] ?? $this->config['timeout']
            ];

            $response = $this->fetchUrl($url, $options);
            return $this->success($response);

        } catch (Exception $e) {
            $this->log('Error: ' . $e->getMessage());
            return $this->error($e->getMessage(), 500);
        }
    }

    private function fetchUrl($url, $options) {
        $cache_key = md5($url);
        $cached = $this->getFromCache($cache_key);
        if ($cached) return $cached;

        $curl = curl_init();
        
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $options['timeout'],
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT => $options['custom_agent'],
            CURLOPT_ACCEPT_ENCODING => 'gzip, deflate',
            CURLOPT_HTTPHEADER => $this->getHeaders($options),
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false
        ]);

        $response = curl_exec($curl);
        $info = curl_getinfo($curl);
        $error = curl_error($curl);
        curl_close($curl);

        if ($error) throw new Exception('cURL Error: ' . $error);
        if ($info['http_code'] >= 400) throw new Exception('HTTP Error: ' . $info['http_code']);

        $content = $this->processContent($response, $options);
        $title = $this->extractTitle($content);

        $result = [
            'content' => $content,
            'title' => $title,
            'url' => $info['url'] ?? $url,
            'status' => $info['http_code']
        ];

        $this->saveToCache($cache_key, $result);
        return $result;
    }

    private function processContent($html, $options) {
        if ($options['block_js']) {
            $html = preg_replace('/<script\b[^>]*>(.*?)<\/script>/is', '', $html);
            $html = preg_replace('/on\w+\s*=\s*["\'][^"\']*["\'']/i', '', $html);
        }

        if ($options['block_trackers']) {
            $html = preg_replace('/<script[^>]*google-analytics[^>]*>.*?<\/script>/is', '', $html);
            $html = preg_replace('/ga\.js|gtag\/js/i', '', $html);
        }

        if ($options['block_cookies']) {
            $script = '<script>Object.defineProperty(document, "cookie", {get: () => "", set: () => true});</script>';
            $html = str_replace('</head>', $script . '</head>', $html);
        }

        return $html;
    }

    private function extractTitle($html) {
        if (preg_match('/<title[^>]*>(.*?)<\/title>/i', $html, $matches)) {
            return trim(strip_tags($matches[1]));
        }
        return 'Untitled';
    }

    private function getHeaders($options) {
        return [
            'User-Agent: ' . $options['custom_agent'],
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,*/*;q=0.8',
            'Accept-Language: en-US,en;q=0.5',
            'DNT: 1',
            'Connection: keep-alive'
        ];
    }

    private function getDefaultAgent() {
        return 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36';
    }

    private function isBlockedDomain($url) {
        $parsed = parse_url($url);
        $host = $parsed['host'] ?? '';
        foreach ($this->blocked_domains as $domain) {
            if (stripos($host, $domain) !== false) return true;
        }
        return false;
    }

    private function getFromCache($key) {
        if (!$this->config['cache_enabled']) return null;
        $file = $this->config['cache_dir'] . '/' . $key;
        if (file_exists($file)) {
            $data = unserialize(file_get_contents($file));
            if (time() - filemtime($file) < 3600) return $data;
            else unlink($file);
        }
        return null;
    }

    private function saveToCache($key, $data) {
        if (!$this->config['cache_enabled']) return;
        $file = $this->config['cache_dir'] . '/' . $key;
        file_put_contents($file, serialize($data));
    }

    private function log($message) {
        if (!$this->config['log_enabled']) return;
        $timestamp = date('Y-m-d H:i:s');
        $log_message = "[{$timestamp}] {$message}\n";
        file_put_contents($this->config['log_file'], $log_message, FILE_APPEND);
    }

    private function success($data) {
        http_response_code(200);
        return json_encode(['success' => true, 'data' => $data]);
    }

    private function error($message, $code = 400) {
        http_response_code($code);
        return json_encode(['success' => false, 'error' => $message, 'code' => $code]);
    }
}

$handler = new ProxyHandler($config);
echo $handler->handleRequest();
?>