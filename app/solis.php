<?php
// SolisCloud API + Open-Meteo weather/climate (port of solis_monitor.py)
require_once __DIR__ . '/util.php';

const SOLIS_BASE = 'https://www.soliscloud.com:13333';
const FIRST_MONTH = '2026-11';            // solar installed 22 Nov 2026
const TILT = 30, AZIMUTH = 0;             // panels: 30°, facing south (Open-Meteo: 0 = south)
const SUN_FROM = 8.5, SUN_TO = 15.5;      // hours the breaker is normally on solar

function inverter_sn() { return cfg()['inverter_sn'] ?? '1031731265301042'; }

function solis_post($path, $payload) {
    $c = cfg();
    if (empty($c['key_id']) || empty($c['key_secret'])) throw new RuntimeException('SolisCloud keys not set (open setup.php)');
    $body = json_encode($payload, JSON_UNESCAPED_SLASHES);
    $md5 = base64_encode(md5($body, true));
    $date = gmdate('D, d M Y H:i:s') . ' GMT';
    $sig = base64_encode(hash_hmac('sha1', "POST\n$md5\napplication/json\n$date\n$path", $c['key_secret'], true));
    $auth = "API {$c['key_id']}:$sig"; $relay = !empty($c['gdrive_url']) && !empty($c['solis_relay']);
    $direct = !$relay || (empty($GLOBALS['SOLIS_QUICK']) && (status_get()['relay_since'] ?? 0) < time() - 86400);   // retry the direct route once a day
    $code = 0; $out = '';
    if ($direct) {
        try { list($code, $out) = http_req('POST', SOLIS_BASE . $path, ["Content-MD5: $md5", 'Content-Type: application/json', "Date: $date", "Authorization: $auth"], $body, 40);
              if ($relay) status_set(['relay_since' => 0, 'solis_route' => 'direct']); }
        catch (RuntimeException $e) {
            if (!$relay && !empty($c['gdrive_url']) && strpos($e->getMessage(), 'Network') === 0 && (status_get()['relay_checked'] ?? 0) < time() - 3600) {
                status_set(['relay_checked' => time()]);   // port blocked: switch to the Google route if the script has it
                try { if (relay_ping() === 'ok') { $c['solis_relay'] = 1; save_cfg($c); $relay = true; } } catch (Throwable $e2) { }
            }
            if (!$relay) throw $e; status_set(['relay_since' => time()]); $direct = false;
        }
    }
    if (!$direct) list($code, $out) = solis_relay($path, $md5, $date, $auth, $body);
    if ($code >= 400) throw new RuntimeException("HTTP $code on $path: " . substr($out, 0, 200));
    $d = json_decode($out, true, 512, JSON_BIGINT_AS_STRING);
    if (!$d || empty($d['success']) || (string)($d['code'] ?? '') !== '0')
        throw new RuntimeException("API error on $path: " . ($d['code'] ?? '?') . ' ' . ($d['msg'] ?? substr($out, 0, 120)));
    return $d['data'];
}
/** SolisCloud call through the owner's Google Apps Script (same web app as the Drive backup). */
function solis_relay($path, $md5, $date, $auth, $body) {
    $c = cfg();
    list($code, $out) = http_req('POST', $c['gdrive_url'], ['Content-Type: application/json'],
        json_encode(['secret' => $c['gdrive_secret'] ?? '', 'action' => 'solis', 'path' => $path, 'md5' => $md5, 'date' => $date, 'auth' => $auth, 'body' => $body], JSON_UNESCAPED_SLASHES), 60);
    $j = json_decode($out, true);
    if (!$j || empty($j['ok'])) throw new RuntimeException('Google relay: ' . ($j['error'] ?? "HTTP $code " . substr(strip_tags($out), 0, 120)));
    status_set(['solis_route' => 'google']);
    return [(int)$j['code'], (string)$j['body']];
}
/** Is the Google relay installed? Old scripts only know backups, so the ping is a harmless tiny file for them. */
function relay_ping() {
    $c = cfg(); if (empty($c['gdrive_url'])) return 'no Google script yet';
    list($code, $out) = http_req('POST', $c['gdrive_url'], ['Content-Type: application/json'],
        json_encode(['secret' => $c['gdrive_secret'] ?? '', 'action' => 'ping', 'name' => 'rana-relay-ping.json', 'content' => '{}']), 40);
    $j = json_decode($out, true); return !empty($j['relay']) ? 'ok' : 'old script';
}
function kwh($r, $k) {
    $v = is_numeric($r[$k] ?? null) ? (float)$r[$k] : 0.0;
    $u = strtolower((string)($r[$k . 'Str'] ?? 'kWh'));
    $m = ['mwh' => 1000, 'gwh' => 1000000, 'wh' => 0.001][$u] ?? 1;
    return round($v * $m, 2);
}
function watts($p, $k) {
    $v = is_numeric($p[$k] ?? null) ? (float)$p[$k] : 0.0;
    $u = strtolower((string)($p[$k . 'Str'] ?? 'W'));
    return $u === 'kw' ? $v * 1000 : $v;
}
/** SolisCloud sends the solar curve in mW on some days. With no export solar = home - LESCO, so compare the sums. */
function fix_pv_scale($P) {
    $pv = $bal = 0; foreach ($P as $q) { $pv += $q['pv']; $bal += max(0, $q['load'] - $q['imp'] + $q['exp']); }
    if ($P && $pv > 20 * ($bal + 5 * count($P))) foreach ($P as $i => $q) $P[$i]['pv'] = (int)round($q['pv'] / 1000);
    return $P;
}
function first_present($r, ...$keys) { foreach ($keys as $k) if (array_key_exists($k, $r)) return $k; return $keys[0]; }
function rec_date($r) {
    $s = $r['dateStr'] ?? null;
    if (is_string($s) && strlen($s) >= 10 && $s[4] === '-') return substr($s, 0, 10);
    if (!empty($r['date'])) return date('Y-m-d', (int)($r['date'] / 1000));
    return '';
}
function month_of($r) {
    $s = $r['dateStr'] ?? null;
    if (is_string($s) && strlen($s) >= 7 && $s[4] === '-') return substr($s, 0, 7);
    if (isset($r['date']) && is_numeric($r['date'])) return date('Y-m', (int)($r['date'] / 1000));
    return substr((string)($r['date'] ?? ''), 0, 7);
}
function energy_row($r) {
    return ['solar_kwh' => kwh($r, first_present($r, 'energy', 'PvEnergy')),
        'grid_import_kwh' => kwh($r, first_present($r, 'gridPurchasedEnergy', 'gridPurchased')),
        'grid_export_kwh' => kwh($r, first_present($r, 'gridSellEnergy', 'gridSell')),
        'load_kwh' => kwh($r, first_present($r, 'consumeEnergy', 'homeLoadEnergy'))];
}
function records($d) { if (isset($d[0]) || $d === []) return $d; $p = $d['page'] ?? $d; return $p['records'] ?? []; }
function scalars($d) { $o = []; foreach (($d ?: []) as $k => $v) if (!is_array($v)) $o[$k] = $v; return $o; }

function station_id() {
    $s = rj('solis_station.json');
    if ($s && !empty($s['id'])) return $s['id'];
    $st = solis_post('/v1/api/userStationList', ['pageNo' => 1, 'pageSize' => 20])['page']['records'][0];
    wj('solis_station.json', ['id' => $st['id'], 'name' => $st['stationName'] ?? null]);
    return $st['id'];
}

/** Daily totals since installation -> solis_daily.json (+ a few live values) */
function fetch_daily() {
    $sid = station_id();
    $rows = [];
    list($y, $m) = array_map('intval', explode('-', FIRST_MONTH));
    // finished months don't change: keep them, ask only for this month and the last one
    $from = date('Y-m', strtotime('first day of last month')); $have = [];
    foreach ((rj('solis_daily.json') ?: [])['days'] ?? [] as $r) if (($r['date'] ?? '') !== '' && $r['date'] < "$from-01") $have[$r['date']] = $r;
    if ($have && min(array_keys($have)) <= '2026-11-22') { $rows = $have; list($y, $m) = array_map('intval', explode('-', $from)); }
    $end = (int)date('Y') * 12 + (int)date('n');
    for ($k = $y * 12 + $m; $k <= $end; $k++) {
        $mm = sprintf('%04d-%02d', intdiv($k - 1, 12), ($k - 1) % 12 + 1);
        foreach ((solis_post('/v1/api/stationMonth', ['id' => $sid, 'money' => 'PKR', 'month' => $mm, 'timeZone' => 5]) ?: []) as $r) {
            $d = rec_date($r);
            if ($d) $rows[$d] = ['date' => $d] + energy_row($r);
        }
    }
    ksort($rows);
    $out = ['fetched_at' => now_iso(), 'days' => array_values($rows)];
    try {
        $d = solis_post('/v1/api/inverterDetail', ['sn' => inverter_sn()]);
        $keep = ['pac', 'pacStr', 'eToday', 'eTodayStr', 'pSum', 'pSumStr', 'familyLoadPower', 'familyLoadPowerStr', 'batteryCapacitySoc',
            'gridPurchasedTodayEnergy', 'gridPurchasedTodayEnergyStr', 'gridSellTodayEnergy', 'gridSellTodayEnergyStr', 'state', 'dataTimestamp'];
        $out['live'] = array_intersect_key($d, array_flip($keep));
    } catch (Throwable $e) { $out['live_error'] = $e->getMessage(); }
    wj('solis_daily.json', $out, true);
    return count($rows);
}

const LIVE_KEYS = ['pac', 'pacStr', 'eToday', 'eTodayStr', 'uAc1', 'iAc1', 'fac', 'inverterTemperature', 'state', 'currentState', 'alarmState',
    'psum', 'pSum', 'pSumStr', 'familyLoadPower', 'familyLoadPowerStr', 'bypassLoadPower', 'bypassLoadPowerStr', 'homeLoadTodayEnergy',
    'homeLoadEnergy', 'gridPurchasedTodayEnergy', 'gridPurchasedEnergy', 'gridSellTodayEnergy', 'dcBus', 'uPv1', 'iPv1', 'pow1', 'uPv2',
    'iPv2', 'pow2', 'timeStr', 'dataTimestamp', 'fullHour', 'power', 'powerStr', 'eTotal', 'eTotalStr', 'eMonth', 'eMonthStr', 'eYear',
    'eYearStr', 'inverterTemperature2', 'stateExceptionFlag'];

/** Today's 5-minute curve + live inverter values -> solis_today.json */
function fetch_today() {
    $sid = station_id();
    $out = ['fetched_at' => now_iso(), 'date' => date('Y-m-d'), 'points' => [], 'live' => []];
    foreach ((solis_post('/v1/api/stationDay', ['id' => $sid, 'money' => 'PKR', 'time' => $out['date'], 'timeZone' => 5]) ?: []) as $p) {
        $t = substr((string)($p['timeStr'] ?? ''), 0, 5) ?: date('H:i', (int)($p['time'] / 1000));
        $out['points'][] = ['t' => $t, 'pv' => (int)round(watts($p, 'power')), 'load' => (int)round((float)($p['consumeEnergy'] ?? 0)),
            'imp' => (int)round((float)($p['psumFu'] ?? 0)), 'exp' => (int)round((float)($p['psumZheng'] ?? 0))];
    }
    $out['points'] = fix_pv_scale($out['points']);
    $inv = solis_post('/v1/api/inverterDetail', ['sn' => inverter_sn()]);
    $out['live'] = array_intersect_key($inv, array_flip(LIVE_KEYS));
    wj('solis_today.json', $out);
    return count($out['points']);
}

function fetch_alarm_list($sid = null) {
    $sid = $sid ?: station_id();
    $keep = array_flip(['alarmCode', 'alarmMsg', 'alarmLevel', 'alarmBeginTime', 'alarmEndTime', 'state', 'advice', 'alarmDeviceSn']);
    return array_map(function ($r) use ($keep) { return array_intersect_key($r, $keep); },
        records(solis_post('/v1/api/alarmList', ['pageNo' => 1, 'pageSize' => 100, 'stationId' => (string)$sid])));
}
function fetch_alarms_only() {
    $ex = rj('solis_extra.json') ?: ['errors' => []];
    $ex['alarms'] = fetch_alarm_list();
    $ex['alarms_at'] = now_iso();
    wj('solis_extra.json', $ex);
}

// ---------- weather & climate ----------
function eff_wm2($g, $t) {               // sun on panels minus heat loss (Ross: cell = air + 0.03·G; −0.35%/°C over 25)
    if ($g === null || $g <= 0) return 0.0;
    $cell = ($t === null ? 25 : $t) + 0.03 * $g;
    return $g * max(0.6, 1 - 0.0035 * ($cell - 25));
}
function daily_from_hourly($h) {
    $days = [];
    foreach ($h['time'] as $i => $t) {
        $d = substr($t, 0, 10); $hr = (int)substr($t, 11, 2);
        $g = $h['global_tilted_irradiance'][$i]; $tc = $h['temperature_2m'][$i];
        if (!isset($days[$d])) $days[$d] = ['date' => $d, 'gti' => 0.0, 'eff' => 0.0, 't' => [], 'h' => array_fill(0, 24, 0), 'cdh' => 0.0, 'cdh_sun' => 0.0];
        $e = eff_wm2($g, $tc);
        $days[$d]['gti'] += ($g ?: 0) / 1000; $days[$d]['eff'] += $e / 1000; $days[$d]['h'][$hr] = (int)round($e);
        if ($tc !== null) {
            $days[$d]['t'][] = $tc; $c = max(0.0, $tc - 24);
            $days[$d]['cdh'] += $c;
            if ($hr + 0.5 >= SUN_FROM && $hr + 0.5 <= SUN_TO) $days[$d]['cdh_sun'] += $c;
        }
    }
    ksort($days);
    $out = [];
    foreach ($days as $x) {
        if (!$x['t']) continue;
        $out[] = ['date' => $x['date'], 'gti' => round($x['gti'], 2), 'eff' => round($x['eff'], 2), 'tmean' => round(array_sum($x['t']) / count($x['t']), 1),
            'tmax' => round(max($x['t']), 1), 'cdh' => round($x['cdh'], 1), 'cdh_sun' => round($x['cdh_sun'], 1), 'h' => $x['h']];
    }
    return $out;
}
function fetch_weather($lat, $lon) {
    $base = ['latitude' => $lat, 'longitude' => $lon, 'timezone' => 'Asia/Karachi', 'past_days' => 31, 'forecast_days' => 3];
    $d = http_json('https://api.open-meteo.com/v1/forecast', $base + ['daily' => 'shortwave_radiation_sum,cloud_cover_mean'])['daily'];
    $hr = http_json('https://api.open-meteo.com/v1/forecast', $base + ['hourly' => 'global_tilted_irradiance,temperature_2m', 'tilt' => TILT, 'azimuth' => AZIMUTH])['hourly'];
    $by = []; foreach (daily_from_hourly($hr) as $x) $by[$x['date']] = $x;
    $out = [];
    foreach ($d['time'] as $i => $day) {
        $mj = $d['shortwave_radiation_sum'][$i]; if ($mj === null) continue;
        $x = $by[$day] ?? [];
        $out[] = ['date' => $day, 'sun_kwh_m2' => round($mj / 3.6, 2), 'cloud' => $d['cloud_cover_mean'][$i] ?? null, 'gti' => $x['gti'] ?? null,
            'eff' => $x['eff'] ?? null, 'tmean' => $x['tmean'] ?? null, 'tmax' => $x['tmax'] ?? null, 'cdh' => $x['cdh'] ?? null,
            'cdh_sun' => $x['cdh_sun'] ?? null, 'h' => $x['h'] ?? null];
    }
    return $out;
}
/** ~6 years of daily temperature / cooling degree-hours / tilted sun (refreshed monthly) */
function fetch_climate($lat, $lon, $years = 6) {
    $old = rj('solis_climate.json');
    if ($old && !empty($old['fetched_at']) && time() - strtotime($old['fetched_at']) < 25 * 86400) return 'cached';
    $end = date('Y-m-d', time() - 6 * 86400); $ey = (int)substr($end, 0, 4);
    $rows = [];
    for ($y = $ey - $years + 1; $y <= $ey; $y++) {
        $hr = http_json('https://archive-api.open-meteo.com/v1/archive', ['latitude' => $lat, 'longitude' => $lon, 'timezone' => 'Asia/Karachi',
            'start_date' => "$y-01-01", 'end_date' => $y < $ey ? "$y-12-31" : $end, 'hourly' => 'global_tilted_irradiance,temperature_2m',
            'tilt' => TILT, 'azimuth' => AZIMUTH], 90)['hourly'];
        foreach (daily_from_hourly($hr) as $x) $rows[] = [$x['date'], $x['tmean'], $x['cdh'], $x['cdh_sun'], $x['eff']];
        unset($hr);
    }
    wj('solis_climate.json', ['fetched_at' => now_iso(), 'cols' => ['date', 'tmean', 'cdh', 'cdh_sun', 'eff'], 'rows' => $rows]);
    return count($rows) . ' days';
}
/** Average load and solar per hour for each of the last 30 days -> solis_hourly.json */
function fetch_hourly($sid, $days = 30, $maxCalls = 12) {
    $have = rj('solis_hourly.json') ?: [];
    $need = [];
    for ($k = 1; $k <= $days; $k++) { $d = date('Y-m-d', strtotime("-$k day")); if (!isset($have[$d]) && $d >= '2026-11-22') $need[] = $d; }
    foreach (array_slice($need, 0, $maxCalls) as $d) {
        $pts = solis_post('/v1/api/stationDay', ['id' => $sid, 'money' => 'PKR', 'time' => $d, 'timeZone' => 5]) ?: [];
        $load = $pv = array_fill(0, 24, 0.0); $n = array_fill(0, 24, 0);
        $sp = $sb = 0; foreach ($pts as $p) { $sp += watts($p, 'power'); $sb += max(0, (float)($p['consumeEnergy'] ?? 0) - (float)($p['psumFu'] ?? 0) + (float)($p['psumZheng'] ?? 0)); }
        $scale = $sp > 20 * ($sb + 5 * count($pts)) ? 1000 : 1;   // whole day came in mW
        foreach ($pts as $p) {
            $t = substr((string)($p['timeStr'] ?? ''), 0, 5); if (strlen($t) < 5) continue;
            $h = (int)substr($t, 0, 2); $w = watts($p, 'power') / $scale;
            $load[$h] += (float)($p['consumeEnergy'] ?? 0); $pv[$h] += $w; $n[$h]++;
        }
        if ($pts) {
            $L = $P = [];
            for ($h = 0; $h < 24; $h++) { $L[] = $n[$h] ? (int)round($load[$h] / $n[$h]) : null; $P[] = $n[$h] ? (int)round($pv[$h] / $n[$h]) : null; }
            $have[$d] = ['load' => $L, 'pv' => $P];
        }
        usleep(600000);
    }
    $keep = []; for ($k = 1; $k <= 60; $k++) $keep[date('Y-m-d', strtotime("-$k day"))] = 1;
    $have = array_intersect_key($have, $keep); ksort($have);
    wj('solis_hourly.json', (object)$have);
    return count($have);
}

/** System info, totals, alarms, Wi-Fi stick, strings, weather, climate, hourly -> solis_extra.json */
function fetch_extra() {
    $sid = station_id();
    $out = ['fetched_at' => now_iso(), 'errors' => []];
    $safe = function ($name, $fn) use (&$out) { try { $out[$name] = $fn(); } catch (Throwable $e) { $out['errors'][$name] = substr($e->getMessage(), 0, 300); } };
    $safe('station', function () use ($sid) { return scalars(solis_post('/v1/api/stationDetail', ['id' => $sid])); });
    $safe('months', function () use ($sid) {
        $rows = []; $y = (int)date('Y');
        foreach ([$y - 1, $y] as $yy) foreach ((solis_post('/v1/api/stationYear', ['id' => $sid, 'money' => 'PKR', 'year' => (string)$yy, 'timeZone' => 5]) ?: []) as $r) {
            $m = month_of($r); if ($m) $rows[] = ['month' => $m] + energy_row($r);
        }
        usort($rows, function ($a, $b) { return strcmp($a['month'], $b['month']); });
        return $rows;
    });
    $safe('lifetime', function () use ($sid) {
        $tot = ['solar_kwh' => 0, 'grid_import_kwh' => 0, 'grid_export_kwh' => 0, 'load_kwh' => 0];
        foreach ((solis_post('/v1/api/stationAll', ['id' => $sid, 'money' => 'PKR', 'timeZone' => 5]) ?: []) as $r)
            foreach (energy_row($r) as $k => $v) $tot[$k] = round($tot[$k] + $v, 2);
        return $tot;
    });
    $safe('alarms', function () use ($sid) { return fetch_alarm_list($sid); });
    $safe('collector', function () use ($sid, &$out) {
        $recs = records(solis_post('/v1/api/collectorList', ['pageNo' => 1, 'pageSize' => 10, 'stationId' => (string)$sid]));
        if (!$recs) return null;
        $c = scalars($recs[0]);
        try { $c = array_merge($c, scalars(solis_post('/v1/api/collectorDetail', ['sn' => $c['sn'] ?? '']))); }
        catch (Throwable $e) { $out['errors']['collectorDetail'] = substr($e->getMessage(), 0, 200); }
        return array_intersect_key($c, array_flip(['sn', 'state', 'rssi', 'rssiLevel', 'dataTimestamp', 'dataTimestampStr', 'version', 'model']));
    });
    $safe('strings', function () {
        $res = [];
        foreach ((solis_post('/v1/api/inverterDay', ['sn' => inverter_sn(), 'money' => 'PKR', 'time' => date('Y-m-d'), 'timeZone' => 5]) ?: []) as $p) {
            $t = (string)($p['timeStr'] ?? ''); $t = strlen($t) >= 16 ? substr($t, 11, 5) : substr($t, 0, 5);
            $f = function ($k) use ($p) { return is_numeric($p[$k] ?? null) ? round((float)$p[$k], 1) : 0; };
            $res[] = ['t' => $t, 'p1' => $f('pow1'), 'p2' => $f('pow2'), 'u1' => $f('uPv1'), 'u2' => $f('uPv2')];
        }
        return $res;
    });
    $st = $out['station'] ?? [];
    $lat = (float)($st['latitude'] ?? 0); $lon = (float)($st['longitude'] ?? 0);
    if (!($lat > 20 && $lat < 40 && $lon > 60 && $lon < 80)) { $lat = 31.46; $lon = 74.26; }   // Awan Town, Lahore
    $safe('weather', function () use ($lat, $lon) { return fetch_weather($lat, $lon); });
    $safe('climate', function () use ($lat, $lon) { return fetch_climate($lat, $lon); });
    $safe('hourly', function () use ($sid) { return fetch_hourly($sid); });
    $old = rj('solis_extra.json');                     // a failed part keeps its last good data
    if ($old) {
        foreach (array_keys($out['errors']) as $k) if (isset($old[$k]) && !isset($out[$k])) $out[$k] = $old[$k];
        $out['stale'] = array_values(array_filter(array_keys($out['errors']), function ($k) use ($out) { return isset($out[$k]); }));
    }
    if (count($out['errors']) >= 7 && !isset($out['station']) && !isset($out['alarms']) && !isset($out['weather'])) return 'all failed';
    wj('solis_extra.json', $out);
    return 'ok, errors: ' . implode(',', array_keys($out['errors']));
}

// ---------- NEPRA fuel-charge decisions (cached 6 h) ----------
const NEPRA = 'https://nepra.org.pk/';
function nepra_items($force = false) {
    $c = rj('nepra_items.json');
    if (!$force && $c && time() - ($c['t'] ?? 0) < 6 * 3600) return $c;
    $MON = ['january','february','march','april','may','june','july','august','september','october','november','december'];
    try {
        list($code, $page) = http_req('GET', NEPRA, ['User-Agent: Mozilla/5.0 (RanaHouseDashboard)'], null, 60);
        if ($code >= 400) throw new RuntimeException("NEPRA HTTP $code");
        $items = [];
        preg_match_all('/<a[^>]+href="([^"]+\.pdf)"/is', $page, $mm, PREG_OFFSET_CAPTURE);
        foreach ($mm[1] as $i => $hrefCap) {
            $href = $hrefCap[0]; $start = $mm[0][$i][1];
            $raw = substr($page, max(0, $start - 900), $start - max(0, $start - 900));
            $ctx = preg_replace('/\s+/', ' ', html_entity_decode(preg_replace('/<[^>]+>/', ' ', $raw), ENT_QUOTES | ENT_HTML5));
            $ctx = substr($ctx, -320);
            if (preg_match_all('/Fuel Charges Adjustment for the month of (\w+),? (20\d\d) for (?:EX-WAPDA|XW)/i', $ctx, $d, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                $d = end($d); $dpos = $d[0][1]; $dend = $dpos + strlen($d[0][0]);
                if (preg_match('/Decision of the Authority/i', substr($ctx, max(0, $dpos - 120), $dpos - max(0, $dpos - 120))) && strlen($ctx) - $dend < 40
                    && in_array(strtolower($d[1][0]), $MON, true)) {
                    preg_match_all('/(\d{2})-(\d{2})-(20\d\d)/', substr($ctx, 0, $dpos), $dt, PREG_SET_ORDER);
                    $last = $dt ? end($dt) : null;
                    $items[] = ['kind' => 'fca', 'month' => sprintf('%s-%02d', $d[2][0], array_search(strtolower($d[1][0]), $MON) + 1), 'path' => $href,
                        'date' => $last ? "{$last[3]}-{$last[2]}-{$last[1]}" : null];
                    continue;
                }
            }
            if (preg_match_all('/Forward[- ]Looking Fuel Charges? Adjustment[^.]{0,120}/i', $ctx, $f, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                $f = end($f); $fpos = $f[0][1];
                if (strlen($ctx) - ($fpos + strlen($f[0][0])) < 60) {
                    $vpos = strrpos(substr($ctx, 0, $fpos), 'view');
                    $tail = substr($ctx, $vpos === false ? 0 : $vpos);
                    $items[] = ['kind' => preg_match('/Decision|Determination|Notification/i', $tail) ? 'ffca-decision' : 'ffca-notice',
                        'title' => substr(trim(substr($ctx, $vpos === false ? 0 : $vpos + 5)), 0, 200), 'path' => $href];
                }
            }
        }
        $seen = []; $out = [];
        foreach ($items as $it) { $k = $it['kind'] . '|' . ($it['month'] ?? '') . '|' . $it['path']; if (!isset($seen[$k])) { $seen[$k] = 1; $out[] = $it; } }
        $c = ['t' => time(), 'items' => $out, 'error' => null];
    } catch (Throwable $e) {
        $c = ['t' => time(), 'items' => $c['items'] ?? [], 'error' => $e->getMessage()];
    }
    wj('nepra_items.json', $c);
    return $c;
}
function nepra_pdf($path) {
    $path = ltrim($path, '/');
    if (strtolower(substr($path, -4)) !== '.pdf' || strpos($path, '..') !== false || strpos($path, '://') !== false) throw new RuntimeException('bad path');
    @mkdir(DATA . '/nepra_cache', 0755, true);
    $fn = DATA . '/nepra_cache/' . substr(preg_replace('/[^A-Za-z0-9._-]+/', '_', rawurldecode($path)), -150);
    if (!is_file($fn)) {
        list($code, $b) = http_req('GET', NEPRA . $path, ['User-Agent: Mozilla/5.0 (RanaHouseDashboard)'], null, 120);
        if (substr($b, 0, 4) !== '%PDF') throw new RuntimeException('not a PDF');
        file_put_contents($fn, $b);
    }
    return file_get_contents($fn);
}
