<?php

namespace App\Http\Controllers\Admin\Payment;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\StudentClass;
use App\Models\User;
use App\Services\NewPayment\ReceiptService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Payment History: every payment, with filters, details, reprint and (admin
 * only) delete with a reason. A deleted payment is kept in
 * payment_deletions and shown under "Deleted".
 */
class PaymentHistoryController extends Controller
{
    /** A payment can be deleted up to this many days after it was taken. */
    public const DELETE_DAYS = 14;

    public function __construct(
        protected ReceiptService $receiptService
    ) {
    }

    public function index(Request $request)
    {
        $filters = $this->filters($request);
        $deleted = $filters['status'] === 'deleted';

        $query = $deleted ? $this->deletedQuery($filters) : $this->paymentQuery($filters);

        $total = (float) (clone $query)->sum('amount');
        $count = (clone $query)->count();

        $rows = $query
            ->orderByDesc($deleted ? 'deleted_at' : 'paid_at')
            ->orderByDesc('id')
            ->paginate($filters['per_page'])
            ->withQueryString();

        return view('admin.payment.history', [
            'rows' => $rows,
            'filters' => $filters,
            'deleted' => $deleted,
            'total' => $total,
            'count' => $count,
            'classes' => StudentClass::query()->orderBy('class_name')->get(['id', 'class_name']),
            'cashiers' => User::query()->whereIn('id', Payment::query()->withTrashed()->select('user_id')->distinct())->orderBy('name')->get(['id', 'name']),
            'isAdmin' => $this->isAdmin(),
            'deleteDays' => self::DELETE_DAYS,
        ]);
    }

    /** One payment's details (the View popup). */
    public function show(Payment $payment): JsonResponse
    {
        $payment->load([
            'student:id,custom_id,full_name,initial_name',
            'enrollment.studentClass.teacher',
            'enrollment.classCategoryFee.category',
            'enrollment.classCategoryFeeOption',
            'collectedBy:id,name',
        ]);

        $class = optional($payment->enrollment)->studentClass;
        $teacher = optional($class)->teacher;

        return response()->json([
            'status' => 'success',
            'data' => [
                'id' => $payment->id,
                'receipt_number' => $payment->receipt_number,
                'offline_receipt_no' => $payment->offline_receipt_no,
                'student' => trim(optional($payment->student)->custom_id . ' - ' . (optional($payment->student)->full_name ?: optional($payment->student)->initial_name)),
                'class' => optional($class)->class_name,
                'category' => optional(optional(optional($payment->enrollment)->classCategoryFee)->category)->category_name,
                'fee_option' => optional(optional($payment->enrollment)->classCategoryFeeOption)->label,
                'teacher' => $teacher ? trim(($teacher->initials ?? '') . ' ' . ($teacher->full_name ?? '')) : null,
                'payment_month' => optional($payment->payment_month)->format('F Y'),
                'paid_at' => optional($payment->paid_at)->format('Y-m-d h:i A'),
                'amount' => (float) $payment->amount,
                'discount_amount' => (float) $payment->discount_amount,
                'payment_method' => $payment->payment_method,
                'reference_number' => $payment->reference_number,
                'mark_method' => $payment->mark_method,
                'status' => $payment->status,
                'cashier' => optional($payment->collectedBy)->name,
                'note' => $payment->note,
                'can_delete' => $this->isAdmin() && $this->deletable($payment),
            ],
        ]);
    }

    /**
     * The receipt again: the payments taken with it (same student, same
     * time), so it prints as it did the first time.
     */
    public function receipt(Payment $payment): JsonResponse
    {
        $payments = Payment::query()
            ->where('student_id', $payment->student_id)
            ->where('paid_at', $payment->paid_at)
            ->where('status', 'completed')
            ->orderBy('id')
            ->get();

        if ($payments->isEmpty()) {
            $payments = collect([$payment]);
        }

        $receipt = $payments->count() > 1
            ? $this->receiptService->bulk($payments)
            : $this->receiptService->single($payment);

        return response()->json([
            'status' => 'success',
            'data' => ['receipt' => $receipt],
        ]);
    }

    /** Admin only: delete with a reason; a copy is kept for the history. */
    public function destroy(Request $request, Payment $payment): JsonResponse
    {
        abort_unless($this->isAdmin(), 403, 'Only an admin can delete a payment.');

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        if (!$this->deletable($payment)) {
            return response()->json([
                'status' => 'error',
                'message' => 'This payment can only be deleted within ' . self::DELETE_DAYS . ' days.',
            ], 422);
        }

        $payment->load([
            'student:id,custom_id,full_name,initial_name',
            'enrollment.studentClass:id,class_name',
            'enrollment.classCategoryFee.category',
            'collectedBy:id,name',
        ]);

        DB::transaction(function () use ($payment, $data) {
            DB::table('payment_deletions')->insert([
                'payment_id' => $payment->id,
                'receipt_number' => $payment->receipt_number,
                'student_id' => $payment->student_id,
                'student_custom_id' => optional($payment->student)->custom_id,
                'student_name' => optional($payment->student)->full_name ?: optional($payment->student)->initial_name,
                'student_class_enrollment_id' => $payment->student_class_enrollment_id,
                'class_name' => optional(optional($payment->enrollment)->studentClass)->class_name,
                'category_name' => optional(optional(optional($payment->enrollment)->classCategoryFee)->category)->category_name,
                'amount' => $payment->amount,
                'discount_amount' => $payment->discount_amount,
                'payment_month' => optional($payment->payment_month)->format('Y-m-d'),
                'paid_at' => $payment->paid_at,
                'payment_method' => $payment->payment_method,
                'paid_by' => $payment->user_id,
                'paid_by_name' => optional($payment->collectedBy)->name,
                'deleted_by' => auth()->id(),
                'deleted_by_name' => optional(auth()->user())->name,
                'reason' => trim($data['reason']),
                'payment' => json_encode($payment->getAttributes()),
                'deleted_at' => now(),
            ]);

            // the month can be paid again (one payment per class and month)
            $payment->splitSnapshot()->forceDelete();
            $payment->forceDelete();
        });

        Log::info('Payment deleted from Payment History.', [
            'payment_id' => $payment->id,
            'receipt_number' => $payment->receipt_number,
            'deleted_by' => auth()->id(),
            'reason' => $data['reason'],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Payment ' . ($payment->receipt_number ?: '#' . $payment->id) . ' deleted.',
        ]);
    }

    /* ---------------------------------------------------------------- */

    protected function filters(Request $request): array
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'class_id' => ['nullable', 'integer'],
            'cashier_id' => ['nullable', 'integer'],
            'method' => ['nullable', 'string', 'max:30'],
            'status' => ['nullable', 'in:completed,deleted'],
            'per_page' => ['nullable', 'integer', 'in:25,50,100,200'],
        ]);

        return [
            'from' => $request->input('from', now()->startOfMonth()->toDateString()),
            'to' => $request->input('to', now()->toDateString()),
            'search' => trim((string) $request->input('search', '')),
            'class_id' => $request->filled('class_id') ? (int) $request->input('class_id') : null,
            'cashier_id' => $request->filled('cashier_id') ? (int) $request->input('cashier_id') : null,
            'method' => $request->input('method') ?: null,
            'status' => $request->input('status', 'completed'),
            'per_page' => (int) $request->input('per_page', 50),
        ];
    }

    protected function paymentQuery(array $f): Builder
    {
        return Payment::query()
            ->with([
                'student:id,custom_id,full_name,initial_name',
                'enrollment:id,student_class_id,class_category_fee_id',
                'enrollment.studentClass:id,class_name',
                'enrollment.classCategoryFee:id,class_category_id',
                'enrollment.classCategoryFee.category:id,category_name',
                'collectedBy:id,name',
            ])
            ->whereDate('paid_at', '>=', $f['from'])
            ->whereDate('paid_at', '<=', $f['to'])
            ->when($f['cashier_id'], fn ($q) => $q->where('user_id', $f['cashier_id']))
            ->when($f['method'], fn ($q) => $q->where('payment_method', $f['method']))
            ->when($f['class_id'], fn ($q) => $q->whereHas('enrollment', fn ($e) => $e->where('student_class_id', $f['class_id'])))
            ->when($f['search'] !== '', function ($q) use ($f) {
                $term = '%' . $f['search'] . '%';
                $q->where(function ($w) use ($term) {
                    $w->where('receipt_number', 'like', $term)
                        // the receipt printed without internet (PC1-000045)
                        ->orWhere('offline_receipt_no', 'like', $term)
                        ->orWhereHas('student', fn ($s) => $s->where('custom_id', 'like', $term)
                            ->orWhere('full_name', 'like', $term)
                            ->orWhere('initial_name', 'like', $term));
                });
            });
    }

    protected function deletedQuery(array $f)
    {
        return DB::table('payment_deletions')
            ->whereDate('deleted_at', '>=', $f['from'])
            ->whereDate('deleted_at', '<=', $f['to'])
            ->when($f['cashier_id'], fn ($q) => $q->where('paid_by', $f['cashier_id']))
            ->when($f['method'], fn ($q) => $q->where('payment_method', $f['method']))
            ->when($f['class_id'], fn ($q) => $q->whereIn(
                'student_class_enrollment_id',
                DB::table('student_class_enrollments')->where('student_class_id', $f['class_id'])->select('id')
            ))
            ->when($f['search'] !== '', function ($q) use ($f) {
                $term = '%' . $f['search'] . '%';
                $q->where(fn ($w) => $w->where('receipt_number', 'like', $term)
                    ->orWhere('student_custom_id', 'like', $term)
                    ->orWhere('student_name', 'like', $term));
            });
    }

    protected function deletable(Payment $payment): bool
    {
        return $payment->created_at === null || $payment->created_at->gte(now()->subDays(self::DELETE_DAYS));
    }

    protected function isAdmin(): bool
    {
        $role = strtoupper((string) optional(optional(auth()->user())->userType)->code);

        return in_array($role, ['SUPER_ADMIN', 'ADMIN'], true);
    }
}
