<?php
// WhatsApp alerts via CallMeBot (port of the Python alert rules)
require_once __DIR__ . '/util.php';

function wa_default() {
    return ['enabled' => false, 'recipients' => [], 'solar_time' => '08:30', 'wapda_time' => '15:30', 'summary_time' => '20:00',
        'alerts' => ['switch' => true, 'cuts' => true, 'overload' => true, 'data' => true, 'reading' => true, 'summary' => true]];
}
function wa_cfg() {
    $c = wa_default(); $u = rj('whatsapp_config.json') ?: [];
    foreach ($u as $k => $v) if ($k !== 'alerts') $c[$k] = $v;
    foreach (($u['alerts'] ?? []) as $k => $v) $c['alerts'][$k] = $v;
    return $c;
}
function wa_save($c) { wj('whatsapp_config.json', $c, true); @chmod(DATA . '/whatsapp_config.json', 0600); }
function wa_status($kv = null) { $s = rj('whatsapp_status.json') ?: ['last_check' => null, 'last_sent' => null, 'last_error' => null];
    if ($kv) { foreach ($kv as $k => $v) $s[$k] = $v; wj('whatsapp_status.json', $s); } return $s; }
function wa_public($c) {
    $o = $c; unset($o['recipients']);
    $o['recipients'] = array_map(function ($r) { return ['name' => $r['name'] ?? '', 'phone' => $r['phone'] ?? '', 'has_key' => !empty($r['apikey'])]; }, $c['recipients'] ?? []);
    $o['status'] = wa_status();
    return $o;
}
function wa_send($text, $only = null) {
    $sent = 0; $errs = [];
    foreach (wa_cfg()['recipients'] ?? [] as $r) {
        if ($only !== null && ($r['phone'] ?? '') !== $only) continue;
        if (empty($r['phone']) || empty($r['apikey'])) continue;
        $who = ($r['name'] ?? '') ?: $r['phone'];
        try {
            list(, $body) = http_req('GET', 'https://api.callmebot.com/whatsapp.php?' . http_build_query(['phone' => $r['phone'], 'apikey' => $r['apikey'], 'text' => $text]), [], null, 40);
            $low = strtolower($body);
            if (strpos($low, 'queued') !== false || strpos($low, 'message sent') !== false) $sent++;
            else {
                $why = trim(preg_replace('/\s+/', ' ', preg_replace('/<[^>]+>/', ' ', $body)));
                $parts = explode('Text to send:', $why); $why = end($parts);
                foreach ([$text, str_replace("\n", '%0A', $text), str_replace("\n", ' ', $text)] as $t) $why = str_replace($t, '', $why);
                $errs[] = "$who: " . substr(trim($why), 0, 160);
            }
        } catch (Throwable $e) { $errs[] = "$who: " . $e->getMessage(); }
        sleep(2);
    }
    $kv = ['last_error' => $errs ? implode('; ', $errs) : null]; if ($sent) $kv['last_sent'] = date('Y-m-d\TH:i:s');
    wa_status($kv);
    return [$sent, $errs];
}

/** Recent days count more (half-life 5 days): chance of a cut tomorrow, usual window, usual length, today's cuts */
function cut_model($alarms, $now) {
    $cuts = [];
    foreach ($alarms ?: [] as $a) {
        if (!preg_match('/no-?grid/i', (string)($a['alarmMsg'] ?? '')) || empty($a['alarmBeginTime'])) continue;
        $b = (int)$a['alarmBeginTime'] / 1000; $e = (int)($a['alarmEndTime'] ?? 0) / 1000 ?: $b;
        if (is_switch((int)$b, empty($a['alarmEndTime']) ? null : (int)$e)) continue;
        if ($e - $b >= 600) $cuts[] = [$b, $e - $b];
    }
    $day0 = strtotime(date('Y-m-d', $now)); $sw = $so = 0.0; $starts = [];
    for ($k = 1; $k <= 21; $k++) {
        $d0 = $day0 - $k * 86400; if ($d0 < strtotime('2026-11-22')) break;
        $w = pow(0.5, ($k - 1) / 5); $cs = array_filter($cuts, function ($c) use ($d0) { return $c[0] >= $d0 && $c[0] < $d0 + 86400; });
        $sw += $w; $so += $w * ($cs ? 1 : 0);
        foreach ($cs as $c) $starts[] = [(int)date('G', (int)$c[0]) * 60 + (int)date('i', (int)$c[0]), $w, $c[1]];
    }
    $p = ($so + 1) / ($sw + 2); $win = $dur = null;
    if (count($starts) >= 2) {
        $st = $starts; usort($st, function ($a, $b) { return $a[0] <=> $b[0]; }); $tot = array_sum(array_column($st, 1));
        $q = function ($f) use ($st, $tot) { $c = 0; foreach ($st as $x) { $c += $x[1]; if ($c >= $f * $tot) return $x[0]; } return end($st)[0]; };
        $win = [$q(.25), $q(.75)];
        $ds = $starts; usort($ds, function ($a, $b) { return $a[2] <=> $b[2]; }); $c = 0;
        foreach ($ds as $x) { $c += $x[1]; if ($c >= $tot / 2) { $dur = $x[2]; break; } }
    }
    $today = array_values(array_filter($cuts, function ($c) use ($day0) { return $c[0] >= $day0; }));
    return [$p, $win, $dur, $today];
}
/** Moving the breaker to Wapda in the evening also logs "no grid". From 3 pm, a real cut shows load on the inverter during it or after it. */
function is_switch($begun, $end) {
    if ((int)date('G', $begun) < 15) return false;
    $d = date('Y-m-d', $begun); $T = rj('solis_today.json') ?: [];
    if (($T['date'] ?? '') === $d) {
        foreach ($T['points'] ?? [] as $p) { $t = strtotime("$d {$p['t']}"); if ((($t >= $begun + 300 && (!$end || $t < $end)) || ($end && $t > $end)) && ($p['load'] ?? 0) > 15) return false; }
        return true;
    }
    if (!$end) return true;
    $H = (rj('solis_hourly.json') ?: [])[$d]['load'] ?? null; if (!$H) return false;
    $from = date('Y-m-d', $end) === $d ? (int)date('G', $end) + 1 : 24;
    foreach (array_slice($H, $from) as $v) if ($v > 5) return false;
    return true;
}
/** When will the power be back? From earlier cuts of 10+ min, recent ones count more. [unix time, % confident] or null */
function cut_back($alarms, $begun) {
    $P = [];
    foreach ($alarms ?: [] as $a) {
        if (!preg_match('/no-?grid/i', (string)($a['alarmMsg'] ?? '')) || empty($a['alarmBeginTime']) || empty($a['alarmEndTime']) || (string)($a['state'] ?? '') === '0') continue;
        $b = (int)($a['alarmBeginTime'] / 1000); $e = (int)($a['alarmEndTime'] / 1000);
        if ($e <= $begun && $e - $b > 600 && !is_switch($b, $e)) $P[] = [$b, $e - $b];
    }
    $est = function ($at) use ($P) {
        $L = []; foreach ($P as $x) if ($x[0] + $x[1] <= $at) $L[] = [$x[1], pow(0.5, ($at - $x[0]) / 86400 / 14)];
        if (count($L) < 3) return null;
        usort($L, function ($a, $b) { return $a[0] <=> $b[0]; }); $T = array_sum(array_column($L, 1)); $c = 0; $d = end($L)[0];
        foreach ($L as $x) { $c += $x[1]; if ($c >= 0.6 * $T) { $d = $x[0]; break; } }
        $d = (int)ceil(($d - 60) / 300) * 300; $k = 0; foreach ($L as $x) if ($x[0] <= $d + 60) $k++;
        return [$d, ($k + 1) / (count($L) + 2)];
    };
    $m = $est($begun); if (!$m) return null;
    $n = $hit = 0; foreach ($P as $x) { $r = $est($x[0]); if (!$r) continue; $n++; if ($x[1] <= $r[0] + 300) $hit++; }
    $q = $n >= 5 ? min($m[1], ($hit + 1) / ($n + 2)) : $m[1];
    return [$begun + $m[0], (int)round($q * 20) * 5];
}
function wa_summary($now) {
    $c = wa_cfg(); $E = rj('solis_extra.json') ?: []; $st = rj('data.json') ?: []; $sol = rj('solis_daily.json') ?: [];
    $day = date('Y-m-d', $now); $tm = date('Y-m-d', $now + 86400);
    $L = ['🌙 *Rana House · ' . date('d M', $now) . '*'];
    foreach ($sol['days'] ?? [] as $d) if (($d['date'] ?? '') === $day) $L[] = sprintf('☀️ Solar used today: %.1f units', max(0, ($d['solar_kwh'] ?? 0) - ($d['grid_export_kwh'] ?? 0)));
    list($p, $win, $dur, $today) = cut_model($E['alarms'] ?? [], $now);
    if ($today) $L[] = sprintf('🔌 Power cuts today: %d (%d min)', count($today), array_sum(array_column($today, 1)) / 60);
    $w = null; foreach ($E['weather'] ?? [] as $x) if (($x['date'] ?? '') === $tm) $w = $x;
    $kwp = (float)($st['solar']['kwp'] ?? 4.26); $tl = "\n*Tomorrow · کل*"; $cloudy = false;
    if ($w) {
        $cl = $w['cloud'] ?? 0; $sky = $cl < 25 ? '☀️ Sunny' : ($cl < 60 ? '⛅ Partly cloudy' : '☁️ Cloudy');
        $pos = ($w['eff'] ?? (($w['sun_kwh_m2'] ?? 0) * 1.2)) * $kwp * 0.86;
        $tl .= sprintf("\n%s · up to %.0f units of sun", $sky, $pos); $cloudy = $cl >= 70;
    }
    $sa = hm($c['solar_time']) + ($cloudy ? 30 : 0); $wa = hm($c['wapda_time']) - ($cloudy ? 30 : 0);
    $tl .= "\n🔁 Breaker: SOLAR " . ampm($sa) . ' → WAPDA ' . ampm($wa);
    if ($p >= 0.5 && $win) $tl .= sprintf("\n⚠️ Power cut likely (%d%%) around %s–%s", round($p * 100), ampm($win[0]), ampm($win[1])) . ($dur ? sprintf(', ~%d min', $dur / 60) : '');
    else $tl .= sprintf("\n🔌 Power cut chance %d%%", round($p * 100));
    $L[] = $tl;
    $log = array_values(array_filter($st['predLog'] ?? [], function ($x) use ($now) { return ($x['d'] ?? '') >= date('Y-m-d', $now - 2 * 86400); }));
    if ($log) { $x = end($log); $L[] = sprintf("\n🧾 %s bills likely Rs %s (Rs %s–%s)", date('F', strtotime($x['B'] . '-01')), number_format($x['rs'][1]), number_format($x['rs'][0]), number_format($x['rs'][2])); }
    return implode("\n", $L);
}
function last_reading_age($now) {
    $ts = []; foreach ((rj('data.json')['readings'] ?? []) as $r) if (($r['src'] ?? '') === 'manual' && !empty($r['t'])) $ts[] = $r['t'];
    if (!$ts) return null;
    return ($now - strtotime(substr(max($ts), 0, 16))) / 3600;
}
/** One pass of the alert rules; each alert goes out at most once (kept in whatsapp_state.json) */
function wa_check($now = null) {
    $now = $now ?: time(); $c = wa_cfg();
    wa_status(['last_check' => date('Y-m-d\TH:i:s', $now)]);
    $cc = cfg(); $any = !empty($cc['tg_chats']) || !empty($cc['ntfy_topic']) || !empty($cc['alert_email']);
    if (!$any && (empty($c['enabled']) || empty($c['recipients']))) return [];
    $st = rj('whatsapp_state.json') ?: []; $day = date('Y-m-d', $now);
    if (($st['day'] ?? '') !== $day) $st = ['day' => $day, 'sent' => [], 'alarms_seen' => $st['alarms_seen'] ?? []];
    $msgs = [];
    $once = function ($key, $text) use (&$st, &$msgs) { if (!in_array($key, $st['sent'], true)) { $st['sent'][] = $key; $msgs[] = $text; } };
    $mins = (int)date('G', $now) * 60 + (int)date('i', $now);
    $T = rj('solis_today.json') ?: []; $live = $T['live'] ?? []; $fresh = ($T['date'] ?? '') === $day; $A = $c['alerts']; $E = rj('solis_extra.json') ?: [];
    if (!empty($A['switch'])) {
        $cloud = 0; foreach ($E['weather'] ?? [] as $w) if (($w['date'] ?? '') === $day) $cloud = $w['cloud'] ?? 0;
        $cl = $cloud >= 70; $sa = hm($c['solar_time']) + ($cl ? 30 : 0); $wa = hm($c['wapda_time']) - ($cl ? 30 : 0);
        $note = $cl ? "\n(cloudy today · آج بادل ہیں)" : '';
        if ($sa <= $mins && $mins < $sa + 90) $once('solar', "☀️ Switch breaker to SOLAR now\nابھی بریکر سولر پر کر دیں" . $note);
        if ($wa <= $mins && $mins < $wa + 90) $once('wapda', "🔌 Switch breaker to WAPDA now\nابھی بریکر واپڈا پر کر دیں" . $note);
    }
    $sm = hm($c['summary_time'] ?? '20:00');
    if (!empty($A['summary']) && $sm <= $mins && $mins < $sm + 90 && !in_array('summary', $st['sent'], true)) {
        try { $once('summary', wa_summary($now)); } catch (Throwable $e) { wa_status(['last_error' => 'summary: ' . $e->getMessage()]); }
    }
    if (!empty($A['reading']) && $mins >= 19 * 60 && $mins < 21 * 60) {
        $age = last_reading_age($now);
        if ($age !== null && $age >= 44) $once('reading', sprintf("📟 No meter reading for %d days. Please send today's readings for Meter 1 and Meter 2.\nمیٹر ریڈنگ بھیج دیں", intdiv((int)$age, 24)));
    }
    if (!empty($A['data']) && $fresh && $mins >= 9 * 60 && $mins <= 16 * 60) {
        $age = ($now * 1000 - (float)($live['dataTimestamp'] ?? 0)) / 60000;
        if (!empty($live['dataTimestamp']) && $age > 45) $once('data', sprintf("📶 Solar data stopped %d min ago. Check inverter Wi-Fi.\nانورٹر کا وائی فائی چیک کریں", $age));
    }
    $seen = $st['alarms_seen'] ?? [];
    foreach ($E['alarms'] ?? [] as $a) {
        $msg = (string)($a['alarmMsg'] ?? ''); $b = $a['alarmBeginTime'] ?? null; if (!$b) continue;
        $key = "$msg|$b"; $active = (string)($a['state'] ?? '') === '0'; $begun = (int)($b / 1000);
        if ($now - $begun > 3 * 3600 && !isset($seen[$key])) { $seen[$key] = 'old'; continue; }
        $prev = $seen[$key] ?? null;
        if (preg_match('/no-?grid/i', $msg) && !empty($A['cuts'])) {
            if ($active && $prev === null && is_switch($begun, null)) continue;   // breaker moved to Wapda, or not certain yet: look again next time
            if ($active && $prev === null) { $bk = cut_back($E['alarms'] ?? [], $begun); $bt = $bk && $bk[0] > $now ? date('g:i a', $bk[0]) : null; $msgs[] = '⚠️ WAPDA gone at ' . date('H:i', $begun) . ($bt ? ". Likely back by $bt ({$bk[1]}%)" : '') . ". If on solar, switch off motor/iron/AC.\nواپڈا چلی گئی۔ موٹر، استری، اے سی بند کریں" . ($bt ? "\nاندازہ: " . date('g:i', $bk[0]) . " بجے تک واپس" : ''); $seen[$key] = 'on'; }
            elseif (!$active && ($prev === null || $prev === 'on')) {
                $e = $a['alarmEndTime'] ?? null;
                if ($prev === 'on' && $e) $msgs[] = sprintf("✅ WAPDA back at %s after %d min\nواپڈا واپس آ گئی", date('H:i', (int)($e / 1000)), ((int)$e - (int)$b) / 60000);
                $seen[$key] = 'done';
            }
        } elseif (preg_match('/overload/i', $msg) && !empty($A['overload'])) {
            if ($prev === null) { $msgs[] = '⚡ Inverter OVERLOAD at ' . date('H:i', $begun) . ". Switch off heavy loads.\nانورٹر اوورلوڈ، بھاری چیزیں بند کریں"; $seen[$key] = 'done'; }
        } elseif (!isset($seen[$key])) $seen[$key] = 'done';
    }
    if (count($seen) > 400) $seen = array_slice($seen, -300, null, true);
    $st['alarms_seen'] = $seen;
    wj('whatsapp_state.json', $st);
    if ($msgs) notify_all(implode("\n\n", $msgs));
    return $msgs;
}
/** Send to every channel that is set up (WhatsApp via CallMeBot, Telegram) */
function notify_all($text) {
    $c = wa_cfg(); $n = 0;
    if (!empty($c['enabled']) && !empty($c['recipients'])) { list($s) = wa_send($text); $n += $s; }
    require_once __DIR__ . '/push.php';
    foreach (['ntfy_send', 'email_alert'] as $fn) { try { $n += $fn($text); } catch (Throwable $e) { wa_status(['last_error' => "$fn: " . $e->getMessage()]); } }
    if (!empty(cfg()['tg_chats'])) { require_once __DIR__ . '/telegram.php'; list($s, $errs) = tg_broadcast($text); $n += $s; if ($errs) wa_status(['last_error' => implode('; ', $errs)]); }
    if ($n) wa_status(['last_sent' => date('Y-m-d\TH:i:s')]);
    return $n;
}
