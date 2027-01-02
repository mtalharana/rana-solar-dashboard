<?php
// Rana House Power — scheduled jobs. Run every 5 minutes from cPanel → Cron Jobs:
//   */5 * * * * php /home/USERNAME/public_html/solar/cron.php >/dev/null 2>&1
// (A web address with the cron key also works — see setup page.)
// some hosts run scheduled tasks with php-cgi, not php-cli: anything that isn't a web request is allowed
if (PHP_SAPI !== 'cli' && !empty($_SERVER['REQUEST_METHOD']) && !defined('RANA_WEB_CRON')) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__ . '/app/util.php';
require_once __DIR__ . '/app/solis.php';
require_once __DIR__ . '/app/alerts.php';
@set_time_limit(280);
ignore_user_abort(true);

$lockf = fopen(DATA . '/cron.lock', 'c');
if (!$lockf || !flock($lockf, LOCK_EX | LOCK_NB)) { echo "busy\n"; exit; }

function run_jobs($force = false) {
    $s = rj('cron_state.json') ?: []; $t = time(); $h = (int)date('G'); $log = [];
    $due = function ($k, $every) use (&$s, $t, $force) { return $force || $t - ($s[$k] ?? 0) >= $every; };
    $run = function ($k, $fn) use (&$s, &$log, $t) {
        try { $t0 = microtime(true); $r = $fn(); $log[] = "$k: $r (" . round(microtime(true) - $t0, 1) . 's)'; $s[$k] = $t; status_set(["{$k}_error" => null]); }
        catch (Throwable $e) { $log[] = "$k ERROR: " . $e->getMessage(); status_set(["{$k}_error" => substr($e->getMessage(), 0, 300)]); $s[$k] = $t - max(0, 300 - 60); }
    };
    $day = $h >= 6 && $h < 21;
    if (push_fresh()) { $log[] = 'solar data: arriving from the Mac, skipping SolisCloud'; foreach (['today', 'daily', 'extra'] as $k) $s[$k] = $t; }
    if ($day && $due('today', 290)) $run('today', function () { return fetch_today() . ' points'; });
    if ($due('alarms', 240))   // power cuts: always checked here, the Mac only looks once an hour
        $run('alarms', function () { fetch_alarms_only(); return 'ok'; });
    if ($due('daily', 3500)) $run('daily', function () { $n = fetch_daily(); status_set(['last_fetch' => date('Y-m-d\TH:i:s'), 'last_error' => null]); return "$n days"; });
    if ($due('extra', $day ? 6 * 3600 : 12 * 3600)) $run('extra', function () { return fetch_extra(); });
    if ($h >= 18 && ($s['fc_day'] ?? '') !== date('Y-m-d')) $run('forecast', function () use (&$s) {
        $w = (rj('solis_extra.json') ?: [])['weather'] ?? []; $t = date('Y-m-d'); $rows = [];
        foreach ($w as $r) if (($r['date'] ?? '') > $t) { unset($r['h']); $rows[] = $r; }
        if (!$rows) throw new RuntimeException('no weather forecast yet');
        $L = rj('forecast_log.json') ?: []; $L[] = ['made' => $t, 'rows' => array_slice($rows, 0, 2)]; wj('forecast_log.json', array_slice($L, -150));
        $s['fc_day'] = $t; return count($rows) . ' days saved';
    });
    if ($due('nepra', 6 * 3600)) $run('nepra', function () { $r = nepra_items(true); return count($r['items'] ?? []) . ' items'; });
    if (!empty(cfg()['tg_token']) && (cfg()['tg_mode'] ?? '') === 'poll') $run('tgpoll', function () { require_once APP . '/telegram.php'; return tg_poll() . ' msgs'; });
    $sd = rj('data.json') ?: []; $bh = md5(json_encode([$sd['bills'] ?? [], $sd['readings'] ?? []]));   // a newly saved bill or meter reading is backed up right away, not only at night
    if (!empty(cfg()['gdrive_url']) && (($h >= 2 && ($s['backup_day'] ?? '') !== date('Y-m-d')) || ($s['backup_bills'] ?? '') !== $bh) && $due('backup', 600)) {
        $run('backup', function () use (&$s, $bh) { require_once APP . '/backup.php'; $r = gdrive_backup(); $s['backup_day'] = date('Y-m-d'); $s['backup_bills'] = $bh; return $r; });
    }
    if (!empty(cfg()['report_to']) && (int)date('j') === 23 && $h >= 9) {
        $B = date('Y-m');
        if (($s['report_B'] ?? '') !== $B && $due('report', 3600)) $run('report', function () use (&$s, $B) { require_once APP . '/report.php'; $r = send_report($B); $s['report_B'] = $B; return $r; });
    }
    if ($due('update', 3600)) $run('update', function () { require_once APP . '/update.php'; return upd_run(); });
    try { $m = wa_check(); if ($m) $log[] = 'whatsapp: ' . count($m) . ' sent'; } catch (Throwable $e) { $log[] = 'whatsapp ERROR: ' . $e->getMessage(); }
    $s['last_run'] = $t; wj('cron_state.json', $s);
    return $log;
}
$out = run_jobs(in_array('--all', $argv ?? [], true));
echo date('Y-m-d H:i:s') . ' ' . implode(' | ', $out) . "\n";
