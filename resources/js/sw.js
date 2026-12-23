(function () {
    'use strict';

    const cfg = self.__MOORING_SW_CONFIG__ || {
        cacheVersion: 'v1',
        precache: ['/'],
        exclude: [],
        prefix: '/_mooring',
        offlineUrl: '/_mooring/offline',
        maxCachedPages: 100,
        maxCachedAssets: 150,
    };

    const PAGE_CACHE = `mooring-pages-${cfg.cacheVersion}`;
    const ASSET_CACHE = `mooring-assets-${cfg.cacheVersion}`;
    const ACTIVE_CACHES = [PAGE_CACHE, ASSET_CACHE];

    const STATIC_EXT_RE = /\.(?:css|js|mjs|png|jpe?g|gif|webp|avif|svg|ico|woff2?|ttf|eot|otf)$/i;

    async function trimCache(cache, maxItems, protectedPaths) {
        if (!maxItems || maxItems <= 0) return;
        const keys = await cache.keys();
        if (keys.length <= maxItems) return;

        const protectedSet = new Set(protectedPaths || []);
        let toRemove = keys.length - maxItems;

        for (const req of keys) {
            if (toRemove <= 0) break;
            const path = new URL(req.url).pathname;
            if (protectedSet.has(path)) continue;
            await cache.delete(req);
            toRemove--;
        }
    }

    function matchesPattern(pathname, pattern) {
        const normalizedPath = pathname.replace(/^\/+/, '');
        const normalizedPattern = String(pattern || '').replace(/^\/+/, '');
        if (!normalizedPattern) return false;

        const escaped = normalizedPattern
            .replace(/[.+?^${}()|[\]\\]/g, '\\$&')
            .replace(/\*/g, '.*');
        return new RegExp(`^${escaped}$`, 'i').test(normalizedPath);
    }

    function isExcluded(url) {
        if (url.pathname.startsWith(cfg.prefix)) {
            return true;
        }
        return (cfg.exclude || []).some((pattern) => matchesPattern(url.pathname, pattern));
    }

    function offlineFallbackHtml() {
        return `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Offline</title>
<style>
  body { margin: 0; font-family: system-ui, -apple-system, sans-serif; background: #0f172a; color: #f8fafc; display: grid; place-items: center; min-height: 100vh; padding: 24px; }
  .card { max-width: 420px; width: 100%; background: #1e293b; border: 1px solid #334155; border-radius: 12px; padding: 28px; text-align: center; box-shadow: 0 20px 50px rgba(0,0,0,.35); }
  h1 { font-size: 20px; margin: 0 0 8px; }
  p { font-size: 14px; color: #94a3b8; margin: 0 0 20px; line-height: 1.6; }
  button { background: #3b82f6; color: #fff; border: 0; border-radius: 8px; padding: 10px 18px; font-size: 14px; font-weight: 600; cursor: pointer; }
  button:hover { background: #2563eb; }
</style>
</head>
<body>
  <div class="card">
    <h1>You are offline</h1>
    <p>This page is not cached yet. Previously visited pages remain available, and queued changes will sync once the connection is restored.</p>
    <button onclick="window.location.reload()">Retry</button>
  </div>
  <script>window.addEventListener('online', () => window.location.reload());</script>
</body>
</html>`;
    }

    self.addEventListener('install', (event) => {
        const urls = Array.isArray(cfg.precache) ? cfg.precache.slice() : [];
        if (cfg.offlineUrl && !urls.includes(cfg.offlineUrl)) {
            urls.push(cfg.offlineUrl);
        }
        event.waitUntil(
            caches
                .open(PAGE_CACHE)
                .then((cache) =>
                    Promise.allSettled(
                        urls.map((url) =>
                            fetch(url, { credentials: 'same-origin' }).then((res) => {
                                if (res && res.ok) {
                                    return cache.put(url, res);
                                }
                            })
                        )
                    )
                )
                .then(() => self.skipWaiting())
        );
    });

    self.addEventListener('activate', (event) => {
        event.waitUntil(
            caches
                .keys()
                .then((keys) =>
                    Promise.all(
                        keys
                            .filter((key) => key.startsWith('mooring-') && !ACTIVE_CACHES.includes(key))
                            .map((key) => caches.delete(key))
                    )
                )
                .then(() => self.clients.claim())
        );
    });

    self.addEventListener('message', (event) => {
        const data = event.data || {};
        if (data.type === 'CLEAR_CACHES') {
            event.waitUntil(
                caches
                    .keys()
                    .then((keys) =>
                        Promise.all(
                            keys.filter((k) => k.startsWith('mooring-')).map((k) => caches.delete(k))
                        )
                    )
            );
        }
    });

    self.addEventListener('fetch', (event) => {
        const req = event.request;
        if (req.method !== 'GET') {
            return;
        }

        const url = new URL(req.url);
        if (url.origin !== self.location.origin || isExcluded(url)) {
            return;
        }

        if (STATIC_EXT_RE.test(url.pathname)) {
            event.respondWith(
                caches.open(ASSET_CACHE).then((cache) =>
                    cache.match(req).then((cached) => {
                        const networkFetch = fetch(req)
                            .then((res) => {
                                if (res && res.ok) {
                                    cache.put(req, res.clone()).then(() => {
                                        trimCache(cache, cfg.maxCachedAssets || 150);
                                    });
                                }
                                return res;
                            })
                            .catch(() => cached || new Response('', { status: 504, statusText: 'Offline' }));

                        return cached || networkFetch;
                    })
                )
            );
            return;
        }

        event.respondWith(
            caches.open(PAGE_CACHE).then((cache) =>
                fetch(req)
                    .then((res) => {
                        if (res && res.ok && res.type === 'basic') {
                            const protectedUrls = (cfg.precache || []).concat(cfg.offlineUrl ? [cfg.offlineUrl] : []);
                            cache.put(req, res.clone()).then(() => {
                                trimCache(cache, cfg.maxCachedPages || 100, protectedUrls);
                            });
                        }
                        return res;
                    })
                    .catch(async () => {
                        const cached = await cache.match(req);
                        if (cached) {
                            return cached;
                        }

                        if (req.mode === 'navigate' || (req.headers.get('Accept') || '').includes('text/html')) {
                            if (cfg.offlineUrl) {
                                const offlinePage = await cache.match(cfg.offlineUrl);
                                if (offlinePage) {
                                    return offlinePage;
                                }
                            }
                            return new Response(offlineFallbackHtml(), {
                                status: 503,
                                headers: { 'Content-Type': 'text/html; charset=utf-8' },
                            });
                        }

                        return new Response(
                            JSON.stringify({ ok: false, offline: true, message: 'Offline and not cached.' }),
                            { status: 503, headers: { 'Content-Type': 'application/json' } }
                        );
                    })
            )
        );
    });
})();
