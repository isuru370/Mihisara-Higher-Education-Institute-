@extends('layouts.app')

@section('title', 'Payment Sync Problems')
@section('page-title', 'Payment Sync Problems')

@section('content')
    @php
        $methods = ['cash' => 'Cash', 'card' => 'Card', 'bank_transfer' => 'Bank transfer', 'online' => 'Online', 'cheque' => 'Cheque', 'other' => 'Other'];
        $resolutions = ['moved' => 'Paid another month', 'refunded' => 'Money given back', 'other' => 'Done'];
    @endphp

    <div class="sp-page">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div>
                <h4 class="fw-bold mb-0">Payment Sync Problems</h4>
                <small class="text-muted">
                    Payments and attendance taken without internet that could not be saved when the internet came back.
                    A payment: pay another month with the money, or mark it given back. Attendance: mark it done.
                </small>
            </div>
            <div class="btn-group">
                <a href="{{ route('admin.payment-sync-problems.index') }}" class="btn {{ $status === 'open' ? 'btn-danger' : 'btn-outline-secondary' }}">
                    To fix <span class="badge bg-light text-dark ms-1">{{ $openCount }}</span>
                </a>
                <a href="{{ route('admin.payment-sync-problems.index', ['status' => 'resolved']) }}" class="btn {{ $status === 'resolved' ? 'btn-success' : 'btn-outline-secondary' }}">Fixed</a>
            </div>
        </div>

        <div id="sp-alert" class="alert d-none" data-persist-alert="true"></div>

        <div class="card border-0 shadow-sm">
            <div class="table-responsive">
                <table class="table align-middle mb-0 sp-table">
                    <thead>
                        <tr>
                            <th>Taken</th>
                            <th>Offline receipt</th>
                            <th>Student</th>
                            <th>Class / month</th>
                            <th class="text-end">Amount</th>
                            <th>Why it was not saved</th>
                            <th>{{ $status === 'open' ? '' : 'What was done' }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $row)
                            <tr>
                                <td class="text-nowrap">
                                    <div class="fw-semibold">{{ \Illuminate\Support\Carbon::parse($row->paid_at)->format('d M Y, H:i') }}</div>
                                    <small class="text-muted">{{ $row->cashier ?: '-' }}{{ $row->device ? ' · ' . $row->device : '' }}</small>
                                </td>
                                <td class="fw-bold text-nowrap">
                                    @if (($row->type ?? 'payment') === 'attendance')
                                        <span class="badge bg-info text-dark">Attendance</span>
                                    @elseif (($row->type ?? 'payment') === 'register')
                                        <span class="badge bg-primary">Registration</span>
                                    @elseif (($row->type ?? 'payment') === 'enroll')
                                        <span class="badge bg-secondary">Add to class</span>
                                    @else
                                        {{ $row->offline_receipt_no ?: '-' }}
                                    @endif
                                </td>
                                <td>
                                    <div class="fw-semibold">{{ $row->student_custom_id }}</div>
                                    <small class="text-muted">{{ $row->student_name ?: '-' }}</small>
                                </td>
                                <td>
                                    <div class="fw-semibold">{{ $row->class_name ?: '-' }}</div>
                                    <small class="text-muted">{{ $row->payment_month ? \Illuminate\Support\Carbon::parse($row->payment_month)->format(($row->type ?? 'payment') === 'attendance' ? 'd M Y' : 'M Y') : '-' }}</small>
                                </td>
                                <td class="text-end fw-bold text-nowrap">
                                    {{ ($row->type ?? 'payment') !== 'payment' ? '-' : 'Rs. ' . number_format($row->amount, 2) }}
                                    <div class="small text-muted fw-normal">{{ $methods[$row->payment_method] ?? $row->payment_method }}</div>
                                </td>
                                <td class="sp-reason">
                                    {{ $row->reason }}
                                    @if ($row->existing_receipt_number)
                                        <div class="small text-muted">First paid: receipt {{ $row->existing_receipt_number }}</div>
                                    @endif
                                </td>
                                <td>
                                    @if ($status === 'open')
                                        @if ($isAdmin)
                                            <div class="d-grid gap-1">
                                            @php
                                                $next = $row->payment_month ? \Illuminate\Support\Carbon::parse($row->payment_month)->addMonth()->format('Y-m') : now()->format('Y-m');
                                            @endphp
                                            @if (($row->type ?? 'payment') === 'payment')
                                            <button type="button" class="btn btn-sm btn-primary" data-pay="{{ $row->id }}" data-month="{{ $next }}"
                                                data-label="{{ $row->offline_receipt_no }} · {{ $row->student_custom_id }} · {{ $row->class_name }} · Rs. {{ number_format($row->amount, 2) }}">
                                                <i class="bi bi-calendar-plus me-1"></i>Pay another month
                                            </button>
                                            @endif
                                            <button type="button" class="btn btn-sm btn-outline-secondary" data-close="{{ $row->id }}"
                                                data-label="{{ $row->offline_receipt_no }} · {{ $row->student_custom_id }} · Rs. {{ number_format($row->amount, 2) }}">
                                                <i class="bi bi-check2 me-1"></i>Given back / done
                                            </button>
                                            </div>
                                        @else
                                            <small class="text-muted">An admin fixes this</small>
                                        @endif
                                    @else
                                        <div class="fw-semibold">{{ $resolutions[$row->resolution] ?? $row->resolution }}
                                            @if ($row->resolved_receipt)
                                                · {{ $row->resolved_receipt }}
                                            @endif
                                        </div>
                                        <small class="text-muted">{{ $row->resolution_note }}</small>
                                        <div class="small text-muted">{{ $row->resolved_by_name ?: '-' }}, {{ $row->resolved_at ? \Illuminate\Support\Carbon::parse($row->resolved_at)->format('d M Y H:i') : '' }}</div>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="text-center text-muted py-5">
                                    @if ($status === 'open')
                                        <i class="bi bi-check-circle text-success fs-3 d-block mb-2"></i>No sync problems. Every offline payment was saved.
                                    @else
                                        Nothing fixed yet.
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="mt-3">{{ $rows->links() }}</div>
    </div>

    {{-- Pay another month --}}
    <div class="modal fade" id="spPay" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="bi bi-calendar-plus me-2"></i>Pay another month</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="fw-semibold mb-2" id="sp-pay-label"></p>
                    <label class="form-label fw-semibold">Month to pay with this money (same class)</label>
                    <input type="month" class="form-control form-control-lg" id="sp-pay-month">
                    <div class="small text-muted mt-2">The payment keeps the time it was taken, the cashier and the offline receipt number, and gets a normal receipt number.</div>
                    <div class="alert alert-danger mt-3 d-none" id="sp-pay-error" data-persist-alert="true"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary fw-bold" id="sp-pay-save">Save the payment</button>
                </div>
            </div>
        </div>
    </div>

    {{-- Given back / done --}}
    <div class="modal fade" id="spClose" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="bi bi-check2-circle me-2"></i>Mark as done</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="fw-semibold mb-2" id="sp-close-label"></p>
                    <label class="form-label fw-semibold">What was done</label>
                    <select class="form-select mb-2" id="sp-close-resolution">
                        <option value="refunded">The money was given back</option>
                        <option value="other">Something else (write it)</option>
                    </select>
                    <textarea class="form-control" id="sp-close-note" rows="3" maxlength="500" placeholder="For example: Rs. 2,500 given back to the parent on 26 Dec."></textarea>
                    <div class="alert alert-danger mt-3 d-none" id="sp-close-error" data-persist-alert="true"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-success fw-bold" id="sp-close-save">Mark as done</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('styles')
    <style>
        .sp-table th { font-size: .8rem; text-transform: uppercase; color: #64748b; white-space: nowrap; }
        .sp-reason { max-width: 340px; color: #7f1d1d; }
    </style>
@endpush

@push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const payUrl = @json(route('admin.payment-sync-problems.pay-month', ['id' => '__ID__']));
            const closeUrl = @json(route('admin.payment-sync-problems.close', ['id' => '__ID__']));
            let current = null;

            async function post(url, data) {
                let response;
                try {
                    response = await fetch(url, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                        body: JSON.stringify(data),
                    });
                } catch (e) {
                    throw new Error('No internet: nothing was changed. Try again when the internet is back.');
                }
                const json = await response.json().catch(function () { return {}; });
                if (response.status === 419 || response.status === 401) throw new Error('You are logged out. Log in again.');
                if (!response.ok || json.status !== 'success') {
                    const errors = json.errors ? Object.values(json.errors).flat().join(' ') : '';
                    throw new Error(errors || json.message || 'It was not saved.');
                }
                return json;
            }

            function done(message) {
                sessionStorage.setItem('sp-message', message);
                window.location.reload();
            }

            const flash = sessionStorage.getItem('sp-message');
            if (flash) {
                sessionStorage.removeItem('sp-message');
                const box = document.getElementById('sp-alert');
                box.className = 'alert alert-success fw-semibold';
                box.textContent = flash;
            }

            document.addEventListener('click', function (e) {
                const pay = e.target.closest('[data-pay]');
                if (pay) {
                    current = pay.dataset.pay;
                    document.getElementById('sp-pay-label').textContent = pay.dataset.label;
                    document.getElementById('sp-pay-month').value = pay.dataset.month;
                    document.getElementById('sp-pay-error').classList.add('d-none');
                    bootstrap.Modal.getOrCreateInstance(document.getElementById('spPay')).show();
                }
                const close = e.target.closest('[data-close]');
                if (close) {
                    current = close.dataset.close;
                    document.getElementById('sp-close-label').textContent = close.dataset.label;
                    document.getElementById('sp-close-note').value = '';
                    document.getElementById('sp-close-error').classList.add('d-none');
                    bootstrap.Modal.getOrCreateInstance(document.getElementById('spClose')).show();
                }
            });

            document.getElementById('sp-pay-save').addEventListener('click', async function () {
                const error = document.getElementById('sp-pay-error');
                error.classList.add('d-none');
                this.disabled = true;
                try {
                    const json = await post(payUrl.replace('__ID__', current), { month: document.getElementById('sp-pay-month').value });
                    done(json.message);
                } catch (err) {
                    error.textContent = err.message;
                    error.classList.remove('d-none');
                }
                this.disabled = false;
            });

            document.getElementById('sp-close-save').addEventListener('click', async function () {
                const error = document.getElementById('sp-close-error');
                error.classList.add('d-none');
                this.disabled = true;
                try {
                    const json = await post(closeUrl.replace('__ID__', current), {
                        resolution: document.getElementById('sp-close-resolution').value,
                        note: document.getElementById('sp-close-note').value,
                    });
                    done(json.message);
                } catch (err) {
                    error.textContent = err.message;
                    error.classList.remove('d-none');
                }
                this.disabled = false;
            });
        });
    </script>
@endpush
