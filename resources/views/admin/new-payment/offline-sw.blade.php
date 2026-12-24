/*
 * Offline payments: keeps the payment pages and their CSS / JS / fonts in
 * this browser, so they open when the internet is down. Data (students,
 * payments) is not kept here: the page keeps it (np-offline.js).
 */
const VERSION = 'np-offline-v1';
const PAGES = 'np-pages-' + VERSION;
const ASSETS = 'np-assets-' + VERSION;
const BASE = @json(rtrim(parse_url(route('admin.new-payment.index'), PHP_URL_PATH), '/'));
const INDEX = BASE;
// every student page is the same page (it reads the student from the URL)
const SHELL = BASE + '/student/__offline__';
const LOGIN = '/login';
// CDN files of the payment pages (Bootstrap, icons, fonts, QR scanner)
const CDN = ['cdn.jsdelivr.net', 'unpkg.com', 'fonts.googleapis.com', 'fonts.gstatic.com'];

self.addEventListener('install', function (event) {
    event.waitUntil(
        caches.open(PAGES)
            .then(function (cache) { return cache.add(new Request(INDEX, { credentials: 'same-origin' })); })
            .catch(function () {})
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

self.addEventListener('fetch', function (event) {
    const request = event.request;
    if (request.method !== 'GET') return;

    const url = new URL(request.url);

    // payment pages: the server first; without internet, the kept copy
    if (request.mode === 'navigate' && isPaymentPage(url)) {
        event.respondWith(
            withTimeout(fetch(request), 8000).then(function (response) {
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
                return cache.match(request).then(function (hit) {
                    const fresh = fetch(request).then(function (response) {
                        if (response.ok || response.type === 'opaque') cache.put(request, response.clone());
                        return response;
                    }).catch(function () { return hit; });
                    return hit || fresh;
                });
            })
        );
    }
});
