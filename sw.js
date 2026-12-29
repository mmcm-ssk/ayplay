const CACHE_VERSION = 'ayp-v497';
const BASE = self.location.pathname.replace(/\/sw\.js.*$/, '/');
const APP_SHELL = [
  '',
  'index.html',
  'player/ayPlayer.css?v=376',
  'player/pako_inflate.min.js?v=16',
  'player/ayumi.js?v=17',
  'player/opn.js?v=1',
  'player/decoder-loader.js?v=1',
  'player/z80core_fixed.js?v=9',
  'player/ay.js?v=25',
  'player/ui/scope-ui.js?v=2',
  'player/ui/waveform-ui.js?v=4',
  'player/ui/auth-ui.js?v=2',
  'player/ayPlayer.js?v=447',
  'init.js',
  'player/streamer.js?v=360',
  'player/processor.js?v=350',
  'player/player_worklet.js?v=360',
  'img/logo_ayplay.svg',
  'img/splash_1260x340.jpg',
  'img/ayplayer_qr.png'
].map(p => BASE + p);

self.addEventListener('install', (e) => {
  e.waitUntil(
    caches.open(CACHE_VERSION).then((cache) =>
      Promise.all(
        APP_SHELL.map((url) =>
          fetch(url, { cache: 'no-cache' })
            .then((resp) => {
              if (resp.ok) cache.put(url, resp);
            })
            .catch(() => {})
        )
      )
    ).then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (e) => {
  e.waitUntil(
    caches.keys().then((keys) => Promise.all(
      keys.filter((key) => key !== CACHE_VERSION).map((key) => caches.delete(key))
    )).then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (e) => {
  if (e.request.method !== 'GET') return;
  const url = new URL(e.request.url);
  if (!/^https?:$/.test(url.protocol)) return;
  if (url.origin !== self.location.origin) return;

  // Maintenance status: always live, never from cache
  if (url.pathname === BASE + 'api/maintenance.php') {
    e.respondWith(fetch(e.request, { cache: 'no-store' }));
    return;
  }

  // Network-First для API
  if (url.pathname.startsWith(BASE + 'api/')) {
    e.respondWith(
      fetch(e.request).then(response => {
        const copy = response.clone();
        caches.open(CACHE_VERSION).then(cache => cache.put(e.request, copy));
        return response;
      }).catch(() => caches.match(e.request))
    );
    return;
  }

  // Network-First для навигации: во время обновления сайта (503 maintenance)
  // показываем актуальный ответ сервера, офлайн — сохранённый index.
  if (e.request.mode === 'navigate') {
    e.respondWith(
      fetch(e.request).then((response) => {
        if (response.ok && !response.headers.get('X-AY-Maintenance')) {
          const copy = response.clone();
          caches.open(CACHE_VERSION).then((cache) => cache.put(BASE, copy));
        }
        return response;
      }).catch(() => caches.match(BASE + 'index.html').then((r) => r || caches.match(BASE)))
    );
    return;
  }

  // Cache-First для чиптюнов и вейвформов
  if (url.pathname.startsWith(BASE + 'chiptunes/') || url.pathname.startsWith(BASE + 'waveforms/')) {
    e.respondWith(
      caches.match(e.request).then((resp) => resp || fetch(e.request).then((response) => {
        if (response.ok) {
          const responseClone = response.clone();
          caches.open(CACHE_VERSION).then((cache) => cache.put(e.request, responseClone));
        }
        return response;
      }))
    );
    return;
  }

  // Stale-While-Revalidate для App Shell (игнорируем ?v= параметры)
  e.respondWith(
    caches.match(e.request).then((cached) => {
      const fetchPromise = fetch(e.request).then((response) => {
        if (response.ok) {
          const clone = response.clone();
          caches.open(CACHE_VERSION).then((cache) => cache.put(e.request, clone));
        }
        return response;
      }).catch(() => cached);
      return cached || fetchPromise;
    })
  );
});


