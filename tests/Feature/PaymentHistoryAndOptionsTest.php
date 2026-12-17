<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Payment popup: each class's fee options; a picked option is used for the
 * amount and stays for the class. Payment History: list, view, reprint and
 * delete with a reason (admin), the month can be paid again.
 */
class PaymentHistoryAndOptionsTest extends TestCase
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

    private function feeOptions(): array
    {
        $feeId = DB::table('student_class_enrollments')->where('id', $this->enrollment)->value('class_category_fee_id');
        $at = ['created_at' => now(), 'updated_at' => now()];
        $normal = DB::table('class_category_fee_options')->insertGetId(['class_category_fee_id' => $feeId, 'label' => 'Normal', 'fee' => 2000, 'is_default' => 1, 'is_active' => 1] + $at);
        $half = DB::table('class_category_fee_options')->insertGetId(['class_category_fee_id' => $feeId, 'label' => 'Half', 'fee' => 1000, 'is_default' => 0, 'is_active' => 1] + $at);
        DB::table('student_class_enrollments')->where('id', $this->enrollment)->update(['class_category_fee_option_id' => $normal]);

        return [$normal, $half];
    }

    private function pay(string $month, array $extra = [])
    {
        return $this->actingAs($this->cashier)->postJson('/admin/new-payment/bulk-pay', ['payments' => [$extra + [
            'code' => 'SA10001', 'enrollment_id' => $this->enrollment, 'amount' => 2000,
            'payment_month' => $month, 'mark_method' => 'manual_web', 'payment_method' => 'cash',
        ]]]);
    }

    public function test_read_gives_the_fee_options(): void
    {
        [$normal, $half] = $this->feeOptions();

        $options = $this->actingAs($this->cashier)->postJson('/admin/new-payment/read', ['code' => 'SA10001'])
            ->assertOk()->json('data.classes.0.fee_options');

        $this->assertSame([$normal, $half], array_column($options, 'id'));
        $this->assertTrue($options[0]['is_current']);
        $this->assertEquals(1000, $options[1]['amount']);
    }

    public function test_a_picked_fee_option_is_paid_and_stays_for_the_class(): void
    {
        [, $half] = $this->feeOptions();

        $this->pay('2026-11-01', ['amount' => 1000, 'fee_option_id' => $half])->assertSuccessful();

        $this->assertEquals(1000, DB::table('payments')->where('student_class_enrollment_id', $this->enrollment)->whereDate('payment_month', '2026-11-01')->value('amount'));
        $this->assertSame($half, (int) DB::table('student_class_enrollments')->where('id', $this->enrollment)->value('class_category_fee_option_id'));

        // next month: the half fee is the student's fee now
        $this->pay('2026-12-01', ['amount' => 1000])->assertSuccessful();
    }

    public function test_an_option_of_another_class_is_refused_and_nothing_changes(): void
    {
        [$normal] = $this->feeOptions();
        $other = DB::table('class_category_fee_options')->insertGetId(['class_category_fee_id' => 999, 'label' => 'X', 'fee' => 1, 'is_default' => 0, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $this->pay('2026-11-01', ['amount' => 1, 'fee_option_id' => $other])->assertStatus(422);

        $this->assertFalse(DB::table('payments')->where('student_class_enrollment_id', $this->enrollment)->whereDate('payment_month', '2026-11-01')->exists());
        $this->assertSame($normal, (int) DB::table('student_class_enrollments')->where('id', $this->enrollment)->value('class_category_fee_option_id'));
    }

    public function test_history_lists_views_and_reprints(): void
    {
        $id = DB::table('payments')->where('receipt_number', 'OLD-2')->value('id');

        $this->actingAs($this->cashier)->get('/admin/payment-history?from=2026-12-01&to=2026-12-31')
            ->assertOk()->assertSee('OLD-1')->assertSee('OLD-2')->assertSee('SA10001')->assertSee('Rs. 4,000.00');

        $this->actingAs($this->cashier)->get('/admin/payment-history?from=2026-12-01&to=2026-12-31&search=OLD-2')
            ->assertOk()->assertSee('OLD-2')->assertDontSee('OLD-1');

        $this->actingAs($this->cashier)->getJson('/admin/payment-history/' . $id)
            ->assertOk()->assertJsonPath('data.receipt_number', 'OLD-2')->assertJsonPath('data.payment_month', 'October 2026')
            ->assertJsonPath('data.can_delete', true);

        $this->actingAs($this->cashier)->getJson('/admin/payment-history/' . $id . '/receipt')
            ->assertOk()->assertJsonPath('status', 'success');
    }

    public function test_delete_needs_a_reason_keeps_a_copy_and_frees_the_month(): void
    {
        $id = DB::table('payments')->where('receipt_number', 'OLD-2')->value('id');

        $this->actingAs($this->cashier)->deleteJson('/admin/payment-history/' . $id, [])->assertStatus(422);

        $this->actingAs($this->cashier)->deleteJson('/admin/payment-history/' . $id, ['reason' => 'Wrong month'])
            ->assertOk()->assertJsonPath('status', 'success');

        $this->assertFalse(DB::table('payments')->where('id', $id)->exists());
        $copy = DB::table('payment_deletions')->where('payment_id', $id)->first();
        $this->assertSame('OLD-2', $copy->receipt_number);
        $this->assertSame('Wrong month', $copy->reason);
        $this->assertSame('SA10001', $copy->student_custom_id);

        $this->actingAs($this->cashier)->get('/admin/payment-history?status=deleted&from=2026-12-01&to=2026-12-31')
            ->assertOk()->assertSee('OLD-2')->assertSee('Wrong month');

        // October can be paid again
        $this->pay('2026-10-01')->assertSuccessful();
    }

    public function test_old_payments_cannot_be_deleted(): void
    {
        $id = DB::table('payments')->where('receipt_number', 'OLD-2')->value('id');
        DB::table('payments')->where('id', $id)->update(['created_at' => now()->subDays(20)]);

        $this->actingAs($this->cashier)->deleteJson('/admin/payment-history/' . $id, ['reason' => 'Too late'])->assertStatus(422);
        $this->assertTrue(DB::table('payments')->where('id', $id)->exists());
    }

    public function test_a_teacher_cannot_open_it(): void
    {
        $type = DB::table('user_types')->insertGetId(['name' => 'Teacher', 'code' => 'TEACHER', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $teacher = new User();
        $teacher->forceFill(['name' => 'T', 'email' => 'teach@example.com', 'password' => 'secret-pass', 'is_active' => true, 'user_type_id' => $type])->save();

        $this->actingAs($teacher)->get('/admin/payment-history')->assertForbidden();
    }

    public function test_an_already_paid_month_is_refused_with_its_receipt(): void
    {
        $class = $this->actingAs($this->cashier)->postJson('/admin/new-payment/read', ['code' => 'SA10001'])->json('data.classes.0');
        $this->assertSame('OLD-2', $class['paid_receipts']['2026-10']['receipt']);

        $response = $this->pay('2026-10-01')->assertStatus(409);
        $this->assertStringContainsString('Oct 2026 is already paid', $response->json('message'));
        $this->assertStringContainsString('OLD-2', $response->json('message'));

        // nothing else was paid in its place
        $this->assertSame(2, DB::table('payments')->where('student_class_enrollment_id', $this->enrollment)->count());
    }
}
