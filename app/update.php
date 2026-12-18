<?php
// Self-update from the public GitHub repository. Only program files change; data/ is never touched.
// If the updated site fails its health check, the previous files are restored automatically.
require_once __DIR__ . '/util.php';

function upd_repo() { return cfg()['update_repo'] ?? 'mtalharana/rana-solar-dashboard'; }
function upd_local_version() { $f = APP . '/VERSION'; return is_file($f) ? trim(file_get_contents($f)) : '0'; }
function upd_allowed($rel) {
    if ($rel === '' || strpos($rel, '..') !== false || $rel[0] === '/') return false;
    if (preg_match('#^(data|\.git|\.github)(/|$)#', $rel)) return false;
    return (bool)preg_match('#^(index\.php|setup\.php|cron\.php|\.htaccess|manifest\.json|icon\.png|icon-512\.png|README\.txt|app/[A-Za-z0-9_.-]+|lib/[A-Za-z0-9_.-]+)$#', $rel)
        && $rel !== 'app/config.php';
}
function upd_list_current() {
    $out = [];
    foreach (['index.php', 'setup.php', 'cron.php', '.htaccess', 'manifest.json', 'icon.png', 'icon-512.png', 'README.txt'] as $f) if (is_file(ROOT . "/$f")) $out[] = $f;
    foreach (['app', 'lib'] as $d) foreach (glob(ROOT . "/$d/{,.}[!.]*", GLOB_BRACE) ?: [] as $f) if (is_file($f)) $out[] = $d . '/' . basename($f);
    return array_values(array_filter(array_unique($out), 'upd_allowed'));
}
function upd_health() {
    $u = rtrim(cfg()['site_url'] ?? '', '/'); if (!$u) return [true, 'no site address saved; skipped'];
    try { list($code, $b) = http_req('GET', $u . '/health?t=' . time(), [], null, 30); } catch (Throwable $e) { return [false, $e->getMessage()]; }
    return [$code === 200 && strpos($b, 'ok') === 0, "HTTP $code " . substr(trim(strip_tags($b)), 0, 120)];
}
/** Check GitHub and install a newer version if there is one. $force installs even if the version is the same. */
function upd_run($force = false) {
    $st = rj('update_state.json') ?: []; $st['checked'] = now_iso(); $repo = upd_repo(); $cur = upd_local_version();
    try {
        list($c, $remote) = http_req('GET', (cfg()['update_raw'] ?? "https://raw.githubusercontent.com/$repo/main") . "/app/VERSION?t=" . time(), [], null, 30);
        if ($c !== 200) throw new RuntimeException("can't read version from GitHub (HTTP $c)");
        $remote = trim($remote); $st['remote'] = $remote;
        if (!$force && version_compare($remote, $cur, '<=')) { $st['error'] = null; wj('update_state.json', $st); return "up to date ($cur)"; }
        if (!$force && ($st['bad'] ?? '') === $remote) { wj('update_state.json', $st); return "skipping $remote (failed before)"; }
        if (!class_exists('ZipArchive')) throw new RuntimeException('PHP zip extension missing (enable "zip" in Select PHP Version)');
        list($c, $zipb) = http_req('GET', (cfg()['update_zip'] ?? "https://codeload.github.com/$repo/zip/refs/heads/main"), [], null, 120);
        if ($c !== 200 || substr($zipb, 0, 2) !== 'PK') throw new RuntimeException("download failed (HTTP $c)");
        $tmp = DATA . '/upd_' . getmypid(); @mkdir($tmp, 0755, true); file_put_contents("$tmp/u.zip", $zipb);
        $z = new ZipArchive(); if ($z->open("$tmp/u.zip") !== true) throw new RuntimeException('bad zip');
        $new = [];
        for ($i = 0; $i < $z->numFiles; $i++) {
            $n = $z->getNameIndex($i); $rel = preg_replace('#^[^/]+/#', '', $n);           // drop "repo-main/" prefix
            if (substr($n, -1) === '/' || !upd_allowed($rel)) continue;
            $new[$rel] = $z->getFromIndex($i);
        }
        $z->close(); @unlink("$tmp/u.zip"); @rmdir($tmp);
        foreach (['index.php', 'cron.php', 'app/util.php', 'app/dashboard.html', 'app/VERSION'] as $must) if (!isset($new[$must])) throw new RuntimeException("update incomplete: $must missing");
        // back up the current program files, then write the new ones
        $bk = DATA . '/code_backup'; if (is_dir($bk)) foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($bk, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f) : @unlink($f);
        $old = upd_list_current();
        foreach ($old as $rel) { @mkdir(dirname("$bk/$rel"), 0755, true); copy(ROOT . "/$rel", "$bk/$rel"); }
        foreach ($new as $rel => $bytes) { @mkdir(dirname(ROOT . "/$rel"), 0755, true); file_put_contents(ROOT . "/$rel.new", $bytes); rename(ROOT . "/$rel.new", ROOT . "/$rel"); }
        if (function_exists('opcache_reset')) @opcache_reset();
        list($ok, $why) = upd_health();
        if (!$ok) {   // roll back
            foreach (array_keys($new) as $rel) if (!in_array($rel, $old, true)) @unlink(ROOT . "/$rel");
            foreach ($old as $rel) copy("$bk/$rel", ROOT . "/$rel");
            if (function_exists('opcache_reset')) @opcache_reset();
            $st['bad'] = $remote;
            throw new RuntimeException("new version failed its health check ($why); previous version restored");
        }
        $st['updated'] = now_iso(); $st['from'] = $cur; $st['version'] = trim($new['app/VERSION']); $st['error'] = null; $st['files'] = count($new);
        wj('update_state.json', $st);
        return "updated $cur → {$st['version']} ({$st['files']} files)";
    } catch (Throwable $e) { $st['error'] = $e->getMessage(); wj('update_state.json', $st); throw $e; }
}
