/*
 * Offline payments (payment pages only).
 *
 * With internet: keeps a copy of every active student (classes, fees,
 * paid months; no phone numbers) in this browser, and keeps it fresh.
 * Without internet: the pages read the student from that copy.
 *
 * window.NpOffline = { ready, fetch, find, isOnline, info, ... }
 */
(function () {
    'use strict';

    const cfg = window.NP_OFFLINE || {};
    const DB_NAME = 'np-offline';
    const LOOP_MS = 10000;          // check the internet every 10 s (a drop is seen soon)
    const LOOP_OFFLINE_MS = 10000;  // ... every 10 s while it is down
    const FETCH_MS = 5000;          // a request slower than this: offline
    const STATE_KEY = 'np-offline-state';
    const STATE_MAX_AGE = 120000;   // "offline" remembered between pages for 2 min

    /** The last known state (the page before this one): no waiting again. */
    function rememberedOnline() {
        try {
            const saved = JSON.parse(localStorage.getItem(STATE_KEY) || 'null');
            if (saved && Date.now() - saved.at < STATE_MAX_AGE) return saved.online;
        } catch (e) { /* no storage */ }
        return navigator.onLine !== false;
    }

    const state = {
        online: rememberedOnline(),
        loggedIn: true,
        pack: null,                 // {meta, students, aliases, changesSince, savedAt}
        byEnrollment: {},           // enrollment_id -> student key
        device: null,               // {code, claim}
        busy: false,
        lastError: '',
        pending: 0,                 // payments waiting to be sent
        syncing: false,
        problems: 0,                // sent but not saved: the admin sees them
    };

    /* ---------------- IndexedDB (one key/value store) ---------------- */

    let dbPromise = null;
    function db() {
        if (!dbPromise) {
            dbPromise = new Promise(function (resolve, reject) {
                const open = indexedDB.open(DB_NAME, 2);
                open.onupgradeneeded = function () {
                    if (!open.result.objectStoreNames.contains('kv')) open.result.createObjectStore('kv');
                    // payments taken without internet, until the server has them
                    if (!open.result.objectStoreNames.contains('queue')) open.result.createObjectStore('queue', { keyPath: 'id' });
                };
                open.onsuccess = function () { resolve(open.result); };
                open.onerror = function () { reject(open.error); };
            });
        }
        return dbPromise;
    }

    function idb(mode, fn, store) {
        return db().then(function (d) {
            return new Promise(function (resolve, reject) {
                const tx = d.transaction(store || 'kv', mode);
                const req = fn(tx.objectStore(store || 'kv'));
                tx.oncomplete = function () { resolve(req ? req.result : undefined); };
                tx.onerror = function () { reject(tx.error); };
                tx.onabort = function () { reject(tx.error); };
            });
        });
    }

    const kv = {
        get: function (key) { return idb('readonly', function (s) { return s.get(key); }); },
        set: function (key, value) { return idb('readwrite', function (s) { return s.put(value, key); }); },
        del: function (key) { return idb('readwrite', function (s) { return s.delete(key); }); },
    };

    const queue = {
        all: function () { return idb('readonly', function (s) { return s.getAll(); }, 'queue'); },
        put: function (item) { return idb('readwrite', function (s) { return s.put(item); }, 'queue'); },
        del: function (id) { return idb('readwrite', function (s) { return s.delete(id); }, 'queue'); },
    };

    /** The next offline receipt number of this computer: PC1-000045. */
    function nextReceiptNo() {
        return db().then(function (d) {
            return new Promise(function (resolve, reject) {
                const tx = d.transaction('kv', 'readwrite');
                const store = tx.objectStore('kv');
                let number = 0;
                const get = store.get('counter');
                get.onsuccess = function () {
                    number = Number(get.result || 0) + 1;
                    store.put(number, 'counter');
                };
                tx.oncomplete = function () { resolve(state.device.code + '-' + String(number).padStart(6, '0')); };
                tx.onerror = function () { reject(tx.error); };
            });
        });
    }

    function uuid() {
        if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
        const a = new Uint8Array(16);
        crypto.getRandomValues(a);
        a[6] = (a[6] & 0x0f) | 0x40;
        a[8] = (a[8] & 0x3f) | 0x80;
        const h = Array.from(a, function (b) { return b.toString(16).padStart(2, '0'); }).join('');
        return h.slice(0, 8) + '-' + h.slice(8, 12) + '-' + h.slice(12, 16) + '-' + h.slice(16, 20) + '-' + h.slice(20);
    }

    /* ---------------- requests ---------------- */

    function OfflineError(message) {
        const e = new Error(message || 'No internet');
        e.offline = true;
        return e;
    }

    /**
     * fetch() that tells "no internet" apart from a server answer:
     * a network failure or no answer in 8 s throws an error with
     * e.offline = true (and the page goes offline).
     */
    function offlineFetch(url, options, ms) {
        // known offline: do not wait for the network again (the check
        // every 10 s finds out when it is back)
        if (state.online === false && !(options && options.probe)) {
            return Promise.reject(OfflineError());
        }

        const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
        const timer = setTimeout(function () { if (controller) controller.abort(); }, ms || FETCH_MS);
        const opts = Object.assign({ credentials: 'same-origin' }, options || {});
        delete opts.probe;
        if (controller) opts.signal = controller.signal;

        return fetch(url, opts).then(function (response) {
            clearTimeout(timer);
            setOnline(true);
            return response;
        }, function () {
            clearTimeout(timer);
            setOnline(false);
            throw OfflineError();
        });
    }

    function setOnline(value) {
        try { localStorage.setItem(STATE_KEY, JSON.stringify({ online: value, at: Date.now() })); } catch (e) { /* no storage */ }
        tellServiceWorker(value);
        if (state.online !== value) {
            state.online = value;
            render();
            if (value) loop();
        }
    }

    /** Offline: the service worker opens pages from its copy at once. */
    function tellServiceWorker(value) {
        if (navigator.serviceWorker && navigator.serviceWorker.controller) {
            navigator.serviceWorker.controller.postMessage({ type: 'np-online', online: value });
        }
    }

    function csrf() {
        return offlineFetch(cfg.tokenUrl, { headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (j) { return j.token; });
    }

    /* ---------------- the copy ---------------- */

    function key(code) {
        return String(code || '').trim().toUpperCase();
    }

    function index() {
        state.byEnrollment = {};
        if (!state.pack) return;
        Object.keys(state.pack.students).forEach(function (k) {
            (state.pack.students[k].classes || []).forEach(function (c) {
                state.byEnrollment[c.enrollment_id] = k;
            });
        });
    }

    function save() {
        state.pack.savedAt = new Date().toISOString();
        return kv.set('pack', state.pack);
    }

    function downloadPack() {
        return offlineFetch(cfg.packUrl, { headers: { Accept: 'application/json' } }, 60000)
            .then(function (r) {
                if (r.status === 401 || r.status === 419 || r.redirected) { state.loggedIn = false; throw new Error('login'); }
                if (!r.ok) throw new Error('The offline copy could not be downloaded (' + r.status + ').');
                return r.json();
            })
            .then(function (json) {
                state.pack = {
                    meta: json.meta,
                    students: json.students || {},
                    aliases: json.aliases || {},
                    changesSince: json.meta.version,
                    user: cfg.userId,
                };
                index();
                return save();
            })
            .then(function () { return applyChanges(); });
    }

    function addPaid(cls, month, receipt, date) {
        const paid = cls.paid_months || (cls.paid_months = []);
        if (paid.indexOf(month) === -1) { paid.push(month); paid.sort(); }
        const receipts = cls.paid_receipts && !Array.isArray(cls.paid_receipts) ? cls.paid_receipts : (cls.paid_receipts = {});
        receipts[month] = { receipt: receipt, date: date };
    }

    function removePaid(cls, month) {
        cls.paid_months = (cls.paid_months || []).filter(function (m) { return m !== month; });
        if (cls.paid_receipts) delete cls.paid_receipts[month];
    }

    function classOf(enrollmentId) {
        const k = state.byEnrollment[enrollmentId];
        const student = k && state.pack.students[k];
        return student ? (student.classes || []).find(function (c) { return c.enrollment_id === enrollmentId; }) : null;
    }

    /** Payments made since the copy was built (any computer). */
    function applyChanges() {
        if (!state.pack) return Promise.resolve();
        const url = cfg.changesUrl + '?since=' + encodeURIComponent(state.pack.changesSince);

        return offlineFetch(url, { headers: { Accept: 'application/json' } })
            .then(function (r) {
                if (r.status === 401 || r.status === 419 || r.redirected) { state.loggedIn = false; throw new Error('login'); }
                if (!r.ok) throw new Error('changes ' + r.status);
                return r.json();
            })
            .then(function (json) {
                (json.data.paid || []).forEach(function (p) {
                    const cls = classOf(p.enrollment_id);
                    if (cls) addPaid(cls, p.month, p.receipt, p.date);
                });
                (json.data.deleted || []).forEach(function (p) {
                    const cls = classOf(p.enrollment_id);
                    if (cls) removePaid(cls, p.month);
                });
                state.pack.changesSince = json.server_time;
                return save();
            });
    }

    /** The student as the payment screen reads it online, from the copy. */
    function find(code) {
        if (!state.pack) return null;
        let k = key(code);
        if (!state.pack.students[k] && state.pack.aliases[k]) k = state.pack.aliases[k];
        const data = state.pack.students[k];
        return data ? JSON.parse(JSON.stringify(data)) : null;
    }

    /* ---------------- payments without internet ---------------- */

    function today() {
        const d = new Date();
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }

    /**
     * Save one month's payments on this computer (no internet): each gets
     * an offline receipt number, the months are marked paid in the copy
     * (so they are not taken twice here), and the receipt to print is
     * returned. They go to the server when the internet is back.
     *
     * group = {month: '2026-12', payments: [bulk-pay rows with local_uuid], items: [the classes]}
     */
    function savePayments(student, group, method) {
        if (!state.device) {
            return Promise.reject(new Error('This computer has no name yet, so it cannot take payments without internet. '
                + 'When the internet is back, click "Set PC name" (top right) and give it a name, for example PC1.'));
        }

        return ready.then(function () {
            group.payments.forEach(function (p) {
                const cls = classOf(p.enrollment_id);
                if (cls && (cls.paid_months || []).indexOf(group.month) !== -1) {
                    const r = (cls.paid_receipts || {})[group.month] || {};
                    throw new Error(group.month + ' is already paid for ' + (cls.class_name || 'this class')
                        + (r.receipt ? ' (receipt ' + r.receipt + ')' : '') + '. It is not paid again.');
                }
            });

            const rows = [];
            let chain = Promise.resolve();
            group.payments.forEach(function (p, i) {
                chain = chain.then(nextReceiptNo).then(function (no) {
                    p.offline_receipt_no = no;
                    const item = group.items[i] || {};
                    rows.push({
                        class_name: item.class_name, category: item.category_name, grade: item.grade,
                        teacher: item.teacher_initials, payment_month: group.month + '-01', receipt_number: no,
                        class_fee: p.amount, payment_status: 'paid (offline)',
                    });
                });
            });

            return chain.then(function () {
                const now = new Date();
                const receipt = {
                    student: { custom_id: student.custom_id, initial_name: student.initial_name, full_name: student.full_name },
                    payment_date: today(),
                    payment_time: now.toTimeString().slice(0, 8),
                    payment_method: method,
                    rows: rows,
                    summary: { total_class_fee: rows.reduce(function (t, r) { return t + Number(r.class_fee || 0); }, 0) },
                };

                return queue.put({
                    id: uuid(),
                    created_at: now.toISOString(),
                    paid_at: now.toISOString(),
                    device: state.device.code,
                    user_id: cfg.userId,
                    month: group.month,
                    student: student.custom_id,
                    payments: group.payments,
                    receipt: receipt,
                }).then(function () {
                    group.payments.forEach(function (p) {
                        const cls = classOf(p.enrollment_id);
                        if (cls) addPaid(cls, group.month, p.offline_receipt_no, today());
                    });
                    return state.pack ? save() : null;
                }).then(function () {
                    return countPending();
                }).then(function () {
                    return receipt;
                });
            });
        });
    }

    function countPending() {
        return queue.all().then(function (items) {
            state.pending = items.reduce(function (n, i) { return n + i.payments.length; }, 0);
            render();
            return items;
        });
    }

    /**
     * Send the waiting payments. Per payment the server answers synced
     * (saved), conflict (kept for the admin) or retry (sent again later).
     */
    function sync() {
        if (state.syncing) return Promise.resolve();

        return queue.all().then(function (items) {
            if (!items.length) { state.pending = 0; return; }
            state.syncing = true;
            render();

            return csrf().then(function (token) {
                let chain = Promise.resolve();
                for (let i = 0; i < items.length; i += 20) {
                    const batch = items.slice(i, i + 20);
                    chain = chain.then(function () { return sendBatch(batch, token); });
                }
                return chain;
            });
        }).catch(function (e) {
            if (!e.offline && e.message !== 'login') state.lastError = e.message;
        }).then(function () {
            state.syncing = false;
            return countPending();
        });
    }

    function sendBatch(items, token) {
        return offlineFetch(cfg.syncUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token },
            body: JSON.stringify({ items: items.map(function (i) {
                return { id: i.id, device: i.device, paid_at: i.paid_at, user_id: i.user_id, payments: i.payments };
            }) }),
        }, 30000).then(function (r) {
            if (r.status === 401 || r.status === 419 || r.redirected) { state.loggedIn = false; throw new Error('login'); }
            return r.json().catch(function () { return {}; }).then(function (json) {
                if (!r.ok || json.status !== 'success') throw new Error(json.message || 'The waiting payments could not be sent (' + r.status + ').');
                return json.results || {};
            });
        }).then(function (results) {
            let chain = Promise.resolve();
            items.forEach(function (item) {
                const left = item.payments.filter(function (p) {
                    const res = results[p.local_uuid];
                    if (res && res.status === 'conflict') state.problems += 1;   // the next check gives the real number
                    return !res || res.status === 'retry';
                });
                chain = chain.then(function () {
                    if (!left.length) return queue.del(item.id);
                    item.payments = left;
                    return queue.put(item);
                });
            });
            return chain;
        });
    }

    /* ---------------- the check every 30 s ---------------- */

    function loop() {
        if (state.busy) return Promise.resolve();
        state.busy = true;

        return offlineFetch(cfg.pingUrl, { headers: { Accept: 'application/json' }, cache: 'no-store', probe: true }, 4000)
            .then(function (r) { return r.json(); })
            .then(function (ping) {
                state.loggedIn = !!ping.logged_in;
                if (!state.loggedIn) return;
                state.problems = Number(ping.open_problems || 0);
                state.problemsUrl = ping.problems_url;
                // waiting payments first: the copy then shows them as paid
                return sync().then(function () {
                    if (!state.pack || state.pack.meta.version !== ping.pack_version) return downloadPack();
                    return applyChanges();
                });
            })
            .then(function () { state.lastError = ''; })
            .catch(function (e) { if (!e.offline && e.message !== 'login') state.lastError = e.message; })
            .then(function () { state.busy = false; render(); });
    }

    /* ---------------- this computer's name (PC1) ---------------- */

    function randomKey() {
        const a = new Uint8Array(16);
        crypto.getRandomValues(a);
        return Array.from(a, function (b) { return b.toString(16).padStart(2, '0'); }).join('');
    }

    function registerDevice(code) {
        const claim = (state.device && state.device.claim) || randomKey();
        return csrf().then(function (token) {
            return offlineFetch(cfg.deviceUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token },
                body: JSON.stringify({ code: code, claim: claim }),
            });
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (j) {
                if (!r.ok || j.status !== 'success') {
                    const errors = j.errors ? Object.values(j.errors).flat().join(' ') : '';
                    throw new Error(errors || j.message || 'The name was not saved.');
                }
                state.device = { code: j.code, claim: claim };
                return kv.set('device', state.device).then(function () { render(); return j.code; });
            });
        });
    }

    function deviceDialog() {
        let el = document.getElementById('np-device-modal');
        if (!el) {
            el = document.createElement('div');
            el.id = 'np-device-modal';
            el.className = 'modal fade';
            el.tabIndex = -1;
            el.innerHTML = '<div class="modal-dialog modal-dialog-centered"><div class="modal-content">'
                + '<div class="modal-header"><h5 class="modal-title fw-bold"><i class="bi bi-pc-display me-2"></i>Name of this computer</h5>'
                + '<button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>'
                + '<div class="modal-body"><p class="mb-2">Receipts printed without internet start with this name, for example <strong>PC1-000045</strong>. '
                + 'Every computer needs its own name.</p>'
                + '<input type="text" class="form-control form-control-lg text-uppercase" id="np-device-code" maxlength="12" placeholder="PC1">'
                + '<div class="text-danger fw-semibold mt-2 d-none" id="np-device-error"></div></div>'
                + '<div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Later</button>'
                + '<button type="button" class="btn btn-primary fw-bold" id="np-device-save">Save</button></div></div></div>';
            document.body.appendChild(el);

            el.querySelector('#np-device-save').addEventListener('click', function () {
                const input = el.querySelector('#np-device-code');
                const error = el.querySelector('#np-device-error');
                error.classList.add('d-none');
                registerDevice(input.value).then(function () {
                    bootstrap.Modal.getOrCreateInstance(el).hide();
                }).catch(function (e) {
                    error.textContent = e.offline ? 'No internet: connect to the internet to save the name.' : e.message;
                    error.classList.remove('d-none');
                });
            });
            el.addEventListener('shown.bs.modal', function () { el.querySelector('#np-device-code').focus(); });
        }
        el.querySelector('#np-device-code').value = state.device ? state.device.code : '';
        bootstrap.Modal.getOrCreateInstance(el).show();
    }

    /* ---------------- the status pill ---------------- */

    function time(iso) {
        if (!iso) return '-';
        const d = new Date(iso);
        return isNaN(d) ? '-' : d.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });
    }

    function render() {
        let el = document.getElementById('np-offline-pill');
        if (!el) {
            el = document.createElement('div');
            el.id = 'np-offline-pill';
            el.style.cssText = 'position:fixed;top:72px;right:16px;z-index:1050;border-radius:999px;padding:6px 14px;'
                + 'font-size:.9rem;font-weight:600;box-shadow:0 4px 14px rgba(0,0,0,.12);display:flex;gap:10px;align-items:center';
            el.addEventListener('click', function (e) {
                if (e.target.closest('[data-np-device]')) deviceDialog();
            });
            document.body.appendChild(el);
        }

        const copy = state.pack
            ? 'Offline copy ' + time(state.pack.savedAt) + ' · ' + Number(state.pack.meta.students).toLocaleString() + ' students'
            : 'No offline copy yet';
        const device = state.device
            ? '<a href="#" data-np-device style="color:inherit">' + state.device.code + '</a>'
            : '<a href="#" data-np-device style="color:inherit;text-decoration:underline">Set PC name</a>';

        const waiting = state.pending
            ? '<span style="background:#fff;color:#b91c1c;border-radius:999px;padding:1px 9px" title="Taken without internet. Do not close Chrome or clear its data until they are sent.">'
              + (state.syncing ? 'Sending ' : '') + state.pending + ' payment' + (state.pending === 1 ? '' : 's') + ' not sent yet</span>'
            : '';
        const problems = state.problems
            ? '<a href="' + (state.problemsUrl || '#') + '" style="background:#fef3c7;color:#92400e;border-radius:999px;padding:1px 9px;text-decoration:none" title="Taken without internet but not saved (for example the month was paid on another computer). Open Payment Sync Problems.">'
              + state.problems + ' sync problem' + (state.problems === 1 ? '' : 's') + '</a>'
            : '';

        if (!state.online) {
            el.style.background = '#dc2626';
            el.style.color = '#fff';
            el.innerHTML = '<span>&#9679; No internet</span><span style="opacity:.9">' + copy + '</span>' + waiting + device;
        } else if (!state.loggedIn) {
            el.style.background = '#f59e0b';
            el.style.color = '#1f2937';
            el.innerHTML = '<span>&#9679; Logged out: log in again' + (state.pending ? ' to send the waiting payments' : '') + '</span>' + waiting + device;
        } else {
            el.style.background = '#16a34a';
            el.style.color = '#fff';
            el.innerHTML = '<span>&#9679; Online</span><span style="opacity:.9">' + copy + '</span>' + waiting + problems + device
                + (state.lastError ? '<span title="' + state.lastError.replace(/"/g, '') + '">&#9888;</span>' : '');
        }
    }

    /* ---------------- start ---------------- */

    const ready = Promise.all([kv.get('pack'), kv.get('device')]).then(function (values) {
        state.pack = values[0] || null;
        state.device = values[1] || null;

        // another cashier logged in on this computer: not their copy
        if (state.pack && cfg.userId && state.pack.user && state.pack.user !== cfg.userId) {
            state.pack = null;
            return kv.del('pack');
        }
    }).catch(function () {
        state.lastError = 'This browser cannot keep an offline copy (private / Incognito window?).';
    }).then(function () {
        index();
        return countPending().catch(function () {});
    }).then(function () {
        render();
    });

    if ('serviceWorker' in navigator && cfg.swUrl) {
        navigator.serviceWorker.register(cfg.swUrl, { scope: cfg.swScope }).catch(function () {});

        // the CSS / JS / fonts this page loaded (Bootstrap, icons, ...): kept
        // for when the internet is down. The first page loads them before
        // the service worker starts, so they are sent to it.
        navigator.serviceWorker.ready.then(function (registration) {
            const send = function () {
                const urls = performance.getEntriesByType('resource')
                    .map(function (e) { return e.name; })
                    .filter(function (u) { return /^https?:/.test(u); });
                if (registration.active && urls.length) registration.active.postMessage({ type: 'np-keep', urls: urls });
                if (registration.active && state.online) registration.active.postMessage({ type: 'np-pages' });
            };
            if (document.readyState === 'complete') setTimeout(send, 1000);
            else window.addEventListener('load', function () { setTimeout(send, 1000); });
        }).catch(function () {});
    }
    if (navigator.storage && navigator.storage.persist) {
        navigator.storage.persist().catch(function () {});
    }

    window.addEventListener('online', function () { loop(); });
    tellServiceWorker(state.online);
    window.addEventListener('offline', function () { setOnline(false); });

    ready.then(function () {
        loop();
        (function next() {
            setTimeout(function () { loop().then(next, next); }, state.online === false ? LOOP_OFFLINE_MS : LOOP_MS);
        })();
    });

    window.NpOffline = {
        ready: ready,
        fetch: offlineFetch,
        find: function (code) { return ready.then(function () { return find(code); }); },
        isOnline: function () { return state.online; },
        info: function () {
            return { online: state.online, packBuiltAt: state.pack ? state.pack.meta.built_at : null, savedAt: state.pack ? state.pack.savedAt : null, device: state.device ? state.device.code : null };
        },
        refresh: loop,
        uuid: uuid,
        savePayments: savePayments,
        sync: sync,
        pending: function () { return state.pending; },
        // a payment saved online: shown paid in the copy at once (not only
        // after the next check), so the next scan shows it paid
        markPaid: function (rows) {
            return ready.then(function () {
                if (!state.pack) return;
                rows.forEach(function (r) {
                    const cls = classOf(r.enrollment_id);
                    if (cls) addPaid(cls, r.month, r.receipt, today());
                });
                return save();
            }).catch(function () {});
        },
        deviceDialog: deviceDialog,
        _state: state,
        _kv: kv,
    };
})();
