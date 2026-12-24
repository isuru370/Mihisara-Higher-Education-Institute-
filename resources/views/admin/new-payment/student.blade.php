@extends('layouts.app')

@section('title', 'New Payment')
@section('page-title', 'New Payment')

{{--
    Step 2 of New Payment: the student (photo, name, grade, guardian mobile)
    and their classes: last payment month, payment month (one month: the one
    after the last payment, or this month when nothing is paid yet) with a big
    red PAY, next payment month. Several classes can be paid together (one
    month each); one receipt per month (the same receipt, in a bigger font).
--}}
@php
    // no photo: a plain outline (no image file needed)
    $noPhoto = "data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><rect width='100' height='100' fill='%23eef2ff'/><circle cx='50' cy='38' r='18' fill='%23a5b4fc'/><path d='M18 88c4-18 18-26 32-26s28 8 32 26z' fill='%23a5b4fc'/></svg>";
@endphp

@section('content')
    <div class="container-fluid py-4 np2">

        <div id="np-loading" class="text-center py-5">
            <div class="spinner-border text-primary" role="status"></div>
            <div class="mt-2 text-muted">Loading the student...</div>
        </div>

        <div id="np-load-error" class="alert alert-danger d-none" data-persist-alert="true"></div>

        {{-- no internet: the student comes from this computer's offline copy --}}
        <div id="np-offline-note" class="alert alert-warning fw-semibold d-none" data-persist-alert="true">
            <i class="bi bi-wifi-off me-1"></i>No internet. This student comes from this computer's offline copy
            (<span id="np-offline-time">-</span>). Payments taken by other computers after that are not shown.
        </div>

        <div id="np-page" class="d-none">
            {{-- STUDENT --}}
            <div class="np-card np-student mb-4">
                <img id="np-photo" src="{{ $noPhoto }}" alt="" class="np-photo">
                <div class="flex-grow-1">
                    <div class="text-muted small">Student ID <strong id="np-custom-id" class="text-dark">-</strong></div>
                    <h3 class="fw-bold mb-2" id="np-full-name">-</h3>
                    <div class="d-flex flex-wrap gap-2">
                        <span class="np-chip"><i class="bi bi-mortarboard me-1"></i>Grade <strong id="np-grade">-</strong></span>
                        <span class="np-chip"><i class="bi bi-telephone me-1"></i>Guardian <strong id="np-guardian">-</strong></span>
                    </div>
                </div>
                <a href="{{ route('admin.new-payment.index') }}" class="btn btn-outline-secondary btn-lg" id="np-next-student">
                    <i class="bi bi-arrow-repeat me-1"></i>Next student <kbd class="ms-1">Esc</kbd>
                </a>
            </div>

            {{-- CLASSES --}}
            <div class="np-card mb-5">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 p-3 px-4 border-bottom">
                    <div>
                        <h5 class="fw-bold mb-0"><i class="bi bi-journal-bookmark-fill text-primary me-1"></i>Classes</h5>
                        <small class="text-muted">PAY takes the payment month (tick "+ Pay this month too" for the next one as well). Red: the payment month is this month or earlier.
                            Keys: <kbd>1</kbd>–<kbd>9</kbd> select / unselect a class, <kbd>Enter</kbd> pay, <kbd>Enter</kbd> again to confirm and print.</small>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-outline-primary" id="np-select-due"><i class="bi bi-check2-all me-1"></i>Select all due</button>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table align-middle mb-0 np-table">
                        <thead>
                            <tr>
                                <th style="width:44px"></th>
                                <th>Class name</th>
                                <th>Last payment month</th>
                                <th>Payment month</th>
                                <th>Next payment month</th>
                                <th class="text-end">Fee</th>
                            </tr>
                        </thead>
                        <tbody id="np-rows"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    {{-- Pay bar (several classes) --}}
    <div id="np-bar" class="np-bar d-none">
        <div class="container-fluid d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div class="text-white">
                <div class="small text-white-50">Selected</div>
                <div class="fs-5 fw-semibold"><span id="np-bar-count">0</span> class(es) · Rs. <span id="np-bar-total">0.00</span></div>
            </div>
            <button type="button" class="btn btn-danger btn-lg px-5 fw-bold" id="np-bar-pay"><i class="bi bi-cash-coin me-2"></i>PAY SELECTED <kbd class="ms-1">Enter</kbd></button>
        </div>
    </div>

    {{-- Confirm --}}
    <div class="modal fade" id="npConfirm" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-xl">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="bi bi-cash-coin text-success me-2"></i>Confirm payment</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div id="np-confirm-offline" class="alert alert-warning fw-semibold mb-3 d-none" data-persist-alert="true">
                        <i class="bi bi-wifi-off me-1"></i>No internet: the payment is saved on this computer, the receipt gets an offline number
                        (<span id="np-confirm-device">PC1</span>-...), and it is sent by itself when the internet is back.
                    </div>
                    <div id="np-confirm-classes"></div>
                    <div class="d-flex justify-content-end align-items-baseline gap-3 border-top pt-3 mb-3 np-total-row">
                        <span class="text-muted fw-bold">TOTAL</span>
                        <span class="fw-bold" style="font-size:2.2rem;color:#15803d">Rs. <span id="np-confirm-total">0.00</span></span>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-5">
                            <label class="form-label fw-semibold">Payment method</label>
                            <select id="np-method" class="form-select form-select-lg">
                                <option value="cash">Cash</option>
                                <option value="card">Card</option>
                                <option value="bank_transfer">Bank transfer</option>
                                <option value="online">Online</option>
                                <option value="cheque">Cheque</option>
                                <option value="other">Other</option>
                            </select>
                        </div>
                        <div class="col-md-7">
                            <label class="form-label fw-semibold">Note (optional)</label>
                            <input type="text" id="np-note" class="form-control form-control-lg" maxlength="255">
                        </div>
                    </div>
                    <div id="np-confirm-error" class="alert alert-danger mt-3 d-none" data-persist-alert="true"></div>
                    <div class="small text-muted mt-2">One receipt is printed for each month. A changed fee option stays for the class from now on.</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary btn-lg" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-success btn-lg px-5 fw-bold" id="np-confirm-btn">
                        <i class="bi bi-check2-circle me-1"></i>Confirm <kbd class="ms-1">Enter</kbd>
                    </button>
                </div>
            </div>
        </div>
    </div>

    {{-- Receipt(s) --}}
    <div class="modal fade" id="npReceipt" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable" style="max-width:460px">
            <div class="modal-content">
                <div class="modal-header border-0">
                    <div>
                        <h5 class="modal-title fw-bold text-success"><i class="bi bi-check-circle-fill me-2"></i>Payment successful</h5>
                        <small class="text-muted">The receipt was sent to the printer</small>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body" id="np-receipts"></div>
                <div class="modal-footer border-0">
                    <div class="d-grid gap-2 w-100">
                        <a href="{{ route('admin.new-payment.index') }}" class="btn btn-success btn-lg fw-bold" id="np-receipt-next">
                            <i class="bi bi-person-plus me-1"></i>Next student <kbd class="ms-1">Enter</kbd>
                        </a>
                        <button type="button" class="btn btn-outline-primary btn-lg" id="np-print-again"><i class="bi bi-printer me-1"></i>Print again</button>
                        <button type="button" class="btn btn-link" data-bs-dismiss="modal">Stay on this student</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('styles')
    <style>
        .np-card { background: #fff; border-radius: 20px; border: 1px solid #eef2f7; box-shadow: 0 6px 20px rgba(0,0,0,.04); }
        .np-student { display: flex; align-items: center; gap: 1.5rem; padding: 1.5rem; flex-wrap: wrap; }
        .np-photo { width: 110px; height: 110px; border-radius: 22px; object-fit: cover; border: 3px solid #eef2ff; }
        .np-chip { background: #f1f5f9; border-radius: 999px; padding: .35rem .9rem; font-size: .95rem; }
        .np-table th { font-size: .8rem; text-transform: uppercase; color: #64748b; white-space: nowrap; }
        .np-table td { font-size: 1rem; }
        .np-table td.text-end { white-space: nowrap; }
        .np-row-due { background: #fef2f2 !important; }
        .np-row-due td:first-child { box-shadow: inset 4px 0 0 #dc2626; }
        .np-row-on { outline: 2px solid #2563eb; outline-offset: -2px; }
        .np-key { background: #e2e8f0; color: #0f172a; font-weight: 700; }
        .np-row-due .np-class-name { color: #b91c1c; }
        .np-pay-month { font-size: 1.1rem; font-weight: 700; min-width: 92px; }
        #npConfirm .modal-dialog { max-width: 1100px; }
        #npConfirm .modal-title { font-size: 1.6rem; }
        .np-pc { border: 2px solid #c7d2fe; border-radius: 16px; margin-bottom: 18px; overflow: hidden; background: #fff; }
        .np-pc-head { background: linear-gradient(90deg, #4338ca, #2563eb); color: #fff; padding: 14px 20px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; }
        .np-pc-title { font-weight: 800; font-size: 1.6rem; }
        .np-pc-cat { background: #fde047; color: #713f12; border-radius: 8px; padding: 3px 12px; font-size: 1.1rem; font-weight: 800; margin-left: 10px; vertical-align: middle; }
        .np-pc-last { font-size: 1.15rem; font-weight: 600; opacity: .95; }
        .np-pc-body { padding: 14px 20px 16px; }
        .np-pc-label { font-size: 1.05rem; font-weight: 800; color: #334155; text-transform: uppercase; letter-spacing: .04em; margin: 12px 0 8px; }
        .np-chip { display: inline-flex; align-items: center; gap: 10px; border: 2px solid #86efac; border-radius: 14px; padding: 10px 18px; margin: 0 10px 10px 0; cursor: pointer; user-select: none; background: #f0fdf4; font-size: 1.35rem; font-weight: 700; color: #14532d; }
        .np-chip input { width: 1.6rem; height: 1.6rem; margin: 0; cursor: pointer; }
        .np-chip small { font-size: 1rem; font-weight: 700; color: #15803d; background: #dcfce7; border-radius: 8px; padding: 2px 8px; }
        .np-chip.is-zero { border-color: #fca5a5; background: #fef2f2; color: #7f1d1d; }
        .np-chip.is-zero small { color: #b91c1c; background: #fee2e2; }
        .np-chip.is-on { background: #1d4ed8; border-color: #1e3a8a; color: #fff; box-shadow: 0 4px 12px rgba(29, 78, 216, .35); }
        .np-chip.is-on small { background: rgba(255, 255, 255, .25); color: #fff; }
        .np-add { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-top: 4px; }
        .np-add .form-select { font-size: 1.2rem; font-weight: 700; padding: 8px 40px 8px 14px; border-width: 2px; width: auto; }
        .np-add .btn { font-size: 1.15rem; font-weight: 700; padding: 8px 18px; border-width: 2px; }
        .np-opt { display: inline-flex; align-items: center; gap: 10px; border: 2px solid #cbd5e1; border-radius: 14px; padding: 12px 20px; margin: 0 10px 10px 0; cursor: pointer; font-size: 1.3rem; font-weight: 700; background: #f8fafc; }
        .np-opt input { width: 1.6rem; height: 1.6rem; margin: 0; cursor: pointer; }
        .np-opt .np-opt-amt { color: #0f766e; font-weight: 800; }
        .np-opt.is-on { border-color: #15803d; background: #16a34a; color: #fff; box-shadow: 0 4px 12px rgba(22, 163, 74, .35); }
        .np-opt.is-on .np-opt-amt { color: #fff; }
        .np-opt .badge { font-size: .85rem; }
        .np-pc-sub { text-align: right; font-weight: 800; font-size: 1.5rem; margin-top: 10px; color: #1e293b; background: #eff6ff; border-radius: 12px; padding: 10px 16px; }
        .np-pc-note { font-size: 1.05rem; font-weight: 600; color: #b45309; margin-top: 4px; }
        .np-pc-err { color: #7f1d1d; background: #fee2e2; border: 2px solid #dc2626; border-radius: 12px; font-size: 1.2rem; font-weight: 700; margin-top: 10px; padding: 10px 14px; }
        #np-confirm-total { font-size: 2.2rem; color: #15803d; }
        #npConfirm .np-total-row { font-size: 1.4rem; }
        #npConfirm .form-label { font-size: 1.15rem; }
        #npConfirm .modal-footer .btn { font-size: 1.35rem; padding: 12px 32px; }
        .np-pay-month.is-due { color: #b91c1c; }
        .np-att { font-size: .85rem; color: #475569; margin-top: .15rem; }
        .np-att.is-zero { color: #b91c1c; font-weight: 700; }
        .np-skip { font-size: .85rem; margin-top: .4rem; color: #475569; }
        .np-skip.is-warn { color: #92400e; background: #fffbeb; border: 1px solid #fde68a; border-radius: 10px; padding: .3rem .55rem; display: inline-block; }
        .np-pay-big { font-size: 1.25rem; font-weight: 800; padding: .65rem 1.8rem; border-radius: 14px; letter-spacing: .05em; }
        .np-bar { position: fixed; left: 0; right: 0; bottom: 0; background: #0f172a; padding: .9rem 0; z-index: 1040; box-shadow: 0 -8px 24px rgba(0,0,0,.2); }
        .receipt-paper { width: 58mm; margin: 0 auto 1rem; padding: 4mm; background: #fff; color: #000; font-family: monospace; font-size: 13px; line-height: 1.5; border: 1px solid #e2e8f0; }
        .receipt-paper strong { font-size: 14px; }
        .receipt-line { border-top: 1px dashed #000; margin: 7px 0; }
        .receipt-summary { line-height: 1.6; font-size: 15px; }
        .receipt-item { line-height: 1.5; word-break: break-word; }
    </style>
@endpush

@push('scripts')
    @include('admin.new-payment.receipt-js')
    @include('admin.new-payment.offline-js')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const R = window.NpReceipt;
            // from the URL: without internet this page is the kept copy of
            // another student's page, so the code in it is not this one
            const urlCode = decodeURIComponent((window.location.pathname.split('/student/')[1] || '').replace(/\/+$/, ''));
            const code = urlCode && urlCode !== '__offline__' ? urlCode : @json($code);
            const markMethod = new URLSearchParams(window.location.search).get('m') === 'qr_web' ? 'qr_web' : 'manual_web';
            const readUrl = @json(route('admin.new-payment.read'));
            const bulkPayUrl = @json(route('admin.new-payment.bulk-pay'));
            const startUrl = @json(route('admin.new-payment.index'));
            const defaultPhoto = @json($noPhoto);
            const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

            const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            const now = new Date();
            const thisMonth = ym(now.getFullYear(), now.getMonth() + 1);

            let student = null;
            let classes = [];
            let skipTo = {};       // enrollment_id -> month chosen instead of the next one (months not attended skipped)
            let alsoNext = {};     // enrollment_id -> true: pay the next payment month too
            let ticked = {};       // enrollment_id -> true (rows ticked for "Pay selected")
            let lastReceipts = [];
            let paying = false;

            /* ---------------- months ---------------- */

            function ym(y, m) { return y + '-' + String(m).padStart(2, '0'); }
            function addMonths(value, n) {
                const [y, m] = value.split('-').map(Number);
                const d = new Date(y, m - 1 + n, 1);
                return ym(d.getFullYear(), d.getMonth() + 1);
            }
            function label(value) {
                if (!value) return '-';
                const [y, m] = String(value).slice(0, 7).split('-').map(Number);
                return MONTHS[m - 1] + ' ' + y;
            }
            function lastPaid(item) {
                const paid = item.paid_months || [];
                const fromApi = item.last_payment?.payment_month ? String(item.last_payment.payment_month).slice(0, 7) : null;
                return paid.length ? paid[paid.length - 1] : fromApi;
            }

            /**
             * The one month to pay now: the month after the last payment, or
             * this month when nothing is paid yet. A promoted class's old place
             * only takes months before its pay_before_month (null: nothing to pay).
             */
            function nextDue(item) {
                const last = lastPaid(item);
                const month = last ? addMonths(last, 1) : thisMonth;
                if (item.pay_before_month && month >= item.pay_before_month) return null;
                return month;
            }

            /** Payment month: the next one, or the month the cashier skipped to. */
            function payMonth(item) {
                return skipTo[item.enrollment_id] || nextDue(item);
            }

            function isDue(item) {
                const month = payMonth(item);
                return month !== null && month <= thisMonth;
            }

            function payable(item) {
                return !item.is_free_card && R.resolveClassFee(item) > 0 && payMonth(item) !== null;
            }

            function nextPayment(item) {
                const month = payMonth(item);
                if (!month) return null;
                const next = addMonths(month, 1);
                return item.pay_before_month && next >= item.pay_before_month ? null : next;
            }

            /** The month(s) PAY takes: the payment month (+ the next one when ticked). */
            function monthsToPay(item) {
                if (!payable(item)) return [];
                const list = [payMonth(item)];
                if (alsoNext[item.enrollment_id] && nextPayment(item)) list.push(nextPayment(item));
                return list;
            }

            /** {days, attended} of a class in a month ("2026-10"). */
            function attendance(item, month) {
                const a = (item.attendance_months || {})[month];
                return a ? { days: Number(a.days || 0), attended: Number(a.attended || 0) } : { days: 0, attended: 0 };
            }

            function attendanceText(item, month) {
                const a = attendance(item, month);
                if (!a.days && !a.attended) return '<div class="np-att text-muted">No class days</div>';
                const zero = a.attended === 0 && month <= thisMonth;
                return '<div class="np-att' + (zero ? ' is-zero' : '') + '"><i class="bi bi-person-check me-1"></i>Attended '
                    + a.attended + ' / ' + a.days + ' days</div>';
            }

            /**
             * Months from the next payment month (up to this month) the student
             * did not come to at all: they can be skipped. Returns
             * {months: [...], to: first month after them} or null.
             */
            function notAttended(item) {
                const start = nextDue(item);
                if (!start || start > thisMonth) return null;
                const months = [];
                let m = start;
                while (m <= thisMonth && attendance(item, m).attended === 0) {
                    months.push(m);
                    m = addMonths(m, 1);
                }
                if (!months.length) return null;
                if (item.pay_before_month && m >= item.pay_before_month) return null;
                return { months: months, to: m };
            }

            /* ---------------- load ---------------- */

            /** The student from the server (throws e.offline without internet). */
            async function readServer() {
                const response = await NpOffline.fetch(readUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({ code: code }),
                });
                const json = await response.json().catch(function () { return {}; });
                if (response.status === 419 || response.status === 401) {
                    throw new Error('You are logged out. Log in again, then scan the student again.');
                }
                if (!response.ok || json.status !== 'success') {
                    throw new Error(json.message || 'Student not found.');
                }
                return json.data;
            }

            function showOfflineNote(show) {
                const info = NpOffline.info();
                document.getElementById('np-offline-time').textContent = info.savedAt
                    ? new Date(info.savedAt).toLocaleString('en-GB', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' })
                    : '-';
                document.getElementById('np-offline-note').classList.toggle('d-none', !show);
            }

            /** Show the student (the ticks of classes still there are kept). */
            function show(data) {
                const keep = ticked;
                student = data.student || {};
                classes = data.classes || [];
                skipTo = {};
                alsoNext = {};
                ticked = {};
                classes.forEach(function (item) {
                    if (keep[item.enrollment_id]) ticked[item.enrollment_id] = true;
                });

                renderStudent();
                renderRows();
                document.getElementById('np-loading').classList.add('d-none');
                document.getElementById('np-load-error').classList.add('d-none');
                document.getElementById('np-page').classList.remove('d-none');
            }

            function showError(message) {
                document.getElementById('np-loading').classList.add('d-none');
                document.getElementById('np-page').classList.add('d-none');
                const box = document.getElementById('np-load-error');
                box.innerHTML = R.escapeHtml(message) + ' <a href="' + startUrl + '" class="alert-link ms-2">Back</a>';
                box.classList.remove('d-none');
            }

            /**
             * The student at once from this computer's copy, then the newest
             * data from the server (the screen updates by itself). Without
             * internet the copy stays, with a note.
             */
            async function load() {
                const local = await NpOffline.find(code);
                if (local) show(local);

                try {
                    const data = await readServer();
                    showOfflineNote(false);
                    // the payment popup is open: its classes stay as they are
                    // (the server checks the payment again when it is saved)
                    if (document.getElementById('npConfirm').classList.contains('show')) {
                        serverData = data;
                        return;
                    }
                    show(data);
                } catch (e) {
                    if (!e.offline) {
                        showError(e.message);
                        return;
                    }
                    if (!local) {
                        showError('No internet, and student ' + code + ' is not in this computer\'s offline copy. '
                            + 'Check the ID, or take this payment when the internet is back.');
                        return;
                    }
                    showOfflineNote(true);
                }
            }

            // the server's data that came while the popup was open
            let serverData = null;
            document.getElementById('npConfirm').addEventListener('hidden.bs.modal', function () {
                if (serverData) {
                    const data = serverData;
                    serverData = null;
                    show(data);
                }
            });

            function renderStudent() {
                document.getElementById('np-custom-id').textContent = student.custom_id || code;
                document.getElementById('np-full-name').textContent = student.full_name || student.initial_name || '-';
                document.getElementById('np-grade').textContent = student.grade || '-';
                document.getElementById('np-guardian').textContent = student.guardian_mobile || '-';
                const photo = document.getElementById('np-photo');
                photo.src = student.image_url || defaultPhoto;
                photo.onerror = function () { photo.onerror = null; photo.src = defaultPhoto; };
            }

            function renderRows() {
                const body = document.getElementById('np-rows');

                if (!classes.length) {
                    body.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-5">This student has no active classes.</td></tr>';
                    updateBar();
                    return;
                }

                body.innerHTML = classes.map(function (item, index) {
                    const id = item.enrollment_id;
                    const fee = R.resolveClassFee(item);
                    const canPay = payable(item);
                    const due = canPay && isDue(item);
                    const sub = [item.category_name, item.teacher_initials, item.fee_option?.label].filter(Boolean).join(' · ');

                    const month = canPay ? payMonth(item) : null;
                    const next = canPay ? nextPayment(item) : null;
                    const gap = canPay ? notAttended(item) : null;
                    const n = monthsToPay(item).length;

                    let note = '';
                    if (skipTo[id]) {
                        note = '<div class="np-skip">Skipped (not attended): ' + R.escapeHtml(skipTo[id + ':months'] || '')
                            + ' <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-unskip="' + id + '">Undo</button></div>';
                    } else if (gap) {
                        note = '<div class="np-skip is-warn"><i class="bi bi-exclamation-triangle-fill me-1"></i>Not attended: '
                            + gap.months.map(label).join(', ')
                            + ' <button type="button" class="btn btn-sm btn-warning ms-1 py-0" data-skip="' + id + '">Skip to ' + label(gap.to) + '</button></div>';
                    }

                    const monthCell = !canPay
                        ? (item.is_free_card ? '<span class="badge bg-info-subtle text-info-emphasis fs-6">Free card</span>' : '<span class="badge bg-success-subtle text-success-emphasis fs-6">Paid</span>')
                        : '<div class="d-flex align-items-center gap-3 flex-wrap">'
                            + '<div><div class="np-pay-month' + (due ? ' is-due' : '') + '">' + label(month) + '</div>' + attendanceText(item, month) + '</div>'
                            + '<button type="button" class="btn btn-danger np-pay-big" data-pay="' + id + '"><i class="bi bi-cash-coin me-1"></i>PAY' + (n > 1 ? ' ×' + n : '') + '</button>'
                            + '</div>' + note;

                    const nextCell = !next ? '-'
                        : '<div class="fw-semibold">' + label(next) + '</div>' + attendanceText(item, next)
                            + '<div class="form-check mt-1"><input type="checkbox" class="form-check-input" id="np-next-' + id + '" data-next="' + id + '"'
                            + (alsoNext[id] ? ' checked' : '') + '><label class="form-check-label small" for="np-next-' + id + '">+ Pay this month too</label></div>';

                    return '<tr class="' + (due ? 'np-row-due' : '') + (ticked[id] ? ' np-row-on' : '') + '">'
                        + '<td class="text-nowrap">' + (index < 9 ? '<kbd class="np-key">' + (index + 1) + '</kbd> ' : '')
                        + (canPay ? '<input type="checkbox" class="form-check-input fs-5 align-middle" data-tick="' + id + '"' + (ticked[id] ? ' checked' : '') + '>' : '') + '</td>'
                        + '<td><div class="fw-bold np-class-name">' + R.escapeHtml(item.class_name || '-') + '</div><small class="text-muted">' + R.escapeHtml(sub) + '</small></td>'
                        + '<td class="fw-semibold">' + R.escapeHtml(label(lastPaid(item))) + '</td>'
                        + '<td>' + monthCell + '</td>'
                        + '<td>' + (canPay ? nextCell : '-') + '</td>'
                        + '<td class="text-end fw-bold">' + (canPay ? 'Rs. ' + R.formatMoney(fee * n) + (n > 1 ? '<div class="small text-muted fw-normal">' + n + ' × ' + R.formatMoney(fee) + '</div>' : '') : '-') + '</td>'
                        + '</tr>';
                }).join('');

                updateBar();
            }

            function selectedItems() {
                return classes.filter(function (item) { return ticked[item.enrollment_id] && monthsToPay(item).length; });
            }

            function updateBar() {
                const items = selectedItems();
                const bar = document.getElementById('np-bar');
                if (items.length < 1) { bar.classList.add('d-none'); return; }

                let count = 0, total = 0;
                items.forEach(function (item) {
                    const n = monthsToPay(item).length;
                    count += n;
                    total += n * R.resolveClassFee(item);
                });
                document.getElementById('np-bar-count').textContent = items.length;
                document.getElementById('np-bar-total').textContent = R.formatMoney(total);
                bar.classList.remove('d-none');
            }

            /* ---------------- clicks ---------------- */

            document.getElementById('np-rows').addEventListener('click', function (e) {
                const skip = e.target.closest('[data-skip]');
                if (skip) {
                    const item = classes.find(function (c) { return c.enrollment_id === Number(skip.dataset.skip); });
                    const gap = notAttended(item);
                    if (gap) {
                        skipTo[item.enrollment_id] = gap.to;
                        skipTo[item.enrollment_id + ':months'] = gap.months.map(label).join(', ');
                        alsoNext[item.enrollment_id] = false;
                    }
                    renderRows();
                    return;
                }

                const unskip = e.target.closest('[data-unskip]');
                if (unskip) {
                    delete skipTo[Number(unskip.dataset.unskip)];
                    delete skipTo[unskip.dataset.unskip + ':months'];
                    alsoNext[Number(unskip.dataset.unskip)] = false;
                    renderRows();
                    return;
                }

                const pay = e.target.closest('[data-pay]');
                if (pay) {
                    const item = classes.find(function (c) { return c.enrollment_id === Number(pay.dataset.pay); });
                    openConfirm([item]);
                }
            });

            document.getElementById('np-rows').addEventListener('change', function (e) {
                if (e.target.matches('[data-tick]')) {
                    ticked[Number(e.target.dataset.tick)] = e.target.checked;
                    renderRows();
                }
                if (e.target.matches('[data-next]')) {
                    alsoNext[Number(e.target.dataset.next)] = e.target.checked;
                    renderRows();
                }
            });

            document.getElementById('np-select-due').addEventListener('click', function () {
                classes.forEach(function (item) {
                    if (payable(item) && isDue(item)) {
                        ticked[item.enrollment_id] = true;
                    }
                });
                renderRows();
            });

            document.getElementById('np-bar-pay').addEventListener('click', function () {
                openConfirm(selectedItems());
            });

            /* ---------------- pay ---------------- */

            /*
             * Payment popup (F8 / PAY): per class, its months to pay (ticked:
             * the PAY month(s); other months still to pay can be ticked; any
             * month can be added with year + month) and its fee options (one;
             * a changed option stays for the class).
             */
            let plan = [];   // [{item, months: Set('2026-10'), optionId, error}]

            function optionAmount(entry) {
                const opt = (entry.item.fee_options || []).find(function (o) { return o.id === entry.optionId; });
                return opt ? Number(opt.amount) : R.resolveClassFee(entry.item);
            }

            function currentOptionId(item) {
                const cur = (item.fee_options || []).find(function (o) { return o.is_current; });
                return cur ? cur.id : null;
            }

            /** Months still to pay: from the first unpaid one (joined month at the earliest) to this month. */
            function dueMonths(item) {
                const paid = new Set(item.paid_months || []);
                let start = item.enrolled_month || thisMonth;
                const last = lastPaid(item);
                if (last && addMonths(last, 1) > start) start = addMonths(last, 1);
                if (start < addMonths(thisMonth, -12)) start = addMonths(thisMonth, -12);
                const list = [];
                for (let m = start; m <= thisMonth; m = addMonths(m, 1)) {
                    if (item.pay_before_month && m >= item.pay_before_month) break;
                    if (!paid.has(m)) list.push(m);
                }
                return list;
            }

            function openConfirm(items) {
                plan = items.filter(function (item) { return payable(item); }).map(function (item) {
                    return { item: item, months: new Set(monthsToPay(item)), optionId: currentOptionId(item), error: '' };
                });

                if (!plan.length) {
                    alertBox('Tick the month(s) to pay first.');
                    return;
                }

                renderConfirm();
                document.getElementById('np-confirm-error').classList.add('d-none');
                document.getElementById('np-confirm-offline').classList.toggle('d-none', NpOffline.isOnline());
                document.getElementById('np-confirm-device').textContent = NpOffline.info().device || 'PC';
                bootstrap.Modal.getOrCreateInstance(document.getElementById('npConfirm')).show();
            }

            function renderConfirm() {
                const years = [];
                const y = now.getFullYear();
                for (let i = y - 2; i <= y + 2; i++) years.push(i);
                let total = 0;

                document.getElementById('np-confirm-classes').innerHTML = plan.map(function (entry, index) {
                    const item = entry.item;
                    const fee = optionAmount(entry);
                    const months = Array.from(new Set(dueMonths(item).concat(Array.from(entry.months)))).sort();
                    const sub = fee * entry.months.size;
                    total += sub;

                    // year / month boxes show the payment month: the month after
                    // the last payment (this month when nothing is paid yet)
                    const ticked = Array.from(entry.months).sort();
                    const pick = ticked.length ? ticked[0] : (payMonth(item) || thisMonth);
                    const pickY = Number(pick.slice(0, 4));
                    const pickM = Number(pick.slice(5, 7));

                    const chips = months.length ? months.map(function (m) {
                        const on = entry.months.has(m);
                        const a = attendance(item, m);
                        const zero = a.attended === 0 && m <= thisMonth;
                        return '<label class="np-chip' + (on ? ' is-on' : '') + (zero ? ' is-zero' : '') + '">'
                            + '<input type="checkbox" class="form-check-input" data-pc="' + index + '" data-month="' + m + '"' + (on ? ' checked' : '') + '>'
                            + label(m) + ' <small>' + (a.days || a.attended ? a.attended + '/' + a.days : 'no days') + '</small></label>';
                    }).join('') : '<span class="text-muted small">No months to pay - add one below.</span>';

                    const options = item.fee_options || [];
                    const optionsHtml = options.length
                        ? (item.has_custom_fee && entry.optionId === null
                            ? '<label class="np-opt is-on"><input type="radio" class="form-check-input" name="np-opt-' + index + '" data-pc="' + index + '" data-opt="" checked>Current fee <span class="np-opt-amt">Rs. ' + R.formatMoney(R.resolveClassFee(item)) + '</span></label>'
                            : '')
                          + options.map(function (o) {
                            const on = entry.optionId === o.id;
                            return '<label class="np-opt' + (on ? ' is-on' : '') + '"><input type="radio" class="form-check-input" name="np-opt-' + index + '" data-pc="' + index + '" data-opt="' + o.id + '"' + (on ? ' checked' : '') + '>'
                                + R.escapeHtml(o.label) + ' <span class="np-opt-amt">Rs. ' + R.formatMoney(o.amount) + '</span>'
                                + (o.is_current ? ' <span class="badge bg-success-subtle text-success-emphasis">current</span>' : '') + '</label>';
                          }).join('')
                        : '<span class="text-muted small">Rs. ' + R.formatMoney(fee) + ' (no fee options for this class)</span>';

                    const changed = options.length && entry.optionId !== currentOptionId(item) && entry.optionId !== null;

                    return '<div class="np-pc">'
                        + '<div class="np-pc-head"><div class="np-pc-title">' + R.escapeHtml(item.class_name || '-')
                        + (item.category_name ? '<span class="np-pc-cat">' + R.escapeHtml(item.category_name) + '</span>' : '') + '</div>'
                        + '<div class="np-pc-last">Last paid: ' + R.escapeHtml(label(lastPaid(item))) + '</div></div>'
                        + '<div class="np-pc-body">'
                        + '<div class="np-pc-label">Months</div><div>' + chips + '</div>'
                        + '<div class="np-add">'
                        + '<select class="form-select" data-pc-year="' + index + '">' + years.map(function (v) { return '<option' + (v === pickY ? ' selected' : '') + '>' + v + '</option>'; }).join('') + '</select>'
                        + '<select class="form-select" data-pc-month="' + index + '">' + MONTHS.map(function (n, i) { return '<option value="' + (i + 1) + '"' + (i + 1 === pickM ? ' selected' : '') + '>' + n + '</option>'; }).join('') + '</select>'
                        + '<button type="button" class="btn btn-outline-primary" data-pc-add="' + index + '"><i class="bi bi-plus-lg"></i> Add month</button></div>'
                        + (entry.error ? '<div class="np-pc-err">' + R.escapeHtml(entry.error) + '</div>' : '')
                        + '<div class="np-pc-label">Fee option</div><div>' + optionsHtml + '</div>'
                        + (changed ? '<div class="np-pc-note"><i class="bi bi-info-circle me-1"></i>The new fee option stays for this class from now on.</div>' : '')
                        + '<div class="np-pc-sub">' + entry.months.size + ' month' + (entry.months.size === 1 ? '' : 's') + ' × Rs. ' + R.formatMoney(fee) + ' = Rs. ' + R.formatMoney(sub) + '</div>'
                        + '</div></div>';
                }).join('');

                document.getElementById('np-confirm-total').textContent = R.formatMoney(total);
            }

            document.getElementById('np-confirm-classes').addEventListener('change', function (e) {
                const el = e.target;
                if (el.dataset.month) {
                    const entry = plan[Number(el.dataset.pc)];
                    if (el.checked) entry.months.add(el.dataset.month); else entry.months.delete(el.dataset.month);
                    entry.error = '';
                    renderConfirm();
                } else if (el.dataset.opt !== undefined) {
                    plan[Number(el.dataset.pc)].optionId = el.dataset.opt === '' ? null : Number(el.dataset.opt);
                    renderConfirm();
                }
            });

            /** Why a month cannot be paid in this class (null: it can). */
            function cannotPay(item, month) {
                if ((item.paid_months || []).includes(month)) {
                    const r = (item.paid_receipts || {})[month] || {};
                    return '\u26A0 ' + label(month) + ' is already paid for this class'
                        + (r.receipt ? ' (receipt ' + r.receipt + (r.date ? ', paid on ' + r.date : '') + ')' : '')
                        + '. It is not paid again.';
                }
                if (item.pay_before_month && month >= item.pay_before_month) {
                    return 'This is the previous class: only months before ' + label(item.pay_before_month) + ' can be paid here.';
                }
                return null;
            }

            function pickedMonth(index) {
                const year = document.querySelector('[data-pc-year="' + index + '"]').value;
                return ym(Number(year), Number(document.querySelector('[data-pc-month="' + index + '"]').value));
            }

            /*
             * Year / month boxes: the chosen month becomes the month to pay
             * (in place of the ticked ones); "Add month" adds it to them. A
             * month already paid is never swapped for another month: the
             * cashier gets a warning and nothing changes.
             */
            function useMonth(index, replace) {
                const entry = plan[index];
                const month = pickedMonth(index);
                const why = cannotPay(entry.item, month);
                if (why) {
                    entry.error = why;
                } else {
                    if (replace) entry.months = new Set();
                    entry.months.add(month);
                    entry.error = '';
                }
                renderConfirm();
            }

            document.getElementById('np-confirm-classes').addEventListener('click', function (e) {
                const add = e.target.closest('[data-pc-add]');
                if (add) useMonth(Number(add.dataset.pcAdd), false);
            });

            document.getElementById('np-confirm-classes').addEventListener('change', function (e) {
                const box = e.target.closest('[data-pc-year], [data-pc-month]');
                if (box) useMonth(Number(box.dataset.pcYear ?? box.dataset.pcMonth), true);
            });

            function alertBox(message) {
                const box = document.getElementById('np-load-error');
                box.textContent = message;
                box.classList.remove('d-none');
                setTimeout(function () { box.classList.add('d-none'); }, 4000);
            }

            async function postJson(url, data) {
                let response;
                try {
                    response = await NpOffline.fetch(url, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                        body: JSON.stringify(data),
                    }, 20000);
                } catch (e) {
                    // no internet: the caller saves it on this computer
                    throw e;
                }
                if (response.status === 419 || response.status === 401) {
                    throw new Error('You are logged out: the payment was not saved. Log in again and take the payment.');
                }
                const json = await response.json().catch(function () { return {}; });
                if (!response.ok || json.status === 'error') {
                    const errors = json.errors ? Object.values(json.errors).flat().join(' ') : '';
                    throw new Error(json.message || errors || 'The payment was not saved.');
                }
                return json;
            }

            async function confirmPay() {
                if (paying || !plan.some(function (entry) { return entry.months.size; })) return;
                paying = true;

                const button = document.getElementById('np-confirm-btn');
                const original = button.innerHTML;
                button.disabled = true;
                button.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Saving...';
                const errorBox = document.getElementById('np-confirm-error');
                errorBox.classList.add('d-none');

                const method = document.getElementById('np-method').value || 'cash';
                const note = document.getElementById('np-note').value || '';

                // one save (and one receipt) per month
                const byMonth = {};
                plan.forEach(function (entry) {
                    entry.months.forEach(function (m) { (byMonth[m] = byMonth[m] || []).push(entry); });
                });
                const receipts = [];
                const saved = [];
                let offline = !NpOffline.isOnline();
                try {
                    for (const month of Object.keys(byMonth).sort()) {
                        const group = {
                            month: month,
                            items: byMonth[month].map(function (entry) { return entry.item; }),
                            payments: byMonth[month].map(function (entry) {
                                const payment = {
                                    code: student.custom_id || code,
                                    enrollment_id: entry.item.enrollment_id,
                                    amount: optionAmount(entry),
                                    payment_month: month + '-01',
                                    mark_method: markMethod,
                                    payment_method: method,
                                    note: note,
                                    // the same id online and offline: never saved twice
                                    local_uuid: NpOffline.uuid(),
                                };
                                if (entry.optionId !== null && entry.optionId !== currentOptionId(entry.item)) {
                                    payment.fee_option_id = entry.optionId;
                                }
                                return payment;
                            }),
                        };

                        if (!offline) {
                            try {
                                const result = await postJson(bulkPayUrl, { payments: group.payments });
                                saved.push(label(month));
                                if (result.data?.receipt) receipts.push(result.data.receipt);
                                const savedRows = result.data?.payments || [];
                                await NpOffline.markPaid(group.payments.map(function (p, i) {
                                    return { enrollment_id: p.enrollment_id, month: month, receipt: (savedRows[i] || {}).receipt_number || '' };
                                }));
                                continue;
                            } catch (e) {
                                if (!e.offline) throw e;
                                offline = true;   // the internet went: this month and the rest on this computer
                            }
                        }

                        receipts.push(await NpOffline.savePayments(student, group, method));
                        saved.push(label(month) + ' (offline)');
                    }
                } catch (e) {
                    errorBox.textContent = (saved.length ? 'Saved: ' + saved.join(', ') + '. ' : '') + 'Not saved: ' + e.message;
                    errorBox.classList.remove('d-none');
                }

                paying = false;
                button.disabled = false;
                button.innerHTML = original;

                if (receipts.length && errorBox.classList.contains('d-none')) {
                    // all saved: print, then straight back to the Student ID box
                    button.disabled = true;
                    button.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Printing...';
                    R.print(receipts, function () {
                        window.location.href = startUrl;
                    });
                } else if (receipts.length) {
                    // part saved: print those, keep the popup with the error
                    R.print(receipts);
                    await load();
                }
            }

            document.getElementById('np-confirm-btn').addEventListener('click', confirmPay);

            function showReceipts(receipts) {
                lastReceipts = receipts;
                document.getElementById('np-receipts').innerHTML = receipts.map(R.build).join('');
                bootstrap.Modal.getOrCreateInstance(document.getElementById('npReceipt')).show();
                setTimeout(function () {
                    R.print(receipts);
                }, 350);
            }

            document.getElementById('np-print-again').addEventListener('click', function () {
                R.print(lastReceipts);
            });

            /* ---------------- keys ---------------- */

            document.addEventListener('keydown', function (e) {
                const confirmOpen = document.getElementById('npConfirm').classList.contains('show');
                const receiptOpen = document.getElementById('npReceipt').classList.contains('show');

                if (e.key === 'Enter' && confirmOpen && !e.target.matches('textarea')) {
                    e.preventDefault();
                    confirmPay();
                } else if (e.key === 'Enter' && receiptOpen) {
                    e.preventDefault();
                    window.location.href = startUrl;
                } else if (e.key === 'Escape' && !confirmOpen && !receiptOpen) {
                    window.location.href = startUrl;
                } else if (!confirmOpen && !receiptOpen && !e.target.matches('input, select, textarea')) {
                    // 1-9: select / unselect that class (the number on its row)
                    if (/^[1-9]$/.test(e.key)) {
                        const item = classes[Number(e.key) - 1];
                        if (item && payable(item)) {
                            e.preventDefault();
                            ticked[item.enrollment_id] = !ticked[item.enrollment_id];
                            renderRows();
                        }
                    } else if (e.key === 'F8' || (e.key === 'Enter' && !e.target.matches('button, a'))) {
                        // Enter (or F8): pay the selected classes; with none
                        // selected, the only class that can be paid
                        e.preventDefault();
                        let items = selectedItems();
                        if (!items.length) {
                            const open = classes.filter(function (item) { return payable(item); });
                            if (open.length === 1) items = open;
                        }
                        if (items.length) {
                            openConfirm(items);
                        } else {
                            alertBox('Select the class first: press its number (1, 2, 3 ...).');
                        }
                    }
                }
            });

            load();
        });
    </script>
@endpush
