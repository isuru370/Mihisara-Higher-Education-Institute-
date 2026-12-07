<?php

namespace Tests\Feature;

use App\Models\ClassPromotion;
use App\Models\StudentClassEnrollment;
use App\Models\User;
use App\Support\PromotedEnrollments;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * "Promote Class": "Maths 10" (grade 10) goes on as "Maths 11" (grade 11)
 * from a start date; the old class stays as it was.
 */
class PromoteClassTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $cashier;
    private int $grade10;
    private int $grade11;
    private int $teacher;
    private int $c1;        // Maths 10 (S1, S2)
    private int $c2;        // English 10 (S1): not promoted
    private int $f1;        // Maths 10 Theory fee
    private int $o1;        // its "Standard" option
    private int $s1;
    private int $s2;
    private int $e1;
    private int $e2;
    private int $e3;
    private int $tuesday;   // Maths 10 class day on Tue 2026-12-29

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-01 10:00:00');
        $now = now();
        $at = ['created_at' => $now, 'updated_at' => $now];

        $type = fn (string $code) => DB::table('user_types')->insertGetId(['name' => $code, 'code' => $code, 'is_active' => true] + $at);
        $user = function (string $email, int $type) {
            $u = new User();
            $u->forceFill(['name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => 'secret-pass', 'is_active' => true, 'user_type_id' => $type])->save();

            return $u;
        };
        $this->admin = $user('admin@example.com', $type('ADMIN'));
        $this->cashier = $user('cashier@example.com', $type('USER'));

        $this->grade10 = DB::table('grades')->insertGetId(['grade_name' => '10', 'is_active' => true] + $at);
        $this->grade11 = DB::table('grades')->insertGetId(['grade_name' => '11', 'is_active' => true] + $at);
        $subject = DB::table('subjects')->insertGetId(['subject_name' => 'Maths', 'is_active' => true] + $at);
        $this->teacher = DB::table('teachers')->insertGetId([
            'custom_id' => 'TC001', 'email' => 'teacher@example.com', 'mobile' => '0700000001', 'nic' => '900000000V',
            'full_name' => 'Teacher One', 'initials' => 'T', 'bday' => '1990-01-01', 'gender' => 'male',
            'address1' => 'Negombo', 'bank_branch_id' => 1, 'is_active' => true,
        ] + $at);
        $theory = DB::table('class_categories')->insertGetId(['category_name' => 'Theory', 'code' => 'THEORY', 'is_active' => true, 'is_schedulable' => true] + $at);

        $class = fn (string $name) => DB::table('student_classes')->insertGetId([
            'class_name' => $name, 'class_type' => 'offline', 'medium' => 'Sinhala', 'is_active' => true, 'is_ongoing' => true,
            'teacher_id' => $this->teacher, 'subject_id' => $subject, 'grade_id' => $this->grade10,
        ] + $at);
        $this->c1 = $class('Maths 10');
        $this->c2 = $class('English 10');

        $this->f1 = DB::table('class_category_fees')->insertGetId(['student_class_id' => $this->c1, 'class_category_id' => $theory, 'fee' => 2000, 'is_active' => true] + $at);
        $f2 = DB::table('class_category_fees')->insertGetId(['student_class_id' => $this->c2, 'class_category_id' => $theory, 'fee' => 1500, 'is_active' => true] + $at);
        $this->o1 = DB::table('class_category_fee_options')->insertGetId(['class_category_fee_id' => $this->f1, 'label' => 'Standard', 'fee' => 2000, 'is_default' => true, 'is_active' => true] + $at);
        DB::table('class_payment_configs')->insert([
            'student_class_id' => $this->c1, 'teacher_id' => $this->teacher, 'teacher_percentage' => 60,
            'organizer_percentage' => 0, 'institution_percentage' => 40, 'is_active' => true,
        ] + $at);

        $pattern = DB::table('class_schedule_patterns')->insertGetId([
            'student_class_id' => $this->c1, 'class_category_fee_id' => $this->f1, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
            'start_time' => '15:00:00', 'end_time' => '17:00:00', 'class_day' => 'tuesday', 'is_active' => true,
        ] + $at);
        $this->tuesday = DB::table('class_schedules')->insertGetId([
            'class_schedule_pattern_id' => $pattern, 'student_class_id' => $this->c1, 'class_category_fee_id' => $this->f1,
            'class_date' => '2026-12-29', 'start_time' => '15:00:00', 'end_time' => '17:00:00', 'day_of_week' => 'tuesday',
            'status' => 'scheduled', 'is_active' => true,
        ] + $at);

        $student = fn (string $code, string $name) => DB::table('students')->insertGetId([
            'custom_id' => $code, 'initial_name' => $name, 'gender' => 'male', 'guardian_mobile' => '0700000000',
            'grade_id' => $this->grade10, 'img_url' => 'x.png', 'is_active' => true, 'student_disable' => false, 'permanent_qr_active' => true,
        ] + $at);
        $this->s1 = $student('S1', 'A. Silva');
        $this->s2 = $student('S2', 'B. Perera');

        $enroll = fn (int $s, int $c, int $f, ?int $o) => DB::table('student_class_enrollments')->insertGetId([
            'student_id' => $s, 'student_class_id' => $c, 'class_category_fee_id' => $f, 'class_category_fee_option_id' => $o,
            'is_active' => true, 'enrolled_at' => '2026-01-01',
        ] + $at);
        $this->e1 = $enroll($this->s1, $this->c1, $this->f1, $this->o1);
        $this->e2 = $enroll($this->s2, $this->c1, $this->f1, null);
        $this->e3 = $enroll($this->s1, $this->c2, $f2, null);

        // S1 paid October to Maths 10
        DB::table('payments')->insert([
            'student_id' => $this->s1, 'student_class_enrollment_id' => $this->e1, 'user_id' => $this->cashier->id,
            'mark_method' => 'manual_web', 'amount' => 2000, 'discount_amount' => 0, 'paid_at' => $now,
            'payment_month' => '2026-10-01', 'payment_method' => 'cash', 'status' => 'completed', 'receipt_number' => 'REC-000001',
        ] + $at);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function promote(string $start, array $students, array $schedules = null)
    {
        return $this->actingAs($this->admin)->post('/admin/class-promotions', [
            'from_class_id' => $this->c1,
            'class_name' => 'Maths 11',
            'grade_id' => $this->grade11,
            'teacher_id' => $this->teacher,
            'start_date' => $start,
            'schedule_until' => Carbon::parse($start)->addYear()->subDay()->toDateString(),
            'student_ids' => $students,
            'schedules' => $schedules ?? [
                ['include' => 1, 'class_day' => 'sunday', 'start_time' => '08:00', 'end_time' => '10:00', 'class_category_fee_id' => $this->f1],
                ['include' => 1, 'class_day' => 'wednesday', 'start_time' => '15:00', 'end_time' => '17:00', 'class_category_fee_id' => $this->f1],
                ['class_day' => 'friday', 'start_time' => '15:00', 'end_time' => '17:00', 'class_category_fee_id' => $this->f1], // not ticked
            ],
        ]);
    }

    private function newClassId(): int
    {
        return (int) ClassPromotion::value('to_class_id');
    }

    public function test_admin_only(): void
    {
        $this->actingAs($this->cashier)->get('/admin/class-promotions')->assertStatus(403);
        $this->actingAs($this->admin)->get('/admin/class-promotions')->assertOk()->assertSee('Maths 10');
    }

    public function test_form_suggests_next_grade_copies_schedule_and_warns_about_paid_months(): void
    {
        $this->actingAs($this->admin)
            ->get('/admin/class-promotions/create?class_id=' . $this->c1 . '&start_date=2026-10-01')
            ->assertOk()
            ->assertSee('value="Maths 11"', false)
            ->assertSee('A. Silva')
            ->assertSee('B. Perera')
            ->assertSee('Oct 2026')                                  // S1 paid October to the old class
            ->assertSee('already paid the old class')
            ->assertSee('<option value="tuesday" selected>', false); // old schedule: Tuesday
    }

    public function test_promote_from_next_year_then_the_start_date_closes_the_old_class(): void
    {
        $this->promote('2027-01-01', [$this->s1])->assertRedirect();

        $p = ClassPromotion::first();
        $this->assertSame(ClassPromotion::SCHEDULED, $p->status);
        $new = $this->newClassId();

        // new class: grade 11; fee, option and teacher % copied
        $class = DB::table('student_classes')->find($new);
        $this->assertSame('Maths 11', $class->class_name);
        $this->assertSame($this->grade11, (int) $class->grade_id);
        $fee = DB::table('class_category_fees')->where('student_class_id', $new)->first();
        $this->assertEquals(2000, $fee->fee);
        $option = DB::table('class_category_fee_options')->where('class_category_fee_id', $fee->id)->first();
        $this->assertEquals(2000, $option->fee);
        $this->assertSame(1, DB::table('class_payment_configs')->where('student_class_id', $new)->where('teacher_percentage', 60)->count());

        // only S1 moved, from the start date, same fee option
        $enrollment = DB::table('student_class_enrollments')->where('student_class_id', $new)->get();
        $this->assertCount(1, $enrollment);
        $this->assertSame($this->s1, (int) $enrollment[0]->student_id);
        $this->assertSame('2027-01-01', substr($enrollment[0]->enrolled_at, 0, 10));
        $this->assertSame($option->id, (int) $enrollment[0]->class_category_fee_option_id);

        // schedule: Sunday + Wednesday in 2027 (Friday not ticked)
        $this->assertSame(2, DB::table('class_schedule_patterns')->where('student_class_id', $new)->count());
        $this->assertSame(52 + 52, DB::table('class_schedules')->where('student_class_id', $new)->count());

        // old class: goes on until 2026-12-31
        $this->assertTrue((bool) DB::table('student_classes')->where('id', $this->c1)->value('is_active'));
        $e1 = DB::table('student_class_enrollments')->find($this->e1);
        $this->assertTrue((bool) $e1->is_active);
        $this->assertSame('2026-12-31', substr($e1->left_at, 0, 10));
        $this->assertSame('scheduled', DB::table('class_schedules')->where('id', $this->tuesday)->value('status'));
        $this->assertSame($this->grade10, (int) DB::table('students')->where('id', $this->s1)->value('grade_id'));

        // ---- the start date comes
        Carbon::setTestNow('2027-01-01 00:30:00');
        $this->artisan('classes:apply-promotions')->expectsOutput('Finished 1 class promotion(s).')->assertExitCode(0);

        $this->assertSame(ClassPromotion::DONE, $p->fresh()->status);
        $this->assertFalse((bool) DB::table('student_classes')->where('id', $this->c1)->value('is_active'));
        $this->assertFalse((bool) DB::table('student_classes')->where('id', $this->c1)->value('is_ongoing'));
        $this->assertFalse((bool) DB::table('student_class_enrollments')->where('id', $this->e1)->value('is_active'));
        $this->assertFalse((bool) DB::table('student_class_enrollments')->where('id', $this->e2)->value('is_active'));
        $this->assertSame($this->grade11, (int) DB::table('students')->where('id', $this->s1)->value('grade_id'));
        $this->assertSame($this->grade10, (int) DB::table('students')->where('id', $this->s2)->value('grade_id')); // left, not moved
        $this->assertSame('Maths 10', DB::table('student_classes')->where('id', $this->c1)->value('class_name'));

        $this->actingAs($this->admin)->get('/admin/class-promotions/' . $p->id)
            ->assertOk()->assertSee('Maths 10 → Maths 11', false)->assertSee('B. Perera')->assertSee('Done');
    }

    public function test_promote_from_today_closes_old_class_now_and_cancels_its_days(): void
    {
        $this->promote('2026-10-01', [$this->s1, $this->s2]);

        $this->assertSame(ClassPromotion::DONE, ClassPromotion::value('status'));
        $this->assertFalse((bool) DB::table('student_classes')->where('id', $this->c1)->value('is_active'));
        $this->assertFalse((bool) DB::table('student_classes')->where('id', $this->c1)->value('is_ongoing'));
        $this->assertSame('cancelled', DB::table('class_schedules')->where('id', $this->tuesday)->value('status'));
        $this->assertSame('2026-09-30', substr(DB::table('class_schedule_patterns')->where('student_class_id', $this->c1)->value('end_date'), 0, 10));
        $this->assertSame(2, DB::table('students')->where('grade_id', $this->grade11)->count());
    }

    public function test_undo_puts_everything_back_unless_the_new_class_has_payments(): void
    {
        $this->promote('2026-10-01', [$this->s1, $this->s2]);
        $p = ClassPromotion::first();
        $new = $this->newClassId();

        $enrollment = DB::table('student_class_enrollments')->where('student_class_id', $new)->value('id');
        $payment = DB::table('payments')->insertGetId([
            'student_id' => $this->s1, 'student_class_enrollment_id' => $enrollment, 'user_id' => $this->cashier->id,
            'mark_method' => 'manual_web', 'amount' => 2000, 'discount_amount' => 0, 'paid_at' => now(), 'payment_month' => '2026-11-01',
            'payment_method' => 'cash', 'status' => 'completed', 'receipt_number' => 'REC-000002',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($this->admin)->post("/admin/class-promotions/{$p->id}/undo")
            ->assertSessionHas('error', 'The new class already has payments: it cannot be undone.');

        DB::table('payments')->where('id', $payment)->delete();
        $this->actingAs($this->admin)->post("/admin/class-promotions/{$p->id}/undo")->assertRedirect("/admin/class-promotions/{$p->id}");

        $this->assertSame(ClassPromotion::UNDONE, $p->fresh()->status);
        $this->assertNotNull(DB::table('student_classes')->where('id', $new)->value('deleted_at'));
        $this->assertTrue((bool) DB::table('student_classes')->where('id', $this->c1)->value('is_active'));
        $this->assertTrue((bool) DB::table('student_classes')->where('id', $this->c1)->value('is_ongoing'));
        $e1 = DB::table('student_class_enrollments')->find($this->e1);
        $this->assertTrue((bool) $e1->is_active);
        $this->assertNull($e1->left_at);
        $this->assertSame('scheduled', DB::table('class_schedules')->where('id', $this->tuesday)->value('status'));
        $this->assertSame(0, DB::table('students')->where('grade_id', $this->grade11)->count());

        // the old class can be promoted again
        $this->promote('2026-10-01', [$this->s1])->assertSessionHasNoErrors();
        $this->assertSame(2, ClassPromotion::count());
    }

    private function paymentRows()
    {
        return collect($this->postJson('/admin/new-payment/read', ['code' => 'S1'])->assertOk()->json('data.classes'));
    }

    public function test_old_class_months_before_the_promotion_can_still_be_paid_and_new_class_shows_its_last_payment(): void
    {
        Carbon::setTestNow('2026-12-07 10:00:00');
        DB::table('payments')->where('student_class_enrollment_id', $this->e1)->delete();

        $this->promote('2026-12-07', [$this->s1]);
        $this->assertFalse((bool) DB::table('student_class_enrollments')->where('id', $this->e1)->value('is_active'));
        $newEnrollment = (int) DB::table('student_class_enrollments')->where('student_class_id', $this->newClassId())
            ->where('student_id', $this->s1)->value('id');

        $this->actingAs($this->admin);

        // the payment screen shows the old class too, for months before Dec 2026
        $old = $this->paymentRows()->firstWhere('enrollment_id', $this->e1);
        $this->assertNotNull($old);
        $this->assertTrue($old['previous_class']);
        $this->assertSame('2026-12', $old['pay_before_month']);
        $this->assertStringContainsString('previous class', $old['class_name']);
        $this->assertFalse($this->paymentRows()->firstWhere('enrollment_id', $newEnrollment)['previous_class']);

        $pay = fn (string $month) => $this->postJson('/admin/new-payment/pay', [
            'code' => 'S1', 'enrollment_id' => $this->e1, 'amount' => 2000, 'discount_amount' => 0,
            'payment_month' => $month, 'payment_method' => 'cash', 'mark_method' => 'manual_web',
        ]);

        // any old month (no limit): March and November
        $pay('2026-03')->assertSuccessful();
        $pay('2026-11')->assertSuccessful();
        $this->assertSame(2, DB::table('payments')->where('student_class_enrollment_id', $this->e1)->count());

        // December and later go to the new class
        $pay('2026-12')->assertStatus(422)->assertJsonFragment(['status' => 'error']);
        $pay('2027-01')->assertStatus(422);
        $this->assertSame(2, DB::table('payments')->where('student_class_enrollment_id', $this->e1)->count());

        // nothing paid in the new class yet: its last payment is the old class's
        $new = $this->paymentRows()->firstWhere('enrollment_id', $newEnrollment);
        $this->assertSame('2026-11-01', $new['last_payment']['payment_month']);
        $this->assertSame('Maths 10', $new['last_payment']['previous_class']);
        $this->assertStringContainsString('previous class: Maths 10', $new['last_payment']['payment_month_name']);

        // an enrollment simply made inactive (class not promoted) stays closed
        DB::table('student_class_enrollments')->where('id', $this->e3)->update(['is_active' => false]);
        $this->assertNull(PromotedEnrollments::payableBefore(StudentClassEnrollment::findOrFail($this->e3)));
    }

    public function test_no_student_ticked_is_refused(): void
    {
        $this->promote('2027-01-01', [])->assertSessionHasErrors('student_ids');
        $this->assertSame(0, ClassPromotion::count());
    }
}
