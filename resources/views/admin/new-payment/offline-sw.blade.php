/*
 * Offline payments: keeps the payment pages and their CSS / JS / fonts in
 * this browser, so they open when the internet is down. Data (students,
 * payments) is not kept here: the page keeps it (np-offline.js).
 */
const VERSION = 'np-offline-v3';
const PAGES = 'np-pages-' + VERSION;
const ASSETS = 'np-assets-' + VERSION;
const BASE = @json(rtrim(parse_url(route('admin.new-payment.index'), PHP_URL_PATH), '/'));
const INDEX = BASE;
// every student page is the same page (it reads the student from the URL)
const SHELL = BASE + '/student/__offline__';
const LOGIN = '/login';
// CDN files of the payment pages (Bootstrap, icons, fonts, QR scanner)
const CDN = ['cdn.jsdelivr.net', 'unpkg.com', 'fonts.googleapis.com', 'fonts.gstatic.com'];
// kept at once when the service worker starts: the first page was loaded
// before it, so these did not pass through it
const CDN_FILES = [
    'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css',
    'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js',
    'https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css',
    'https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js',
];

function isCdn(url) {
    return CDN.indexOf(new URL(url).hostname) !== -1;
}

/** Keep these files (the page sends the CSS / JS / fonts it loaded). */
function keep(urls) {
    return caches.open(ASSETS).then(function (cache) {
        return Promise.all(urls.map(function (url) {
            return cache.match(url, { ignoreVary: true }).then(function (hit) {
                if (hit) return;
                const request = new Request(url, { mode: isCdn(url) ? 'no-cors' : 'same-origin', credentials: isCdn(url) ? 'omit' : 'same-origin' });
                return fetch(request).then(function (response) {
                    if (response.ok || response.type === 'opaque') return cache.put(url, response);
                }).catch(function () {});
            });
        }));
    });
}

self.addEventListener('install', function (event) {
    event.waitUntil(
        keepPages()
            .then(function () { return keep(CDN_FILES); })
            .then(function () { return self.skipWaiting(); })
    );
});

self.addEventListener('activate', function (event) {
    event.waitUntil(
        caches.keys().then(function (keys) {
            return Promise.all(keys
                .filter(function (k) { return k.indexOf('np-') === 0 && k.indexOf(VERSION) === -1; })
                .map(function (k) { return caches.delete(k); }));
        }).then(function () { return self.clients.claim(); })
    );
});

function isPaymentPage(url) {
    return url.origin === self.location.origin
        && (url.pathname === INDEX || url.pathname === INDEX + '/' || url.pathname.indexOf(BASE + '/student/') === 0);
}

function pageKey(url) {
    return url.pathname.indexOf(BASE + '/student/') === 0 ? SHELL : INDEX;
}

function withTimeout(promise, ms) {
    return new Promise(function (resolve, reject) {
        const timer = setTimeout(function () { reject(new Error('timeout')); }, ms);
        promise.then(function (r) { clearTimeout(timer); resolve(r); }, function (e) { clearTimeout(timer); reject(e); });
    });
}

// the page says the internet is down: pages come from the copy at once
// (no waiting for the network), for 2 minutes after the last word
let offlineSince = 0;

/**
 * The ID page and the student page, kept at once: without them the first
 * time offline would open nothing (or the ID page for a student).
 */
function keepPages() {
    return caches.open(PAGES).then(function (cache) {
        return Promise.all([INDEX, SHELL].map(function (url) {
            return fetch(new Request(url, { credentials: 'same-origin' })).then(function (response) {
                // logged out: the login page, not this one
                if (response.ok && !response.redirected) return cache.put(url, response);
            }).catch(function () {});
        }));
    });
}

self.addEventListener('message', function (event) {
    if (event.data && event.data.type === 'np-pages') {
        event.waitUntil(keepPages());
    }
    if (event.data && event.data.type === 'np-online') {
        offlineSince = event.data.online ? 0 : Date.now();
    }
    if (event.data && event.data.type === 'np-keep' && Array.isArray(event.data.urls)) {
        event.waitUntil(keep(event.data.urls.filter(function (u) {
            try {
                const url = new URL(u);
                return isCdn(u) || (url.origin === self.location.origin && /\.(css|js|woff2?|ttf)$/i.test(url.pathname));
            } catch (e) { return false; }
        })));
    }
});

self.addEventListener('fetch', function (event) {
    const request = event.request;
    if (request.method !== 'GET') return;

    const url = new URL(request.url);

    // payment pages: the server first; without internet, the kept copy
    if (request.mode === 'navigate' && isPaymentPage(url)) {
        const knownOffline = offlineSince && Date.now() - offlineSince < 120000;
        event.respondWith(
            (knownOffline ? Promise.reject(new Error('offline')) : withTimeout(fetch(request), 4000)).then(function (response) {
                const loginPage = response.redirected && new URL(response.url).pathname === LOGIN;
                if (response.ok && !loginPage) {
                    const copy = response.clone();
                    caches.open(PAGES).then(function (cache) { cache.put(pageKey(url), copy); });
                }
                return response;
            }).catch(function () {
                return caches.open(PAGES).then(function (cache) {
                    return cache.match(pageKey(url)).then(function (hit) {
                        return hit || cache.match(INDEX);
                    });
                }).then(function (hit) {
                    return hit || new Response(
                        '<!DOCTYPE html><meta charset="utf-8"><title>No internet</title>'
                        + '<body style="font-family:sans-serif;padding:40px"><h2>No internet</h2>'
                        + '<p>This computer has no offline copy of the payment page yet. Open the payment page once with internet.</p></body>',
                        { headers: { 'Content-Type': 'text/html; charset=utf-8' } }
                    );
                });
            })
        );
        return;
    }

    // CSS / JS / fonts / images: the kept copy at once, refreshed behind
    const sameOriginAsset = url.origin === self.location.origin
        && /\.(css|js|woff2?|ttf|png|jpe?g|svg|ico)$/i.test(url.pathname)
        && url.pathname.indexOf('/admin/new-payment/offline-sw.js') === -1;
    const cdnAsset = CDN.indexOf(url.hostname) !== -1;

    if (sameOriginAsset || cdnAsset) {
        event.respondWith(
            caches.open(ASSETS).then(function (cache) {
                return cache.match(request, { ignoreVary: true }).then(function (hit) {
                    // offline: the kept copy, no request that only waits
                    if (hit && offlineSince && Date.now() - offlineSince < 120000) return hit;
                    const fresh = fetch(request).then(function (response) {
                        if (response.ok || response.type === 'opaque') cache.put(request, response.clone());
                        return response;
                    }).catch(function () { return hit; });
                    if (hit) return hit;
                    // not kept yet: wait 4 s at most. Internet "connected" but
                    // not working would hold a CSS file, and with it the page.
                    return withTimeout(fresh, 4000).catch(function () {
                        return new Response('', { status: 504, statusText: 'No internet' });
                    }).then(function (r) { return r || new Response('', { status: 504, statusText: 'No internet' }); });
                });
            })
        );
    }
});
