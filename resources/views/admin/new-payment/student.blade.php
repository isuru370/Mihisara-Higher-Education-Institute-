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
                            Keys: <kbd>1</kbd>–<kbd>9</kbd> select / unselect a class, <kbd>F8</kbd> pay the selected.</small>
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
            <button type="button" class="btn btn-danger btn-lg px-5 fw-bold" id="np-bar-pay"><i class="bi bi-cash-coin me-2"></i>PAY SELECTED <kbd class="ms-1">F8</kbd></button>
        </div>
    </div>

    {{-- Confirm --}}
    <div class="modal fade" id="npConfirm" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="bi bi-cash-coin text-success me-2"></i>Confirm payment</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <table class="table align-middle mb-3">
                        <thead><tr><th>Class</th><th>Month</th><th class="text-end">Fee</th></tr></thead>
                        <tbody id="np-confirm-rows"></tbody>
                        <tfoot><tr><th colspan="2" class="text-end">Total</th><th class="text-end fs-5">Rs. <span id="np-confirm-total">0.00</span></th></tr></tfoot>
                    </table>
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
                    <div class="small text-muted mt-2">One receipt is printed for each month.</div>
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
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const R = window.NpReceipt;
            const code = @json($code);
            const markMethod = @json($markMethod);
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
            let toPay = [];        // [{item, month}]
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

            async function load() {
                try {
                    const response = await fetch(readUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                        body: JSON.stringify({ code: code }),
                    });
                    const json = await response.json().catch(function () { return {}; });
                    if (!response.ok || json.status !== 'success') {
                        throw new Error(json.message || 'Student not found.');
                    }

                    student = json.data.student || {};
                    classes = json.data.classes || [];
                    skipTo = {};
                    alsoNext = {};
                    ticked = {};

                    renderStudent();
                    renderRows();
                    document.getElementById('np-loading').classList.add('d-none');
                    document.getElementById('np-page').classList.remove('d-none');
                } catch (e) {
                    document.getElementById('np-loading').classList.add('d-none');
                    const box = document.getElementById('np-load-error');
                    box.innerHTML = R.escapeHtml(e.message) + ' <a href="' + startUrl + '" class="alert-link ms-2">Back</a>';
                    box.classList.remove('d-none');
                }
            }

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

            function openConfirm(items) {
                toPay = [];
                items.forEach(function (item) {
                    monthsToPay(item).forEach(function (m) { toPay.push({ item: item, month: m }); });
                });

                if (!toPay.length) {
                    alertBox('Tick the month(s) to pay first.');
                    return;
                }

                toPay.sort(function (a, b) { return a.month.localeCompare(b.month); });
                let total = 0;
                document.getElementById('np-confirm-rows').innerHTML = toPay.map(function (p) {
                    const fee = R.resolveClassFee(p.item);
                    total += fee;
                    return '<tr><td class="fw-semibold">' + R.escapeHtml(p.item.class_name || '-') + '</td><td>' + label(p.month) + '</td><td class="text-end">Rs. ' + R.formatMoney(fee) + '</td></tr>';
                }).join('');
                document.getElementById('np-confirm-total').textContent = R.formatMoney(total);
                document.getElementById('np-confirm-error').classList.add('d-none');
                bootstrap.Modal.getOrCreateInstance(document.getElementById('npConfirm')).show();
            }

            function alertBox(message) {
                const box = document.getElementById('np-load-error');
                box.textContent = message;
                box.classList.remove('d-none');
                setTimeout(function () { box.classList.add('d-none'); }, 4000);
            }

            async function postJson(url, data) {
                const response = await fetch(url, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify(data),
                });
                const json = await response.json().catch(function () { return {}; });
                if (!response.ok || json.status === 'error') {
                    const errors = json.errors ? Object.values(json.errors).flat().join(' ') : '';
                    throw new Error(json.message || errors || 'The payment was not saved.');
                }
                return json;
            }

            async function confirmPay() {
                if (paying || !toPay.length) return;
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
                toPay.forEach(function (p) { (byMonth[p.month] = byMonth[p.month] || []).push(p.item); });

                const receipts = [];
                const saved = [];
                try {
                    for (const month of Object.keys(byMonth).sort()) {
                        const result = await postJson(bulkPayUrl, {
                            payments: byMonth[month].map(function (item) {
                                return {
                                    code: student.custom_id || code,
                                    enrollment_id: item.enrollment_id,
                                    amount: R.resolveClassFee(item),
                                    payment_month: month + '-01',
                                    mark_method: markMethod,
                                    payment_method: method,
                                    note: note,
                                };
                            }),
                        });
                        saved.push(label(month));
                        if (result.data?.receipt) receipts.push(result.data.receipt);
                    }
                } catch (e) {
                    errorBox.textContent = (saved.length ? 'Saved: ' + saved.join(', ') + '. ' : '') + 'Not saved: ' + e.message;
                    errorBox.classList.remove('d-none');
                }

                paying = false;
                button.disabled = false;
                button.innerHTML = original;

                if (receipts.length) {
                    if (errorBox.classList.contains('d-none')) {
                        bootstrap.Modal.getInstance(document.getElementById('npConfirm'))?.hide();
                    }
                    showReceipts(receipts);
                    await load();
                }
            }

            document.getElementById('np-confirm-btn').addEventListener('click', confirmPay);

            function showReceipts(receipts) {
                lastReceipts = receipts;
                document.getElementById('np-receipts').innerHTML = receipts.map(R.build).join('');
                bootstrap.Modal.getOrCreateInstance(document.getElementById('npReceipt')).show();
                setTimeout(function () {
                    if (!R.print(receipts)) alertBox('Allow pop-ups to print the receipt automatically.');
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
                    } else if (e.key === 'F8') {
                        // pay the selected classes
                        e.preventDefault();
                        if (selectedItems().length) openConfirm(selectedItems());
                    }
                }
            });

            load();
        });
    </script>
@endpush
