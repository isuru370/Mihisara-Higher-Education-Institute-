<?php

namespace App\Services\Offline;

use App\Models\Payment;
use App\Services\NewPayment\DuplicateLocalPayment;
use App\Services\NewPayment\PaymentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Saves payments taken without internet when they reach the server.
 *
 * Per payment: "synced" (saved now, or saved before: the same payment is
 * never saved twice), "conflict" (it cannot be saved, e.g. the month was
 * paid on another computer: kept for the admin, the computer drops it) or
 * "retry" (a server problem: the computer sends it again later).
 */
class OfflinePaymentSync
{
    public function __construct(protected PaymentService $payments)
    {
    }

    public function sync(array $items): array
    {
        $results = [];

        foreach ($items as $item) {
            $paidAt = $this->paidAt($item['paid_at']);
            $userId = $this->cashier($item['user_id'] ?? null);

            foreach ($item['payments'] as $row) {
                $results[$row['local_uuid']] = $this->one($row, $item, $paidAt, $userId);
            }
        }

        return $results;
    }

    private function one(array $row, array $item, Carbon $paidAt, ?int $userId): array
    {
        try {
            $payment = $this->payments->saveOffline($row, $paidAt, $userId);

            return ['status' => 'synced', 'receipt_number' => $payment->receipt_number];
        } catch (DuplicateLocalPayment $e) {
            return [
                'status' => 'synced',
                'receipt_number' => Payment::query()->where('local_uuid', $row['local_uuid'])->value('receipt_number'),
            ];
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            if ($e instanceof \Illuminate\Database\QueryException) {
                return $this->retry($row, $e);
            }

            $this->keepConflict($row, $item, $paidAt, $userId, $e->getMessage());

            return ['status' => 'conflict', 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            return $this->retry($row, $e);
        }
    }

    private function retry(array $row, \Throwable $e): array
    {
        Log::error('Offline payment sync failed (will be sent again).', [
            'local_uuid' => $row['local_uuid'],
            'error' => $e->getMessage(),
        ]);

        return ['status' => 'retry', 'message' => 'Server problem: it will be sent again.'];
    }

    /** The payment waits for the admin (Offline payments > Sync problems). */
    private function keepConflict(array $row, array $item, Carbon $paidAt, ?int $userId, string $reason): void
    {
        if (DB::table('offline_payment_conflicts')->where('local_uuid', $row['local_uuid'])->exists()) {
            return;
        }

        $student = DB::table('students')
            ->where('custom_id', trim((string) $row['code']))
            ->orWhere('temporary_qr_code', trim((string) $row['code']))
            ->first(['id', 'custom_id', 'full_name', 'initial_name']);

        // a class added offline has no enrollment id (0 or less)
        $enrollmentId = (int) $row['enrollment_id'] > 0 ? (int) $row['enrollment_id'] : null;

        $class = $enrollmentId
            ? DB::table('student_class_enrollments as e')
                ->leftJoin('student_classes as c', 'c.id', '=', 'e.student_class_id')
                ->where('e.id', $enrollmentId)
                ->value('c.class_name')
            : DB::table('student_classes')->where('id', $row['student_class_id'] ?? 0)->value('class_name');

        $month = Carbon::parse($row['payment_month'])->startOfMonth();

        $existingReceipt = DB::table('payments')
            ->where('student_class_enrollment_id', $enrollmentId ?? 0)
            ->whereDate('payment_month', $month)
            ->where('status', 'completed')
            ->value('receipt_number');

        DB::table('offline_payment_conflicts')->insert([
            'local_uuid' => $row['local_uuid'],
            'offline_receipt_no' => $row['offline_receipt_no'],
            'device' => $item['device'] ?? null,
            'student_id' => $student->id ?? null,
            'student_custom_id' => $student->custom_id ?? $row['code'],
            'student_name' => $student ? ($student->full_name ?: $student->initial_name) : null,
            'student_class_enrollment_id' => $enrollmentId,
            'class_name' => $class,
            'payment_month' => $month->toDateString(),
            'amount' => $row['amount'],
            'payment_method' => $row['payment_method'] ?? 'cash',
            'paid_at' => $paidAt,
            'user_id' => $userId,
            'reason' => mb_substr($reason, 0, 500),
            'existing_receipt_number' => $existingReceipt,
            'payload' => json_encode($row),
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** When the money was taken (the computer's clock), never later than now. */
    private function paidAt(string $value): Carbon
    {
        $at = Carbon::parse($value)->setTimezone(config('app.timezone'));

        return $at->greaterThan(now()) ? now() : $at;
    }

    /** The cashier who took the money (when the user still exists). */
    private function cashier($userId): ?int
    {
        if ($userId && DB::table('users')->where('id', $userId)->exists()) {
            return (int) $userId;
        }

        return auth()->id();
    }
}
