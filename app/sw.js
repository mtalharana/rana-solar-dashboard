// Rana House service worker: opens instantly and works offline with the last data.
const V = 'rana-__VER__';
const STATIC = ['lib/chart.umd.js', 'lib/chartjs-plugin-annotation.min.js', 'icon.png', 'icon-512.png', 'manifest.json'];
self.addEventListener('install', e => { e.waitUntil(caches.open(V).then(c => c.addAll(STATIC).catch(() => {})).then(() => self.skipWaiting())); });
self.addEventListener('activate', e => { e.waitUntil(caches.keys().then(ks => Promise.all(ks.filter(k => k !== V).map(k => caches.delete(k)))).then(() => self.clients.claim())); });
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
    e.respondWith(fetch(r).then(res => {
      if (res.ok && !res.redirected) { const cp = res.clone();
        cp.text().then(t => { if (rel === 'api/data' ? t.indexOf('"auth":true') >= 0 : t.indexOf('id="app"') >= 0)   // never cache the login page
          caches.open(V).then(cc => cc.put(rel === '' ? base : r, new Response(t, { headers: { 'Content-Type': rel === '' ? 'text/html; charset=utf-8' : 'application/json' } }))); }); }
      return res;
    }).catch(() => caches.match(rel === '' ? base : r).then(c => {
      if (!c) return new Response('Offline', { status: 503 });
      if (rel !== 'api/data') return c;
      return c.text().then(t => new Response(t, { headers: { 'Content-Type': 'application/json', 'X-Rana-Offline': '1' } }));
    })));
  }
});
