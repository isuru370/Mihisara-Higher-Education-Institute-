<?php

namespace App\Services\Offline;

use App\Models\Student;
use App\Models\StudentClassEnrollment;
use App\Services\StudentCardService;
use App\Services\StudentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Students registered and added to classes on a phone without internet,
 * saved when the internet is back (in that order, before their payments).
 * Each is saved once (offline_synced_items); one that cannot be saved
 * (the card was given to another student meanwhile, ...) waits for the
 * admin on the sync problems page. No SMS.
 */
class OfflineRegistrationSync
{
    public function __construct(
        protected StudentCardService $cards,
        protected StudentService $students,
    ) {
    }

    /** One student (with the photo taken offline, if any). */
    public function register(array $item, ?UploadedFile $photo): array
    {
        $done = DB::table('offline_synced_items')->where('local_uuid', $item['local_uuid'])->first();
        if ($done) {
            return ['status' => 'synced', 'student_id' => $done->ref_id];
        }

        $at = $this->time($item['registered_at']);

        try {
            $student = DB::transaction(function () use ($item, $photo, $at) {
                $card = $this->cards->findAvailableCardByQr($item['card_qr_code']);

                $student = Student::create([
                    'custom_id' => $card->qr_code,
                    'initial_name' => $item['initial_name'],
                    'guardian_mobile' => $item['guardian_mobile'],
                    'grade_id' => $item['grade_id'],
                    'gender' => $item['gender'],
                    'img_url' => $this->students->handleStudentImage($photo, $item['gender']),
                    'last_image_update_at' => $photo ? $at->toDateString() : null,
                ]);

                $this->cards->assignCard($student->id, $card->id);
                $this->students->createStudentIdCard($student, 'completed');

                if (!empty($item['admission_id'])) {
                    $admission = DB::table('admissions')->where('id', $item['admission_id'])->first();
                    if ($admission) {
                        \App\Models\AdmissionPayment::create([
                            'student_id' => $student->id,
                            'admission_id' => $admission->id,
                            'amount' => $admission->amount,
                            'payment_method' => 'cash',
                            'status' => \App\Models\AdmissionPayment::STATUS_PAID,
                            'paid_at' => $at,
                            'user_id' => $this->staff($item['user_id'] ?? null),
                            'note' => 'Taken without internet'
                                . (!empty($item['admission_receipt_no']) ? ', receipt ' . $item['admission_receipt_no'] : ''),
                        ]);
                        $student->update(['admission' => true]);
                    }
                }

                // parents app login (no SMS: it is not part of offline)
                $this->students->createStudentPortalLogin($student);

                DB::table('offline_synced_items')->insert([
                    'local_uuid' => $item['local_uuid'], 'type' => 'register', 'ref_id' => $student->id,
                    'created_at' => now(), 'updated_at' => now(),
                ]);

                return $student;
            });

            return ['status' => 'synced', 'student_id' => $student->id];
        } catch (\Throwable $e) {
            if ($e instanceof \Illuminate\Database\QueryException) {
                Log::error('Offline registration sync failed (will be sent again).', ['local_uuid' => $item['local_uuid'], 'error' => $e->getMessage()]);

                return ['status' => 'retry', 'message' => 'Server problem: it will be sent again.'];
            }

            $reason = 'Card ' . $item['card_qr_code'] . ': ' . $e->getMessage();
            $this->keepConflict('register', $item, $item['card_qr_code'], $item['initial_name'] ?? null, null, $at, $reason);

            return ['status' => 'conflict', 'message' => $reason];
        }
    }

    /** Students added to classes offline. */
    public function enroll(array $items): array
    {
        $results = [];

        foreach ($items as $item) {
            $results[$item['local_uuid']] = $this->enrollOne($item);
        }

        return $results;
    }

    private function enrollOne(array $item): array
    {
        if (DB::table('offline_synced_items')->where('local_uuid', $item['local_uuid'])->exists()) {
            return ['status' => 'synced'];
        }

        $at = $this->time($item['enrolled_at']);
        $class = DB::table('student_classes')->where('id', $item['student_class_id'])->value('class_name');

        try {
            $student = Student::query()->where('custom_id', trim((string) $item['code']))->first();
            if (!$student) {
                throw new \RuntimeException('Student ' . $item['code'] . ' was not found (was the registration saved?).');
            }

            $fee = DB::table('class_category_fees')
                ->where('id', $item['class_category_fee_id'])
                ->where('student_class_id', $item['student_class_id'])
                ->where('is_active', true)
                ->exists();
            if (!$fee) {
                throw new \RuntimeException('The category of this class is not active any more.');
            }

            $existing = StudentClassEnrollment::withTrashed()
                ->where('student_id', $student->id)
                ->where('student_class_id', $item['student_class_id'])
                ->where('class_category_fee_id', $item['class_category_fee_id'])
                ->first();

            $enrollment = $existing ?: StudentClassEnrollment::create([
                'student_id' => $student->id,
                'student_class_id' => $item['student_class_id'],
                'class_category_fee_id' => $item['class_category_fee_id'],
                'class_category_fee_option_id' => $item['class_category_fee_option_id'] ?? null,
                'is_active' => true,
                'is_free_card' => (bool) ($item['is_free_card'] ?? false),
                'custom_fee' => $item['custom_fee'] ?? null,
                'custom_fee_reason' => $item['custom_fee_reason'] ?? null,
                'discount_percentage' => $item['discount_percentage'] ?? null,
                'discount_reason' => $item['discount_reason'] ?? null,
                'enrolled_at' => $at->toDateString(),
                'left_at' => null,
                'note' => $item['note'] ?? null,
            ]);

            DB::table('offline_synced_items')->insert([
                'local_uuid' => $item['local_uuid'], 'type' => 'enroll', 'ref_id' => $enrollment->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return ['status' => 'synced', 'enrollment_id' => $enrollment->id];
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Offline enrollment sync failed (will be sent again).', ['local_uuid' => $item['local_uuid'], 'error' => $e->getMessage()]);

            return ['status' => 'retry', 'message' => 'Server problem: it will be sent again.'];
        } catch (\Throwable $e) {
            $this->keepConflict('enroll', $item, $item['code'], null, $class, $at, $e->getMessage());

            return ['status' => 'conflict', 'message' => $e->getMessage()];
        }
    }

    private function keepConflict(string $type, array $item, ?string $code, ?string $name, ?string $class, Carbon $at, string $reason): void
    {
        if (DB::table('offline_payment_conflicts')->where('local_uuid', $item['local_uuid'])->exists()) {
            return;
        }

        DB::table('offline_payment_conflicts')->insert([
            'type' => $type,
            'local_uuid' => $item['local_uuid'],
            'device' => $item['device'] ?? null,
            'student_custom_id' => $code,
            'student_name' => $name,
            'class_name' => $class,
            'amount' => 0,
            'paid_at' => $at,
            'user_id' => $this->staff($item['user_id'] ?? null),
            'reason' => mb_substr($reason, 0, 500),
            'payload' => json_encode(array_diff_key($item, ['photo' => 1])),
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function time(string $value): Carbon
    {
        $at = Carbon::parse($value)->setTimezone(config('app.timezone'));

        return $at->greaterThan(now()) ? now() : $at;
    }

    private function staff($userId): ?int
    {
        if ($userId && DB::table('users')->where('id', $userId)->exists()) {
            return (int) $userId;
        }

        return auth()->id();
    }
}
