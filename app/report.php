<?php
// Monthly email report (sent on the 23rd, the day after bill day) — server-side bill maths ported from the dashboard
require_once __DIR__ . '/util.php';
require_once __DIR__ . '/alerts.php';

function m_add($m, $k) { list($y, $mm) = array_map('intval', explode('-', $m)); $t = $y * 12 + $mm - 1 + $k; return sprintf('%04d-%02d', intdiv($t, 12), $t % 12 + 1); }
function cycle_of_bill($B) { $e = strtotime($B . '-22'); $s = strtotime(m_add($B, -1) . '-22'); return [$s, $e]; }
function energy_rs($S, $u, $status) {
    $T = $S['tariff'];
    if ($status === 'protected' && $u <= 200) { $a = $T['prot'][0]; $b = $T['prot'][1];
        return $u <= $a[0] ? [$u * $a[1], $a[2]] : [$a[0] * $a[1] + ($u - $a[0]) * $b[1], $b[2]]; }
    $s = end($T['unprot']); foreach ($T['unprot'] as $x) if ($u <= $x[0]) { $s = $x; break; }
    return [$u * $s[1], $s[2]];
}
function hist_units($S, $meter, $m) {
    foreach ($S['history'] ?? [] as $h) if (($h['m'] ?? '') === $m && isset($h[$meter])) return $h[$meter]['u'];
    foreach ($S['bills'] ?? [] as $b) if (($b['m'] ?? '') === $m && ($b['meter'] ?? '') === $meter) return $b['units'];
    return null;
}
/** Per-unit adjustment and tax rate learned from LESCO's own bills (same rule as the dashboard) */
function learnt_rates($S, $meter, $B) {
    $M = $S['meters'][$meter]; $adj = null; $tax = (float)$M['tax']; $L = [];
    foreach ($S['bills'] ?? [] as $b) if (($b['meter'] ?? '') === $meter && ($b['units'] ?? 0) >= 5 && isset($b['base'])) $L[] = $b;
    usort($L, function ($a, $b) { return strcmp($a['m'], $b['m']); });
    $fuel = function ($b) { if (isset($b['fpa']) && $b['fpa'] !== '') return (float)$b['fpa']; $g = ($b['total'] ?? 0) - $b['base'] - ($b['taxes'] ?? 0); return isset($b['total'], $b['taxes']) && $g > 3 ? round($g) : null; };
    $pick = $L[0] ?? null; foreach ($L as $b) if ($b['m'] <= $B) { $pick = $b; if ($fuel($b) !== null && isset($b['taxes']) && $b['base'] > 0) $tax = $b['taxes'] / $b['base'] * 100; }
    if ($pick) {
        list($e, $fix) = energy_rs($S, $pick['units'], $M['status']); $old = 0;
        if ($fuel($pick) === null) { $ref = m_add($pick['m'], -2); $v = $S['fca'][$ref] ?? null; $old = (($v === null || $v === '') ? (float)$S['fcaEst'] : (float)$v) * (hist_units($S, $meter, $ref) ?: 0); }
        $x = ($pick['base'] - $old - $e - $fix * $M['kw']) / $pick['units']; if ($x > -2 && $x < 12) $adj = $x;
    }
    return [$adj, $tax];
}
function bill_rs($S, $meter, $u, $B) {
    $M = $S['meters'][$meter]; list($e, $fixRate) = energy_rs($S, $u, $M['status']); list($adj, $tax) = learnt_rates($S, $meter, $B);
    $base = $e + $fixRate * $M['kw'] + ($adj !== null ? $adj * $u : (float)($M['calib'] ?? 0));
    $X = $S['ffca'] ?? []; $isF = isset($X['rate']) && $X['rate'] !== '' && !empty($X['from']) && $B >= $X['from'] && (empty($X['to']) || $B <= $X['to']);
    if ($isF) $fpa = (float)$X['rate'] * $u;
    else { $ref = m_add($B, -2); $v = $S['fca'][$ref] ?? null; $rate = ($v === null || $v === '') ? (float)$S['fcaEst'] : (float)$v; $fpa = $rate * (hist_units($S, $meter, $ref) ?: 0); }
    return $base + $fpa + $tax / 100 * ($base + $fpa);
}
function meter_at($S, $meter, $T) {
    $R = []; foreach ($S['readings'] ?? [] as $r) if (($r['m'] ?? '') === $meter && ($r['src'] ?? '') !== 'bill') $R[] = [strtotime(substr($r['t'], 0, 16)), (float)$r['r']];
    usort($R, function ($a, $b) { return $a[0] <=> $b[0]; }); $a = $b = null;
    foreach ($R as $x) { if ($x[0] <= $T) $a = $x; else { $b = $x; break; } }
    if ($a && $b && $b[0] - $a[0] <= 12 * 86400) return $a[1] + ($b[1] - $a[1]) * ($T - $a[0]) / ($b[0] - $a[0]);
    if ($a && $T - $a[0] <= 3 * 86400) return $a[1]; if ($b && $b[0] - $T <= 3 * 86400) return $b[1];
    return null;
}
function rs_fmt($v) { return 'Rs ' . number_format(round($v)); }

/** Build the report for bill month $B (the cycle that ended on the 22nd). Returns [subject, html, text]. */
function build_report($B) {
    $S = rj('data.json'); if (!$S) throw new RuntimeException('no data');
    list($s, $e) = cycle_of_bill($B); $mon = date('F Y', strtotime($B . '-01'));
    $rows = []; $tot = 0; $totAct = null; $units = []; $fromFc = false;
    $LB = array_values(array_filter($S['predLog'] ?? [], function ($x) use ($B) { return ($x['B'] ?? '') === $B; })); $lastFc = $LB ? end($LB) : null;
    foreach (['M1', 'M2'] as $m) {
        $a = meter_at($S, $m, $s); $b = meter_at($S, $m, $e - 3600);
        $u = ($a !== null && $b !== null) ? max(0, $b - $a) : null;
        if ($u === null && $lastFc) { $u = (float)$lastFc[$m][1]; $fromFc = true; }   // no reading near bill day: use the latest forecast
        $units[$m] = $u;
        $est = $u !== null ? bill_rs($S, $m, $u, $B) : null;
        $act = null; foreach ($S['bills'] ?? [] as $x) if (($x['m'] ?? '') === $B && ($x['meter'] ?? '') === $m) $act = $x;
        if ($est !== null) $tot += $est; if ($act) $totAct = ($totAct ?: 0) + (float)$act['total'];
        $rows[] = [$S['meters'][$m]['name'] ?? $m, $u, $est, $act];
    }
    // solar used in the cycle and what it saved (solar is on the meter that carried it; Meter 1 by default)
    $sun = 0.0; foreach ((rj('solis_daily.json')['days'] ?? []) as $d) { $t = strtotime($d['date']); if ($t >= $s && $t < $e) $sun += max(0, $d['solar_kwh'] - $d['grid_export_kwh']); }
    $saved = null; if ($units['M1'] !== null) $saved = bill_rs($S, 'M1', $units['M1'] + $sun, $B) - bill_rs($S, 'M1', $units['M1'], $B);
    // power cuts & overloads in the cycle
    $cuts = 0; $cutMin = 0; $ovl = 0;
    foreach ((rj('solis_extra.json')['alarms'] ?? []) as $a) {
        $b0 = (int)($a['alarmBeginTime'] ?? 0) / 1000; if ($b0 < $s || $b0 >= $e) continue; $e0 = (int)($a['alarmEndTime'] ?? 0) / 1000 ?: $b0;
        if (preg_match('/no-?grid/i', $a['alarmMsg'] ?? '') && $e0 - $b0 >= 600 && !is_switch((int)$b0, (int)$e0)) { $cuts++; $cutMin += ($e0 - $b0) / 60; }
        if (preg_match('/overload/i', $a['alarmMsg'] ?? '')) $ovl++;
    }
    // forecast accuracy: the forecast made ~10 days before bill day vs. this month's result
    $L = array_values(array_filter($S['predLog'] ?? [], function ($x) use ($B) { return ($x['B'] ?? '') === $B; })); $fc = null;
    if ($L) { usort($L, function ($a, $b) use ($e) { return abs(strtotime($a['d']) - ($e - 10 * 86400)) <=> abs(strtotime($b['d']) - ($e - 10 * 86400)); }); $fc = $L[0]; }
    $truth = $totAct !== null ? $totAct : ($tot > 0 && !$fromFc ? $tot : null);
    // next month's outlook
    $N = array_values(array_filter($S['predLog'] ?? [], function ($x) use ($B) { return ($x['B'] ?? '') === m_add($B, 1); })); $next = $N ? end($N) : null;
    $P = $S['solar'] ?? []; $life = rj('solis_extra.json')['lifetime'] ?? null;

    $h = function ($x) { return htmlspecialchars((string)$x); };
    $tr = function ($a, $b, $c = '') { return "<tr><td style='padding:6px 8px;border-bottom:1px solid #eee'>$a</td><td style='padding:6px 8px;border-bottom:1px solid #eee;text-align:right'>$b</td><td style='padding:6px 8px;border-bottom:1px solid #eee;text-align:right;color:#666'>$c</td></tr>"; };
    $html = "<div style='font:15px/1.5 -apple-system,Segoe UI,Arial,sans-serif;color:#1c1c1e;max-width:560px'>"
        . "<h2 style='margin:0 0 4px'>☀️ Rana House · {$h($mon)}</h2><div style='color:#666;margin-bottom:14px'>" . date('j M', $s) . ' – ' . date('j M', $e - 86400) . '</div>'
        . "<h3 style='margin:14px 0 6px'>🧾 Bills</h3><table style='border-collapse:collapse;width:100%'>"
        . $tr('<b>Meter</b>', '<b>Estimate</b>', '<b>Actual bill</b>');
    $text = "Rana House · $mon\n\nBILLS\n";
    foreach ($rows as $r) {
        $html .= $tr($h($r[0]) . ($r[1] !== null ? ' · ' . round($r[1]) . ' units' : ''), $r[2] !== null ? rs_fmt($r[2]) : '–', $r[3] ? rs_fmt($r[3]['total']) : 'not uploaded');
        $text .= "- {$r[0]}: " . ($r[1] !== null ? round($r[1]) . ' units, ' : '') . ($r[2] !== null ? rs_fmt($r[2]) : '–') . ($r[3] ? ' (actual ' . rs_fmt($r[3]['total']) . ')' : '') . "\n";
    }
    if ($fromFc) $html .= "<tr><td colspan='3' style='padding:6px 8px;color:#b25000;font-size:13px'>No meter reading near bill day, so units come from the dashboard's forecast. Send readings around the 22nd for exact figures.</td></tr>";
    $html .= $tr('<b>Total</b>', '<b>' . rs_fmt($tot) . '</b>', $totAct !== null ? '<b>' . rs_fmt($totAct) . '</b>' : '') . '</table>';
    $text .= 'Total: ' . rs_fmt($tot) . ($totAct !== null ? ' (actual ' . rs_fmt($totAct) . ')' : '') . "\n";
    $html .= "<h3 style='margin:18px 0 6px'>☀️ Solar</h3><table style='border-collapse:collapse;width:100%'>" . $tr('Solar units used', round($sun, 1)) . ($saved !== null ? $tr('Saved on the bill (about)', rs_fmt($saved)) : '');
    $html .= '</table>';
    $text .= "\nSOLAR\n- Used " . round($sun, 1) . " units" . ($saved !== null ? ', saved about ' . rs_fmt($saved) : '') . "\n";
    $html .= "<h3 style='margin:18px 0 6px'>🔌 Power</h3><table style='border-collapse:collapse;width:100%'>" . $tr('Power cuts (10+ min)', $cuts, $cuts ? round($cutMin / 60, 1) . ' h total' : '') . $tr('Inverter overloads', $ovl) . '</table>';
    $text .= "\nPOWER\n- $cuts power cuts" . ($cuts ? ', ' . round($cutMin / 60, 1) . ' h total' : '') . ", $ovl overloads\n";
    if ($fc && $truth !== null) {
        $err = $truth - $fc['rs'][1]; $in = $truth >= $fc['rs'][0] && $truth <= $fc['rs'][2];
        $html .= "<h3 style='margin:18px 0 6px'>🎯 Forecast check</h3><div>On " . date('j M', strtotime($fc['d'])) . ' the dashboard predicted <b>' . rs_fmt($fc['rs'][1]) . '</b> (' . rs_fmt($fc['rs'][0]) . '–' . rs_fmt($fc['rs'][2]) . '). '
            . ($totAct !== null ? 'Actual' : 'Estimate now') . ' <b>' . rs_fmt($truth) . '</b>: off by ' . rs_fmt(abs($err)) . ($in ? ' · inside the range ✓' : ' · outside the range') . '.</div>';
        $text .= "\nFORECAST CHECK\n- Predicted " . rs_fmt($fc['rs'][1]) . ', result ' . rs_fmt($truth) . ($in ? ' (in range)' : ' (outside range)') . "\n";
    }
    if ($next) {
        $html .= "<h3 style='margin:18px 0 6px'>🔮 Next month</h3><div>" . date('F', strtotime($next['B'] . '-01')) . ' bills likely <b>' . rs_fmt($next['rs'][1]) . '</b> (' . rs_fmt($next['rs'][0]) . '–' . rs_fmt($next['rs'][2]) . ').</div>';
        $text .= "\nNEXT MONTH\n- Likely " . rs_fmt($next['rs'][1]) . "\n";
    }
    $url = cfg()['site_url'] ?? '';
    if ($url) $html .= "<p style='margin-top:20px'><a href='{$h($url)}' style='color:#007aff'>Open the dashboard →</a></p>";
    $html .= "<p style='color:#999;font-size:12px;margin-top:18px'>Sent automatically on the 23rd by your Rana House dashboard.</p></div>";
    return ["☀️ Rana House · $mon: " . rs_fmt($totAct !== null ? $totAct : $tot), $html, $text];
}
function send_report($B, $to = null) {
    $c = cfg(); $to = $to ?: ($c['report_to'] ?? ''); if (!$to) throw new RuntimeException('No email address set (setup page)');
    list($subj, $html, $text) = build_report($B);
    $host = preg_replace('/^www\./', '', parse_url($c['site_url'] ?? 'http://localhost', PHP_URL_HOST) ?: 'localhost');
    $from = 'solar@' . $host; $bnd = 'b' . bin2hex(random_bytes(8));
    $headers = "From: Rana House <$from>\r\nReply-To: $from\r\nMIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"$bnd\"";
    $body = "--$bnd\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n$text\r\n--$bnd\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n$html\r\n--$bnd--";
    $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subj) . '?=', $body, $headers, '-f' . $from);
    if (!$ok) throw new RuntimeException('The server refused to send email (mail() failed)');
    return $subj;
}
