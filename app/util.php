<?php
// Rana House Power — shared helpers (PHP 7.4+)
date_default_timezone_set('Asia/Karachi');
define('ROOT', dirname(__DIR__));
define('DATA', ROOT . '/data');
define('APP', __DIR__);

$GLOBALS['__rana_cfg'] = null;
function cfg() {
    if ($GLOBALS['__rana_cfg'] === null) { $f = DATA . '/config.php'; $c = file_exists($f) ? (include $f) : []; $GLOBALS['__rana_cfg'] = is_array($c) ? $c : []; }
    return $GLOBALS['__rana_cfg'];
}
function save_cfg(array $c) {
    $php = "<?php\n// Rana House Power settings (private)\nreturn " . var_export($c, true) . ";\n";
    $tmp = DATA . '/config.php.tmp';
    file_put_contents($tmp, $php, LOCK_EX);
    @chmod($tmp, 0600);
    rename($tmp, DATA . '/config.php');
    $GLOBALS['__rana_cfg'] = $c;
    if (function_exists('opcache_invalidate')) @opcache_invalidate(DATA . '/config.php', true);
}
function rj($name) {
    $f = DATA . '/' . $name;
    if (!is_file($f)) return null;
    $j = json_decode(file_get_contents($f), true);
    return $j === null ? null : $j;
}
function wj($name, $obj, $pretty = false) {
    $f = DATA . '/' . $name;
    $tmp = $f . '.tmp' . getmypid();
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | ($pretty ? JSON_PRETTY_PRINT : 0);
    file_put_contents($tmp, json_encode($obj, $flags), LOCK_EX);
    rename($tmp, $f);
}
function now_iso() { return date('Y-m-d\TH:i:sP'); }
function jout($obj, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo is_string($obj) ? $obj : json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}
function status_get() { return rj('status.json') ?: ['last_fetch' => null, 'last_error' => null]; }
function server_status() { $s = status_get(); if (push_fresh()) { $s['last_error'] = null; $s['via_mac'] = true; } return $s; }
// backup trigger: if the scheduled task hasn't run for 10 minutes, start it in the background via the web cron
function kick_cron() {
    $cs = rj('cron_state.json') ?: []; if (time() - ($cs['last_run'] ?? 0) < 600 || time() - ($cs['kicked'] ?? 0) < 300) return;
    $cs['kicked'] = time(); wj('cron_state.json', $cs); $c = cfg(); if (empty($c['site_url']) || empty($c['cron_key'])) return;
    try { http_req('GET', rtrim($c['site_url'], '/') . '/cron?key=' . $c['cron_key'] . '&t=' . time(), [], null, 2); } catch (Throwable $e) { }
}
function push_fresh($sec = 7200) { $p = status_get()['pushed_at'] ?? 0; return $p && time() - $p < $sec; }
function status_set(array $kv) { $s = status_get(); foreach ($kv as $k => $v) $s[$k] = $v; wj('status.json', $s); }

/** HTTP request with cURL (falls back to streams). Returns [code, body]. */
function http_req($method, $url, $headers = [], $body = null, $timeout = 30) {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => 'RanaHouseDashboard/2']);
        // plain POST (not CUSTOMREQUEST) so a 302 redirect is followed with GET — Google Apps Script needs this
        if ($method === 'POST') curl_setopt($ch, CURLOPT_POST, true);
        elseif ($method !== 'GET') curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $out = curl_exec($ch);
        if ($out === false) { $e = curl_error($ch); curl_close($ch); throw new RuntimeException("Network: $e"); }
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$code, $out];
    }
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", array_merge($headers, ['User-Agent: RanaHouseDashboard/2'])),
        'content' => $body, 'timeout' => $timeout, 'ignore_errors' => true]]);
    $out = @file_get_contents($url, false, $ctx);
    if ($out === false) throw new RuntimeException("Network error: $url");
    $code = 200;
    foreach ($http_response_header ?? [] as $h) if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $code = (int)$m[1];
    return [$code, $out];
}
function http_json($url, $params = [], $timeout = 60) {
    list($code, $b) = http_req('GET', $url . ($params ? '?' . http_build_query($params) : ''), [], null, $timeout);
    $j = json_decode($b, true);
    if ($code >= 400 || $j === null) throw new RuntimeException("HTTP $code from " . parse_url($url, PHP_URL_HOST) . ': ' . substr($b, 0, 160));
    return $j;
}
function hm($s) { $p = explode(':', $s ?: '0:0'); return (int)$p[0] * 60 + (int)($p[1] ?? 0); }
function ampm($m) { $m = (int)$m; $h = intdiv($m, 60); return sprintf('%d:%02d %s', ($h % 12) ?: 12, $m % 60, $h < 12 ? 'am' : 'pm'); }
