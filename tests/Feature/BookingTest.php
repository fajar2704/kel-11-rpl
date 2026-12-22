<?php

namespace Tests\Feature;

use App\Models\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BookingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('09:00');
    }

    protected function tearDown(): void
    {
        $this->assertIntegrity();
        parent::tearDown();
    }

    public function test_tiket_terbit_berurutan_dengan_estimasi(): void
    {
        $clinic = $this->clinic();
        $this->book($this->patientUser(), $clinic)->assertCreated()->assertJson(['number' => 'U-001', 'ahead' => 0, 'status' => 'waiting', 'version' => 1]);
        $this->book($this->patientUser(), $clinic)->assertJson(['number' => 'U-002']);
        $r = $this->book($user = $this->patientUser(), $clinic);
        $r->assertJson(['number' => 'U-003', 'ahead' => 2, 'estimated_wait_minutes' => 16, 'patient_name' => $user->name]);
        $this->assertStringStartsWith('AP1:', $r->json('qr_payload'));
        $this->as($user)->get("/api/v1/tickets/{$r->json('id')}/qr.svg")->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
        $this->assertStringNotContainsString($user->patient->nik, $r->getContent());
    }

    public function test_hanya_hari_ini_dan_besok(): void
    {
        $clinic = $this->clinic();
        $user = $this->patientUser();
        foreach (['2027-01-11', '2027-01-14'] as $date) {
            $this->book($user, $clinic, $date)->assertStatus(422)->assertJson(['code' => 'INVALID_DATE']);
        }
        $this->book($user, $clinic, self::NEXT)->assertCreated()->assertJson(['is_today' => false, 'estimate_basis' => 'opening']);
        $this->getJson('/api/v1/clinics?date=2027-01-14')->assertStatus(422);
    }

    /** BR-3: tepat pada batas diterima, satu detik sesudahnya ditolak. Loket sampai sebelum jam tutup. */
    public function test_batas_waktu_online_dan_loket(): void
    {
        $clinic = $this->clinic();
        $staff = $this->staff($clinic);
        $walkIn = fn ($nik) => $this->send($staff, 'POST', "staff/clinics/{$clinic->id}/walk-ins", ['nik' => $nik, 'full_name' => 'Pasien Loket', 'birth_date' => '1980-02-02']);

        $this->at('07:59:59');
        $walkIn('1111111111111110')->assertStatus(409)->assertJson(['code' => 'BOOKING_CLOSED']);
        $this->at('13:00:00');
        $this->book($this->patientUser(), $clinic)->assertCreated();
        $this->at('13:00:01');
        $this->book($this->patientUser(), $clinic)->assertStatus(409)->assertJson(['code' => 'BOOKING_CLOSED']);
        $this->getJson('/api/v1/clinics')->assertJsonPath('clinics.0.status', 'closed')->assertJsonPath('clinics.0.reason', 'Pendaftaran online ditutup. Pelayanan sampai 14.00.');
        $this->at('13:59:59');
        $walkIn('1111111111111111')->assertCreated()->assertJsonPath('ticket.number', 'U-002');
        $this->at('14:00:00');
        $walkIn('1111111111111112')->assertStatus(409);
    }

    public function test_pemesanan_besok_dibuka_tengah_malam(): void
    {
        $clinic = $this->clinic();
        $this->at('23:59:59');
        $this->book($this->patientUser(), $clinic, '2027-01-14')->assertStatus(422);
        $this->at('00:00:00', self::NEXT);
        $this->artisan('antrian:rutin');
        $this->book($this->patientUser(), $clinic, '2027-01-14')->assertCreated()->assertJson(['number' => 'U-001']);
    }

    public function test_kuota_dan_pembatalan(): void
    {
        $clinic = $this->clinic(quota: 1);
        $first = $this->patientUser();
        $id = $this->book($first, $clinic)->json('id');
        $this->book($second = $this->patientUser(), $clinic)->assertStatus(409)->assertJson(['code' => 'QUOTA_FULL', 'alternative_date' => self::NEXT]);
        $this->getJson('/api/v1/clinics')->assertJsonPath('clinics.0.status', 'full')->assertJsonPath('clinics.0.remaining', 0);

        $this->send($second, 'POST', "tickets/$id/cancel", ['expected_ticket_version' => 1])->assertNotFound();
        $this->send($first, 'POST', "tickets/$id/cancel", ['expected_ticket_version' => 9])->assertStatus(409)->assertJson(['code' => 'STALE_STATE']);
        $this->send($first, 'POST', "tickets/$id/cancel", ['expected_ticket_version' => 1])->assertOk()->assertJson(['status' => 'cancelled', 'qr_payload' => null]);
        $this->getJson('/api/v1/clinics')->assertJsonPath('clinics.0.remaining', 1);
        $this->book($second, $clinic)->assertCreated()->assertJson(['number' => 'U-002']);
        $this->as($first)->getJson('/api/v1/tickets')->assertJsonPath('data.0.status', 'cancelled');
    }

    public function test_satu_tiket_aktif_lintas_akun_dan_loket(): void
    {
        $clinic = $this->clinic();
        $child = $this->patientUser('Budi Kecil');
        $parent = $this->patientUser();
        $as = $this->family($child->patient->nik, ' budi  KECIL ', '1990-01-01');
        $this->book($parent, $clinic, extra: $as)->assertCreated()->assertJson(['patient_name' => 'Budi Kecil']);

        $r = $this->book($child, $clinic)->assertStatus(409)->assertJson(['code' => 'ACTIVE_TICKET_EXISTS']);
        $this->assertStringNotContainsString('U-001', $r->getContent());
        $r->assertJsonMissingPath('ticket_id');
        $this->send($this->staff($clinic), 'POST', "staff/clinics/{$clinic->id}/walk-ins", ['nik' => $child->patient->nik, 'full_name' => 'Budi Kecil', 'birth_date' => '1990-01-01'])
            ->assertStatus(409)->assertJson(['code' => 'ACTIVE_TICKET_EXISTS']);
        // Pemesan yang sama diarahkan ke tiketnya; poli lain tetap boleh.
        $this->book($parent, $clinic, extra: $as)->assertJsonStructure(['ticket_id']);
        $this->book($child, $this->clinic(['prefix' => 'G']))->assertCreated();
        // Tiket keluarga hanya tampil pada akun pemesan.
        $this->as($child)->getJson('/api/v1/tickets')->assertJsonCount(1, 'data');
    }

    public function test_identitas_tidak_cocok_tidak_membuka_data(): void
    {
        $clinic = $this->clinic();
        $other = $this->patientUser('Nama Rahasia');
        $r = $this->book($this->patientUser(), $clinic, extra: $this->family($other->patient->nik, 'Tebakan'))->assertStatus(409)->assertJson(['code' => 'IDENTITY_MISMATCH']);
        $this->assertStringNotContainsString('Rahasia', $r->getContent());
    }

    public function test_idempotensi(): void
    {
        $clinic = $this->clinic();
        $user = $this->patientUser();
        $id = $this->book($user, $clinic, key: 'kunci-yang-sama')->json('id');
        $this->book($user, $clinic, key: 'kunci-yang-sama')->assertCreated()->assertJson(['id' => $id]);
        $this->book($user, $clinic, self::NEXT, key: 'kunci-yang-sama')->assertStatus(409)->assertJson(['code' => 'IDEMPOTENCY_KEY_REUSED']);
        $this->book($user, $clinic, key: 'x')->assertStatus(422)->assertJson(['code' => 'IDEMPOTENCY_KEY_REQUIRED']);
        $this->assertDatabaseCount('tickets', 1);

        // Pembatalan yang diulang mengembalikan hasil lama walaupun versinya sudah berubah.
        $cancel = fn () => $this->send($user, 'POST', "tickets/$id/cancel", ['expected_ticket_version' => 1], 'kunci-pembatalan');
        $cancel()->assertOk();
        $cancel()->assertOk()->assertJson(['status' => 'cancelled']);
    }

    public function test_kegagalan_tidak_menghabiskan_kuota_atau_membuat_identitas(): void
    {
        $clinic = $this->clinic(quota: 1);
        $this->book($this->patientUser(), $clinic)->assertCreated();
        $this->book($this->patientUser(), $clinic, extra: $this->family('3333333333333333'))->assertStatus(409);
        $this->assertFalse(Patient::where('nik', '3333333333333333')->exists());
    }

    public function test_validasi_keluarga_dan_markup_ditampilkan_sebagai_data(): void
    {
        $clinic = $this->clinic();
        $user = $this->patientUser();
        // Semua kolom yang salah dilaporkan sekaligus, bukan satu per satu.
        $this->assertEqualsCanonicalizing(['family.nik', 'family.full_name', 'family.birth_date', 'consent'], array_keys($this->book($user, $clinic, extra: ['visitor' => 'family'])->assertStatus(422)->json('errors')));
        $this->book($user, $clinic, extra: $this->family('123'))->assertStatus(422)->assertJsonPath('errors', ['family.nik' => ['NIK harus terdiri dari 16 digit angka.']]);
        $name = "O'Brien \"<script>alert(1)</script>";
        $this->book($user, $clinic, extra: $this->family('4444444444444444', $name))->assertCreated()->assertJson(['patient_name' => $name]);
    }

    public function test_status_libur_tutup_penuh_buka(): void
    {
        $clinic = $this->clinic(quota: 0);
        $status = fn () => $this->getJson('/api/v1/clinics')->json('clinics.0.status');
        $this->assertSame('full', $status());
        DB::table('service_days')->update(['paused_at' => now()]);
        $this->assertSame('closed', $status());
        DB::table('service_days')->update(['closure_scope' => 'global', 'closure_reason' => 'Libur']);
        $this->assertSame('holiday', $status());
    }
}
