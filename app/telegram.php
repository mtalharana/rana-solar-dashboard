<?php
// Telegram bot: alerts + two-way chat (send meter readings, ask for bill / tomorrow / now)
require_once __DIR__ . '/util.php';

function tg_api($method, $params = []) {
    $t = cfg()['tg_token'] ?? ''; if (!$t) throw new RuntimeException('Telegram bot not set up');
    list($code, $out) = http_req('POST', "https://api.telegram.org/bot$t/$method", ['Content-Type: application/json'], json_encode($params, JSON_UNESCAPED_UNICODE), 30);
    $j = json_decode($out, true);
    if (empty($j['ok'])) throw new RuntimeException('Telegram: ' . ($j['description'] ?? "HTTP $code"));
    return $j['result'];
}
function tg_say($chat, $text) { return tg_api('sendMessage', ['chat_id' => $chat, 'text' => str_replace('*', '', $text), 'disable_web_page_preview' => true]); }
function tg_chats() { return cfg()['tg_chats'] ?? []; }
function tg_broadcast($text) {
    $sent = 0; $errs = [];
    foreach (tg_chats() as $c) { try { tg_say($c['id'], $text); $sent++; } catch (Throwable $e) { $errs[] = ($c['name'] ?? $c['id']) . ': ' . $e->getMessage(); } }
    return [$sent, $errs];
}
/** Connect the bot: check the token, then point Telegram at this website (webhook). */
function tg_connect($token, $site) {
    $c = cfg(); $c['tg_token'] = $token;
    if (empty($c['tg_code'])) $c['tg_code'] = (string)random_int(100000, 999999);
    if (empty($c['tg_secret'])) $c['tg_secret'] = bin2hex(random_bytes(16));
    save_cfg($c);
    $me = tg_api('getMe');
    $c['tg_bot'] = $me['username'] ?? '';
    try { tg_api('setWebhook', ['url' => rtrim($site, '/') . '/tg', 'secret_token' => $c['tg_secret'], 'allowed_updates' => ['message']]); $c['tg_mode'] = 'webhook'; }
    catch (Throwable $e) { tg_api('deleteWebhook'); $c['tg_mode'] = 'poll'; }
    save_cfg($c);
    return $c;
}
function tg_help() {
    return "☀️ Rana House bot\n\n📟 Send meter readings like:\n4790.5 74490\n(Meter 1 first, or just one number)\n\nOther messages:\nbill – this month's bill forecast\nnow – solar right now\ntomorrow – tomorrow's plan\nhelp – this list";
}
/** Save readings sent as text. Numbers are matched to the meter whose last reading is closest. */
function tg_readings($nums) {
    $lock = fopen(DATA . '/state.lock', 'c'); flock($lock, LOCK_EX);
    $S = rj('data.json'); $last = [];
    foreach ($S['readings'] as $r) if (in_array($r['m'], ['M1', 'M2'], true) && (!isset($last[$r['m']]) || $r['t'] > $last[$r['m']]['t'])) $last[$r['m']] = $r;
    $now = date('Y-m-d\TH:i'); $out = []; $used = [];
    foreach ($nums as $v) {
        $best = null; foreach ($last as $m => $r) { if (isset($used[$m])) continue; $d = abs($v - $r['r']); if ($best === null || $d < $best[1]) $best = [$m, $d]; }
        if (!$best) continue; $m = $best[0]; $prev = (float)$last[$m]['r']; $diff = $v - $prev;
        if (($last[$m]['src'] ?? '') === 'manual' && time() - strtotime(substr($last[$m]['t'], 0, 16)) < 3600) {
            $before = null; foreach ($S['readings'] as $r) if ($r['m'] === $m && $r !== $last[$m] && ($before === null || $r['t'] > $before['t'])) $before = $r;
            if ($before) { $prev = (float)$before['r']; $diff = $v - $prev; }
        }
        if ($diff < 0) { $out[] = "⚠️ $v is lower than the last " . ($S['meters'][$m]['name'] ?? $m) . " reading ($prev). Not saved."; continue; }
        if ($diff > 400) { $out[] = "⚠️ $v is $diff units above the last " . ($S['meters'][$m]['name'] ?? $m) . " reading ($prev). Check the number. Not saved."; continue; }
        $name = $S['meters'][$m]['name'] ?? $m; $vs = rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.'); $used[$m] = 1;
        if (($last[$m]['src'] ?? '') === 'manual' && time() - strtotime(substr($last[$m]['t'], 0, 16)) < 3600) {   // correction within an hour
            foreach ($S['readings'] as $i => $r) if ($r === $last[$m]) { $S['readings'][$i]['r'] = $v; break; }
            $out[] = "✏️ $name corrected to $vs"; continue;
        }
        $S['readings'][] = ['t' => $now, 'm' => $m, 'r' => $v, 'src' => 'manual'];
        $days = max(0.01, (time() - strtotime(substr($last[$m]['t'], 0, 16))) / 86400);
        $out[] = sprintf("✅ %s: %s (+%.1f, about %.1f units/day)", $name, $vs, $diff, $diff / $days);
    }
    if ($used) {
        if (is_file(DATA . '/data.json')) copy(DATA . '/data.json', DATA . '/data.bak.json');
        $S['rev'] = ($S['rev'] ?? 0) + 1; wj('data.json', $S, true);
    }
    flock($lock, LOCK_UN);
    return implode("\n", $out) ?: 'No reading saved.';
}
function tg_bill_text() {
    $S = rj('data.json'); $L = $S['predLog'] ?? [];
    if (!$L) return 'No forecast yet. Open the dashboard once and it will be saved.';
    $x = end($L);
    return sprintf("🧾 %s bills (forecast from %s)\nMost likely Rs %s\nRange Rs %s – %s\nMeter 1 ≈ %d units · Meter 2 ≈ %d units",
        date('F', strtotime($x['B'] . '-01')), date('j M', strtotime($x['d'])), number_format($x['rs'][1]), number_format($x['rs'][0]), number_format($x['rs'][2]), $x['M1'][1], $x['M2'][1]);
}
function tg_now_text() {
    $T = rj('solis_today.json'); $L = $T['live'] ?? []; if (!$L) return 'No live solar data yet.';
    $pv = (float)($L['pac'] ?? 0); if (($L['pacStr'] ?? 'kW') === 'W') $pv /= 1000;
    $age = !empty($L['dataTimestamp']) ? round((time() * 1000 - (float)$L['dataTimestamp']) / 60000) : null;
    return sprintf("☀️ Solar now: %.2f kW\n📈 Today: %s units\n%s", $pv, $L['eToday'] ?? '?', $age !== null ? "Updated $age min ago" : '');
}
/** Handle one incoming Telegram update */
function tg_handle($u) {
    $msg = $u['message'] ?? null; if (!$msg || !isset($msg['chat']['id'])) return;
    $chat = $msg['chat']['id']; $text = trim((string)($msg['text'] ?? '')); $c = cfg();
    $known = false; foreach (tg_chats() as $x) if ((string)$x['id'] === (string)$chat) $known = true;
    $code = $c['tg_code'] ?? '';
    if (!$known) {
        if ($code && preg_match('/\b' . preg_quote($code, '/') . '\b/', $text)) {
            $c['tg_chats'][] = ['id' => $chat, 'name' => trim(($msg['from']['first_name'] ?? '') . ' ' . ($msg['from']['last_name'] ?? ''))];
            save_cfg($c); tg_say($chat, "✅ Linked! You'll get Rana House alerts here.\n\n" . tg_help());
        } else tg_say($chat, 'This is a private bot. Send the link code shown on the setup page.');
        return;
    }
    $low = strtolower($text);
    $bare = preg_replace('/\b(m(eter)?\s*[12])\b|[:=,;\/\-]/i', ' ', $text);
    if (preg_match('/^\s*\d{3,6}(\.\d{1,2})?(\s+\d{3,6}(\.\d{1,2})?)?\s*$/', $bare)) { preg_match_all('/\d{3,6}(?:\.\d{1,2})?/', $bare, $m); tg_say($chat, tg_readings(array_map('floatval', $m[0]))); return; }
    require_once __DIR__ . '/alerts.php';
    if (preg_match('/\b(bill|bil|بل)\b/u', $low)) tg_say($chat, tg_bill_text());
    elseif (preg_match('/\b(now|solar|abhi)\b/', $low)) tg_say($chat, tg_now_text());
    elseif (preg_match('/\b(tomorrow|kal|summary)\b/', $low)) tg_say($chat, wa_summary(time()));
    else tg_say($chat, tg_help());
}
/** Fallback when the webhook couldn't be set: read new messages on each cron run */
function tg_poll() {
    $c = cfg(); if (empty($c['tg_token']) || ($c['tg_mode'] ?? '') !== 'poll') return 0;
    $st = rj('tg_state.json') ?: ['offset' => 0];
    $ups = tg_api('getUpdates', ['offset' => $st['offset'], 'timeout' => 0, 'allowed_updates' => ['message']]);
    foreach ($ups as $u) { $st['offset'] = $u['update_id'] + 1; try { tg_handle($u); } catch (Throwable $e) { } }
    wj('tg_state.json', $st);
    return count($ups);
}
