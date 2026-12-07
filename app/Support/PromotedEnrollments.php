<?php

namespace App\Support;

use App\Models\ClassPromotion;
use App\Models\Payment;
use App\Models\StudentClassEnrollment;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * A student's place in a class that was promoted (Promote Class).
 *
 * - Old class: inactive from the start date, but the months BEFORE the start
 *   month still belong to it and can still be paid there (any old month).
 * - New class: until something is paid there, its "last payment" is the old
 *   class's last payment.
 */
class PromotedEnrollments
{
    /**
     * The first month the old enrollment can NOT be paid for (the promotion's
     * start month), or null when it is not the old place of a done promotion.
     */
    public static function payableBefore(StudentClassEnrollment $enrollment): ?Carbon
    {
        if ($enrollment->is_active) {
            return null;
        }

        $promotions = ClassPromotion::query()
            ->where('status', ClassPromotion::DONE)
            ->where('from_class_id', $enrollment->student_class_id)
            ->orderByDesc('id')
            ->get(['id', 'start_date', 'changes']);

        foreach ($promotions as $promotion) {
            $ids = collect($promotion->changes['old_enrollments'] ?? [])->pluck('id')->map(fn ($id) => (int) $id);
            if ($ids->contains((int) $enrollment->id)) {
                return Carbon::parse($promotion->start_date)->startOfMonth();
            }
        }

        return null;
    }

    /**
     * The student's old (promoted) enrollments that can still be paid.
     *
     * @return Collection<int, StudentClassEnrollment>
     */
    public static function forStudent(int $studentId, array $with = []): Collection
    {
        $promotedClasses = ClassPromotion::query()
            ->where('status', ClassPromotion::DONE)
            ->pluck('from_class_id');

        if ($promotedClasses->isEmpty()) {
            return collect();
        }

        return StudentClassEnrollment::query()
            ->with($with)
            ->where('student_id', $studentId)
            ->where('is_active', false)
            ->whereIn('student_class_id', $promotedClasses)
            ->get()
            ->filter(fn (StudentClassEnrollment $e) => self::payableBefore($e) !== null)
            ->values();
    }

    /**
     * The old class's last completed payment for a new (promoted) enrollment,
     * with the old class's name in previous_class_name. Null when none.
     */
    public static function previousLastPayment(StudentClassEnrollment $enrollment): ?Payment
    {
        $promotion = ClassPromotion::query()
            ->where('to_class_id', $enrollment->student_class_id)
            ->where('status', '!=', ClassPromotion::UNDONE)
            ->latest('id')
            ->first(['id', 'from_class_id', 'from_class_name']);

        if (! $promotion) {
            return null;
        }

        $payment = Payment::query()
            ->where('student_id', $enrollment->student_id)
            ->where('status', 'completed')
            ->whereIn('student_class_enrollment_id', StudentClassEnrollment::withTrashed()
                ->where('student_class_id', $promotion->from_class_id)
                ->where('student_id', $enrollment->student_id)
                ->select('id'))
            ->orderByDesc('payment_month')
            ->orderByDesc('paid_at')
            ->first();

        if ($payment) {
            $payment->previous_class_name = $promotion->from_class_name;
        }

        return $payment;
    }
}
