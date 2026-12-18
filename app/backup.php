<?php
// Nightly backup to the user's own Google Drive through a tiny Apps Script web app (no Google Cloud setup)
require_once __DIR__ . '/util.php';

function gdrive_script($secret) {
    return <<<JS
// Rana House backup receiver — paste into script.google.com, then Deploy → Web app
const SECRET = '$secret';
const FOLDER = 'Rana House Backups';
const KEEP_DAYS = 90;

function doPost(e) {
  const b = JSON.parse(e.postData.contents);
  if (b.secret !== SECRET) return out({ ok: false, error: 'bad secret' });
  if (b.action === 'ping') return out({ ok: true, relay: 2 });
  if (b.action === 'solis') {  // your host blocks port 13333, so Google makes the SolisCloud call for it
    if (!/^\/v1\/api\/[A-Za-z]+$/.test(b.path)) return out({ ok: false, error: 'bad path' });
    const r = UrlFetchApp.fetch('https://www.soliscloud.com:13333' + b.path, { method: 'post', contentType: 'application/json',
      headers: { 'Content-MD5': b.md5, 'Date': b.date, 'Authorization': b.auth }, payload: b.body, muteHttpExceptions: true });
    return out({ ok: true, code: r.getResponseCode(), body: r.getContentText() });
  }
  const it = DriveApp.getFoldersByName(FOLDER);
  const folder = it.hasNext() ? it.next() : DriveApp.createFolder(FOLDER);
  const same = folder.getFilesByName(b.name);
  while (same.hasNext()) same.next().setTrashed(true);
  folder.createFile(b.name, b.content, 'application/json');
  const cut = Date.now() - KEEP_DAYS * 864e5, all = folder.getFiles();
  while (all.hasNext()) { const f = all.next(); if (f.getDateCreated().getTime() < cut) f.setTrashed(true); }
  return out({ ok: true, name: b.name, folder: folder.getUrl() });
}
function out(o) { return ContentService.createTextOutput(JSON.stringify(o)).setMimeType(ContentService.MimeType.JSON); }
// Run this once from the editor (select "authorize" → ▶ Run) so Google asks for both permissions
function authorize() { DriveApp.getRootFolder(); UrlFetchApp.fetch('https://www.google.com'); }
JS;
}
/** Send one backup file. Secrets (keys, password, WhatsApp/Telegram tokens) are never included. */
function gdrive_backup() {
    $c = cfg(); if (empty($c['gdrive_url']) || empty($c['gdrive_secret'])) throw new RuntimeException('Google Drive backup not set up');
    $wa = rj('whatsapp_config.json'); if ($wa) foreach ($wa['recipients'] ?? [] as $i => $r) unset($wa['recipients'][$i]['apikey']);
    $payload = ['created' => now_iso(), 'data' => rj('data.json'), 'whatsapp' => $wa, 'solis_daily' => rj('solis_daily.json'),
        'solis_hourly' => rj('solis_hourly.json'), 'alarms' => (rj('solis_extra.json')['alarms'] ?? null)];
    $name = 'rana-backup-' . date('Y-m-d') . '.json';
    $body = json_encode(['secret' => $c['gdrive_secret'], 'name' => $name, 'content' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)], JSON_UNESCAPED_UNICODE);
    list($code, $out) = http_req('POST', $c['gdrive_url'], ['Content-Type: application/json'], $body, 90);
    $j = json_decode($out, true);
    if (empty($j['ok'])) throw new RuntimeException('Drive said: ' . ($j['error'] ?? ('HTTP ' . $code . ' ' . substr(strip_tags($out), 0, 120))));
    return $name . ' → ' . ($j['folder'] ?? 'Drive');
}
