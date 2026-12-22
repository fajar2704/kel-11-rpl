<?php

namespace Tests\Feature;

use App\Domain\Access\AccountService;
use App\Models\Clinic;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Satu uji untuk setiap ID pada docs/White_Box_Testing_Antrian_Puskesmas.docx. */
class WhiteBoxTest extends TestCase
{
    use RefreshDatabase;

    private Clinic $clinic;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('09:00');
        $this->clinic = $this->clinic(quota: 5);
        $this->staff = $this->staff($this->clinic);
    }

    protected function tearDown(): void
    {
        $this->assertIntegrity();
        parent::tearDown();
    }

    private function login(string $identifier, string $password = 'rahasia-uji')
    {
        return $this->postJson('/api/v1/auth/login', compact('identifier', 'password'));
    }

    private function ticket(?User $user = null): string
    {
        return $this->book($user ?? $this->patientUser(), $this->clinic)->assertCreated()->json('id');
    }

    private function find(string $id): Ticket
    {
        return Ticket::where('public_id', $id)->first();
    }

    private function checkIn(string $code)
    {
        return $this->send($this->staff, 'POST', "staff/clinics/{$this->clinic->id}/check-ins", ['code' => $code]);
    }

    private function dayAction(string $action, ?string $reason = null)
    {
        return $this->send($this->staff, 'POST', "staff/clinics/{$this->clinic->id}/$action", ['expected_day_revision' => $this->day($this->clinic)->revision, 'reason' => $reason]);
    }

    private function clinicBody(array $change = [], array $schedule = []): array
    {
        return $change + ['prefix' => 'U', 'name' => $this->clinic->name, 'avg_minutes' => 8, 'schedules' => array_map(
            fn ($d) => $schedule + ['weekday' => $d, 'opens_at' => '08:00', 'closes_at' => '14:00', 'quota' => 5], range(1, 7))];
    }

    // ---------------------------------------------------------------- 1. Autentikasi dan hak akses

    public function test_wb01_login_dengan_nik(): void
    {
        $this->login($this->patientUser()->patient->nik)->assertOk()->assertJson(['redirect' => '/tiket']);
        $this->assertDatabaseCount('login_sessions', 1);
    }

    public function test_wb02_login_dengan_nomor_hp_sesuai_peran(): void
    {
        $this->login($this->staff->login_phone)->assertOk()->assertJson(['redirect' => '/petugas']);
        $this->assertSame('/admin', app(AccountService::class)->attempt($this->admin()->login_phone, 'rahasia-uji')->homePath());
    }

    public function test_wb03_pengenal_tidak_terdaftar(): void
    {
        $this->login('089999999999')->assertStatus(422)->assertJson(['code' => 'INVALID_CREDENTIALS']);
        $this->assertDatabaseCount('login_sessions', 0);
    }

    public function test_wb04_sandi_salah_menambah_penghitung(): void
    {
        $this->login($this->staff->login_phone, 'salah')->assertStatus(422)->assertJson(['code' => 'INVALID_CREDENTIALS']);
        $this->assertSame(1, $this->staff->fresh()->failed_logins);
        $this->assertNull($this->staff->fresh()->locked_until);
    }

    public function test_wb05_kegagalan_kelima_mengunci(): void
    {
        foreach (range(1, 4) as $_) {
            $this->login($this->staff->login_phone, 'salah')->assertStatus(422);
        }
        $this->login($this->staff->login_phone, 'salah')->assertStatus(429)->assertJson(['code' => 'LOGIN_LOCKED']);
        $this->login($this->staff->login_phone)->assertStatus(429);
        $this->travel(15)->minutes();
        $this->login($this->staff->login_phone)->assertOk();
    }

    public function test_wb06_akun_nonaktif(): void
    {
        $this->staff->update(['status' => 'disabled']);
        $this->login($this->staff->login_phone)->assertStatus(403)->assertJson(['code' => 'ACCOUNT_DISABLED']);
        $this->assertDatabaseCount('login_sessions', 0);
    }

    public function test_wb07_percabangan_peran(): void
    {
        $this->getJson('/api/v1/admin/users')->assertStatus(401)->assertJson(['code' => 'UNAUTHENTICATED']);
        $this->send($this->patientUser(), 'GET', 'admin/users')->assertStatus(403)->assertJson(['code' => 'FORBIDDEN']);
        $this->send($this->admin(), 'GET', 'admin/users')->assertOk();
    }

    public function test_wb08_batas_sesi_menganggur(): void
    {
        $user = $this->patientUser();
        $this->as($user);
        $this->travel(30)->minutes();
        $this->getJson('/api/v1/tickets', ['X-Background-Poll' => '1'])->assertOk();
        $this->travel(1)->seconds();
        $this->getJson('/api/v1/tickets', ['X-Background-Poll' => '1'])->assertStatus(401);
        $this->assertDatabaseCount('login_sessions', 0);
    }

    // ---------------------------------------------------------------- 2. Pemesanan dan kuota

    public function test_wb09_pemesanan_normal(): void
    {
        $this->book($this->patientUser(), $this->clinic)->assertCreated()->assertJson(['number' => 'U-001', 'status' => 'waiting']);
        $day = $this->day($this->clinic);
        $this->assertSame([1, 4], [$day->used_slots, $day->remaining()]);
    }

    public function test_wb10_kuota_habis(): void
    {
        foreach (range(1, 5) as $_) {
            $this->ticket();
        }
        $this->book($this->patientUser(), $this->clinic)->assertStatus(409)->assertJson(['code' => 'QUOTA_FULL']);
        $this->assertSame(5, $this->day($this->clinic)->used_slots);
    }

    public function test_wb11_tanggal_di_luar_jangkauan(): void
    {
        foreach (['2027-01-11', '2027-01-14'] as $date) {
            $this->book($this->patientUser(), $this->clinic, $date)->assertStatus(422)->assertJson(['code' => 'INVALID_DATE']);
        }
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_wb12_batas_jam_pemesanan(): void
    {
        $this->at('13:00:00');
        $this->ticket();
        $this->at('13:00:01');
        $this->book($this->patientUser(), $this->clinic)->assertStatus(409)->assertJson(['code' => 'BOOKING_CLOSED']);
    }

    public function test_wb13_tiket_aktif_ganda(): void
    {
        $this->ticket($user = $this->patientUser());
        $this->book($user, $this->clinic)->assertStatus(409)->assertJson(['code' => 'ACTIVE_TICKET_EXISTS']);
        $this->assertSame(1, $this->day($this->clinic)->used_slots);
    }

    public function test_wb14_idempotensi(): void
    {
        $user = $this->patientUser();
        $id = $this->book($user, $this->clinic, key: 'kunci-uji-01')->assertCreated()->json('id');
        $this->book($user, $this->clinic, key: 'kunci-uji-01')->assertCreated()->assertJson(['id' => $id]);
        $this->book($user, $this->clinic, self::NEXT, key: 'kunci-uji-01')->assertStatus(409)->assertJson(['code' => 'IDEMPOTENCY_KEY_REUSED']);
        $this->assertDatabaseCount('tickets', 1);
    }

    public function test_wb15_pembatalan_mengembalikan_kuota(): void
    {
        $id = $this->ticket($user = $this->patientUser());
        $this->send($user, 'POST', "tickets/$id/cancel", ['expected_ticket_version' => 1])->assertOk()->assertJson(['status' => 'cancelled']);
        $this->assertSame(0, $this->day($this->clinic)->used_slots);
        $this->assertDatabaseCount('active_tickets', 0);
    }

    public function test_wb16_pembatalan_setelah_dipanggil(): void
    {
        $id = $this->ticket($user = $this->patientUser());
        $this->callNext($this->staff, $this->clinic)->assertOk();
        $this->send($user, 'POST', "tickets/$id/cancel", ['expected_ticket_version' => 2])->assertStatus(409)->assertJson(['code' => 'INVALID_TRANSITION']);
        $this->assertSame('called', $this->find($id)->status);
    }

    // ---------------------------------------------------------------- 3. Pemanggilan dan pelayanan

    public function test_wb17_prioritas_dipanggil_lebih_dulu(): void
    {
        $this->ticket();
        $second = $this->ticket();
        $this->act($this->staff, $second, 'priority', ['category' => 'elderly'])->assertOk();
        $this->callNext($this->staff, $this->clinic)->assertOk()->assertJsonPath('ticket.number', 'U-002');
        $this->assertDatabaseCount('current_calls', 1);
    }

    public function test_wb18_masih_ada_panggilan_aktif(): void
    {
        $this->ticket();
        $this->ticket();
        $this->callNext($this->staff, $this->clinic)->assertOk();
        $this->callNext($this->staff, $this->clinic)->assertStatus(409)->assertJson(['code' => 'INVALID_TRANSITION']);
        $this->assertSame(1, Ticket::where('status', 'called')->count());
    }

    public function test_wb19_revisi_usang(): void
    {
        $this->ticket();
        $old = $this->day($this->clinic)->revision;
        $this->ticket();
        $this->send($this->staff, 'POST', "staff/clinics/{$this->clinic->id}/call-next", ['expected_day_revision' => $old])->assertStatus(409)->assertJson(['code' => 'STALE_STATE']);
        $this->assertDatabaseCount('current_calls', 0);
    }

    public function test_wb20_mulai_tanpa_check_in(): void
    {
        $id = $this->ticket();
        $this->callNext($this->staff, $this->clinic);
        $this->act($this->staff, $id, 'start')->assertStatus(409)->assertJson(['code' => 'INVALID_TRANSITION']);
        $this->assertNull($this->find($id)->service_started_at);
    }

    public function test_wb21_mulai_lalu_selesai(): void
    {
        $id = $this->ticket();
        $this->checkIn('U-001')->assertOk();
        $this->callNext($this->staff, $this->clinic);
        $this->act($this->staff, $id, 'complete')->assertStatus(409); // cabang service_started_at kosong
        $this->act($this->staff, $id, 'start')->assertOk();
        $this->act($this->staff, $id, 'complete')->assertOk()->assertJsonPath('ticket.status', 'completed');
        $this->assertDatabaseCount('current_calls', 0);
        $this->assertDatabaseCount('active_tickets', 0);
    }

    public function test_wb22_batas_lewati_15_menit(): void
    {
        $first = $this->ticket();
        $this->ticket();
        $this->callNext($this->staff, $this->clinic);
        $this->at('09:14:59');
        $this->act($this->staff, $first, 'skip')->assertStatus(409)->assertJson(['code' => 'INVALID_TRANSITION']);
        $this->at('09:15:00');
        $this->act($this->staff, $first, 'skip')->assertOk()->assertJsonPath('ticket.status', 'skipped')->assertJsonPath('called.number', 'U-002');
    }

    public function test_wb23_dilewati_dua_kali_hangus(): void
    {
        $id = $this->ticket();
        $this->callNext($this->staff, $this->clinic);
        $this->at('09:15');
        $this->act($this->staff, $id, 'skip')->assertOk();
        $this->act($this->staff, $id, 'requeue')->assertOk();
        $this->callNext($this->staff, $this->clinic);
        $this->at('09:30');
        $this->act($this->staff, $id, 'skip', ['reason' => 'Tidak ada di ruang tunggu'])->assertOk()->assertJsonPath('ticket.status_detail', 'expired');
        $this->act($this->staff, $id, 'requeue')->assertStatus(409);
    }

    public function test_wb24_kembali_ke_akhir_antrian(): void
    {
        $first = $this->ticket();
        $this->ticket();
        $this->ticket();
        $this->callNext($this->staff, $this->clinic);
        $this->at('09:15');
        $this->act($this->staff, $first, 'skip')->assertOk();
        $this->act($this->staff, $first, 'requeue')->assertOk()->assertJsonPath('ticket.status', 'waiting')->assertJsonPath('ticket.number', 'U-001');
        $this->assertSame($first, Ticket::where('status', 'waiting')->orderByDesc('queue_order')->first()->public_id);
    }

    public function test_wb25_poli_dijeda(): void
    {
        $this->ticket();
        $this->dayAction('pause', 'Istirahat')->assertOk();
        $this->callNext($this->staff, $this->clinic)->assertStatus(409)->assertJson(['code' => 'BOOKING_CLOSED']);
        $this->book($this->patientUser(), $this->clinic)->assertStatus(409);
        $this->dayAction('resume')->assertOk();
        $this->callNext($this->staff, $this->clinic)->assertOk();
    }

    // ---------------------------------------------------------------- 4. Poli, penutupan, dan laporan

    public function test_wb26_kuota_di_bawah_terpakai(): void
    {
        $this->ticket();
        $this->ticket();
        $this->send($this->admin(), 'PUT', "admin/clinics/{$this->clinic->id}", $this->clinicBody(schedule: ['quota' => 1]))->assertStatus(422)->assertJson(['code' => 'QUOTA_BELOW_USED']);
        $this->assertSame(5, $this->day($this->clinic)->quota);
        $this->send($this->admin(), 'PUT', "admin/clinics/{$this->clinic->id}", $this->clinicBody(schedule: ['quota' => 2]))->assertOk();
        $this->send($this->admin(), 'PUT', "admin/clinics/{$this->clinic->id}", $this->clinicBody(schedule: ['quota' => -1]))->assertStatus(422);
    }

    public function test_wb27_perubahan_jadwal_butuh_konfirmasi(): void
    {
        $this->ticket();
        $body = $this->clinicBody(schedule: ['closes_at' => '13:00']);
        $this->send($this->admin(), 'PUT', "admin/clinics/{$this->clinic->id}", $body)->assertStatus(409)->assertJson(['code' => 'CONFIRMATION_REQUIRED', 'affected_tickets' => 1]);
        $this->assertSame('14:00:00', $this->day($this->clinic)->closes_at);
        $this->send($this->admin(), 'PUT', "admin/clinics/{$this->clinic->id}", $body + ['confirm' => true])->assertOk();
        $this->assertSame('13:00:00', $this->day($this->clinic)->closes_at);
        $this->assertDatabaseHas('notifications', ['type' => 'schedule_changed']);
    }

    public function test_wb28_hapus_atau_arsip_poli(): void
    {
        $empty = $this->clinic(['prefix' => 'Z']);
        $this->ticket();
        $this->send($this->admin(), 'DELETE', "admin/clinics/{$empty->id}")->assertOk()->assertJson(['archived' => false]);
        $this->assertDatabaseMissing('clinics', ['id' => $empty->id]);
        $this->send($this->admin(), 'DELETE', "admin/clinics/{$this->clinic->id}")->assertOk()->assertJson(['archived' => true]);
        $this->assertNotNull($this->clinic->fresh()->archived_at);
        $this->assertDatabaseCount('tickets', 1);
    }

    public function test_wb29_status_libur_dan_tutup(): void
    {
        $admin = $this->admin();
        $close = fn ($clinicId) => $this->send($admin, 'POST', 'admin/closures', ['date' => self::NEXT, 'clinic_id' => $clinicId, 'reason' => 'Uji penutupan'])->assertCreated()->json('id');
        $status = fn () => $this->day($this->clinic, self::NEXT)->bookingStatus()[0];
        $one = $close($this->clinic->id);
        $this->assertSame('closed', $status());
        $all = $close(null);
        $this->assertSame('holiday', $status());
        foreach ([$one, $all] as $id) {
            $this->send($admin, 'DELETE', "admin/closures/$id")->assertOk();
        }
        $this->assertSame('open', $status());
    }

    public function test_wb30_rata_rata_tunggu(): void
    {
        $id = $this->ticket();
        $report = fn () => $this->send($this->admin(), 'GET', 'admin/reports?from='.self::DAY.'&to='.self::DAY)->assertOk();
        $this->assertNull($report()->json('total.avg_wait_minutes'));
        $this->checkIn('U-001');
        $this->callNext($this->staff, $this->clinic);
        $this->at('09:12');
        $this->act($this->staff, $id, 'start')->assertOk();
        $this->act($this->staff, $id, 'complete')->assertOk();
        $this->assertEquals([12.0, 1, 1], [$report()->json('total.avg_wait_minutes'), $report()->json('total.wait_samples'), $report()->json('total.completed')]);
    }

    public function test_wb31_ekspor_kosong_dan_terisi(): void
    {
        $csv = fn () => $this->send($this->admin(), 'GET', 'admin/reports/export?format=csv&from='.self::DAY.'&to='.self::DAY)->assertOk()->assertDownload()->getFile()->getContent();
        $this->assertStringContainsString('Tiket terbit', $csv());
        $this->assertStringNotContainsString($this->clinic->name, $csv());
        $this->ticket();
        $this->assertStringContainsString($this->clinic->name, $csv());
    }
}
