<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Offline registration (mobile app): a student registered with a card
 * without internet, added to a class and paid, all saved in that order
 * when the internet is back, each once. A card given meanwhile waits for
 * the admin.
 */
class OfflineRegistrationTest extends TestCase
{
    use RefreshDatabase;
    use OfflineFixture;

    private int $classId;
    private int $feeId;
    private int $gradeId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOffline();
        Storage::fake('public');

        $enrollment = DB::table('student_class_enrollments')->find($this->enrollment);
        $this->classId = (int) $enrollment->student_class_id;
        $this->feeId = (int) $enrollment->class_category_fee_id;
        $this->gradeId = (int) DB::table('students')->where('id', $this->student)->value('grade_id');

        DB::table('admissions')->insert(['id' => 1, 'name' => 'Admission', 'amount' => 1000, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['MH0101', 'MH0102'] as $i => $qr) {
            DB::table('student_cards')->insert([
                'card_sequence' => $i + 1, 'card_number' => 'C' . ($i + 1), 'qr_code' => $qr, 'status' => 'available',
                'is_current' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        Sanctum::actingAs($this->cashier);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        File::deleteDirectory(storage_path('app/offline'));
        parent::tearDown();
    }

    private function register(string $uuid, string $card = 'MH0101', array $extra = [])
    {
        return $this->post('/api/offline/register', $extra + [
            'local_uuid' => $uuid, 'card_qr_code' => $card, 'initial_name' => 'N. Perera', 'guardian_mobile' => '0712345678',
            'grade_id' => $this->gradeId, 'gender' => 'female', 'admission_id' => 1, 'admission_receipt_no' => 'PH1-000001',
            'registered_at' => '2026-12-07T09:00:00+05:30', 'user_id' => $this->cashier->id, 'device' => 'PH1',
        ], ['Accept' => 'application/json']);
    }

    public function test_the_copy_has_what_the_register_screens_need(): void
    {
        $pack = json_decode(gzdecode($this->get('/api/offline/pack')->assertOk()->getContent()), true);

        $this->assertSame(['MH0101', 'MH0102'], $pack['register']['cards']);
        $this->assertSame([['id' => 1, 'name' => 'Admission', 'amount' => 1000]], $pack['register']['admissions']);
        $this->assertSame($this->gradeId, $pack['register']['grades'][0]['id']);
        $classes = $pack['register']['classes_by_grade'][(string) $this->gradeId];
        $this->assertTrue($classes['success']);
        $this->assertSame('Maths 10', $classes['data'][0]['class_name']);
    }

    public function test_register_add_class_and_pay_offline_are_saved_in_order_once(): void
    {
        $student = '7f1c3a52-5555-4a6b-9a7e-000000000001';
        $enroll = '7f1c3a52-5555-4a6b-9a7e-000000000002';
        $pay = '7f1c3a52-5555-4a6b-9a7e-000000000003';

        $result = $this->register($student, 'MH0101', ['photo' => UploadedFile::fake()->image('p.jpg')])->assertOk()->json('result');
        $this->assertSame('synced', $result['status']);
        $new = DB::table('students')->where('custom_id', 'MH0101')->first();
        $this->assertSame('N. Perera', $new->initial_name);
        $this->assertStringStartsWith('uploads/', $new->img_url);
        $this->assertSame('assigned', DB::table('student_cards')->where('qr_code', 'MH0101')->value('status'));
        $admission = DB::table('admission_payments')->where('student_id', $new->id)->first();
        $this->assertEquals(1000, $admission->amount);
        $this->assertSame('2026-12-07 09:00:00', $admission->paid_at);
        $this->assertStringContainsString('PH1-000001', $admission->note);

        // sent again: once
        $this->assertSame('synced', $this->register($student)->json('result.status'));
        $this->assertSame(1, DB::table('students')->where('custom_id', 'MH0101')->count());

        $this->postJson('/api/offline/enroll', ['items' => [[
            'local_uuid' => $enroll, 'code' => 'MH0101', 'student_class_id' => $this->classId, 'class_category_fee_id' => $this->feeId,
            'enrolled_at' => '2026-12-07T09:01:00+05:30', 'user_id' => $this->cashier->id,
        ]]])->assertOk()->assertJsonPath('results.' . $enroll . '.status', 'synced');
        $enrollment = DB::table('student_class_enrollments')->where('student_id', $new->id)->first();
        $this->assertSame('2026-12-07', $enrollment->enrolled_at);

        // the payment made offline for that class (no enrollment id on the phone)
        $this->postJson('/api/offline/sync', ['items' => [[
            'id' => 'i1', 'device' => 'PH1', 'paid_at' => '2026-12-07T09:02:00+05:30', 'user_id' => $this->cashier->id,
            'payments' => [[
                'local_uuid' => $pay, 'offline_receipt_no' => 'PH1-000002', 'code' => 'MH0101', 'enrollment_id' => -1,
                'student_class_id' => $this->classId, 'class_category_fee_id' => $this->feeId,
                'amount' => 2000, 'payment_month' => '2026-12-01', 'mark_method' => 'qr_mobile', 'payment_method' => 'cash',
            ]],
        ]]])->assertOk()->assertJsonPath('results.' . $pay . '.status', 'synced');

        $payment = DB::table('payments')->where('local_uuid', $pay)->first();
        $this->assertSame((int) $enrollment->id, (int) $payment->student_class_enrollment_id);
        $this->assertSame('PH1-000002', $payment->offline_receipt_no);
    }

    public function test_a_card_given_meanwhile_waits_for_the_admin(): void
    {
        DB::table('student_cards')->where('qr_code', 'MH0102')->update(['status' => 'assigned', 'student_id' => $this->student]);
        $uuid = '7f1c3a52-5555-4a6b-9a7e-000000000004';

        $result = $this->register($uuid, 'MH0102')->assertOk()->json('result');

        $this->assertSame('conflict', $result['status']);
        $conflict = DB::table('offline_payment_conflicts')->first();
        $this->assertSame('register', $conflict->type);
        $this->assertStringContainsString('MH0102', $conflict->reason);
        $this->assertSame(0, DB::table('students')->where('initial_name', 'N. Perera')->count());

        $this->actingAs($this->cashier)->get('/admin/payment-sync-problems')->assertOk()->assertSee('Registration');
    }
}
