<?php
require_once __DIR__ . '/util.php';
const COOKIE = 'rana_session';
function make_token($days = 180) { $c = cfg(); $exp = (string)(time() + $days * 86400); return $exp . '.' . hash_hmac('sha256', $exp, $c['secret']); }
function token_ok($tok) {
    $c = cfg(); if (empty($c['secret']) || !is_string($tok) || strpos($tok, '.') === false) return false;
    list($exp, $sig) = explode('.', $tok, 2);
    return hash_equals(hash_hmac('sha256', $exp, $c['secret']), $sig) && (int)$exp > time();
}
function authed() { $c = cfg(); if (empty($c['pw_hash'])) return false; return token_ok($_COOKIE[COOKIE] ?? ''); }
function client_ip() { return $_SERVER['REMOTE_ADDR'] ?? '?'; }
function is_https() { return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'); }
function set_session() {
    $p = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/';
    $exp = time() + 180 * 86400;
    header('Set-Cookie: ' . COOKIE . '=' . make_token() . '; Expires=' . gmdate('D, d M Y H:i:s', $exp) . ' GMT; Max-Age=' . (180 * 86400)
        . '; Path=' . $p . '; HttpOnly; SameSite=Lax' . (is_https() ? '; Secure' : ''), false);
}
function login_page($err = '', $code = 200) {
    http_response_code($code); header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store');
    $e = htmlspecialchars($err);
    echo <<<HTML
<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="apple-mobile-web-app-capable" content="yes"><link rel="apple-touch-icon" href="icon.png"><link rel="manifest" href="manifest.json"><title>Rana House Power</title>
<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f2f2f7;font:17px -apple-system,system-ui,sans-serif;color:#1c1c1e}
@media(prefers-color-scheme:dark){body{background:#000;color:#fff}form{background:#1c1c1e!important}input{background:#2c2c2e!important;color:#fff}}
form{background:#fff;border-radius:22px;padding:28px;width:min(340px,90vw);text-align:center}h1{font-size:24px;margin:6px 0 18px}
input{width:100%;box-sizing:border-box;font-size:18px;padding:14px;border:none;border-radius:12px;background:#f2f2f7;margin-bottom:12px}
button{width:100%;padding:14px;border:none;border-radius:12px;background:#007aff;color:#fff;font:600 17px -apple-system,system-ui,sans-serif}.e{color:#ff3b30;font-size:14px;min-height:18px}</style></head>
<body><form method="post" action="login"><div style="font-size:40px">&#9728;&#65039;</div><h1>Rana House</h1>
<input type="password" name="password" placeholder="Password" autofocus autocomplete="current-password"><div class="e">$e</div><button>Sign in</button></form></body></html>
HTML;
    exit;
}
function do_login() {
    $ip = client_ip(); $F = rj('fails.json') ?: []; $mine = array_values(array_filter($F[$ip] ?? [], function ($t) { return time() - $t < 900; }));
    if (count($mine) >= 10) login_page('Too many tries. Wait 15 minutes.', 429);
    if (password_verify((string)($_POST['password'] ?? ''), cfg()['pw_hash'] ?? '')) {
        unset($F[$ip]); wj('fails.json', $F); set_session(); header('Location: ./', true, 303); exit;
    }
    $mine[] = time(); $F[$ip] = $mine; wj('fails.json', $F); sleep(1);
    login_page('Wrong password', 401);
}
