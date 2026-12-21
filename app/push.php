<?php
// Phone push notifications through ntfy (free app for Android & iPhone, no account) + email alerts
require_once __DIR__ . '/util.php';

function ntfy_topic() { return cfg()['ntfy_topic'] ?? ''; }
function ntfy_server() { return rtrim(cfg()['ntfy_server'] ?? 'https://ntfy.sh', '/'); }
/** Which screen an alert should open: tapping the notification goes straight there. */
function alert_link($text) {
    $u = rtrim(cfg()['site_url'] ?? '', '/'); if (!$u) return '';
    $t = strtolower($text);
    if (preg_match('/reading|meter reading/', $t)) return "$u/#reading";
    if (preg_match('/bill|units|200|protected/', $t) && !preg_match('/power cut|cut|overload|switch|breaker/', $t)) return "$u/#bill";
    if (preg_match('/tomorrow|forecast/', $t)) return "$u/#ahead";
    return "$u/#today";
}
function ntfy_send($text, $title = 'Rana House', $prio = 'default') {
    $t = ntfy_topic(); if (!$t) return 0;
    $lines = explode("\n", str_replace('*', '', $text));
    if (count($lines) > 1 && strlen($lines[0]) < 90) { $title = $lines[0]; $text = trim(implode("\n", array_slice($lines, 1))); }
    $hd = ['Title: =?UTF-8?B?' . base64_encode($title) . '?=', 'Priority: ' . $prio, 'Content-Type: text/plain; charset=utf-8'];
    if (!empty(cfg()['ntfy_token'])) $hd[] = 'Authorization: Bearer ' . cfg()['ntfy_token'];
    if ($lk = alert_link($title . ' ' . $text)) $hd[] = 'Click: ' . $lk;
    list($code, $out) = http_req('POST', ntfy_server() . '/' . rawurlencode($t), $hd, $text, 20);
    if ($code >= 400) throw new RuntimeException("ntfy HTTP $code: " . substr($out, 0, 120));
    return 1;
}
function email_alert($text) {
    $c = cfg(); $to = $c['alert_email'] ?? ''; if (!$to) return 0;
    $host = preg_replace('/^www\./', '', parse_url($c['site_url'] ?? 'http://localhost', PHP_URL_HOST) ?: 'localhost'); $from = 'solar@' . $host;
    $lines = explode("\n", str_replace('*', '', $text)); $subj = $lines[0];
    $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subj) . '?=', str_replace('*', '', $text) . "\n\nOpen: " . alert_link($text) . "\n— Rana House dashboard",
        "From: Rana House <$from>\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8", '-f' . $from);
    if (!$ok) throw new RuntimeException('mail() failed');
    return 1;
}
