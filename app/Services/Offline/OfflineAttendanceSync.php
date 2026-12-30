<?php

namespace App\Services\Offline;

use App\Models\StudentAttendance;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Saves attendance marked on a phone without internet, when it reaches
 * the server: with the time the student came and the staff member who
 * scanned. No SMS.
 *
 * Per mark: "synced" (saved now, saved before, or the student was marked
 * for that class on another device: nothing lost), "conflict" (it cannot
 * be saved, e.g. the class was cancelled or the student is not in it any
 * more: kept for the admin) or "retry" (a server problem).
 */
class OfflineAttendanceSync
{
    public function sync(array $items): array
    {
        $results = [];

        foreach ($items as $item) {
            $results[$item['local_uuid']] = $this->one($item);
        }

        return $results;
    }

    private function one(array $item): array
    {
        try {
            if (StudentAttendance::query()->withTrashed()->where('local_uuid', $item['local_uuid'])->exists()) {
                return ['status' => 'synced'];
            }

            $student = DB::table('students')
                ->where('custom_id', trim((string) $item['code']))
                ->orWhere('temporary_qr_code', trim((string) $item['code']))
                ->first(['id', 'custom_id', 'full_name', 'initial_name']);

            $schedule = DB::table('class_schedules')->where('id', $item['class_schedule_id'])->first();

            $problem = null;
            $enrollment = null;

            if (!$student) {
                $problem = 'Student ' . $item['code'] . ' was not found.';
            } elseif (!$schedule) {
                $problem = 'The class day was deleted.';
            } elseif ($schedule->status === 'cancelled' || !$schedule->is_active) {
                $problem = 'The class on ' . Carbon::parse($schedule->class_date)->format('d M Y') . ' was cancelled.';
            } else {
                $enrollment = DB::table('student_class_enrollments')
                    ->where('student_id', $student->id)
                    ->where('student_class_id', $schedule->student_class_id)
                    ->where('class_category_fee_id', $schedule->class_category_fee_id)
                    ->orderByDesc('is_active')
                    ->first(['id', 'is_active']);

                if (!$enrollment) {
                    $problem = 'The student is not in this class.';
                }
            }

            if ($problem) {
                $this->keepConflict($item, $student, $schedule, $problem);

                return ['status' => 'conflict', 'message' => $problem];
            }

            // marked for this class already (another phone, or online)
            if (StudentAttendance::query()->where('student_id', $student->id)->where('class_schedule_id', $schedule->id)->exists()) {
                return ['status' => 'synced', 'message' => 'Marked already.'];
            }

            $at = Carbon::parse($item['attended_at'])->setTimezone(config('app.timezone'));

            try {
                StudentAttendance::create([
                    'local_uuid' => $item['local_uuid'],
                    'student_id' => $student->id,
                    'class_schedule_id' => $schedule->id,
                    'student_class_enrollment_id' => $enrollment->id,
                    'attended_at' => $at->greaterThan(now()) ? now() : $at,
                    'mark_method' => $item['mark_method'] ?? 'qr_mobile',
                    'marked_by' => $this->staff($item['user_id'] ?? null),
                    'is_synced' => true,
                    'note' => 'Marked without internet' . (!empty($item['device']) ? ' (' . $item['device'] . ')' : ''),
                ]);
            } catch (QueryException $e) {
                // a parallel scan of the same student for the same class won
                if (str_contains($e->getMessage(), 'unique_student_schedule_attendance') || str_contains($e->getMessage(), 'local_uuid')) {
                    return ['status' => 'synced', 'message' => 'Marked already.'];
                }
                throw $e;
            }

            return ['status' => 'synced'];
        } catch (\Throwable $e) {
            Log::error('Offline attendance sync failed (will be sent again).', [
                'local_uuid' => $item['local_uuid'],
                'error' => $e->getMessage(),
            ]);

            return ['status' => 'retry', 'message' => 'Server problem: it will be sent again.'];
        }
    }

    private function keepConflict(array $item, ?object $student, ?object $schedule, string $reason): void
    {
        if (DB::table('offline_payment_conflicts')->where('local_uuid', $item['local_uuid'])->exists()) {
            return;
        }

        $class = $schedule ? DB::table('student_classes')->where('id', $schedule->student_class_id)->value('class_name') : null;
        $at = Carbon::parse($item['attended_at'])->setTimezone(config('app.timezone'));

        DB::table('offline_payment_conflicts')->insert([
            'type' => 'attendance',
            'local_uuid' => $item['local_uuid'],
            'device' => $item['device'] ?? null,
            'student_id' => $student->id ?? null,
            'student_custom_id' => $student->custom_id ?? $item['code'],
            'student_name' => $student ? ($student->full_name ?: $student->initial_name) : null,
            'class_schedule_id' => $schedule->id ?? null,
            'class_name' => $class,
            'payment_month' => $schedule ? substr((string) $schedule->class_date, 0, 10) : null,
            'amount' => 0,
            'paid_at' => $at,
            'user_id' => $this->staff($item['user_id'] ?? null),
            'reason' => mb_substr($reason, 0, 500),
            'payload' => json_encode($item),
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function staff($userId): ?int
    {
        if ($userId && DB::table('users')->where('id', $userId)->exists()) {
            return (int) $userId;
        }

        return auth()->id();
    }
}
