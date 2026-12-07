<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * New Payment in two steps: the student ID page, then the student's classes
 * with the months still to pay.
 */
class NewPaymentPagesTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;
    private int $enrollment;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 10:00:00');
        $at = ['created_at' => now(), 'updated_at' => now()];

        $type = DB::table('user_types')->insertGetId(['name' => 'Admin', 'code' => 'ADMIN', 'is_active' => true] + $at);
        $this->cashier = new User();
        $this->cashier->forceFill(['name' => 'Cashier', 'email' => 'cashier@example.com', 'password' => 'secret-pass', 'is_active' => true, 'user_type_id' => $type])->save();

        $grade = DB::table('grades')->insertGetId(['grade_name' => '10', 'is_active' => true] + $at);
        $subject = DB::table('subjects')->insertGetId(['subject_name' => 'Maths', 'is_active' => true] + $at);
        $teacher = DB::table('teachers')->insertGetId([
            'custom_id' => 'TC001', 'email' => 't@example.com', 'mobile' => '0700000001', 'nic' => '900000000V',
            'full_name' => 'Teacher One', 'initials' => 'T', 'bday' => '1990-01-01', 'gender' => 'male',
            'address1' => 'Negombo', 'bank_branch_id' => 1, 'is_active' => true,
        ] + $at);
        $category = DB::table('class_categories')->insertGetId(['category_name' => 'Theory', 'code' => 'THEORY', 'is_active' => true] + $at);
        $class = DB::table('student_classes')->insertGetId([
            'class_name' => 'Maths 10', 'class_type' => 'offline', 'medium' => 'Sinhala', 'is_active' => true,
            'teacher_id' => $teacher, 'subject_id' => $subject, 'grade_id' => $grade,
        ] + $at);
        $fee = DB::table('class_category_fees')->insertGetId(['student_class_id' => $class, 'class_category_id' => $category, 'fee' => 2000, 'is_active' => true] + $at);
        $student = DB::table('students')->insertGetId([
            'custom_id' => 'SA10001', 'full_name' => 'Amal Silva', 'initial_name' => 'A. Silva', 'gender' => 'male',
            'guardian_mobile' => '0711111111', 'grade_id' => $grade, 'img_url' => 'x.png',
            'is_active' => true, 'student_disable' => false, 'permanent_qr_active' => true,
        ] + $at);
        $this->enrollment = DB::table('student_class_enrollments')->insertGetId([
            'student_id' => $student, 'student_class_id' => $class, 'class_category_fee_id' => $fee,
            'is_active' => true, 'enrolled_at' => '2026-09-05',
        ] + $at);

        foreach (['2026-09-01', '2026-10-01'] as $i => $month) {
            DB::table('payments')->insert([
                'student_id' => $student, 'student_class_enrollment_id' => $this->enrollment, 'user_id' => $this->cashier->id,
                'mark_method' => 'manual_web', 'amount' => 2000, 'discount_amount' => 0, 'paid_at' => now(),
                'payment_month' => $month, 'payment_method' => 'cash', 'status' => 'completed', 'receipt_number' => 'OLD-' . ($i + 1),
            ] + $at);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_two_pages_open(): void
    {
        $this->actingAs($this->cashier)->get('/admin/new-payment')->assertOk()->assertSee('Student ID');
        $this->actingAs($this->cashier)->get('/admin/new-payment/student/SA10001')->assertOk()
            ->assertSee('"SA10001"', false)->assertSee('Last payment month')->assertSee('Next payment month');
    }

    public function test_read_gives_paid_months_and_the_join_month(): void
    {
        $class = $this->actingAs($this->cashier)->postJson('/admin/new-payment/read', ['code' => 'SA10001'])
            ->assertOk()->json('data.classes.0');

        $this->assertSame(['2026-09', '2026-10'], $class['paid_months']);
        $this->assertSame('2026-09', $class['enrolled_month']);
    }

    public function test_a_wrong_id_is_not_found(): void
    {
        $this->actingAs($this->cashier)->postJson('/admin/new-payment/read', ['code' => 'NOPE'])->assertStatus(404);
    }

    public function test_two_months_of_one_class_are_two_saves(): void
    {
        foreach (['2026-11-01', '2026-12-01'] as $month) {
            $this->actingAs($this->cashier)->postJson('/admin/new-payment/bulk-pay', ['payments' => [[
                'code' => 'SA10001', 'enrollment_id' => $this->enrollment, 'amount' => 2000,
                'payment_month' => $month, 'mark_method' => 'manual_web', 'payment_method' => 'cash',
            ]]])->assertSuccessful()->assertJsonPath('status', 'success');
        }

        $this->assertSame(4, DB::table('payments')->where('student_class_enrollment_id', $this->enrollment)->count());
        $class = $this->actingAs($this->cashier)->postJson('/admin/new-payment/read', ['code' => 'SA10001'])->json('data.classes.0');
        $this->assertSame(['2026-09', '2026-10', '2026-11', '2026-12'], $class['paid_months']);
    }
}
