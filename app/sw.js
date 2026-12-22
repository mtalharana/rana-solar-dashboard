// Rana House service worker: opens instantly and works offline with the last data.
const V = 'rana-__VER__';
const KEEP = 'rana-saved';   // last page + data; survives updates
const STATIC = ['lib/chart.umd.js', 'lib/chartjs-plugin-annotation.min.js', 'icon.png', 'icon-512.png', 'manifest.json'];
self.addEventListener('install', e => { e.waitUntil(caches.open(V).then(c => c.addAll(STATIC).catch(() => {})).then(() => self.skipWaiting())); });
self.addEventListener('activate', e => { e.waitUntil((async () => {
  const keep = await caches.open(KEEP), base = self.registration.scope.replace(location.origin, '');
  for (const k of await caches.keys()) {
    if (k === V || k === KEEP) continue;
    const old = await caches.open(k);
    for (const u of [base, base + 'api/data']) { const r = await old.match(u); if (r && !(await keep.match(u))) await keep.put(u, r); }
    await caches.delete(k);
  }
  await self.clients.claim();
})()); });
// one dropped connection is common on phones: try again before giving up
const wait = ms => new Promise(f => setTimeout(f, ms));
const net = r => fetch(r).catch(() => wait(700).then(() => fetch(r)));
const OFF = `<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Rana House</title><style>:root{color-scheme:light dark}body{font-family:-apple-system,system-ui,sans-serif;margin:0;min-height:90vh;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;padding:24px;box-sizing:border-box}h1{font-size:24px;margin:12px 0 6px}p{margin:0 0 22px;opacity:.7}button{font:600 17px system-ui;padding:13px 28px;border:0;border-radius:14px;background:#0a6cd6;color:#fff}</style></head><body><div style="font-size:48px">\u{1F4E1}</div><h1>No connection</h1><p>This page opens by itself when you're back online.</p><button onclick="location.reload()">Try again</button><script>const go=()=>fetch('health?t='+Date.now(),{cache:'no-store'}).then(r=>{if(r.ok)location.reload()}).catch(()=>{});addEventListener('online',go);setInterval(go,4000)</script></body></html>`;
self.addEventListener('fetch', e => {
  const r = e.request, u = new URL(r.url);
  if (r.method !== 'GET' || u.origin !== location.origin) return;
  const p = u.pathname, base = self.registration.scope.replace(location.origin, '');
  const rel = p.startsWith(base) ? p.slice(base.length) : p;
  if (/^lib\/|^icon|manifest\.json$/.test(rel)) {                        // static: cache first
    e.respondWith(caches.match(r).then(c => c || fetch(r).then(res => { const cp = res.clone(); caches.open(V).then(cc => cc.put(r, cp)); return res; })));
    return;
  }
  if (rel === '' || rel === 'api/data') {                                 // page + data: network first, last copy when offline
    e.respondWith(net(r).then(res => {
      if (res.ok && !res.redirected) { const cp = res.clone();
        cp.text().then(t => { if (rel === 'api/data' ? t.indexOf('"auth":true') >= 0 : t.indexOf('id="app"') >= 0)   // never cache the login page
          caches.open(KEEP).then(cc => cc.put(p, new Response(t, { headers: { 'Content-Type': rel === '' ? 'text/html; charset=utf-8' : 'application/json' } }))); }); }
      return res;
    }).catch(() => caches.match(p).then(c => {
      if (!c) return rel === '' ? new Response(OFF, { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8' } }) : new Response('{}', { status: 503, headers: { 'Content-Type': 'application/json' } });
      if (rel !== 'api/data') return c;
      return c.text().then(t => new Response(t, { headers: { 'Content-Type': 'application/json', 'X-Rana-Offline': '1' } }));
    })));
  }
});
