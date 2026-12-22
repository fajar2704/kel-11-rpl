<?php

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('09:00');
        $this->admin = $this->admin();
    }

    private function payload(Clinic $c, array $change = [], array $schedule = []): array
    {
        return $change + ['prefix' => $c->prefix, 'name' => $c->name, 'avg_minutes' => $c->avg_minutes,
            'schedules' => array_map(fn ($d) => $schedule + ['weekday' => $d, 'opens_at' => '08:00', 'closes_at' => '14:00', 'quota' => 30], range(1, 7))];
    }

    public function test_kelola_poli(): void
    {
        $r = $this->send($this->admin, 'POST', 'admin/clinics', ['prefix' => 'g', 'name' => 'Poli Gigi', 'avg_minutes' => 12, 'schedules' => [['weekday' => 2, 'opens_at' => '08:00', 'closes_at' => '13:00', 'quota' => 20]]])->assertCreated();
        $this->getJson('/api/v1/clinics')->assertJsonPath('clinics.0.remaining', 20)->assertJsonPath('clinics.0.hours', '08.00 – 13.00 WIB');
        $this->getJson('/api/v1/clinics?date='.self::NEXT)->assertJsonPath('clinics.0.status', 'closed');
        $this->send($this->admin, 'DELETE', "admin/clinics/{$r->json('id')}")->assertJson(['archived' => false]);

        $clinic = $this->clinic();
        $this->book($this->patientUser(), $clinic)->assertCreated();
        $this->send($this->admin, 'DELETE', "admin/clinics/{$clinic->id}")->assertJson(['archived' => true]);
        $this->getJson('/api/v1/clinics')->assertJsonCount(0, 'clinics');
        $this->book($this->patientUser(), $clinic)->assertStatus(409);
        $this->send($this->admin, 'POST', "admin/clinics/{$clinic->id}/restore")->assertOk();
        $this->book($this->patientUser(), $clinic)->assertCreated()->assertJson(['number' => 'U-002']);
    }

    public function test_perubahan_kuota_jam_dan_awalan(): void
    {
        $clinic = $this->clinic();
        $user = $this->patientUser();
        $this->book($user, $clinic);
        $this->book($this->patientUser(), $clinic);
        $put = fn ($p) => $this->send($this->admin, 'PUT', "admin/clinics/{$clinic->id}", $p);

        $put($this->payload($clinic, schedule: ['quota' => 1]))->assertStatus(422)->assertJson(['code' => 'QUOTA_BELOW_USED']);
        $this->assertSame(30, $this->day($clinic)->quota); // seluruh perubahan dibatalkan
        $put($this->payload($clinic, schedule: ['quota' => 2]))->assertOk();
        $this->getJson('/api/v1/clinics')->assertJsonPath('clinics.0.status', 'full');

        $put($this->payload($clinic, schedule: ['closes_at' => '12:00']))->assertStatus(409)->assertJson(['code' => 'CONFIRMATION_REQUIRED', 'affected_tickets' => 2]);
        $put($this->payload($clinic, ['confirm' => true], ['closes_at' => '12:00']))->assertOk()->assertJson(['affected_tickets' => 2]);
        $this->assertSame('12:00:00', $this->day($clinic)->closes_at);
        $this->assertSame(1, Notification::where('user_id', $user->id)->where('type', 'schedule_changed')->count());

        $put($this->payload($clinic, ['prefix' => 'UM'], ['closes_at' => '12:00']))->assertOk();
        $this->assertSame('U', $this->day($clinic)->prefix); // hari yang sudah menerbitkan nomor
        $this->assertSame('UM', $this->day($clinic, self::NEXT)->prefix);
    }

    public function test_penutupan_dan_libur(): void
    {
        $clinic = $this->clinic();
        $user = $this->patientUser();
        $id = $this->book($user, $clinic, self::NEXT)->json('id');
        $body = ['date' => self::NEXT, 'clinic_id' => null, 'reason' => 'Libur daerah'];
        $this->send($this->admin, 'GET', 'admin/closures/impact?date='.self::NEXT)->assertJson(['affected_tickets' => 1]);
        $this->send($this->admin, 'POST', 'admin/closures', $body)->assertStatus(409)->assertJson(['code' => 'CONFIRMATION_REQUIRED']);
        $this->assertDatabaseCount('service_closures', 0);
        $closure = $this->send($this->admin, 'POST', 'admin/closures', $body + ['confirm' => true])->assertCreated()->json('id');

        $this->getJson('/api/v1/clinics?date='.self::NEXT)->assertJsonPath('clinics.0.status', 'holiday');
        $this->book($this->patientUser(), $clinic, self::NEXT)->assertStatus(409)->assertJson(['code' => 'BOOKING_CLOSED', 'alternative_date' => self::DAY]);
        $this->as($user)->getJson("/api/v1/tickets/$id")->assertJson(['status' => 'waiting'])->assertJsonPath('notice', fn ($n) => str_contains($n, 'Libur daerah'));

        $this->send($this->admin, 'DELETE', "admin/closures/$closure")->assertOk();
        $this->getJson('/api/v1/clinics?date='.self::NEXT)->assertJsonPath('clinics.0.status', 'open');
        $this->assertIntegrity();
    }

    public function test_dasbor_laporan_dan_ekspor_konsisten(): void
    {
        $clinic = $this->clinic();
        $staff = $this->staff($clinic);
        $ids = [];
        foreach (range(1, 5) as $_) {
            $ids[] = $this->book($last = $this->patientUser(), $clinic)->json('id');
        }
        $this->send($last, 'POST', "tickets/{$ids[4]}/cancel", ['expected_ticket_version' => 1]);
        $this->callNext($staff, $clinic);
        $this->send($staff, 'POST', "staff/clinics/{$clinic->id}/check-ins", ['code' => 'U-1']);
        $this->at('09:10');
        $this->act($staff, $ids[0], 'start');
        $this->act($staff, $ids[0], 'complete');
        $this->callNext($staff, $clinic);
        $this->at('09:25');
        $this->act($staff, $ids[1], 'skip');
        $this->send($staff, 'POST', "staff/clinics/{$clinic->id}/close-day", ['expected_day_revision' => $this->day($clinic)->revision, 'reason' => 'Selesai']);

        $expect = ['issued' => 5, 'completed' => 1, 'cancelled' => 1, 'day_closed' => 3, 'skipped' => 0, 'open' => 0, 'ever_skipped' => 1, 'wait_samples' => 1, 'avg_wait_minutes' => 10];
        $this->as($this->admin)->getJson('/api/v1/admin/dashboard')->assertJson(['total' => $expect]);
        foreach (['day' => '12 Januari 2027', 'month' => 'Januari 2027', 'year' => '2027'] as $group => $label) {
            $this->as($this->admin)->getJson("/api/v1/admin/reports?from=2027-01-01&to=2027-12-31&group=$group")
                ->assertJson(['total' => $expect])->assertJsonPath('rows.0.period_label', $label)->assertJsonPath('rows.0.issued', 5);
        }
        $this->as($this->admin)->getJson('/api/v1/admin/reports?from=2027-01-01&to=2027-01-11')->assertJsonCount(0, 'rows')->assertJsonPath('total.avg_wait_minutes', null);
        $this->as($this->admin)->getJson('/api/v1/admin/reports?from=2027-02-01&to=2027-01-11')->assertStatus(422);

        foreach (['pdf' => '%PDF', 'xlsx' => 'PK', 'csv' => "\xEF\xBB\xBF"] as $format => $magic) {
            $r = $this->as($this->admin)->get("/api/v1/admin/reports/export?from=2027-01-01&to=2027-12-31&format=$format")->assertOk();
            $body = file_get_contents($r->baseResponse->getFile()->getPathname());
            $this->assertStringStartsWith($magic, $body);
            if ($format === 'csv') {
                $this->assertStringContainsString('Total,,5,1,0,0,1,3,0,10,1,5,1', $body);
            }
        }
        $this->assertSame(3, DB::table('admin_audit_events')->where('action', 'report.exported')->count());
        $this->assertIntegrity();
    }

    public function test_kelola_akun_petugas(): void
    {
        $clinic = $this->clinic();
        $r = $this->send($this->admin, 'POST', 'admin/users', ['role' => 'staff', 'name' => 'Petugas Baru', 'phone' => '081299990000', 'clinic_ids' => [$clinic->id]])->assertCreated();
        $staff = User::find($r->json('id'));
        $this->assertTrue($staff->worksAt($clinic->id) && $staff->must_change_password);
        $this->send($this->admin, 'PUT', "admin/users/{$staff->id}", ['name' => 'Petugas Baru', 'phone' => '081299990000', 'clinic_ids' => []])->assertOk();
        $this->assertFalse($staff->fresh()->worksAt($clinic->id));
        $this->as($staff);
        $this->send($this->admin, 'POST', "admin/users/{$staff->id}/disable")->assertJson(['status' => 'disabled']);
        $this->assertSame(0, DB::table('login_sessions')->where('user_id', $staff->id)->count());
        $this->as($this->admin)->getJson('/api/v1/admin/users?role=staff&q=petugas')->assertJsonCount(1, 'data');
        $nik = $this->patientUser()->patient->nik;
        $this->assertStringNotContainsString($nik, $this->as($this->admin)->getJson("/api/v1/admin/users?q=$nik")->assertJsonCount(1, 'data')->getContent());
    }
}
