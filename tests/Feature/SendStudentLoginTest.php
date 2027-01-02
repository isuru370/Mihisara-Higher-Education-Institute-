<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\StudentPortalLogin;
use App\Services\ParentHub\ParentHubService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Parent Hub code given by the hub, and the student page
 * "Send login details" button.
 */
class SendStudentLoginTest extends TestCase
{
    use RefreshDatabase;
    use OfflineFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOffline();
        AppSetting::flushCache();
        config([
            'app.url' => 'https://mihisaraeducation.nexorait.lk',
            'services.parent_hub.url' => 'https://hub.test/api/v1',
            'services.parent_hub.secret' => 'shared-secret',
            'services.parent_hub.app_link' => null,
            'services.institute.name' => 'Mihisara Higher Education Institute',
        ]);
    }

    public function test_register_institute_keeps_the_code_the_hub_gives(): void
    {
        Http::fake(['hub.test/*' => Http::response(['success' => true, 'data' => ['code' => 'INS0007']])]);

        $this->artisan('parenthub:register')->assertExitCode(0);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'register-institute')
            && $r['institute_code'] === null
            && $r['institute_name'] === 'Mihisara Higher Education Institute'
            && $r['api_url'] === 'https://mihisaraeducation.nexorait.lk');

        AppSetting::flushCache();
        $this->assertSame('INS0007', ParentHubService::savedCode());
    }

    public function test_send_login_details(): void
    {
        $sms = null;
        Http::fake(function (Request $r) use (&$sms) {
            if (str_contains($r->url(), 'hub.test')) {
                return Http::response(['success' => true]);
            }
            $sms = json_encode($r->data());

            return Http::response(['status_code' => 204]);
        });

        $this->actingAs($this->cashier)->post(route('admin.students.sendLogin', $this->student))
            ->assertSessionHas('success');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'register-student')
            && $r['api_url'] === 'https://mihisaraeducation.nexorait.lk' && $r['username'] === 'SA10001');

        $login = StudentPortalLogin::where('student_id', $this->student)->firstOrFail();
        preg_match('/Password: ([A-Z0-9]{8})/', stripcslashes((string) $sms), $m);
        $this->assertNotEmpty($m[1] ?? null);
        $this->assertTrue(Hash::check($m[1], $login->password));
        $this->assertStringNotContainsString('internaltest', (string) $sms);
    }

    public function test_hub_down_changes_nothing(): void
    {
        Http::fake(['hub.test/*' => Http::response('down', 500), '*' => Http::response(['status_code' => 204])]);

        $this->actingAs($this->cashier)->post(route('admin.students.sendLogin', $this->student))
            ->assertSessionHas('error');

        $this->assertFalse(StudentPortalLogin::where('student_id', $this->student)->exists());
    }
}
