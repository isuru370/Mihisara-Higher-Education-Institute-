<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Offline payments in the mobile app: the same copy, changes, phone name
 * and sync as the web, with the app's token. No SMS for offline payments.
 */
class OfflineAppApiTest extends TestCase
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

    public function test_the_app_needs_its_token(): void
    {
        $this->getJson('/api/offline/status')->assertStatus(401);
        $this->getJson('/api/offline/pack')->assertStatus(401);
        $this->postJson('/api/offline/sync', [])->assertStatus(401);
    }

    public function test_the_app_gets_the_copy_status_and_changes(): void
    {
        Sanctum::actingAs($this->cashier);

        $pack = json_decode(gzdecode($this->get('/api/offline/pack')->assertOk()->getContent()), true);
        $this->assertSame(['SA10001'], array_keys($pack['students']));
        $this->assertStringNotContainsString('0711111111', json_encode($pack));

        $this->getJson('/api/offline/status')->assertOk()
            ->assertJson(['logged_in' => true, 'pack_version' => $pack['meta']['version'], 'open_problems' => 0]);

        $this->getJson('/api/offline/changes?since=' . urlencode($pack['meta']['version']))->assertOk()
            ->assertJsonStructure(['data' => ['paid', 'deleted'], 'server_time']);
    }

    public function test_a_phone_gets_a_name_and_sends_its_offline_payments_without_sms(): void
    {
        Sanctum::actingAs($this->cashier);
        // no SMS / notification for a payment taken without internet
        $this->mock(\App\Services\Notification\PaymentNotificationService::class)->shouldNotReceive('sendSuccess');

        $this->postJson('/api/offline/device', ['code' => 'ph1', 'claim' => 'phone-key'])->assertOk()->assertJson(['code' => 'PH1']);

        $uuid = '7f1c3a52-3333-4a6b-9a7e-000000000001';
        $result = $this->postJson('/api/offline/sync', ['items' => [[
            'id' => 'item-1', 'device' => 'PH1', 'paid_at' => '2026-12-07T09:30:00+05:30', 'user_id' => $this->cashier->id,
            'payments' => [[
                'local_uuid' => $uuid, 'offline_receipt_no' => 'PH1-000001', 'code' => 'SA10001',
                'enrollment_id' => $this->enrollment, 'amount' => 2000, 'payment_month' => '2026-11-01',
                'mark_method' => 'qr_mobile', 'payment_method' => 'cash',
            ]],
        ]]])->assertOk()->json('results.' . $uuid);

        $this->assertSame('synced', $result['status']);
        $payment = DB::table('payments')->where('local_uuid', $uuid)->first();
        $this->assertSame('PH1-000001', $payment->offline_receipt_no);
        $this->assertSame('qr_mobile', $payment->mark_method);
    }
}
