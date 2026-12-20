<?php

namespace App\Support;

use App\Models\AppSetting;
use Carbon\Carbon;

/**
 * Which class fees go into a teacher's salary of a month.
 *
 * The salary of a month is paid on the cut-off day of the next month (e.g.
 * November's on 15 December). So the salary of November has:
 *  - fees taken in November, except fees for an earlier month taken on 1-15
 *    November (those went into October's salary), and
 *  - fees for November or an earlier month taken on 1-15 December.
 *
 * Cut-off day 0 = by the day the fee was taken only (the old way).
 */
class SalaryMonth
{
    public const SETTING = 'salary_cutoff_day';
    public const DEFAULT_DAY = 15;

    public static function cutoffDay(): int
    {
        $day = (int) AppSetting::get(self::SETTING, self::DEFAULT_DAY);

        return max(0, min(28, $day));
    }

    /**
     * Filter fee rows (payments, or payment split snapshots) to a salary month.
     *
     * @param  string  $dateColumn  when the fee was taken (paid_at / payment_date)
     * @param  callable  $feeMonthBefore  fn ($query, Carbon $date) that keeps rows whose fee month is before $date
     */
    public static function apply($query, int $year, int $month, string $dateColumn, callable $feeMonthBefore)
    {
        $start = Carbon::create($year, $month, 1)->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $cut = self::cutoffDay();

        if ($cut <= 0) {
            return $query->whereBetween($dateColumn, [$start, $end]);
        }

        $early = $start->copy()->addDays($cut - 1)->endOfDay();
        $nextStart = $start->copy()->addMonth()->startOfMonth();
        $nextEarly = $nextStart->copy()->addDays($cut - 1)->endOfDay();

        return $query->where(function ($w) use ($start, $end, $early, $nextStart, $nextEarly, $dateColumn, $feeMonthBefore) {
            // taken this month, but not an earlier month's fee taken by the cut-off day
            $w->where(function ($a) use ($start, $end, $early, $dateColumn, $feeMonthBefore) {
                $a->whereBetween($dateColumn, [$start, $end])
                    ->where(function ($keep) use ($start, $early, $dateColumn, $feeMonthBefore) {
                        $keep->where($dateColumn, '>', $early)
                            ->orWhere(function ($forThisMonth) use ($start, $feeMonthBefore) {
                                $feeMonthBefore($forThisMonth, $start, true);
                            });
                    });
            })
            // this month's (or an earlier) fee taken next month by the cut-off day
            ->orWhere(function ($b) use ($nextStart, $nextEarly, $dateColumn, $feeMonthBefore) {
                $b->whereBetween($dateColumn, [$nextStart, $nextEarly]);
                $feeMonthBefore($b, $nextStart, false);
            });
        });
    }

    /** For payment split snapshots (fee month from their payment). */
    public static function snapshots($query, int $year, int $month)
    {
        return self::apply($query, $year, $month, 'payment_date', function ($q, Carbon $date, bool $notBefore) {
            $q->whereHas('payment', fn ($p) => $p->where('payment_month', $notBefore ? '>=' : '<', $date->toDateString()));
        });
    }

    /** For payments. */
    public static function payments($query, int $year, int $month)
    {
        return self::apply($query, $year, $month, 'paid_at', function ($q, Carbon $date, bool $notBefore) {
            $q->where('payment_month', $notBefore ? '>=' : '<', $date->toDateString());
        });
    }
}
