<?php
// Rana House Power — web entry point (dashboard, login, api/*)
require_once __DIR__ . '/app/util.php';
require_once __DIR__ . '/app/auth.php';

$base = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
$path = '/' . ltrim(substr(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), strlen($base)), '/');
if ($path === '/index.php') $path = '/';
$method = $_SERVER['REQUEST_METHOD'];
$c = cfg();

if ($path === '/sw.js') {   // service worker (offline + instant open); served from here so the updater needs no new file rules
    header('Content-Type: application/javascript'); header('Cache-Control: no-cache'); header('Service-Worker-Allowed: ' . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/');
    echo str_replace('__VER__', trim((string)@file_get_contents(APP . '/VERSION')), (string)@file_get_contents(APP . '/sw.js')); exit;
}
if ($path === '/health') {
    foreach (['solis', 'alerts', 'auth', 'report', 'backup', 'push', 'telegram', 'update'] as $m) if (is_file(APP . "/$m.php")) require_once APP . "/$m.php";
    header('Content-Type: text/plain'); header('Cache-Control: no-store');
    echo is_file(APP . '/dashboard.html') && filesize(APP . '/dashboard.html') > 50000 ? 'ok ' . trim(@file_get_contents(APP . '/VERSION')) : 'missing dashboard'; exit;
}
if (empty($c['pw_hash'])) { header('Location: ' . $base . '/setup.php'); exit; }

// cron by web address (for hosts without command-line cron): /cron?key=...
if ($path === '/cron') {
    if (!hash_equals($c['cron_key'] ?? 'x', (string)($_GET['key'] ?? ''))) { http_response_code(403); exit('Forbidden'); }
    header('Content-Type: text/plain'); header('Cache-Control: no-store, private'); define('RANA_WEB_CRON', 1); require __DIR__ . '/cron.php'; exit;
}
// data push from another machine (fallback when the host blocks SolisCloud's port 13333)
if ($path === '/api/push' && $method === 'POST') {
    if (!hash_equals($c['cron_key'] ?? 'x', (string)($_GET['key'] ?? ''))) jout(['error' => 'forbidden'], 403);
    $in = json_decode(file_get_contents('php://input'), true);
    $ok = ['solis_today.json', 'solis_daily.json', 'solis_extra.json', 'solis_hourly.json', 'solis_climate.json'];
    if (!is_array($in) || !in_array($in['file'] ?? '', $ok, true) || !is_array($in['data'] ?? null)) jout(['error' => 'bad data'], 400);
    if ($in['file'] === 'solis_extra.json') {   // keep our own newer power-cut list
        $old = rj('solis_extra.json') ?: [];
        if (isset($old['alarms'], $old['alarms_at']) && strtotime($old['alarms_at']) > strtotime((string)($in['data']['fetched_at'] ?? '1970-01-01'))) { $in['data']['alarms'] = $old['alarms']; $in['data']['alarms_at'] = $old['alarms_at']; }
    }
    wj($in['file'], $in['data']);
    $kv = ['pushed_at' => time(), 'pushed_by' => substr((string)($in['from'] ?? 'mac'), 0, 40)];
    if (in_array($in['file'], ['solis_today.json', 'solis_daily.json'], true)) { $kv['last_fetch'] = date('Y-m-d\TH:i:s'); $kv['last_error'] = null; }
    status_set($kv); kick_cron(); jout(['ok' => true]);
}
// Telegram webhook (Telegram signs each call with our secret header)
if ($path === '/tg' && $method === 'POST') {
    if (empty($c['tg_secret']) || !hash_equals($c['tg_secret'], (string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''))) jout(['error' => 'forbidden'], 403);
    require_once APP . '/telegram.php';
    try { tg_handle(json_decode(file_get_contents('php://input'), true) ?: []); } catch (Throwable $e) { }
    jout(['ok' => true]);
}
if ($path === '/logout') { setcookie(COOKIE, '', 1, $base . '/'); header('Location: ./', true, 303); exit; }
if ($path === '/login') { if ($method === 'POST') do_login(); login_page(); }

if (!authed()) {
    if (strpos($path, '/api/') === 0) jout(['error' => 'login required'], 401);
    login_page();
}

if ($method === 'GET') {
    if ($path === '/' || $path === '/dashboard.html') {
        header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store');
        readfile(APP . '/dashboard.html'); exit;
    }
    if ($path === '/api/data') {
        kick_cron();
        require_once APP . '/alerts.php';
        jout(['state' => rj('data.json'), 'solis' => rj('solis_daily.json'), 'today' => rj('solis_today.json'), 'extra' => rj('solis_extra.json'),
            'climate' => rj('solis_climate.json'), 'hourly' => rj('solis_hourly.json'), 'fclog' => rj('forecast_log.json'), 'server' => server_status(), 'auth' => true]);
    }
    if ($path === '/api/whatsapp') { require_once APP . '/alerts.php'; jout(wa_public(wa_cfg())); }
    if ($path === '/api/nepra') { require_once APP . '/solis.php'; jout(nepra_items(isset($_GET['force']))); }
    if ($path === '/api/nepra_pdf') {
        require_once APP . '/solis.php';
        try { $b = nepra_pdf((string)($_GET['u'] ?? '')); header('Content-Type: application/pdf'); header('Cache-Control: no-store'); echo $b; exit; }
        catch (Throwable $e) { jout(['error' => $e->getMessage()], 502); }
    }
    jout(['error' => 'not found'], 404);
}

if ($method === 'POST') {
    $raw = file_get_contents('php://input');
    if (strlen($raw) > 5000000) jout(['error' => 'too big'], 413);
    if ($path === '/api/reading') {   // add meter readings on their own: never clashes with another device
        $in = json_decode($raw, true); $L = [];
        foreach (is_array($in) && is_array($in['readings'] ?? null) ? array_slice($in['readings'], 0, 100) : [] as $r) {
            if (!is_array($r) || !in_array($r['m'] ?? '', ['M1', 'M2'], true) || !is_numeric($r['r'] ?? null) || $r['r'] < 0 || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d$/', (string)($r['t'] ?? ''))) jout(['error' => 'that reading looks wrong'], 400);
            $L[] = ['t' => $r['t'], 'm' => $r['m'], 'r' => $r['r'] + 0, 'src' => 'manual'];
        }
        if (!$L) jout(['error' => 'no reading received'], 400);
        $lock = fopen(DATA . '/state.lock', 'c'); flock($lock, LOCK_EX);
        $cur = rj('data.json');
        if (!$cur || !isset($cur['meters'])) jout(['error' => 'the site has no data yet'], 409);
        $new = 0;
        foreach ($L as $r) {
            foreach ($cur['readings'] ?? [] as $o) if ($o['t'] === $r['t'] && $o['m'] === $r['m'] && (float)$o['r'] === (float)$r['r']) continue 2;
            $cur['readings'][] = $r; $new++;
        }
        if ($new) { $cur['rev'] = ($cur['rev'] ?? 0) + 1; copy(DATA . '/data.json', DATA . '/data.bak.json'); wj('data.json', $cur, true); }
        flock($lock, LOCK_UN); kick_cron();
        jout(['ok' => true, 'state' => $cur]);
    }
    if ($path === '/api/state') {
        $obj = json_decode($raw, true);
        if (!is_array($obj) || !isset($obj['meters'])) jout(['error' => 'bad data'], 400);
        $lock = fopen(DATA . '/state.lock', 'c'); flock($lock, LOCK_EX);
        $cur = rj('data.json');
        if ($cur && ($cur['rev'] ?? 0) >= ($obj['rev'] ?? 0)) jout(['error' => 'stale', 'state' => $cur], 409);
        if (is_file(DATA . '/data.json')) {
            copy(DATA . '/data.json', DATA . '/data.bak.json');
            @mkdir(DATA . '/backups', 0755, true);
            $daily = DATA . '/backups/data-' . date('Y-m-d') . '.json';
            if (!is_file($daily)) {
                copy(DATA . '/data.json', $daily);
                $all = glob(DATA . '/backups/data-*.json'); sort($all);
                foreach (array_slice($all, 0, max(0, count($all) - 60)) as $old) @unlink($old);
            }
        }
        wj('data.json', $obj, true);
        jout(['ok' => true]);
    }
    if ($path === '/api/whatsapp') {
        require_once APP . '/alerts.php';
        $in = json_decode($raw, true); if (!is_array($in)) jout(['error' => 'bad data'], 400);
        $w = wa_cfg(); $act = $in['action'] ?? '';
        if ($act === 'test') { list($ok, $errs) = wa_send("✅ Rana House alerts are working\nرانا ہاؤس الرٹس کام کر رہے ہیں", $in['phone'] ?? null); jout(['sent' => $ok, 'errors' => $errs]); }
        if ($act === 'remove') $w['recipients'] = array_values(array_filter($w['recipients'], function ($r) use ($in) { return ($r['phone'] ?? '') !== ($in['phone'] ?? ''); }));
        elseif ($act === 'add') {
            $ph = preg_replace('/[^0-9+]/', '', (string)($in['phone'] ?? '')); if (strpos($ph, '03') === 0) $ph = '+92' . substr($ph, 1);
            if (!preg_match('/^\+\d{10,15}$/', $ph) || trim((string)($in['apikey'] ?? '')) === '') jout(['error' => 'Phone like +923001234567 and the API key are needed'], 400);
            if (!$w['recipients']) $w['enabled'] = true;
            $w['recipients'] = array_values(array_filter($w['recipients'], function ($r) use ($ph) { return ($r['phone'] ?? '') !== $ph; }));
            $w['recipients'][] = ['name' => substr((string)($in['name'] ?? ''), 0, 40), 'phone' => $ph, 'apikey' => substr(trim((string)$in['apikey']), 0, 40)];
        } else {
            if (array_key_exists('enabled', $in)) $w['enabled'] = (bool)$in['enabled'];
            foreach (['solar_time', 'wapda_time'] as $k) if (preg_match('/^\d{1,2}:\d{2}$/', (string)($in[$k] ?? ''))) $w[$k] = $in[$k];
            if (is_array($in['alerts'] ?? null)) foreach ($in['alerts'] as $k => $v) if (array_key_exists($k, $w['alerts'])) $w['alerts'][$k] = (bool)$v;
        }
        wa_save($w); jout(wa_public($w));
    }
    if ($path === '/api/refresh') {   // only what changes minute to minute; the cron looks after the rest
        require_once APP . '/solis.php';
        @set_time_limit(100); $GLOBALS['SOLIS_QUICK'] = true; $part = (string)($_GET['part'] ?? ''); $err = null;
        $old = function ($at, $sec) { return !$at || time() - strtotime($at) > $sec; };
        if (($part === '' || $part === 'today') && $old((rj('solis_today.json') ?: [])['fetched_at'] ?? null, 60)) {
            try { fetch_today(); status_set(['today_error' => null]); } catch (Throwable $e) { $err = $e->getMessage(); status_set(['today_error' => substr($err, 0, 300)]); }
        }
        if (($part === '' || $part === 'alarms') && $old((rj('solis_extra.json') ?: [])['alarms_at'] ?? null, 60)) {
            try { fetch_alarms_only(); } catch (Throwable $e) { $err = $e->getMessage(); }
        }
        if ($part === 'daily' && $old((rj('solis_daily.json') ?: [])['fetched_at'] ?? null, 1200)) {
            try { fetch_daily(); status_set(['last_fetch' => date('Y-m-d\TH:i:s'), 'last_error' => null]); }
            catch (Throwable $e) { $err = $e->getMessage(); if (!push_fresh()) status_set(['last_error' => substr($err, 0, 400)]); }
        }
        jout(['ok' => $err === null, 'server' => server_status(), 'solis' => rj('solis_daily.json'), 'today' => rj('solis_today.json'), 'extra' => rj('solis_extra.json')]);
    }
    jout(['error' => 'not found'], 404);
}
jout(['error' => 'method'], 405);
