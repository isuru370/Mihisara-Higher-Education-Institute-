<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Payment Sync Problems: an offline payment for a month already paid is
 * used for another month, or marked given back. Admins only.
 */
class OfflineSyncProblemsTest extends TestCase
{
    use RefreshDatabase;
    use OfflineFixture;

    private const UUID = '7f1c3a52-2222-4a6b-9a7e-000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOffline();

        // October taken offline on PC1 at 9:15, but it was paid already (OLD-1)
        $this->actingAs($this->cashier)->postJson('/admin/new-payment/offline/sync', ['items' => [[
            'id' => 'item-1', 'device' => 'PC1', 'paid_at' => '2026-12-07T09:15:00+05:30', 'user_id' => $this->cashier->id,
            'payments' => [[
                'local_uuid' => self::UUID, 'offline_receipt_no' => 'PC1-000009', 'code' => 'SA10001',
                'enrollment_id' => $this->enrollment, 'amount' => 2000, 'payment_month' => '2026-10-01',
                'mark_method' => 'manual_web', 'payment_method' => 'cash',
            ]],
        ]]])->assertOk()->assertJsonPath('results.' . self::UUID . '.status', 'conflict');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        File::deleteDirectory(storage_path('app/offline'));
        parent::tearDown();
    }

    private function conflictId(): int
    {
        return (int) DB::table('offline_payment_conflicts')->value('id');
    }

    public function test_the_page_lists_the_problem(): void
    {
        $this->actingAs($this->cashier)->get('/admin/payment-sync-problems')
            ->assertOk()
            ->assertSee('PC1-000009')
            ->assertSee('SA10001')
            ->assertSee('First paid: receipt OLD-1')
            ->assertSee('Pay another month');

        $this->actingAs($this->cashier)->getJson('/offline/ping')->assertJson(['open_problems' => 1]);
    }

    public function test_the_money_pays_another_month_with_its_time_cashier_and_offline_receipt(): void
    {
        $this->actingAs($this->cashier)->postJson('/admin/payment-sync-problems/' . $this->conflictId() . '/pay-month', ['month' => '2026-11'])
            ->assertOk()->assertJsonFragment(['status' => 'success']);

        $payment = DB::table('payments')->where('student_class_enrollment_id', $this->enrollment)->whereDate('payment_month', '2026-11-01')->first();
        $this->assertSame('PC1-000009', $payment->offline_receipt_no);
        $this->assertSame('2026-12-07 09:15:00', $payment->paid_at);
        $this->assertStringStartsWith('REC-', $payment->receipt_number);
        $this->assertStringContainsString('moved from Oct 2026', $payment->note);

        $conflict = DB::table('offline_payment_conflicts')->first();
        $this->assertSame('resolved', $conflict->status);
        $this->assertSame('moved', $conflict->resolution);
        $this->assertSame((int) $payment->id, (int) $conflict->resolved_payment_id);

        // fixed once only
        $this->actingAs($this->cashier)->postJson('/admin/payment-sync-problems/' . $this->conflictId() . '/pay-month', ['month' => '2026-12'])
            ->assertStatus(409);
        $this->actingAs($this->cashier)->getJson('/offline/ping')->assertJson(['open_problems' => 0]);
    }

    public function test_a_month_paid_already_is_refused_and_the_problem_stays(): void
    {
        $this->actingAs($this->cashier)->postJson('/admin/payment-sync-problems/' . $this->conflictId() . '/pay-month', ['month' => '2026-10'])
            ->assertStatus(422)->assertJsonFragment(['status' => 'error']);

        $this->assertSame('open', DB::table('offline_payment_conflicts')->value('status'));
    }

    public function test_given_back_needs_a_note(): void
    {
        $url = '/admin/payment-sync-problems/' . $this->conflictId() . '/close';

        $this->actingAs($this->cashier)->postJson($url, ['resolution' => 'refunded', 'note' => ''])->assertStatus(422);

        $this->actingAs($this->cashier)->postJson($url, ['resolution' => 'refunded', 'note' => 'Rs. 2,000 given back to the parent'])->assertOk();

        $conflict = DB::table('offline_payment_conflicts')->first();
        $this->assertSame('resolved', $conflict->status);
        $this->assertSame('refunded', $conflict->resolution);
        $this->assertSame($this->cashier->id, (int) $conflict->resolved_by);

        $this->actingAs($this->cashier)->get('/admin/payment-sync-problems?status=resolved')
            ->assertOk()->assertSee('Money given back')->assertSee('Rs. 2,000 given back to the parent');
    }

    public function test_only_an_admin_fixes_it(): void
    {
        $teacherType = DB::table('user_types')->insertGetId(['name' => 'Teacher', 'code' => 'TEACHER', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $teacher = new User();
        $teacher->forceFill(['name' => 'T', 'email' => 'teacher@example.com', 'password' => 'secret-pass', 'is_active' => true, 'user_type_id' => $teacherType])->save();

        $this->actingAs($teacher)->postJson('/admin/payment-sync-problems/' . $this->conflictId() . '/close', ['resolution' => 'other', 'note' => 'done it'])
            ->assertStatus(403);
        $this->assertSame('open', DB::table('offline_payment_conflicts')->value('status'));
    }
}
