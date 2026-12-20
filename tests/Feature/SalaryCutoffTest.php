<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Services\TeacherSalaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Teacher salary of a month = fees taken that month + fees for that month or
 * earlier taken on the next month's 1st..cut-off day (default 15); fees for an
 * earlier month taken on 1..15 belong to the month before. Never twice.
 */
class SalaryCutoffTest extends TestCase
{
    use RefreshDatabase;

    private int $teacher;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        AppSetting::flushCache();
        $this->teacher = DB::table('teachers')->insertGetId([
            'custom_id' => 'TC1', 'full_name' => 'Sunil', 'initials' => 'S', 'email' => 't1@example.com',
            'mobile' => '0700000000', 'nic' => '900000000V', 'bday' => '1990-01-01', 'gender' => 'male',
            'address1' => 'Negombo', 'is_active' => 1, 'bank_branch_id' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A fee of $teacherAmount for $feeMonth taken on $paidAt. */
    private function fee(string $feeMonth, string $paidAt, float $teacherAmount): void
    {
        $this->n++;
        $at = ['created_at' => now(), 'updated_at' => now()];
        $payment = DB::table('payments')->insertGetId([
            'student_id' => 1, 'student_class_enrollment_id' => $this->n, 'user_id' => 1, 'mark_method' => 'manual_web',
            'amount' => $teacherAmount, 'discount_amount' => 0, 'paid_at' => $paidAt, 'payment_month' => $feeMonth,
            'payment_method' => 'cash', 'status' => 'completed', 'receipt_number' => 'R' . $this->n,
        ] + $at);
        DB::table('payment_split_snapshots')->insert([
            'payment_id' => $payment, 'student_class_id' => 1, 'student_class_enrollment_id' => $this->n,
            'teacher_id' => $this->teacher, 'payment_amount' => $teacherAmount, 'teacher_percentage' => 100,
            'institution_percentage' => 0, 'teacher_amount' => $teacherAmount, 'institution_amount' => 0,
            'payment_date' => $paidAt,
        ] + $at);
    }

    private function gross(int $year, int $month): float
    {
        return (float) app(TeacherSalaryService::class)->teachersMonthlyIncome($year, $month)['data'][0]['gross_earnings'];
    }

    private function fees(): void
    {
        $this->fee('2026-11-01', '2026-11-20 10:00:00', 1);     // Nov fee in Nov        -> Nov
        $this->fee('2026-11-01', '2026-12-10 10:00:00', 10);    // Nov fee Dec 10        -> Nov
        $this->fee('2026-10-01', '2026-12-05 10:00:00', 100);   // Oct fee Dec 5         -> Nov
        $this->fee('2026-11-01', '2026-12-15 18:00:00', 1000);  // Nov fee Dec 15 (cut)  -> Nov
        $this->fee('2026-12-01', '2026-12-10 10:00:00', 10000); // Dec fee Dec 10        -> Dec
        $this->fee('2026-11-01', '2026-12-20 10:00:00', 100000); // Nov fee Dec 20 (late) -> Dec
        $this->fee('2026-10-01', '2026-11-03 10:00:00', 1000000); // Oct fee Nov 3       -> Oct
    }

    public function test_fees_go_to_the_salary_month_by_the_cut_off_day(): void
    {
        $this->fees();

        $this->assertEquals(1000000, $this->gross(2026, 10));
        $this->assertEquals(1 + 10 + 100 + 1000, $this->gross(2026, 11));
        $this->assertEquals(10000 + 100000, $this->gross(2026, 12));
    }

    public function test_cut_off_day_is_a_setting_and_zero_is_the_old_way(): void
    {
        $this->fees();

        AppSetting::put('salary_cutoff_day', '10');
        $this->assertEquals(1 + 10 + 100, $this->gross(2026, 11));

        AppSetting::put('salary_cutoff_day', '0');
        $this->assertEquals(1 + 1000000, $this->gross(2026, 11));
        $this->assertEquals(10 + 100 + 1000 + 10000 + 100000, $this->gross(2026, 12));
    }

    public function test_admin_sets_the_day_on_the_salary_page(): void
    {
        $type = DB::table('user_types')->insertGetId(['name' => 'Admin', 'code' => 'ADMIN', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $admin = new \App\Models\User();
        $admin->forceFill(['name' => 'A', 'email' => 'admin@example.com', 'password' => 'secret-pass', 'is_active' => true, 'user_type_id' => $type])->save();

        $this->actingAs($admin)->post('/admin/teacher-salaries/settings', ['salary_cutoff_day' => 12])->assertRedirect();
        AppSetting::flushCache();
        $this->assertSame('12', AppSetting::get('salary_cutoff_day'));

        $this->actingAs($admin)->post('/admin/teacher-salaries/settings', ['salary_cutoff_day' => 40])->assertSessionHasErrors('salary_cutoff_day');

        $this->actingAs($admin)->get('/admin/teacher-salaries?year=2026&month=11')
            ->assertOk()->assertSee('Salary paid on day')->assertSee('taken on Dec 1–12');
    }
}
