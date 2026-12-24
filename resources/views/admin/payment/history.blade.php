@extends('layouts.app')

@section('title', 'Payment History')
@section('page-title', 'Payment History')

@section('content')
    @php
        $methods = ['cash' => 'Cash', 'card' => 'Card', 'bank_transfer' => 'Bank transfer', 'online' => 'Online', 'cheque' => 'Cheque', 'other' => 'Other'];
    @endphp

    <div class="ph-page">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 ph-noprint">
            <div>
                <h4 class="fw-bold mb-0">Payment History</h4>
                <small class="text-muted">Every payment: view, reprint the receipt{{ $isAdmin ? ', delete' : '' }}.</small>
            </div>
            <div class="d-flex gap-2">
                <a href="{{ route('admin.new-payment.index') }}" class="btn btn-outline-primary"><i class="bi bi-cash-coin me-1"></i>New Payment</a>
                <button type="button" class="btn btn-primary" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print list</button>
            </div>
        </div>

        {{-- Filters --}}
        <form method="GET" class="card border-0 shadow-sm mb-3 ph-noprint">
            <div class="card-body row g-2 align-items-end">
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-semibold mb-1">From</label>
                    <input type="date" name="from" value="{{ $filters['from'] }}" class="form-control">
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-semibold mb-1">To</label>
                    <input type="date" name="to" value="{{ $filters['to'] }}" class="form-control">
                </div>
                <div class="col-12 col-md-3">
                    <label class="form-label small fw-semibold mb-1">Student / receipt no</label>
                    <input type="text" name="search" value="{{ $filters['search'] }}" class="form-control" placeholder="ST001, name or receipt no">
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-semibold mb-1">Class</label>
                    <select name="class_id" class="form-select">
                        <option value="">All classes</option>
                        @foreach ($classes as $class)
                            <option value="{{ $class->id }}" {{ $filters['class_id'] === $class->id ? 'selected' : '' }}>{{ $class->class_name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-semibold mb-1">Cashier</label>
                    <select name="cashier_id" class="form-select">
                        <option value="">All</option>
                        @foreach ($cashiers as $cashier)
                            <option value="{{ $cashier->id }}" {{ $filters['cashier_id'] === $cashier->id ? 'selected' : '' }}>{{ $cashier->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-6 col-md-1">
                    <label class="form-label small fw-semibold mb-1">Method</label>
                    <select name="method" class="form-select">
                        <option value="">All</option>
                        @foreach ($methods as $value => $text)
                            <option value="{{ $value }}" {{ $filters['method'] === $value ? 'selected' : '' }}>{{ $text }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-semibold mb-1">Show</label>
                    <select name="status" class="form-select">
                        <option value="completed" {{ !$deleted ? 'selected' : '' }}>Payments</option>
                        <option value="deleted" {{ $deleted ? 'selected' : '' }}>Deleted payments</option>
                    </select>
                </div>
                <div class="col-6 col-md-1">
                    <label class="form-label small fw-semibold mb-1">Rows</label>
                    <select name="per_page" class="form-select">
                        @foreach ([25, 50, 100, 200] as $n)
                            <option value="{{ $n }}" {{ $filters['per_page'] === $n ? 'selected' : '' }}>{{ $n }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-md-auto d-flex gap-2">
                    <button class="btn btn-primary"><i class="bi bi-funnel me-1"></i>Filter</button>
                    <a href="{{ route('admin.payment-history.index') }}" class="btn btn-light border">Reset</a>
                </div>
            </div>
        </form>

        {{-- Print heading --}}
        <div class="ph-print-only mb-2">
            <h5 class="fw-bold mb-0">{{ $deleted ? 'Deleted payments' : 'Payment History' }}</h5>
            <small>{{ $filters['from'] }} to {{ $filters['to'] }}{{ $filters['search'] ? ' · ' . $filters['search'] : '' }} · printed {{ now()->format('Y-m-d h:i A') }}</small>
        </div>

        <div class="d-flex flex-wrap gap-3 mb-2">
            <div class="ph-stat"><span>{{ $deleted ? 'Deleted' : 'Payments' }}</span><b>{{ number_format($count) }}</b></div>
            <div class="ph-stat"><span>Total</span><b>Rs. {{ number_format($total, 2) }}</b></div>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 ph-table">
                    <thead class="table-light">
                        <tr>
                            <th>Receipt</th>
                            <th>{{ $deleted ? 'Paid / deleted' : 'Paid at' }}</th>
                            <th>Student</th>
                            <th>Class</th>
                            <th>Month</th>
                            <th class="text-end">Amount</th>
                            <th>Method</th>
                            <th>Cashier</th>
                            @if ($deleted)
                                <th>Deleted by / reason</th>
                            @else
                                <th class="text-end ph-noprint">Actions</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $row)
                            @if ($deleted)
                                <tr class="ph-deleted">
                                    <td class="fw-semibold">{{ $row->receipt_number ?: '-' }} <span class="badge bg-danger-subtle text-danger-emphasis">Deleted</span></td>
                                    <td class="small">{{ $row->paid_at ? \Carbon\Carbon::parse($row->paid_at)->format('Y-m-d h:i A') : '-' }}<div class="text-danger">{{ \Carbon\Carbon::parse($row->deleted_at)->format('Y-m-d h:i A') }}</div></td>
                                    <td><div class="fw-semibold">{{ $row->student_custom_id }}</div><small class="text-muted">{{ $row->student_name }}</small></td>
                                    <td>{{ $row->class_name ?: '-' }}<div class="small text-muted">{{ $row->category_name }}</div></td>
                                    <td>{{ $row->payment_month ? \Carbon\Carbon::parse($row->payment_month)->format('M Y') : '-' }}</td>
                                    <td class="text-end fw-bold">{{ number_format($row->amount, 2) }}</td>
                                    <td>{{ $methods[$row->payment_method] ?? $row->payment_method }}</td>
                                    <td>{{ $row->paid_by_name ?: '-' }}</td>
                                    <td class="small"><b>{{ $row->deleted_by_name ?: '-' }}</b><div class="text-muted">{{ $row->reason }}</div></td>
                                </tr>
                            @else
                                @php
                                    $enrollment = $row->enrollment;
                                    $category = optional(optional(optional($enrollment)->classCategoryFee)->category)->category_name;
                                @endphp
                                <tr>
                                    <td class="fw-semibold">{{ $row->receipt_number ?: '#' . $row->id }}
                                        @if ($row->offline_receipt_no)
                                            <div class="small text-muted fw-normal" title="Taken without internet: the receipt the student has"><i class="bi bi-wifi-off me-1"></i>{{ $row->offline_receipt_no }}</div>
                                        @endif
                                        @if ($row->status !== 'completed')
                                            <span class="badge bg-secondary">{{ ucfirst($row->status) }}</span>
                                        @endif
                                    </td>
                                    <td class="small">{{ optional($row->paid_at)->format('Y-m-d h:i A') }}</td>
                                    <td><div class="fw-semibold">{{ optional($row->student)->custom_id }}</div><small class="text-muted">{{ optional($row->student)->full_name ?: optional($row->student)->initial_name }}</small></td>
                                    <td>{{ optional(optional($enrollment)->studentClass)->class_name ?: '-' }}<div class="small text-muted">{{ $category }}</div></td>
                                    <td>{{ optional($row->payment_month)->format('M Y') }}</td>
                                    <td class="text-end fw-bold">{{ number_format($row->amount, 2) }}</td>
                                    <td>{{ $methods[$row->payment_method] ?? $row->payment_method }}</td>
                                    <td>{{ optional($row->collectedBy)->name ?: '-' }}</td>
                                    <td class="text-end text-nowrap ph-noprint">
                                        <button type="button" class="btn btn-sm btn-outline-secondary" data-view="{{ $row->id }}" title="View"><i class="bi bi-eye"></i></button>
                                        <button type="button" class="btn btn-sm btn-outline-primary" data-reprint="{{ $row->id }}" title="Reprint receipt"><i class="bi bi-printer"></i></button>
                                        @if ($isAdmin)
                                            <button type="button" class="btn btn-sm btn-outline-danger" data-delete="{{ $row->id }}" data-label="{{ $row->receipt_number ?: '#' . $row->id }} · {{ optional($row->student)->custom_id }} · {{ optional($row->payment_month)->format('M Y') }} · Rs. {{ number_format($row->amount, 2) }}" title="Delete"><i class="bi bi-trash"></i></button>
                                        @endif
                                    </td>
                                </tr>
                            @endif
                        @empty
                            <tr><td colspan="9" class="text-center text-muted py-5">No payments for these filters.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="mt-3 ph-noprint">{{ $rows->links() }}</div>
    </div>

    {{-- View --}}
    <div class="modal fade" id="phView" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="bi bi-receipt me-2"></i>Payment <span id="ph-view-title"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body" id="ph-view-body"><div class="text-center py-4"><span class="spinner-border"></span></div></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-primary" id="ph-view-reprint"><i class="bi bi-printer me-1"></i>Reprint receipt</button>
                    @if ($isAdmin)
                        <button type="button" class="btn btn-outline-danger" id="ph-view-delete"><i class="bi bi-trash me-1"></i>Delete</button>
                    @endif
                    <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    @if ($isAdmin)
        {{-- Delete --}}
        <div class="modal fade" id="phDelete" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title fw-bold text-danger"><i class="bi bi-trash me-2"></i>Delete payment</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="fw-semibold mb-2" id="ph-delete-label"></div>
                        <label class="form-label fw-semibold">Reason <span class="text-danger">*</span></label>
                        <textarea id="ph-delete-reason" class="form-control" rows="3" maxlength="500" placeholder="Why is this payment deleted?"></textarea>
                        <div class="small text-muted mt-2">The month can be paid again after this. A copy is kept under "Deleted payments". Only payments of the last {{ $deleteDays }} days can be deleted.</div>
                        <div id="ph-delete-error" class="alert alert-danger mt-3 d-none" data-persist-alert="true"></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-danger" id="ph-delete-confirm"><i class="bi bi-trash me-1"></i>Delete</button>
                    </div>
                </div>
            </div>
        </div>
    @endif
@endsection

@push('styles')
    <style>
        .ph-stat { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 8px 16px; }
        .ph-stat span { display: block; font-size: .78rem; color: #64748b; }
        .ph-stat b { font-size: 1.15rem; }
        .ph-table td, .ph-table th { white-space: nowrap; }
        .ph-deleted td { background: #fef2f2; }
        .ph-print-only { display: none; }
        .ph-detail th { width: 38%; color: #64748b; font-weight: 600; }
        @media print {
            .ph-noprint, .sidebar, nav, header, .navbar, footer { display: none !important; }
            .ph-print-only { display: block; }
            .ph-table { font-size: 11px; }
            .card { box-shadow: none !important; border: 0 !important; }
        }
    </style>
@endpush

@push('scripts')
    @include('admin.new-payment.receipt-js')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const R = window.NpReceipt;
            const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const showUrl = @json(route('admin.payment-history.show', ['payment' => '__ID__']));
            const receiptUrl = @json(route('admin.payment-history.receipt', ['payment' => '__ID__']));
            const deleteUrl = @json(route('admin.payment-history.destroy', ['payment' => '__ID__']));
            const METHODS = @json($methods);
            let current = null;   // payment id in the View popup
            let deleting = null;  // payment id to delete

            async function getJson(url, options) {
                const response = await fetch(url, Object.assign({ headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json' } }, options || {}));
                const json = await response.json().catch(function () { return {}; });
                if (!response.ok || json.status === 'error') {
                    const errors = json.errors ? Object.values(json.errors).flat().join(' ') : '';
                    throw new Error(json.message || errors || 'Something went wrong.');
                }
                return json;
            }

            async function view(id) {
                current = id;
                const body = document.getElementById('ph-view-body');
                body.innerHTML = '<div class="text-center py-4"><span class="spinner-border"></span></div>';
                document.getElementById('ph-view-title').textContent = '';
                bootstrap.Modal.getOrCreateInstance(document.getElementById('phView')).show();
                try {
                    const p = (await getJson(showUrl.replace('__ID__', id))).data;
                    document.getElementById('ph-view-title').textContent = p.receipt_number || ('#' + p.id);
                    const rows = [
                        ['Student', p.student], ['Class', p.class], ['Category', p.category], ['Fee option (now)', p.fee_option],
                        ['Teacher', p.teacher], ['Fee month', p.payment_month], ['Paid at', p.paid_at],
                        ['Amount', 'Rs. ' + R.formatMoney(p.amount)], ['Discount', p.discount_amount > 0 ? 'Rs. ' + R.formatMoney(p.discount_amount) : '-'],
                        ['Method', METHODS[p.payment_method] || p.payment_method], ['Reference', p.reference_number],
                        ['Taken by', p.cashier], ['Taken from', (p.mark_method || '').replace('_', ' ')], ['Status', p.status], ['Note', p.note],
                    ];
                    if (p.offline_receipt_no) rows.unshift(['Offline receipt', p.offline_receipt_no + ' (taken without internet)']);
                    body.innerHTML = '<table class="table table-sm ph-detail mb-0">' + rows.map(function (r) {
                        return '<tr><th>' + r[0] + '</th><td>' + R.escapeHtml(r[1] || '-') + '</td></tr>';
                    }).join('') + '</table>';
                    const del = document.getElementById('ph-view-delete');
                    if (del) del.classList.toggle('d-none', !p.can_delete);
                } catch (e) {
                    body.innerHTML = '<div class="alert alert-danger mb-0">' + R.escapeHtml(e.message) + '</div>';
                }
            }

            async function reprint(id, button) {
                const original = button ? button.innerHTML : null;
                if (button) { button.disabled = true; button.innerHTML = '<span class="spinner-border spinner-border-sm"></span>'; }
                try {
                    const receipt = (await getJson(receiptUrl.replace('__ID__', id))).data.receipt;
                    R.print([receipt]);
                } catch (e) {
                    alert(e.message);
                }
                if (button) { button.disabled = false; button.innerHTML = original; }
            }

            function askDelete(id, label) {
                deleting = id;
                document.getElementById('ph-delete-label').textContent = label || ('Payment #' + id);
                document.getElementById('ph-delete-reason').value = '';
                document.getElementById('ph-delete-error').classList.add('d-none');
                bootstrap.Modal.getInstance(document.getElementById('phView'))?.hide();
                bootstrap.Modal.getOrCreateInstance(document.getElementById('phDelete')).show();
                setTimeout(function () { document.getElementById('ph-delete-reason').focus(); }, 300);
            }

            document.addEventListener('click', function (e) {
                const v = e.target.closest('[data-view]');
                if (v) return view(v.dataset.view);
                const r = e.target.closest('[data-reprint]');
                if (r) return reprint(r.dataset.reprint, r);
                const d = e.target.closest('[data-delete]');
                if (d) return askDelete(d.dataset.delete, d.dataset.label);
            });

            document.getElementById('ph-view-reprint').addEventListener('click', function () {
                if (current) reprint(current, this);
            });

            const viewDelete = document.getElementById('ph-view-delete');
            if (viewDelete) {
                viewDelete.addEventListener('click', function () {
                    const row = document.querySelector('[data-delete="' + current + '"]');
                    askDelete(current, row ? row.dataset.label : null);
                });
            }

            const confirmDelete = document.getElementById('ph-delete-confirm');
            if (confirmDelete) {
                confirmDelete.addEventListener('click', async function () {
                    const reason = document.getElementById('ph-delete-reason').value.trim();
                    const box = document.getElementById('ph-delete-error');
                    if (reason.length < 3) {
                        box.textContent = 'Write the reason first.';
                        box.classList.remove('d-none');
                        return;
                    }
                    this.disabled = true;
                    try {
                        await getJson(deleteUrl.replace('__ID__', deleting), { method: 'DELETE', body: JSON.stringify({ reason: reason }) });
                        window.location.reload();
                    } catch (e) {
                        box.textContent = e.message;
                        box.classList.remove('d-none');
                        this.disabled = false;
                    }
                });
            }
        });
    </script>
@endpush
