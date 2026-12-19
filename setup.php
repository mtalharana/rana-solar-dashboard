<?php
// Rana House Power — one-time setup (password, SolisCloud keys, connection test, cron line)
require_once __DIR__ . '/app/util.php';
require_once __DIR__ . '/app/auth.php';
$c = cfg(); $first = empty($c['pw_hash']);
if (!$first && !authed()) login_page('Sign in to change settings');
$msg = ''; $tests = null;
if (!is_writable(DATA)) $msg = 'The data folder is not writable. In cPanel File Manager set "data" permissions to 755.';
$act = $_POST['act'] ?? 'main';
$proto0 = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$site0 = $proto0 . '://' . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$msg && !$first && $act !== 'main') {
    try {
        if ($act === 'update') { require_once APP . '/update.php'; $msg = 'Update: ' . upd_run(!empty($_POST['force'])); }
        elseif ($act === 'ntfy') {
            if (empty($c['ntfy_topic'])) $c['ntfy_topic'] = 'rana-house-' . bin2hex(random_bytes(6));
            $c['alert_email'] = implode(', ', array_filter(array_map('trim', explode(',', (string)($_POST['alert_email'] ?? ''))), function ($e) { return filter_var($e, FILTER_VALIDATE_EMAIL); }));
            $tok = trim((string)($_POST['ntfy_token'] ?? '')); if ($tok !== '') $c['ntfy_token'] = preg_replace('/[^A-Za-z0-9_\-]/', '', $tok);
            if (!empty($_POST['ntfy_token_clear'])) unset($c['ntfy_token']);
            $c['site_url'] = $site0; save_cfg($c); require_once APP . '/push.php'; $r = [];
            if (!empty($_POST['test'])) {
                try { ntfy_send("✅ Rana House alerts are working\nرانا ہاؤس الرٹس کام کر رہے ہیں"); $r[] = 'push sent ✓'; } catch (Throwable $e) { $r[] = 'push failed: ' . $e->getMessage(); }
                if ($c['alert_email']) { try { email_alert("✅ Rana House alerts are working\nEmail alerts are on."); $r[] = 'email sent ✓'; } catch (Throwable $e) { $r[] = 'email failed: ' . $e->getMessage(); } }
            }
            $msg = 'Saved. ' . implode(' · ', $r);
        } elseif ($act === 'tg') {
            $tok = trim((string)($_POST['tg_token'] ?? ''));
            if ($tok === '' && !empty($c['tg_token'])) $tok = $c['tg_token'];
            if (!preg_match('/^\d+:[\w-]{30,}$/', $tok)) throw new RuntimeException('That does not look like a bot token (numbers:letters).');
            require_once APP . '/telegram.php'; $c = tg_connect($tok, $site0);
            $msg = 'Telegram bot @' . $c['tg_bot'] . ' connected (' . ($c['tg_mode'] === 'webhook' ? 'instant replies' : 'replies within 5 min') . ').';
        } elseif ($act === 'tg_test') { require_once APP . '/telegram.php'; list($n, $e) = tg_broadcast("✅ Rana House alerts are working\nرانا ہاؤس الرٹس کام کر رہے ہیں"); $msg = $n ? "Test sent to $n chat(s) ✓" : ('Not sent: ' . implode('; ', $e) ?: 'no linked chats yet'); }
        elseif ($act === 'tg_unlink') { $c['tg_chats'] = array_values(array_filter($c['tg_chats'] ?? [], function ($x) { return (string)$x['id'] !== (string)($_POST['id'] ?? ''); })); save_cfg($c); $msg = 'Removed.'; }
        elseif ($act === 'gd') {
            $u = trim((string)($_POST['gdrive_url'] ?? '')); if ($u === '' && !empty($c['gdrive_url'])) $u = $c['gdrive_url'];
            if (!preg_match('#^https://script\.google\.com/macros/s/[\w-]+/exec$#', $u)) throw new RuntimeException('Paste the Web app URL (it starts with https://script.google.com/macros/s/ and ends with /exec).');
            $c['gdrive_url'] = $u; save_cfg($c); require_once APP . '/backup.php'; $msg = 'Backup test ✓ ' . gdrive_backup();
        } elseif ($act === 'relay') {
            require_once APP . '/solis.php'; $p = relay_ping();
            if ($p !== 'ok') throw new RuntimeException($p === 'old script' ? 'Your Google script is still the old version: paste the new code, then Deploy → Manage deployments → ✏️ → Version: New version → Deploy.' : $p);
            $c['solis_relay'] = 1; save_cfg($c); status_set(['relay_since' => time()]);
            $s = solis_post('/v1/api/userStationList', ['pageNo' => 1, 'pageSize' => 5]);
            $msg = 'Google route ✓ SolisCloud answered: ' . ($s['page']['records'][0]['stationName'] ?? 'plant found') . '. Solar data now comes straight to the website.';
        } elseif ($act === 'gd_test') { require_once APP . '/backup.php'; $msg = 'Backup ✓ ' . gdrive_backup(); }
        elseif ($act === 'mail') {
            $to = implode(', ', array_filter(array_map('trim', explode(',', (string)($_POST['report_to'] ?? ''))), function ($e) { return filter_var($e, FILTER_VALIDATE_EMAIL); }));
            if (!$to) throw new RuntimeException('Enter at least one valid email address.');
            $c['report_to'] = $to; $c['site_url'] = $site0; save_cfg($c); $msg = 'Saved. Reports go to ' . $to . ' on the 23rd.';
            if (!empty($_POST['send_now'])) { require_once APP . '/report.php'; $B = (int)date('j') >= 22 ? date('Y-m') : date('Y-m', strtotime(date('Y-m-01') . ' -1 month')); $msg .= ' Test sent: ' . send_report($B); }
        }
    } catch (Throwable $e) { $msg = '⚠️ ' . $e->getMessage(); }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$msg && $act === 'main') {
    $pw = (string)($_POST['pw'] ?? ''); $pw2 = (string)($_POST['pw2'] ?? '');
    if ($first && strlen($pw) < 8) $msg = 'Password must be at least 8 characters.';
    elseif ($pw !== '' && $pw !== $pw2) $msg = 'Passwords do not match.';
    else {
        if ($pw !== '') $c['pw_hash'] = password_hash($pw, PASSWORD_DEFAULT);
        if (empty($c['secret'])) $c['secret'] = bin2hex(random_bytes(32));
        if (empty($c['cron_key'])) $c['cron_key'] = bin2hex(random_bytes(16));
        if (empty($c['gdrive_secret'])) $c['gdrive_secret'] = bin2hex(random_bytes(16));
        $c['site_url'] = $site0;
        foreach (['key_id', 'key_secret'] as $k) if (trim((string)($_POST[$k] ?? '')) !== '') $c[$k] = trim($_POST[$k]);
        if (preg_match('/^\d{10,20}$/', trim((string)($_POST['sn'] ?? '')))) $c['inverter_sn'] = trim($_POST['sn']);
        save_cfg($c);
        if ($first) set_session();
        $first = false; $msg = 'Saved ✓';
        $_GET['test'] = 1;
    }
}
if (isset($_GET['test']) && !$first) {
    require_once APP . '/solis.php';
    $t = function ($name, $fn) { $s = microtime(true); try { $r = $fn(); return [$name, true, $r, round(microtime(true) - $s, 1)]; } catch (Throwable $e) { return [$name, false, $e->getMessage(), round(microtime(true) - $s, 1)]; } };
    $tests = [
        $t('SolisCloud (port 13333)', function () { $s = solis_post('/v1/api/userStationList', ['pageNo' => 1, 'pageSize' => 5]); return 'Plant: ' . ($s['page']['records'][0]['stationName'] ?? '?'); }),
        $t('Weather (Open-Meteo)', function () { $j = http_json('https://api.open-meteo.com/v1/forecast', ['latitude' => 31.46, 'longitude' => 74.26, 'daily' => 'temperature_2m_max', 'forecast_days' => 1]); return 'Lahore max ' . $j['daily']['temperature_2m_max'][0] . ' °C'; }),
        $t('WhatsApp (CallMeBot)', function () { list($code) = http_req('GET', 'https://api.callmebot.com/', [], null, 20); return "reachable (HTTP $code)"; }),
        $t('NEPRA website', function () { list($code) = http_req('GET', 'https://nepra.org.pk/', ['User-Agent: Mozilla/5.0'], null, 30); return "reachable (HTTP $code)"; }),
        $t('PHP', function () { return PHP_VERSION . (function_exists('curl_init') ? ' · cURL ✓' : ' · no cURL'); }),
    ];
}
$dir = __DIR__; $php = PHP_BINARY && strpos(PHP_BINARY, 'fpm') === false ? PHP_BINARY : '/usr/local/bin/php';
$proto = (function_exists('is_https') && is_https()) ? 'https' : 'http';
$url = $proto . '://' . ($_SERVER['HTTP_HOST'] ?? 'yourdomain') . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
$h = function ($s) { return htmlspecialchars((string)$s); };
?><!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Rana House · Setup</title>
<style>body{margin:0;background:#f2f2f7;font:16px/1.5 -apple-system,system-ui,sans-serif;color:#1c1c1e}main{max-width:560px;margin:0 auto;padding:24px 16px}
.card{background:#fff;border-radius:18px;padding:20px;margin-bottom:16px}h1{font-size:26px;margin:8px 0 16px}h2{font-size:18px;margin:0 0 10px}
label{display:block;font-size:14px;color:#6e6e73;margin:10px 0 4px}input{width:100%;box-sizing:border-box;font-size:16px;padding:12px;border:1px solid #d1d1d6;border-radius:10px}
button{margin-top:16px;width:100%;padding:14px;border:none;border-radius:12px;background:#007aff;color:#fff;font:600 17px system-ui}
code{display:block;background:#f2f2f7;border-radius:8px;padding:10px;font-size:13px;word-break:break-all}.ok{color:#248a3d}.bad{color:#d70015}.m{padding:10px 12px;border-radius:10px;background:#fff4d6;margin-bottom:14px}
td{padding:6px 4px;vertical-align:top;font-size:14px}a{color:#007aff}</style></head><body><main>
<?php if (!$first): ?><a href="./#more" style="display:inline-block;margin:0 0 4px;font-size:17px;text-decoration:none">‹ Dashboard</a><?php endif; ?>
<h1>☀️ Rana House · Setup</h1>
<?php if ($msg): ?><div class="m"><?= $h($msg) ?></div><?php endif; ?>
<form method="post" class="card"><h2><?= $first ? '1. Choose a password' : 'Change settings' ?></h2>
<label>Dashboard password<?= $first ? '' : ' (leave blank to keep)' ?></label><input type="password" name="pw" autocomplete="new-password" <?= $first ? 'required minlength="8"' : '' ?>>
<label>Repeat password</label><input type="password" name="pw2" autocomplete="new-password">
<h2 style="margin-top:20px"><?= $first ? '2. ' : '' ?>SolisCloud API keys</h2>
<label>Key ID <?= !empty($c['key_id']) ? '(set ✓, leave blank to keep)' : '' ?></label><input name="key_id" autocomplete="off">
<label>Key Secret <?= !empty($c['key_secret']) ? '(set ✓, leave blank to keep)' : '' ?></label><input name="key_secret" type="password" autocomplete="off">
<label>Inverter serial number</label><input name="sn" value="<?= $h($c['inverter_sn'] ?? '1031731265301042') ?>">
<button>Save &amp; test connections</button></form>
<?php if ($tests): ?><div class="card"><h2>Connection test</h2><table>
<?php foreach ($tests as list($n, $ok, $r, $s)): ?><tr><td><?= $ok ? '✅' : '❌' ?></td><td><b><?= $h($n) ?></b><br><span class="<?= $ok ? 'ok' : 'bad' ?>"><?= $h($r) ?></span> · <?= $s ?>s</td></tr><?php endforeach; ?>
</table><?php if (!$tests[0][1] && strpos($tests[0][2], 'API error') === false): ?><p class="bad">Your host may block port 13333. Ask hosting support: "please allow outgoing connections to www.soliscloud.com port 13333". Meanwhile the Mac can push data here (see guide).</p><?php endif; ?></div><?php endif; ?>
<?php if (!$first): ?><div class="card"><h2>3. Cron job (runs everything automatically)</h2>
<p>cPanel → <b>Cron Jobs</b> → Common settings: <b>Once per five minutes</b> → Command:</p>
<code><?= $h($php) ?> <?= $h($dir) ?>/cron.php &gt;/dev/null 2&gt;&amp;1</code>
<p style="font-size:14px;color:#6e6e73">If that doesn't work, use this command instead:</p>
<code>wget -q -O /dev/null "<?= $h($url) ?>/cron?key=<?= $h($c['cron_key'] ?? '') ?>"</code>
<?php $cs = rj('cron_state.json'); ?><p>Last cron run: <b><?= !empty($cs['last_run']) ? date('d M H:i', $cs['last_run']) : 'not yet' ?></b></p>
<p><a href="<?= $h($url) ?>/">Open the dashboard →</a> · <a href="?test=1">Test again</a></p></div><?php endif; ?>
<?php if (!$first): $us = rj('update_state.json') ?: []; ?>
<div class="card"><h2>Automatic updates</h2>
<p>Version <b><?= $h(trim(@file_get_contents(APP . '/VERSION'))) ?></b><?= !empty($us['updated']) ? ' · last updated ' . $h(date('j M H:i', strtotime($us['updated']))) : '' ?><?= !empty($us['checked']) ? ' · checked ' . $h(date('j M H:i', strtotime($us['checked']))) : '' ?></p>
<?php if (!empty($us['error'])): ?><p class="bad"><?= $h($us['error']) ?></p><?php endif; ?>
<p style="font-size:14px;color:#6e6e73">New versions install themselves every hour from github.com/<?= $h(cfg()['update_repo'] ?? 'mtalharana/rana-solar-dashboard') ?>. Your data is never touched; a broken update is rolled back automatically.</p>
<form method="post"><input type="hidden" name="act" value="update"><button>Check for updates now</button></form></div>
<?php endif; ?>
<?php if (!$first): ?>
<div class="card"><h2>4. Phone alerts (push notifications)</h2>
<?php if (empty($c['ntfy_topic'])): ?><p>Press the button once to create your private alert channel.</p><?php else: ?>
<ol style="padding-left:18px;margin:0 0 8px"><li>Install the free <b>ntfy</b> app: <a href="https://play.google.com/store/apps/details?id=io.heckel.ntfy" target="_blank">Android</a> · <a href="https://apps.apple.com/app/ntfy/id1625396347" target="_blank">iPhone</a></li>
<li>In the app tap <b>+</b> (Subscribe to topic) and enter exactly:<br><b style="font-size:18px;user-select:all"><?= $h($c['ntfy_topic']) ?></b></li>
<li>Do this on every phone that should get alerts (yours, your uncle's). Keep the name private.</li></ol><?php endif; ?>
<form method="post"><input type="hidden" name="act" value="ntfy"><label>Also email alerts to (optional)</label><input name="alert_email" value="<?= $h($c['alert_email'] ?? '') ?>" placeholder="you@gmail.com">
<?php if (!empty($c['ntfy_topic'])): ?><details style="margin:8px 0"><summary style="cursor:pointer;color:#6e6e73">Push says "limit reached"? (shared server)</summary><p style="font-size:14px;color:#6e6e73">Your website shares its internet address with other sites, so ntfy's free per-address limit can run out. Fix: make a free account at <a href="https://ntfy.sh/signup" target="_blank">ntfy.sh/signup</a> → Account → Access tokens → Create, and paste the token here. Pushes then count against your own account.</p>
<label>ntfy access token <?= !empty($c['ntfy_token']) ? '(set ✓, leave blank to keep)' : '(optional)' ?></label><input name="ntfy_token" placeholder="tk_…" autocomplete="off"></details><?php endif; ?>
<label style="display:flex;gap:8px;align-items:center;color:#1c1c1e"><input type="checkbox" name="test" value="1" checked style="width:auto"> Send a test alert</label><button><?= empty($c['ntfy_topic']) ? 'Create alert channel' : 'Save' ?></button></form>
<p style="font-size:14px;color:#6e6e73">Alerts: breaker switch times, power cut / back, overload, solar data stopped, reading reminder (7 pm), evening summary (8 pm). Times and on/off are in the dashboard → More → Alerts.</p></div>
<?php endif; ?>
<?php if (!$first): ?>
<div class="card"><h2>4b. Telegram (optional · needs VPN in Pakistan)</h2>
<?php if (empty($c['tg_token'])): ?>
<ol style="padding-left:18px;margin:0 0 8px"><li>In Telegram, open <b>@BotFather</b> → send <code style="display:inline;padding:2px 6px">/newbot</code> → choose any name, e.g. <i>Rana House</i>, and a username ending in <i>bot</i>.</li><li>BotFather replies with a <b>token</b> (like <i>123456:ABC…</i>). Paste it below.</li></ol>
<?php else: ?><p>Bot: <b>@<?= $h($c['tg_bot'] ?? '') ?></b> · <?= ($c['tg_mode'] ?? '') === 'webhook' ? 'instant replies ✓' : 'replies within 5 min' ?></p>
<p>On each phone: open <a href="https://t.me/<?= $h($c['tg_bot'] ?? '') ?>" target="_blank">t.me/<?= $h($c['tg_bot'] ?? '') ?></a> → <b>Start</b> → send this code: <b style="font-size:20px;letter-spacing:2px"><?= $h($c['tg_code'] ?? '') ?></b></p>
<?php if (!empty($c['tg_chats'])): ?><table><?php foreach ($c['tg_chats'] as $x): ?><tr><td>✅ <?= $h($x['name'] ?: $x['id']) ?></td><td><form method="post" style="margin:0"><input type="hidden" name="act" value="tg_unlink"><input type="hidden" name="id" value="<?= $h($x['id']) ?>"><button style="margin:0;padding:4px 10px;width:auto;background:#ff3b30;font-size:13px">Remove</button></form></td></tr><?php endforeach; ?></table>
<form method="post"><input type="hidden" name="act" value="tg_test"><button>Send test message</button></form><?php endif; ?>
<?php endif; ?>
<form method="post"><input type="hidden" name="act" value="tg"><label>Bot token<?= !empty($c['tg_token']) ? ' (set ✓, leave blank to reconnect)' : '' ?></label><input name="tg_token" autocomplete="off"><button><?= empty($c['tg_token']) ? 'Connect bot' : 'Reconnect' ?></button></form></div>

<div class="card"><h2>5. Google Drive nightly backup</h2>
<?php if (!empty($c['gdrive_url']) && empty($c['solis_relay'])): ?><div style="background:#fff4e5;border-radius:12px;padding:10px 12px;margin:0 0 10px;font-size:14px"><b>🔁 Script update: lets Google fetch your solar data</b> (your host blocks SolisCloud's port 13333).<ol style="padding-left:18px;margin:6px 0">
<li>Open <a href="https://script.google.com/home" target="_blank">your Rana House script</a> → click in the code → <b>Cmd+A</b>, then paste the code below (it's the same plus 10 lines) → 💾 Save.</li>
<li><b>Deploy → Manage deployments</b> → ✏️ → Version: <b>New version</b> → Deploy. If asked, Authorize again. The URL stays the same.</li>
<li>Press <b>Test Google route</b>.</li></ol><form method="post" style="margin:0"><input type="hidden" name="act" value="relay"><button>Test Google route</button></form></div><?php endif; ?>
<?php if (!empty($c['solis_relay'])): ?><p style="font-size:14px">🔁 Solar data route: <b><?= (status_get()['solis_route'] ?? '') === 'direct' ? 'direct' : 'via your Google script' ?></b></p><?php endif; ?>
<ol style="padding-left:18px;margin:0 0 8px"><li>Open <a href="https://script.google.com/home/projects/create" target="_blank">script.google.com → New project</a> (signed in to your Google account).</li>
<li>Delete what's there, paste <b>all</b> of the code below, press 💾 Save.</li>
<li><b>Deploy → New deployment</b> → ⚙️ type <b>Web app</b> → Execute as: <b>Me</b> → Who has access: <b>Anyone</b> → Deploy → Authorize (choose your account → Advanced → Go to project → Allow).</li>
<li>Copy the <b>Web app URL</b> and paste it below.</li></ol>
<textarea readonly onclick="this.select()" style="width:100%;box-sizing:border-box;height:150px;font:12px monospace;border:1px solid #d1d1d6;border-radius:10px;padding:8px"><?php require_once APP . '/backup.php'; echo $h(gdrive_script($c['gdrive_secret'] ?? '')); ?></textarea>
<form method="post"><input type="hidden" name="act" value="gd"><label>Web app URL<?= !empty($c['gdrive_url']) ? ' (set ✓)' : '' ?></label><input name="gdrive_url" value="<?= $h($c['gdrive_url'] ?? '') ?>" placeholder="https://script.google.com/macros/s/…/exec"><button>Save &amp; send a test backup</button></form>
<?php $cs2 = rj('cron_state.json'); if (!empty($cs2['backup_day'])): ?><p>Last backup: <b><?= $h($cs2['backup_day']) ?></b> (folder "Rana House Backups", 90 days kept)</p><?php endif; ?></div>

<div class="card"><h2>6. Monthly email report (23rd)</h2>
<form method="post"><input type="hidden" name="act" value="mail"><label>Send to (comma-separate several)</label><input name="report_to" type="text" value="<?= $h($c['report_to'] ?? '') ?>" placeholder="you@gmail.com">
<label style="display:flex;gap:8px;align-items:center;color:#1c1c1e"><input type="checkbox" name="send_now" value="1" style="width:auto"> Send last month's report now as a test</label><button>Save</button></form>
<p style="font-size:14px;color:#6e6e73">Bills (estimate and actual), solar used and saved, power cuts, forecast check, next month. Check your spam folder the first time.</p></div>
<?php endif; ?>
<?php if (!$first): ?><p style="text-align:center"><a href="./#more">‹ Back to the dashboard</a></p><?php endif; ?></main></body></html>
