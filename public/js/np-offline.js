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
    const LOOP_MS = 30000;          // check the internet every 30 s
    const FETCH_MS = 8000;          // a request slower than this: offline

    const state = {
        online: navigator.onLine !== false,
        loggedIn: true,
        pack: null,                 // {meta, students, aliases, changesSince, savedAt}
        byEnrollment: {},           // enrollment_id -> student key
        device: null,               // {code, claim}
        busy: false,
        lastError: '',
    };

    /* ---------------- IndexedDB (one key/value store) ---------------- */

    let dbPromise = null;
    function db() {
        if (!dbPromise) {
            dbPromise = new Promise(function (resolve, reject) {
                const open = indexedDB.open(DB_NAME, 1);
                open.onupgradeneeded = function () {
                    if (!open.result.objectStoreNames.contains('kv')) open.result.createObjectStore('kv');
                };
                open.onsuccess = function () { resolve(open.result); };
                open.onerror = function () { reject(open.error); };
            });
        }
        return dbPromise;
    }

    function idb(mode, fn) {
        return db().then(function (d) {
            return new Promise(function (resolve, reject) {
                const tx = d.transaction('kv', mode);
                const req = fn(tx.objectStore('kv'));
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
        const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
        const timer = setTimeout(function () { if (controller) controller.abort(); }, ms || FETCH_MS);
        const opts = Object.assign({ credentials: 'same-origin' }, options || {});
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
        if (state.online !== value) {
            state.online = value;
            render();
            if (value) loop();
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

    /* ---------------- the check every 30 s ---------------- */

    function loop() {
        if (state.busy) return Promise.resolve();
        state.busy = true;

        return offlineFetch(cfg.pingUrl, { headers: { Accept: 'application/json' }, cache: 'no-store' }, 5000)
            .then(function (r) { return r.json(); })
            .then(function (ping) {
                state.loggedIn = !!ping.logged_in;
                if (!state.loggedIn) return;
                if (!state.pack || state.pack.meta.version !== ping.pack_version) return downloadPack();
                return applyChanges();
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

        if (!state.online) {
            el.style.background = '#dc2626';
            el.style.color = '#fff';
            el.innerHTML = '<span>&#9679; No internet</span><span style="opacity:.9">' + copy + '</span>' + device;
        } else if (!state.loggedIn) {
            el.style.background = '#f59e0b';
            el.style.color = '#1f2937';
            el.innerHTML = '<span>&#9679; Logged out: log in again</span>' + device;
        } else {
            el.style.background = '#16a34a';
            el.style.color = '#fff';
            el.innerHTML = '<span>&#9679; Online</span><span style="opacity:.9">' + copy + '</span>' + device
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
        render();
    });

    if ('serviceWorker' in navigator && cfg.swUrl) {
        navigator.serviceWorker.register(cfg.swUrl, { scope: cfg.swScope }).catch(function () {});
    }
    if (navigator.storage && navigator.storage.persist) {
        navigator.storage.persist().catch(function () {});
    }

    window.addEventListener('online', function () { loop(); });
    window.addEventListener('offline', function () { setOnline(false); });

    ready.then(function () {
        loop();
        setInterval(loop, LOOP_MS);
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
        deviceDialog: deviceDialog,
        _state: state,
        _kv: kv,
    };
})();
