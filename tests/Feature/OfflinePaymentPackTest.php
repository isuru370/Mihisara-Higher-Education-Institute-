<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Offline\OfflinePaymentPack;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Offline payments: the copy of the payment screen (every active
 * student, no phone numbers), what changed since, the computer's name.
 */
class OfflinePaymentPackTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;
    private int $enrollment;
    private int $student;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 10:00:00');
        File::deleteDirectory(storage_path('app/offline'));
        $at = ['created_at' => now(), 'updated_at' => now()];

        $type = DB::table('user_types')->insertGetId(['name' => 'Admin', 'code' => 'ADMIN', 'is_active' => true] + $at);
        $this->cashier = new User();
        $this->cashier->forceFill(['name' => 'Cashier', 'email' => 'cashier@example.com', 'password' => 'secret-pass', 'is_active' => true, 'user_type_id' => $type])->save();

        $grade = DB::table('grades')->insertGetId(['grade_name' => '10', 'is_active' => true] + $at);
        $subject = DB::table('subjects')->insertGetId(['subject_name' => 'Maths', 'is_active' => true] + $at);
        $bank = DB::table('banks')->insertGetId(['bank_name' => 'Bank', 'bank_code' => 'B1', 'is_active' => true] + $at);
        $branch = DB::table('bank_branches')->insertGetId(['bank_id' => $bank, 'branch_name' => 'Main', 'branch_code' => '001'] + $at);
        $teacher = DB::table('teachers')->insertGetId([
            'custom_id' => 'TC001', 'email' => 't@example.com', 'mobile' => '0700000001', 'nic' => '900000000V',
            'full_name' => 'Teacher One', 'initials' => 'T', 'bday' => '1990-01-01', 'gender' => 'male',
            'address1' => 'Negombo', 'bank_branch_id' => $branch, 'is_active' => true,
        ] + $at);
        $category = DB::table('class_categories')->insertGetId(['category_name' => 'Theory', 'code' => 'THEORY', 'is_active' => true] + $at);
        $class = DB::table('student_classes')->insertGetId([
            'class_name' => 'Maths 10', 'class_type' => 'offline', 'medium' => 'Sinhala', 'is_active' => true,
            'teacher_id' => $teacher, 'subject_id' => $subject, 'grade_id' => $grade,
        ] + $at);
        $fee = DB::table('class_category_fees')->insertGetId(['student_class_id' => $class, 'class_category_id' => $category, 'fee' => 2000, 'is_active' => true] + $at);
        $this->student = DB::table('students')->insertGetId([
            'custom_id' => 'SA10001', 'full_name' => 'Amal Silva', 'initial_name' => 'A. Silva', 'gender' => 'male',
            'mobile' => '0722222222', 'guardian_mobile' => '0711111111', 'grade_id' => $grade,
            'img_url' => 'x.png', 'temporary_qr_code' => 'tmp-77', 'is_active' => true, 'student_disable' => false, 'permanent_qr_active' => true,
        ] + $at);
        DB::table('students')->insert([
            'custom_id' => 'SA10002', 'full_name' => 'Left School', 'initial_name' => 'L. School', 'gender' => 'male',
            'guardian_mobile' => '0733333333', 'grade_id' => $grade, 'img_url' => 'y.png', 'is_active' => false, 'student_disable' => true, 'permanent_qr_active' => false,
        ] + $at);
        $this->enrollment = DB::table('student_class_enrollments')->insertGetId([
            'student_id' => $this->student, 'student_class_id' => $class, 'class_category_fee_id' => $fee,
            'is_active' => true, 'enrolled_at' => '2026-09-05',
        ] + $at);

        $this->payment('2026-10-01', 'REC-000001');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        File::deleteDirectory(storage_path('app/offline'));
        parent::tearDown();
    }

    private function payment(string $month, string $receipt): void
    {
        DB::table('payments')->insert([
            'student_id' => $this->student, 'student_class_enrollment_id' => $this->enrollment, 'user_id' => $this->cashier->id,
            'mark_method' => 'manual_web', 'amount' => 2000, 'discount_amount' => 0, 'paid_at' => now(),
            'payment_month' => $month, 'payment_method' => 'cash', 'status' => 'completed', 'receipt_number' => $receipt,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function downloadPack(): array
    {
        $response = $this->actingAs($this->cashier)->get('/admin/new-payment/offline/pack')->assertOk();
        $this->assertSame('gzip', $response->headers->get('Content-Encoding'));

        return json_decode(gzdecode($response->getContent()), true);
    }

    public function test_the_copy_has_every_active_student_without_phone_numbers(): void
    {
        $pack = $this->downloadPack();

        $this->assertSame(['SA10001'], array_keys($pack['students']));
        $this->assertSame('SA10001', $pack['aliases']['TMP-77']);

        $student = $pack['students']['SA10001'];
        $this->assertSame('Amal Silva', $student['student']['full_name']);
        $this->assertArrayNotHasKey('mobile', $student['student']);
        $this->assertArrayNotHasKey('guardian_mobile', $student['student']);
        $this->assertStringNotContainsString('0711111111', json_encode($pack));
        $this->assertStringNotContainsString('0722222222', json_encode($pack));

        // the same data as the screen reads online
        $online = $this->actingAs($this->cashier)->postJson('/admin/new-payment/read', ['code' => 'SA10001'])->json('data.classes');
        $this->assertSame($online, $student['classes']);
        $this->assertSame(['2026-10'], $student['classes'][0]['paid_months']);
    }

    public function test_an_unchanged_copy_is_not_downloaded_again(): void
    {
        $etag = $this->actingAs($this->cashier)->get('/admin/new-payment/offline/pack')->headers->get('ETag');

        $this->actingAs($this->cashier)->get('/admin/new-payment/offline/pack', ['If-None-Match' => $etag])->assertStatus(304);
    }

    public function test_payments_after_the_copy_come_as_changes(): void
    {
        $version = app(OfflinePaymentPack::class)->build()['version'];

        Carbon::setTestNow('2026-12-07 10:05:00');
        $this->payment('2026-11-01', 'REC-000002');

        $changes = $this->actingAs($this->cashier)->getJson('/admin/new-payment/offline/changes?since=' . urlencode($version))
            ->assertOk()->json('data');

        // (a payment in the same second as the build may come again: the
        // computer just marks the month paid again)
        $this->assertContains([
            'enrollment_id' => $this->enrollment, 'month' => '2026-11', 'receipt' => 'REC-000002', 'date' => '2026-12-07',
        ], $changes['paid']);
        $this->assertSame([], $changes['deleted']);
    }

    public function test_the_ping_tells_online_and_logged_in(): void
    {
        $this->getJson('/offline/ping')->assertOk()->assertJson(['online' => true, 'logged_in' => false, 'pack_version' => null]);

        app(OfflinePaymentPack::class)->build();
        $this->actingAs($this->cashier)->getJson('/offline/ping')->assertJson(['logged_in' => true])
            ->assertJsonStructure(['pack_version']);
    }

    public function test_the_service_worker_is_public(): void
    {
        $this->get('/admin/new-payment/offline-sw.js')->assertOk()
            ->assertHeader('Service-Worker-Allowed', '/admin/new-payment')
            ->assertSee("const SHELL = BASE + '/student/__offline__';", false);
    }

    public function test_a_computer_name_is_used_by_one_computer_only(): void
    {
        $this->actingAs($this->cashier)->postJson('/admin/new-payment/offline/device', ['code' => 'pc1', 'claim' => 'key-a'])
            ->assertOk()->assertJson(['code' => 'PC1']);

        // the same computer again: fine
        $this->actingAs($this->cashier)->postJson('/admin/new-payment/offline/device', ['code' => 'PC1', 'claim' => 'key-a'])->assertOk();

        // another computer
        $this->actingAs($this->cashier)->postJson('/admin/new-payment/offline/device', ['code' => 'PC1', 'claim' => 'key-b'])
            ->assertStatus(422)->assertJsonFragment(['message' => 'PC1 is already used by another computer. Choose another name, for example PC2.']);

        $this->actingAs($this->cashier)->postJson('/admin/new-payment/offline/device', ['code' => 'PC 1!', 'claim' => 'key-c'])
            ->assertStatus(422)->assertJsonValidationErrors('code');
    }

    public function test_the_copy_needs_a_login(): void
    {
        $this->get('/admin/new-payment/offline/pack')->assertRedirect();
        $this->getJson('/admin/new-payment/offline/changes?since=2026-12-01')->assertStatus(401);
    }
}
