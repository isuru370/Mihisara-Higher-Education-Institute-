<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Offline attendance (mobile app): the copy has today's classes and who
 * is marked; marks taken without internet are saved with their time and
 * staff member, once; a cancelled class waits for the admin.
 */
class OfflineAttendanceTest extends TestCase
{
    use RefreshDatabase;
    use OfflineFixture;

    private int $schedule;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOffline();

        $enrollment = DB::table('student_class_enrollments')->find($this->enrollment);
        $this->schedule = DB::table('class_schedules')->insertGetId([
            'student_class_id' => $enrollment->student_class_id, 'class_category_fee_id' => $enrollment->class_category_fee_id,
            'class_date' => '2026-12-07', 'start_time' => '09:00:00', 'end_time' => '11:00:00',
            'day_of_week' => 'monday', 'status' => 'scheduled', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Sanctum::actingAs($this->cashier);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        File::deleteDirectory(storage_path('app/offline'));
        parent::tearDown();
    }

    private function mark(string $uuid, array $extra = [])
    {
        return $this->postJson('/api/offline/attendance', ['items' => [$extra + [
            'local_uuid' => $uuid, 'code' => 'SA10001', 'class_schedule_id' => $this->schedule,
            'attended_at' => '2026-12-07T08:40:00+05:30', 'mark_method' => 'qr_mobile',
            'user_id' => $this->cashier->id, 'device' => 'PH1',
        ]]]);
    }

    public function test_the_copy_has_todays_classes_and_who_is_marked(): void
    {
        $pack = json_decode(gzdecode($this->get('/api/offline/pack')->assertOk()->getContent()), true);

        $this->assertCount(1, $pack['schedules']);
        $this->assertSame($this->schedule, $pack['schedules'][0]['id']);
        $this->assertSame('Maths 10', $pack['schedules'][0]['class']['class_name']);
        $this->assertSame('2026-12-07', $pack['schedules'][0]['class_date']);
        $this->assertSame([], (array) $pack['attended']);

        $this->mark('7f1c3a52-4444-4a6b-9a7e-000000000001')->assertOk();
        $changes = $this->getJson('/api/offline/changes?since=' . urlencode($pack['meta']['version']))->json('data');
        $this->assertSame([['student_id' => $this->student, 'class_schedule_id' => $this->schedule]], $changes['attended']);
        $this->assertCount(1, $changes['schedules']);
    }

    public function test_a_mark_without_internet_is_saved_with_its_time_and_staff_once(): void
    {
        $uuid = '7f1c3a52-4444-4a6b-9a7e-000000000002';

        $this->assertSame('synced', $this->mark($uuid)->assertOk()->json('results.' . $uuid . '.status'));
        $this->assertSame('synced', $this->mark($uuid)->json('results.' . $uuid . '.status'));

        $rows = DB::table('student_attendances')->where('student_id', $this->student)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('2026-12-07 08:40:00', $rows[0]->attended_at);
        $this->assertSame($this->cashier->id, (int) $rows[0]->marked_by);
        $this->assertSame($this->enrollment, (int) $rows[0]->student_class_enrollment_id);
        $this->assertStringContainsString('PH1', $rows[0]->note);
    }

    public function test_marked_on_another_device_is_fine(): void
    {
        $this->mark('7f1c3a52-4444-4a6b-9a7e-000000000003')->assertOk();

        $uuid = '7f1c3a52-4444-4a6b-9a7e-000000000004';
        $this->assertSame('synced', $this->mark($uuid, ['device' => 'PH2'])->json('results.' . $uuid . '.status'));
        $this->assertSame(1, DB::table('student_attendances')->count());
        $this->assertSame(0, DB::table('offline_payment_conflicts')->count());
    }

    public function test_a_cancelled_class_waits_for_the_admin(): void
    {
        DB::table('class_schedules')->where('id', $this->schedule)->update(['status' => 'cancelled']);
        $uuid = '7f1c3a52-4444-4a6b-9a7e-000000000005';

        $result = $this->mark($uuid)->json('results.' . $uuid);

        $this->assertSame('conflict', $result['status']);
        $this->assertSame('The class on 07 Dec 2026 was cancelled.', $result['message']);
        $conflict = DB::table('offline_payment_conflicts')->first();
        $this->assertSame('attendance', $conflict->type);
        $this->assertSame($this->schedule, (int) $conflict->class_schedule_id);
        $this->assertSame(0, DB::table('student_attendances')->count());

        // the page shows it, with "done" only
        $this->actingAs($this->cashier)->get('/admin/payment-sync-problems')->assertOk()
            ->assertSee('Attendance')->assertSee('was cancelled')->assertDontSee('data-pay="', false);
        $this->actingAs($this->cashier)->postJson('/admin/payment-sync-problems/' . $conflict->id . '/pay-month', ['month' => '2026-12'])
            ->assertStatus(422);
    }
}
