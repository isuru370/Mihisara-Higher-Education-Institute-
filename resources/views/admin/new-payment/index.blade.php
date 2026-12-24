@extends('layouts.app')

@section('title', 'New Payment')
@section('page-title', 'New Payment')

{{-- Step 1: scan or type the student ID; step 2 (student.blade.php) shows the classes and months to pay. --}}
@section('content')
    <div class="container-fluid py-4">
        <div class="np-step-card mx-auto">
            <div class="text-center mb-4">
                <div class="np-step-icon"><i class="bi bi-qr-code-scan"></i></div>
                <h3 class="fw-bold mb-1">New Payment</h3>
                <div class="text-muted">Scan the student's card or type the Student ID and press Enter</div>
            </div>

            <form id="np-search-form" autocomplete="off">
                <div class="input-group input-group-lg">
                    <input type="text" id="np-code" class="form-control np-code-input" placeholder="Student ID (e.g. SA10001)"
                        autocomplete="off" autofocus>
                    <button type="submit" class="btn btn-primary px-4 fw-semibold" id="np-search-btn">
                        <i class="bi bi-arrow-right-circle me-1"></i>Next
                    </button>
                </div>
            </form>

            <div id="np-warning" class="alert alert-danger d-flex align-items-center gap-2 mt-3 d-none" role="alert" data-persist-alert="true">
                <i class="bi bi-exclamation-triangle-fill fs-4"></i>
                <div>
                    <div class="fw-bold" id="np-warning-title">Student not found</div>
                    <div id="np-warning-text">Check the ID and scan or type it again.</div>
                </div>
            </div>

            <div class="text-center mt-4">
                <button type="button" class="btn btn-outline-secondary" id="np-camera-btn">
                    <i class="bi bi-camera me-1"></i>Scan with the camera
                </button>
                <div id="qr-reader" class="mx-auto mt-3"></div>
                <div id="qr-reader-status" class="small text-muted mt-2"></div>
            </div>
        </div>
    </div>
@endsection

@push('styles')
    <style>
        .np-step-card { max-width: 620px; background: #fff; border-radius: 24px; border: 1px solid #eef2f7; box-shadow: 0 10px 30px rgba(0,0,0,.05); padding: 2.5rem 2rem; margin-top: 4vh; }
        .np-step-icon { width: 72px; height: 72px; border-radius: 22px; background: #eef2ff; color: #4f46e5; display: inline-flex; align-items: center; justify-content: center; font-size: 2.2rem; margin-bottom: 1rem; }
        .np-code-input { font-size: 1.6rem; font-weight: 700; letter-spacing: .04em; }
        #qr-reader { width: 100%; max-width: 360px; }
        #qr-reader video { max-height: 240px; object-fit: cover; border-radius: 12px; }
    </style>
@endpush

@push('scripts')
    <script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
    @include('admin.new-payment.offline-js')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const readUrl = @json(route('admin.new-payment.read'));
            const studentUrl = @json(route('admin.new-payment.student', ['code' => '__CODE__']));
            const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

            const form = document.getElementById('np-search-form');
            const input = document.getElementById('np-code');
            const button = document.getElementById('np-search-btn');
            const warning = document.getElementById('np-warning');
            let busy = false;
            let scanner = null;

            function focusInput() {
                input.focus();
                input.select();
            }

            function showWarning(title, text) {
                document.getElementById('np-warning-title').textContent = title;
                document.getElementById('np-warning-text').textContent = text;
                warning.classList.remove('d-none');
                input.value = '';
                focusInput();
            }

            async function check(code, markMethod) {
                code = String(code || '').trim();
                if (!code || busy) return;

                busy = true;
                button.disabled = true;
                warning.classList.add('d-none');

                try {
                    // in this computer's copy: open the student at once (the
                    // student page reads the newest data from the server)
                    let found = !!(await NpOffline.find(code));
                    if (!found) try {
                        const response = await NpOffline.fetch(readUrl, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                            body: JSON.stringify({ code: code }),
                        });
                        const json = await response.json().catch(function () { return {}; });
                        if (response.status === 419 || response.status === 401) {
                            showWarning('You are logged out', 'Log in again, then scan the student again.');
                            return;
                        }
                        found = response.ok && json.status === 'success';
                    } catch (e) {
                        if (!e.offline) throw e;
                        // no internet: the student from this computer's offline copy
                        if (!(await NpOffline.find(code))) {
                            showWarning('No internet, and ' + code + ' is not in the offline copy',
                                'Check the ID. A student registered after the copy was made can be paid when the internet is back.');
                            return;
                        }
                    }

                    if (!found) {
                        showWarning('Student not found: ' + code, 'Check the ID and scan or type it again.');
                        return;
                    }

                    if (scanner) {
                        try { await scanner.stop(); } catch (e) {}
                    }

                    let url = studentUrl.replace('__CODE__', encodeURIComponent(code));
                    if (markMethod === 'qr_web') url += '?m=qr_web';
                    window.location.href = url;
                } catch (e) {
                    showWarning('Could not check the ID', 'Check the internet connection and try again.');
                } finally {
                    busy = false;
                    button.disabled = false;
                }
            }

            form.addEventListener('submit', function (e) {
                e.preventDefault();
                check(input.value, 'manual_web');
            });

            // camera (the USB scanner types the ID and presses Enter by itself)
            let lastCode = '';
            document.getElementById('np-camera-btn').addEventListener('click', function () {
                const status = document.getElementById('qr-reader-status');
                if (typeof Html5Qrcode === 'undefined') {
                    status.textContent = 'The camera scanner could not load. Type the Student ID instead.';
                    return;
                }
                if (scanner) return;

                scanner = new Html5Qrcode('qr-reader');
                scanner.start({ facingMode: 'environment' }, { fps: 10, qrbox: { width: 200, height: 200 } }, function (text) {
                    const code = String(text || '').trim();
                    if (!code || code === lastCode) return;
                    lastCode = code;
                    setTimeout(function () { lastCode = ''; }, 4000);
                    check(code, 'qr_web');
                }, function () {}).then(function () {
                    status.innerHTML = '<i class="bi bi-camera-video text-success me-1"></i>Show the student QR to the camera';
                }).catch(function () {
                    scanner = null;
                    status.textContent = 'Camera permission is needed. Type the Student ID instead.';
                });
            });

            focusInput();
        });
    </script>
@endpush
