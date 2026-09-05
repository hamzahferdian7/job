// Service Worker — Barokah CNC Dashboard PWA
const CACHE_NAME = 'bcm-v4-20260804-css-perf';

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', event => {
  event.waitUntil(
    caches.keys()
      .then(keys => Promise.all(keys
        .filter(k => k !== CACHE_NAME && !k.startsWith('bcm-shop-'))
        .map(k => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

// Network-first strategy: always try network, fallback to cache
self.addEventListener('fetch', event => {
  // Skip non-GET and API calls
  if (event.request.method !== 'GET') return;
  const url = new URL(event.request.url);
  if (url.pathname.startsWith('/japi/') || url.pathname.startsWith('/api/')) return;

  event.respondWith(
    fetch(event.request, url.pathname === '/' || url.pathname.endsWith('.html') ? { cache: 'no-store' } : undefined)
      .then(res => {
        // Cache successful responses for offline fallback
        if (res.ok && (url.pathname === '/' || url.pathname.endsWith('.html') || url.pathname.startsWith('/icons/') || url.pathname.startsWith('/assets/'))) {
          const clone = res.clone();
          caches.open(CACHE_NAME).then(c => c.put(event.request, clone));
        }
        return res;
      })
      .catch(() => caches.match(event.request))
  );
});
