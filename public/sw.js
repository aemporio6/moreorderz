/* MoreOrderz phone app: the screen shell is kept on the phone so the app opens fast and shows a clear message without network.
   Data (/api/…) always comes from the server – never from the phone's cache, so nothing old or private is kept there. */
const SHELL = 'mo-shell-v5';
const FILES = ['/app/design.css', '/app/app.css', '/app/app.js', '/app/icons.js', '/app/icons/icon-192.png', '/offline.html'];
self.addEventListener('install', e => { e.waitUntil(caches.open(SHELL).then(c => c.addAll(FILES)).then(() => self.skipWaiting())); });
self.addEventListener('activate', e => { e.waitUntil(caches.keys().then(ks => Promise.all(ks.filter(k => k !== SHELL && k !== 'mo-share').map(k => caches.delete(k)))).then(() => self.clients.claim())); });
self.addEventListener('fetch', e => {
  const u = new URL(e.request.url);
  // Owner 27-11: Share from WhatsApp, the gallery, e-mail… → MoreOrderz. The phone posts the shared things here; they wait on the phone (never on a
  // server without sign-in) and the app opens them on the Capture screen (THE BIG PLAN 2.2), one by one: edit, read, put in place.
  if (e.request.method === 'POST' && u.origin === location.origin && u.pathname === '/share-in') {
    e.respondWith((async () => {
      const fd = await e.request.formData(); const c = await caches.open('mo-share'); const stamp = Date.now(); const files = [];
      for (const f of fd.getAll('files')) { if (!f || !f.size) continue; const key = `/share-file/${stamp}-${files.length}`; await c.put(key, new Response(f, { headers: { 'content-type': f.type || 'application/octet-stream', 'x-name': encodeURIComponent(f.name || 'shared') } })); files.push(key); }
      await c.put(`/share-meta/${stamp}`, new Response(JSON.stringify({ title: fd.get('title') || '', text: fd.get('text') || '', url: fd.get('url') || '', files })));
      return Response.redirect('/#/capture?share=' + stamp, 303);      // THE BIG PLAN 2.2: the Capture screen, one item after the other
    })());
    return;
  }
  if (e.request.method !== 'GET' || u.origin !== location.origin || u.pathname.startsWith('/api/') || u.pathname.startsWith('/wa/') || u.pathname.startsWith('/print-agent/')) return;
  if (e.request.mode === 'navigate') { e.respondWith(fetch(e.request).catch(() => caches.match('/offline.html'))); return; }
  if (u.pathname.startsWith('/app/')) e.respondWith(fetch(e.request).then(r => { const c = r.clone(); caches.open(SHELL).then(x => x.put(u.pathname, c)); return r; }).catch(() => caches.match(u.pathname)));
});
// Owner 19-12 (Rule 0): free phone notifications – what is new in the bell shows on the lock screen; a tap opens the page it is about.
self.addEventListener('push', e => {
  let d = {}; try { d = e.data ? e.data.json() : {}; } catch (x) { d = { title: 'MoreOrderz', body: e.data ? e.data.text() : '' }; }
  const acts = Array.isArray(d.actions) ? d.actions : [];
  self.clients.matchAll({ type: 'window' }).then(cs => cs.forEach(c => c.postMessage({ type: 'mo-bell' }))).catch(() => {});      // an open app shows it at once at the top
  // owner 23-12: seen and heard – its own tag, vibration and sound, stays on the screen until touched
  e.waitUntil(self.registration.showNotification(d.title || 'MoreOrderz', { body: d.body || '', icon: '/app/icons/icon-192.png', badge: '/app/icons/icon-192.png', tag: d.tag || ('mo-' + Date.now()), renotify: true, silent: false, vibrate: [300, 120, 300, 120, 300], requireInteraction: true, timestamp: Date.now(),
    actions: acts.map(a => ({ action: a.action, title: a.title })), data: { url: d.url || '/', acts: Object.fromEntries(acts.map(a => [a.action, a.url])) } }));
});
self.addEventListener('notificationclick', e => {
  const dt = e.notification.data || {};
  if (e.action && dt.acts && dt.acts[e.action]) {      // owner 19-12 22:12: a button on the notification – done without opening the tool, the answer shows as a short notification
    e.notification.close();
    e.waitUntil(fetch(dt.acts[e.action], { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(r => r.json()).catch(() => ({ ok: false, message: 'No internet – open MoreOrderz.' }))
      .then(j => self.registration.showNotification(j.ok ? 'MoreOrderz ✓' : 'MoreOrderz', { body: j.message || '', icon: '/app/icons/icon-192.png', tag: 'mo-answer', data: { url: dt.url || '/' } })));
    return;
  }
  e.notification.close(); const url = dt.url || '/';
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(ws => { for (const w of ws) if (new URL(w.url).origin === location.origin && 'focus' in w) { w.navigate(url).catch(() => {}); return w.focus(); } return self.clients.openWindow(url); }));
});
