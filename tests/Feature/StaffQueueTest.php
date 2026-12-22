<?php

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Notification;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StaffQueueTest extends TestCase
{
    use RefreshDatabase;

    private Clinic $clinic;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('09:00');
        $this->clinic = $this->clinic();
        $this->staff = $this->staff($this->clinic);
    }

    protected function tearDown(): void
    {
        $this->assertIntegrity();
        parent::tearDown();
    }

    /** @return array<int, array{0:User, 1:string}> */
    private function line(int $n): array
    {
        return array_map(function () {
            $user = $this->patientUser();

            return [$user, $this->book($user, $this->clinic)->assertCreated()->json('id')];
        }, range(1, $n));
    }

    public function test_alur_layanan_lengkap(): void
    {
        [[$user, $id]] = $this->line(1);
        $qr = $this->as($user)->getJson("/api/v1/tickets/$id")->json('qr_payload');
        $path = "staff/clinics/{$this->clinic->id}/check-ins";

        $this->callNext($this->staff, $this->clinic)->assertOk()->assertJsonPath('ticket.number', 'U-001');
        $this->getJson('/api/v1/display')->assertJsonPath('clinics.0.number', 'U-001');
        $this->send($user, 'POST', "tickets/$id/cancel", ['expected_ticket_version' => 2])->assertStatus(409)->assertJson(['code' => 'INVALID_TRANSITION']);
        $this->act($this->staff, $id, 'start')->assertStatus(409); // belum check-in
        $this->send($this->staff, 'POST', $path, ['code' => $qr])->assertOk()->assertJson(['already_checked_in' => false]);
        $at = Ticket::first()->checked_in_at;
        $this->at('09:05');
        $this->send($this->staff, 'POST', $path, ['code' => 'u1'])->assertOk()->assertJson(['already_checked_in' => true]);
        $this->assertEquals($at, Ticket::first()->checked_in_at);

        $this->act($this->staff, $id, 'complete')->assertStatus(409); // belum mulai
        $this->act($this->staff, $id, 'start')->assertOk();
        $this->act($this->staff, $id, 'recall')->assertStatus(409);
        $this->at('09:12');
        $this->act($this->staff, $id, 'complete')->assertOk()->assertJsonPath('ticket.status', 'completed');
        $this->getJson('/api/v1/display')->assertJsonPath('clinics.0.number', null);
        $this->send($this->staff, 'POST', $path, ['code' => $qr])->assertStatus(409);
        $this->callNext($this->staff, $this->clinic)->assertOk()->assertJsonPath('ticket', null);
        $this->assertSame(['issued', 'called', 'checked_in', 'service_started', 'completed'], DB::table('ticket_events')->orderBy('id')->pluck('type')->all());
    }

    public function test_batas_15_menit_dan_hangus(): void
    {
        [[, $a], [, $b]] = $this->line(2);
        $this->callNext($this->staff, $this->clinic);
        $this->at('09:10');
        $this->act($this->staff, $a, 'recall')->assertOk()->assertJsonPath('ticket.recall_count', 1);
        $this->at('09:14:59');
        $this->act($this->staff, $a, 'skip')->assertStatus(409);
        $this->at('09:15:00');
        $this->act($this->staff, $a, 'skip')->assertOk()->assertJsonPath('ticket.status', 'skipped')->assertJsonPath('ticket.can_return', true)->assertJsonPath('called.number', 'U-002');

        $this->act($this->staff, $a, 'requeue')->assertOk()->assertJsonPath('ticket.status', 'waiting')->assertJsonPath('ticket.number', 'U-001');
        $owner = Ticket::where('public_id', $a)->first()->booked_by_user_id;
        $this->send(User::find($owner), 'POST', "tickets/$a/cancel", ['expected_ticket_version' => Ticket::where('public_id', $a)->value('version')])->assertStatus(409); // BR-4

        $this->at('09:30');
        $this->act($this->staff, $b, 'skip')->assertOk()->assertJsonPath('called.number', 'U-001');
        $this->at('09:45');
        $this->act($this->staff, $a, 'skip')->assertStatus(422)->assertJson(['code' => 'REASON_REQUIRED']); // sudah check-in saat kembali
        $this->act($this->staff, $a, 'skip', ['reason' => 'Tidak ada di ruang tunggu'])->assertOk()->assertJsonPath('ticket.status_detail', 'expired');
        $this->act($this->staff, $a, 'requeue')->assertStatus(409);
        $this->assertSame(2, $this->day($this->clinic)->used_slots);
    }

    public function test_prioritas_didahulukan_dan_tidak_publik(): void
    {
        $line = $this->line(4);
        [$user, $id] = $line[3];
        $this->act($this->staff, $id, 'priority', ['category' => 'pregnant'])->assertOk();
        $this->as($user)->getJson("/api/v1/tickets/$id")->assertJson(['ahead' => 0]);
        $this->as($line[0][0])->getJson("/api/v1/tickets/{$line[0][1]}")->assertJson(['ahead' => 1, 'estimated_wait_minutes' => 8]);
        $this->callNext($this->staff, $this->clinic)->assertJsonPath('ticket.number', 'U-004');
        $this->assertDatabaseHas('ticket_events', ['type' => 'priority_set', 'reason' => 'pregnant', 'actor_user_id' => $this->staff->id]);

        $display = $this->getJson('/api/v1/display');
        $this->assertSame(['visit_date', 'updated_at', 'clinics'], array_keys($display->json()));
        $this->assertSame(['name', 'number', 'called_at'], array_keys($display->json('clinics.0')));
    }

    public function test_dua_petugas_dengan_revisi_lama(): void
    {
        $this->line(2);
        $revision = $this->day($this->clinic)->revision;
        $call = fn () => $this->send($this->staff, 'POST', "staff/clinics/{$this->clinic->id}/call-next", ['expected_day_revision' => $revision]);
        $call()->assertOk();
        $call()->assertStatus(409)->assertJson(['code' => 'STALE_STATE']);
        $this->callNext($this->staff, $this->clinic)->assertStatus(409)->assertJson(['code' => 'INVALID_TRANSITION']);
    }

    public function test_notifikasi_tidak_ganda(): void
    {
        $line = $this->line(6);
        $types = fn (User $u) => Notification::where('user_id', $u->id)->orderBy('id')->pluck('type')->all();
        $this->assertSame(['near'], $types($line[3][0])); // tiga di depan
        $this->assertSame([], $types($line[4][0]));

        $this->callNext($this->staff, $this->clinic);
        $this->act($this->staff, $line[0][1], 'recall');
        $this->act($this->staff, $line[0][1], 'recall');
        $this->assertSame(['near', 'called'], $types($line[0][0]));
        $this->assertSame([], $types($line[4][0])); // tiga menunggu ditambah satu dipanggil

        $this->send($this->staff, 'POST', "staff/clinics/{$this->clinic->id}/check-ins", ['code' => 'U-001']);
        $this->act($this->staff, $line[0][1], 'start');
        $this->act($this->staff, $line[0][1], 'complete');
        $this->assertSame(['near'], $types($line[4][0]));
        $n = $this->as($line[0][0])->getJson('/api/v1/notifications')->assertJson(['unread' => 2])->json('data.0.id');
        $this->as($line[1][0])->patchJson("/api/v1/notifications/$n")->assertNotFound();
        $this->as($line[0][0])->patchJson("/api/v1/notifications/$n")->assertOk();
        $this->as($line[0][0])->getJson('/api/v1/notifications?count_only=1')->assertJson(['unread' => 1]);
    }

    public function test_notifikasi_hampir_tiba_menunggu_jam_buka(): void
    {
        $user = $this->patientUser();
        $this->book($user, $this->clinic, self::NEXT)->assertCreated();
        $this->at('07:59', self::NEXT);
        $this->artisan('antrian:rutin');
        $this->assertSame(0, Notification::count());
        $this->at('08:00', self::NEXT);
        $this->artisan('antrian:rutin');
        $this->artisan('antrian:rutin');
        $this->assertSame(1, Notification::where('type', 'near')->count());
    }

    public function test_jeda_menahan_tiket_dan_panggilan_baru(): void
    {
        [[, $a]] = $this->line(2);
        $this->callNext($this->staff, $this->clinic);
        $this->send($this->staff, 'POST', "staff/clinics/{$this->clinic->id}/check-ins", ['code' => 'U-1']);
        $this->act($this->staff, $a, 'start');
        $toggle = fn ($action) => $this->send($this->staff, 'POST', "staff/clinics/{$this->clinic->id}/$action", ['expected_day_revision' => $this->day($this->clinic)->revision, 'reason' => 'Dokter rapat']);
        $toggle('pause')->assertOk();
        $this->book($this->patientUser(), $this->clinic)->assertStatus(409)->assertJson(['code' => 'BOOKING_CLOSED']);
        $this->act($this->staff, $a, 'complete')->assertOk();
        $this->callNext($this->staff, $this->clinic)->assertStatus(409);
        $toggle('resume')->assertOk();
        $this->callNext($this->staff, $this->clinic)->assertOk()->assertJsonPath('ticket.number', 'U-002');
        $this->assertDatabaseHas('service_day_events', ['type' => 'pause', 'reason' => 'Dokter rapat']);
    }

    public function test_tutup_hari_dan_nomor_baru_esok(): void
    {
        [[, $a]] = $this->line(3);
        $this->callNext($this->staff, $this->clinic);
        $this->send($this->staff, 'POST', "staff/clinics/{$this->clinic->id}/check-ins", ['code' => 'U-1']);
        $this->act($this->staff, $a, 'start');
        $close = fn () => $this->send($this->staff, 'POST', "staff/clinics/{$this->clinic->id}/close-day", ['expected_day_revision' => $this->day($this->clinic)->revision, 'reason' => 'Jam layanan berakhir']);
        $close()->assertStatus(409);
        $this->act($this->staff, $a, 'complete');
        $close()->assertOk();
        $this->assertSame(2, Ticket::where('status', 'waiting')->where('status_detail', 'service_day_closed')->count());

        $this->at('08:00', self::NEXT);
        $this->book($this->patientUser(), $this->clinic, self::NEXT)->assertCreated()->assertJson(['number' => 'U-001']);
    }

    public function test_pergantian_tanggal_dan_tindak_lanjut(): void
    {
        [[, $a]] = $this->line(2);
        $this->callNext($this->staff, $this->clinic);
        $this->send($this->staff, 'POST', "staff/clinics/{$this->clinic->id}/check-ins", ['code' => 'U-1']);
        $this->act($this->staff, $a, 'start');
        $this->at('00:01', self::NEXT);
        $this->artisan('antrian:rutin');
        $this->getJson('/api/v1/display')->assertJsonPath('visit_date', self::NEXT)->assertJsonPath('clinics.0.number', null);
        $this->as($this->staff)->getJson("/api/v1/staff/clinics/{$this->clinic->id}/queue")->assertJsonPath('follow_ups.0.number', 'U-001');
        $this->act($this->staff, $a, 'complete')->assertOk();
        $this->as($this->staff)->getJson("/api/v1/staff/clinics/{$this->clinic->id}/queue")->assertJsonCount(0, 'follow_ups');
        $this->assertSame('service_day_closed', Ticket::where('queue_number', 2)->value('status_detail'));
    }

    public function test_panggilan_berhenti_saat_jam_berakhir(): void
    {
        [[, $a]] = $this->line(2);
        $this->at('13:50');
        $this->callNext($this->staff, $this->clinic)->assertOk();
        $this->at('14:05');
        $this->act($this->staff, $a, 'skip')->assertOk()->assertJsonPath('called', null);
        $this->callNext($this->staff, $this->clinic)->assertStatus(409);
    }

    public function test_akses_poli_di_luar_penugasan(): void
    {
        [[$patient, $id]] = $this->line(1);
        $other = $this->staff($this->clinic(['prefix' => 'G']));
        $this->as($other)->getJson("/api/v1/staff/clinics/{$this->clinic->id}/queue")->assertForbidden();
        $this->send($other, 'POST', "staff/clinics/{$this->clinic->id}/check-ins", ['code' => 'U-001'])->assertForbidden();
        $this->act($other, $id, 'priority', ['category' => 'elderly'])->assertForbidden();
        $this->as($patient)->getJson("/api/v1/staff/clinics/{$this->clinic->id}/queue")->assertForbidden();
        $this->as($this->admin())->getJson("/api/v1/staff/clinics/{$this->clinic->id}/queue")->assertForbidden(); // D-06
        // QR poli lain tidak membuka detail.
        $qr = $this->as($patient)->getJson("/api/v1/tickets/$id")->json('qr_payload');
        $r = $this->send($other, 'POST', 'staff/clinics/'.$other->clinics()->first()->id.'/check-ins', ['code' => $qr])->assertStatus(409)->assertJson(['code' => 'TICKET_CONTEXT_MISMATCH']);
        $this->assertStringNotContainsString($patient->name, $r->getContent());
    }
}
