/**
 * JiSo service worker.
 *
 * Strategy
 *   - the app shell (HTML, CSS, every ES module, the manifest and the logo)
 *     is pre-cached so the app starts without a network;
 *   - navigations are network first with the cached shell as the fallback, so
 *     a deep link always works;
 *   - API calls are never cached by the worker: the app keeps the last
 *     rendered conversation in localStorage and reads that when offline.
 */

const VERSION = 'jiso-shell-v1';
const SHELL_CACHE = VERSION + '-shell';

const SHELL = [
  '/app.html',
  '/manifest.webmanifest',
  '/assets/css/app.css',
  '/assets/img/logo.svg',
  '/assets/js/app.js',
  '/assets/js/api.js',
  '/assets/js/store.js',
  '/assets/js/router.js',
  '/assets/js/ui.js',
  '/assets/js/crypto.js',
  '/assets/js/views/auth.js',
  '/assets/js/views/onboarding.js',
  '/assets/js/views/chats.js',
  '/assets/js/views/status.js',
  '/assets/js/views/feed.js',
  '/assets/js/views/groups.js',
  '/assets/js/views/wallet.js',
  '/assets/js/views/profile.js',
  '/assets/js/views/help.js',
  '/assets/js/views/admin.js',
  '/assets/js/views/call.js',
  '/assets/js/views/menu.js',
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(SHELL_CACHE)
      .then((cache) => Promise.all(SHELL.map((url) => cache.add(url).catch(() => null))))
      .then(() => self.skipWaiting()),
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(
        keys.filter((key) => key !== SHELL_CACHE).map((key) => caches.delete(key)),
      ))
      .then(() => self.clients.claim()),
  );
});

self.addEventListener('sync', (event) => {
  if (event.tag === 'jiso-offline-queue') {
    event.waitUntil(processOfflineQueueInSW());
  }
});

async function processOfflineQueueInSW() {
  // Notify all clients to process the queue
  const clients = await self.clients.matchAll({ type: 'window' });
  for (const client of clients) {
    client.postMessage({ type: 'PROCESS_OFFLINE_QUEUE' });
  }
}

self.addEventListener('push', (event) => {
  let data = {};
  try { data = event.data ? event.data.json() : {}; } catch (e) { data = { title: 'JiSo', body: event.data ? event.data.text() : '' }; }
  const title = data.title || 'JiSo';
  const options = {
    body: data.body || '',
    icon: '/assets/img/logo.svg',
    badge: '/assets/img/logo.svg',
    tag: data.tag || 'jiso-push',
    data: data.data || {},
  };
  event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const url = (event.notification.data && event.notification.data.url) || '/app.html';
  event.waitUntil(
    self.clients.matchAll({ type: 'window' }).then((clients) => {
      for (const client of clients) {
        if (client.url.includes('/app.html') && 'focus' in client) return client.focus();
      }
      if (self.clients.openWindow) return self.clients.openWindow(url);
    }),
  );
});
function isApi(url) {
  return url.pathname.indexOf('/api/') === 0;
}

self.addEventListener('fetch', (event) => {
  const request = event.request;
  if (request.method !== 'GET') return;

  const url = new URL(request.url);
  if (url.origin !== self.location.origin) return;

  if (isApi(url)) {
    // Let the network answer; when it cannot, answer with the standard
    // JSON envelope so the client can show its offline state.
    event.respondWith(
      fetch(request).catch(() => new Response(
        JSON.stringify({
          ok: false,
          error: { code: 'OFFLINE', message: 'You appear to be offline. Reconnect to continue.' },
        }),
        { status: 503, headers: { 'Content-Type': 'application/json; charset=utf-8' } },
      )),
    );
    return;
  }

  if (request.mode === 'navigate') {
    event.respondWith(
      fetch(request)
        .then((response) => {
          const copy = response.clone();
          caches.open(SHELL_CACHE).then((cache) => cache.put('/app.html', copy)).catch(() => null);
          return response;
        })
        .catch(() => caches.match('/app.html').then((cached) => cached || Response.error())),
    );
    return;
  }

  event.respondWith(
    caches.match(request).then((cached) => {
      if (cached) return cached;
      return fetch(request).then((response) => {
        if (response && response.status === 200 && response.type === 'basic') {
          const copy = response.clone();
          caches.open(SHELL_CACHE).then((cache) => cache.put(request, copy)).catch(() => null);
        }
        return response;
      });
    }),
  );
});
