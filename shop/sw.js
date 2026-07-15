const SHOP_CACHE = 'bcm-shop-v6-20260623-product-bottom';
const SHOP_SHELL = [
  '/shop/',
  '/shop/index.html',
  '/shop/manifest.json',
  '/icons/shop-bcm-32.png',
  '/icons/shop-bcm-180.png',
  '/icons/shop-bcm-192.png',
  '/icons/shop-bcm-512.png',
  '/icons/logo-square.png'
];

self.addEventListener('install', event => {
  event.waitUntil(
    caches.open(SHOP_CACHE)
      .then(cache => cache.addAll(SHOP_SHELL.map(url => new Request(url, { cache: 'reload' }))))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', event => {
  event.waitUntil(
    caches.keys()
      .then(keys => Promise.all(keys
        .filter(key => key.startsWith('bcm-shop-') && key !== SHOP_CACHE)
        .map(key => caches.delete(key))))
      .then(() => self.clients.claim())
      .then(() => self.clients.matchAll({ type: 'window' }))
      .then(clients => Promise.all(clients.map(client => client.navigate(client.url))))
  );
});

self.addEventListener('fetch', event => {
  if (event.request.method !== 'GET') return;

  const url = new URL(event.request.url);
  if (url.origin !== location.origin) return;

  if (url.pathname.startsWith('/japi/') || url.pathname.startsWith('/api/')) {
    event.respondWith(fetch(event.request));
    return;
  }

  if (event.request.mode === 'navigate') {
    event.respondWith(
      fetch(event.request, { cache: 'no-store' })
        .then(response => {
          if (response.ok) {
            const copy = response.clone();
            caches.open(SHOP_CACHE).then(cache => {
              cache.put('/shop/', copy.clone());
              cache.put('/shop/index.html', copy);
            });
          }
          return response;
        })
        .catch(() => caches.match('/shop/index.html'))
    );
    return;
  }

  if (url.pathname.startsWith('/icons/') || url.pathname.startsWith('/shop/')) {
    event.respondWith(
      caches.match(event.request)
        .then(cached => cached || fetch(event.request).then(response => {
          if (response.ok) {
            const copy = response.clone();
            caches.open(SHOP_CACHE).then(cache => cache.put(event.request, copy));
          }
          return response;
        }))
    );
  }
});
