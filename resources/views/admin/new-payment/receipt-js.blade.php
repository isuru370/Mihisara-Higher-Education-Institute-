{{-- Receipt helpers for the payment pages: the same receipt as before, in a bigger font. --}}
<script>
    window.NpReceipt = (function () {
            function formatMoney(value) {
                return Number(value || 0).toLocaleString('en-US', {
                    minimumFractionDigits: 2,
                    maximumFractionDigits: 2
                });
            }

            function escapeHtml(value) {
                return String(value ?? '')
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;')
                    .replace(/'/g, '&#039;');
            }

            /*
            |--------------------------------------------------------------------------
            | Class Fee Resolver
            |--------------------------------------------------------------------------
            */

            function resolveClassFee(item) {
                if (!item) return 0;

                const candidates = [
                    item.class_fee,
                    item.final_fee,
                    item.total_fee,
                    item.fee?.class_fee,
                    item.fee?.final_fee
                ];

                for (const candidate of candidates) {
                    const value = Number(candidate ?? 0);

                    if (value > 0) {
                        return value;
                    }
                }

                return 0;
            }

            /*
            |--------------------------------------------------------------------------
            | Receipt Format Helpers
            |--------------------------------------------------------------------------
            */

            function formatReceiptMonth(value) {
                if (!value) return '-';

                try {
                    let normalized = String(value);

                    if (/^\d{4}-\d{2}$/.test(normalized)) {
                        normalized = normalized + '-01';
                    }

                    if (/T\d{2}:\d{2}/.test(normalized)) {
                        normalized = normalized.split('T')[0];
                    }

                    const parts = normalized.split('-');

                    if (parts.length === 3) {
                        const d = new Date(
                            parseInt(parts[0]),
                            parseInt(parts[1]) - 1,
                            parseInt(parts[2])
                        );

                        if (!isNaN(d.getTime())) {
                            return d.toLocaleDateString('en-US', {
                                month: 'long',
                                year: 'numeric'
                            });
                        }
                    }

                    return String(value);
                } catch (e) {
                    return String(value);
                }
            }

            function formatReceiptDate(value) {
                if (!value) return '-';

                try {
                    let normalized = String(value);

                    if (/T\d{2}:\d{2}/.test(normalized)) {
                        normalized = normalized.split('T')[0];
                    }

                    const parts = normalized.split('-');

                    if (parts.length === 3) {
                        const d = new Date(
                            parseInt(parts[0]),
                            parseInt(parts[1]) - 1,
                            parseInt(parts[2])
                        );

                        if (!isNaN(d.getTime())) {
                            return d.toLocaleDateString('en-GB', {
                                day: '2-digit',
                                month: '2-digit',
                                year: 'numeric'
                            });
                        }
                    }

                    return String(value);
                } catch (e) {
                    return String(value);
                }
            }

            function formatReceiptTime(value) {
                if (!value) return '-';

                try {
                    if (/^\d{2}:\d{2}(:\d{2})?$/.test(String(value))) {
                        return String(value);
                    }

                    if (/T\d{2}:\d{2}/.test(String(value))) {
                        const timePart = String(value).split('T')[1] || '';
                        const clean = timePart.replace(/Z$/, '').split('.')[0];

                        if (/^\d{2}:\d{2}:\d{2}$/.test(clean)) {
                            return clean;
                        }
                    }

                    const d = new Date(value);

                    if (isNaN(d.getTime())) {
                        return String(value);
                    }

                    return d.toLocaleTimeString('en-GB', {
                        hour: '2-digit',
                        minute: '2-digit',
                        second: '2-digit',
                        hour12: false
                    });
                } catch (e) {
                    return String(value);
                }
            }

            function buildReceiptHtml(receipt) {

                if (!receipt) {
                    return '';
                }

                const rows =
                    receipt.rows ||
                    receipt.payments || [];

                const student =
                    receipt.student ||
                    rows[0]?.student || {};

                const paymentDate =
                    receipt.payment_date ||
                    rows[0]?.payment_date ||
                    new Date();

                const paymentTime =
                    receipt.payment_time ||
                    rows[0]?.payment_time ||
                    new Date();

                const paymentMethod =
                    receipt.payment_method ||
                    rows[0]?.payment_method ||
                    '-';

                let html = `
                    <div id="receipt-print-area" class="receipt-paper">
                        <div class="text-center">
                            {{-- name on two lines: "Mihisara" / "Higher Education Institute" --}}
                            @php($receiptName = explode(' ', trim(config('app.name')), 2))
                            <strong class="receipt-name">{{ $receiptName[0] }}</strong><br>
                            @if (!empty($receiptName[1]))
                                <strong class="receipt-name-sub">{{ $receiptName[1] }}</strong><br>
                            @endif
                            PAYMENT RECEIPT
                        </div>
                        <div class="receipt-line"></div>

                        Student ID: ${escapeHtml(student.custom_id || '-')}<br>
                        Student: ${escapeHtml(student.initial_name || student.full_name || '-')}<br>
                        Date: ${escapeHtml(formatReceiptDate(paymentDate))}<br>
                        Time: ${escapeHtml(formatReceiptTime(paymentTime))}
                        <div class="receipt-line"></div>
                `;

                if (rows.length) {

                    rows.forEach(function(row) {

                        const classFee = Number(
                            row.class_fee ??
                            row.final_fee ??
                            row.total_fee ??
                            0
                        );

                        const className =
                            row.class_name ||
                            row.class?.class_name ||
                            '-';

                        const category =
                            row.category ||
                            row.class?.category_name ||
                            row.class?.category?.name ||
                            '-';

                        const grade =
                            row.grade ||
                            row.class?.grade ||
                            '-';

                        const teacher =
                            row.teacher ||
                            row.class?.teacher_initials ||
                            '-';

                        const month =
                            row.payment_month ||
                            row.class?.payment_month ||
                            '-';

                        const receiptNumber =
                            row.receipt_number ||
                            row.class?.receipt_number ||
                            '-';

                        const paymentStatus =
                            row.payment_status ||
                            row.status ||
                            '-';

                        html += `
    <div class="receipt-item">

        <strong>${escapeHtml(className)}</strong><br>

        Category: ${escapeHtml(category)}<br>

        Grade: ${escapeHtml(grade)}<br>

        Teacher: ${escapeHtml(teacher)}<br>

        Month: ${escapeHtml(
            formatReceiptMonth(month)
        )}<br>

        Receipt: ${escapeHtml(receiptNumber)}<br>

        Class Fee: Rs. ${formatMoney(classFee)}<br>

        Payment Status: ${escapeHtml(
            String(paymentStatus).toUpperCase()
        )}

    </div>

    <div class="receipt-line"></div>
`;
                    });

                } else {

                    html += `
                        <div class="receipt-item text-center text-muted">
                            No payment rows available.
                        </div>
                        <div class="receipt-line"></div>
                    `;
                }

                const totalClassFee = Number(
                    receipt.summary?.total_class_fee || 0
                );

                html += `
    <div class="receipt-summary">

        <strong>
            TOTAL FEE: Rs. ${formatMoney(totalClassFee)}
        </strong>

    </div>

    <div class="receipt-line"></div>

    Payment: ${escapeHtml(paymentMethod || '-')}

    <br><br>

    <div class="text-center">
        Thank You!
    </div>

    </div>
`;

                return html;
            }


        // 58 mm paper: the same details, a bigger font
        const PRINT_CSS = '@page{size:58mm auto;margin:0}html,body{margin:0;padding:0;width:58mm}'
            + 'body{font-family:monospace;font-size:13px;color:#000;background:#fff}'
            + '.receipt-paper{width:58mm;box-sizing:border-box;padding:3mm;font-size:13px;line-height:1.5}'
            + '.receipt-paper strong{font-size:14px}.receipt-line{border-top:1px dashed #000;margin:7px 0}'
            + '.receipt-summary{line-height:1.6;font-size:15px}.receipt-item{line-height:1.5;word-break:break-word}'
            + '.receipt-paper .receipt-name{font-size:18px;letter-spacing:1px}.receipt-paper .receipt-name-sub{font-size:12px;white-space:nowrap}'
            + '.text-center{text-align:center}';

        /**
         * Print one or more receipts (one per month) in one go.
         *
         * Printed from a hidden frame in this page, not a new window: the
         * browser blocked the new window (it opened after the payment was
         * saved, not on a click), so the printer never came up.
         */
        function print(receipts, done) {
            const list = (Array.isArray(receipts) ? receipts : [receipts]).filter(Boolean);
            if (!list.length) {
                if (done) done();
                return false;
            }

            const old = document.getElementById('np-print-frame');
            if (old) old.remove();

            const frame = document.createElement('iframe');
            frame.id = 'np-print-frame';
            frame.setAttribute('aria-hidden', 'true');
            frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden';
            document.body.appendChild(frame);

            const doc = frame.contentWindow.document;
            const body = list.map(buildReceiptHtml).join('<div style="page-break-after:always"></div>');
            doc.open();
            doc.write('<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Payment Receipt</title><style>'
                + PRINT_CSS + '</style></head><body>' + body + '</body></html>');
            doc.close();

            setTimeout(function () {
                try {
                    frame.contentWindow.focus();
                    // returns when the print is sent (or its preview closed)
                    frame.contentWindow.print();
                } catch (e) {
                    console.error('Receipt print failed', e);
                }
                // give the printer the page before the caller moves on
                if (done) setTimeout(done, 800);
            }, 300);

            return true;
        }

        return {
            formatMoney: formatMoney,
            escapeHtml: escapeHtml,
            resolveClassFee: resolveClassFee,
            formatReceiptMonth: formatReceiptMonth,
            build: buildReceiptHtml,
            print: print,
        };
    })();
</script>
