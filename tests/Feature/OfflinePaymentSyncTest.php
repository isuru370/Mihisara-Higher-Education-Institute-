<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Offline payments: payments taken without internet reach the server.
 * Saved once (sent twice: still once), with the time the money was taken,
 * the cashier who took it, the offline receipt number and a normal one.
 * A month paid on another computer in between waits for the admin.
 */
class OfflinePaymentSyncTest extends TestCase
{
    use RefreshDatabase;
    use OfflineFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOffline();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        File::deleteDirectory(storage_path('app/offline'));
        parent::tearDown();
    }

    private function item(string $uuid, string $month, array $extra = []): array
    {
        return [
            'id' => 'item-' . $uuid,
            'device' => 'PC1',
            'paid_at' => '2026-12-07T09:15:00+05:30',
            'user_id' => $this->cashier->id,
            'payments' => [$extra + [
                'local_uuid' => $uuid,
                'offline_receipt_no' => 'PC1-000001',
                'code' => 'SA10001',
                'enrollment_id' => $this->enrollment,
                'amount' => 2000,
                'payment_month' => $month,
                'mark_method' => 'manual_web',
                'payment_method' => 'cash',
            ]],
        ];
    }

    private function sync(array $items, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->cashier)->postJson('/admin/new-payment/offline/sync', ['items' => $items]);
    }

    public function test_an_offline_payment_is_saved_with_its_time_cashier_and_both_receipt_numbers(): void
    {
        $uuid = '7f1c3a52-1111-4a6b-9a7e-000000000001';

        $result = $this->sync([$this->item($uuid, '2026-11-01')])->assertOk()->json('results.' . $uuid);

        $this->assertSame('synced', $result['status']);
        $payment = DB::table('payments')->where('local_uuid', $uuid)->first();
        $this->assertSame($result['receipt_number'], $payment->receipt_number);
        $this->assertStringStartsWith('REC-', $payment->receipt_number);
        $this->assertSame('PC1-000001', $payment->offline_receipt_no);
        $this->assertSame('2026-12-07 09:15:00', $payment->paid_at);
        $this->assertSame($this->cashier->id, (int) $payment->user_id);
    }

    public function test_the_cashier_who_took_the_money_is_kept_when_another_one_sends_it(): void
    {
        $other = new User();
        $other->forceFill(['name' => 'Other', 'email' => 'other@example.com', 'password' => 'secret-pass', 'is_active' => true, 'user_type_id' => $this->cashier->user_type_id])->save();
        $uuid = '7f1c3a52-1111-4a6b-9a7e-000000000002';

        $this->sync([$this->item($uuid, '2026-11-01')], $other)->assertOk();

        $this->assertSame($this->cashier->id, (int) DB::table('payments')->where('local_uuid', $uuid)->value('user_id'));
    }

    public function test_a_payment_sent_twice_is_saved_once(): void
    {
        $uuid = '7f1c3a52-1111-4a6b-9a7e-000000000003';

        $first = $this->sync([$this->item($uuid, '2026-11-01')])->json('results.' . $uuid);
        $again = $this->sync([$this->item($uuid, '2026-11-01')])->json('results.' . $uuid);

        $this->assertSame('synced', $again['status']);
        $this->assertSame($first['receipt_number'], $again['receipt_number']);
        $this->assertSame(1, DB::table('payments')->where('local_uuid', $uuid)->count());
        $this->assertSame(0, DB::table('offline_payment_conflicts')->count());
    }

    public function test_a_month_paid_on_another_computer_waits_for_the_admin(): void
    {
        // October was paid online (OLD-1); this computer took it too, offline
        $uuid = '7f1c3a52-1111-4a6b-9a7e-000000000004';

        $result = $this->sync([$this->item($uuid, '2026-10-01')])->assertOk()->json('results.' . $uuid);

        $this->assertSame('conflict', $result['status']);
        $this->assertStringContainsString('already paid', $result['message']);
        $this->assertSame(1, DB::table('payments')->where('student_class_enrollment_id', $this->enrollment)->whereDate('payment_month', '2026-10-01')->count());

        $conflict = DB::table('offline_payment_conflicts')->where('local_uuid', $uuid)->first();
        $this->assertSame('open', $conflict->status);
        $this->assertSame('PC1-000001', $conflict->offline_receipt_no);
        $this->assertSame('OLD-1', $conflict->existing_receipt_number);
        $this->assertSame('SA10001', $conflict->student_custom_id);
        $this->assertSame('Maths 10', $conflict->class_name);
        $this->assertEquals(2000, $conflict->amount);

        // sent again: kept once
        $this->sync([$this->item($uuid, '2026-10-01')])->assertOk();
        $this->assertSame(1, DB::table('offline_payment_conflicts')->count());
    }

    public function test_one_problem_does_not_stop_the_other_payments(): void
    {
        $bad = '7f1c3a52-1111-4a6b-9a7e-000000000005';
        $good = '7f1c3a52-1111-4a6b-9a7e-000000000006';

        $results = $this->sync([
            $this->item($bad, '2026-10-01'),
            $this->item($good, '2026-12-01', ['offline_receipt_no' => 'PC1-000002']),
        ])->assertOk()->json('results');

        $this->assertSame('conflict', $results[$bad]['status']);
        $this->assertSame('synced', $results[$good]['status']);
    }

    public function test_an_offline_receipt_number_used_twice_waits_for_the_admin(): void
    {
        $this->sync([$this->item('7f1c3a52-1111-4a6b-9a7e-00000000000a', '2026-11-01')])->assertOk();

        // the same computer number again (its browser data was cleared)
        $uuid = '7f1c3a52-1111-4a6b-9a7e-00000000000b';
        $result = $this->sync([$this->item($uuid, '2026-12-01')])->json('results.' . $uuid);

        $this->assertSame('conflict', $result['status']);
        $this->assertSame('Offline receipt PC1-000001 is already used by another payment.', $result['message']);
    }

    public function test_a_time_after_now_is_saved_as_now(): void
    {
        $uuid = '7f1c3a52-1111-4a6b-9a7e-000000000007';

        $this->sync([['paid_at' => '2026-12-09T10:00:00+05:30'] + $this->item($uuid, '2026-11-01')])->assertOk();

        $this->assertSame('2026-12-07 10:00:00', DB::table('payments')->where('local_uuid', $uuid)->value('paid_at'));
    }

    public function test_an_online_payment_sent_again_gives_the_same_receipt(): void
    {
        $uuid = '7f1c3a52-1111-4a6b-9a7e-000000000008';
        $payment = [
            'code' => 'SA10001', 'enrollment_id' => $this->enrollment, 'amount' => 2000, 'payment_month' => '2026-11-01',
            'mark_method' => 'manual_web', 'payment_method' => 'cash', 'local_uuid' => $uuid,
        ];

        $first = $this->actingAs($this->cashier)->postJson('/admin/new-payment/bulk-pay', ['payments' => [$payment]])->assertSuccessful();
        $again = $this->actingAs($this->cashier)->postJson('/admin/new-payment/bulk-pay', ['payments' => [$payment]])->assertSuccessful();

        $this->assertSame($first->json('data.payments.0.receipt_number'), $again->json('data.payments.0.receipt_number'));
        $this->assertSame(1, DB::table('payments')->where('local_uuid', $uuid)->count());

        // and offline after that (the answer was lost): saved already
        $this->assertSame('synced', $this->sync([$this->item($uuid, '2026-11-01')])->json('results.' . $uuid . '.status'));
    }

    public function test_payment_history_finds_the_offline_receipt(): void
    {
        $uuid = '7f1c3a52-1111-4a6b-9a7e-000000000009';
        $this->sync([$this->item($uuid, '2026-11-01', ['offline_receipt_no' => 'PC1-000077'])])->assertOk();

        $this->actingAs($this->cashier)->get('/admin/payment-history?search=PC1-000077&from=2026-12-01&to=2026-12-31')
            ->assertOk()->assertSee('PC1-000077');
    }
}
