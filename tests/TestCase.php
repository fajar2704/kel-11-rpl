<?php

namespace Tests;

use App\Domain\Calendar\CalendarService;
use App\Domain\Queue\QueueService;
use App\Models\Clinic;
use App\Models\Patient;
use App\Models\ServiceDay;
use App\Models\Ticket;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    /** Selasa, 12 Januari 2027. */
    protected const DAY = '2027-01-12';

    protected const NEXT = '2027-01-13';

    private static int $seq = 0;

    protected function at(string $time, string $date = self::DAY): void
    {
        $this->travelTo(CarbonImmutable::parse("$date $time", 'Asia/Jakarta')->utc());
    }

    protected function clinic(array $attributes = [], int $quota = 30, string $opens = '08:00', string $closes = '14:00'): Clinic
    {
        $n = ++self::$seq;
        $clinic = Clinic::create($attributes + ['prefix' => 'U', 'name' => "Poli Umum $n", 'avg_minutes' => 8, 'sort_order' => $n]);
        foreach (range(1, 7) as $weekday) {
            $clinic->schedules()->create(['weekday' => $weekday, 'opens_at' => "$opens:00", 'closes_at' => "$closes:00", 'quota' => $quota]);
        }
        app(CalendarService::class)->publish();

        return $clinic;
    }

    protected function patientUser(?string $name = null): User
    {
        $n = ++self::$seq;
        $patient = Patient::create(['nik' => sprintf('99%014d', $n), 'full_name' => $name ?? "Pasien Uji $n", 'birth_date' => '1990-01-01']);

        return User::create(['patient_id' => $patient->id, 'name' => $patient->full_name, 'login_phone' => sprintf('08%010d', $n), 'password_hash' => Hash::make('rahasia-uji'), 'role' => 'patient'])->fresh();
    }

    protected function staff(Clinic ...$clinics): User
    {
        $user = User::create(['name' => 'Petugas Uji', 'login_phone' => sprintf('08%010d', ++self::$seq), 'password_hash' => Hash::make('rahasia-uji'), 'role' => 'staff'])->fresh();
        $user->clinics()->sync(array_map(fn ($c) => $c->id, $clinics));

        return $user;
    }

    protected function admin(): User
    {
        return User::create(['name' => 'Admin Uji', 'login_phone' => sprintf('08%010d', ++self::$seq), 'password_hash' => Hash::make('rahasia-uji'), 'role' => 'admin'])->fresh();
    }

    protected function as(User $user): static
    {
        $id = Str::random(40);
        DB::table('login_sessions')->insert(['id' => $id, 'user_id' => $user->id, 'last_interaction_at' => now(), 'created_at' => now()]);

        return $this->actingAs($user->fresh())->withSession(['login_session' => $id]);
    }

    protected function send(User $user, string $method, string $path, array $body = [], ?string $key = null): TestResponse
    {
        return $this->as($user)->json($method, "/api/v1/$path", $body, ['Idempotency-Key' => $key ?? Str::random(20)]);
    }

    protected function book(User $user, Clinic $clinic, string $date = self::DAY, array $extra = ['visitor' => 'self'], ?string $key = null): TestResponse
    {
        return $this->send($user, 'POST', 'tickets', ['clinic_id' => $clinic->id, 'visit_date' => $date] + $extra, $key);
    }

    protected function family(string $nik, string $name = 'Anak Uji', string $birth = '2015-05-05'): array
    {
        return ['visitor' => 'family', 'consent' => true, 'family' => ['nik' => $nik, 'full_name' => $name, 'birth_date' => $birth]];
    }

    protected function day(Clinic $clinic, string $date = self::DAY): ServiceDay
    {
        return ServiceDay::with('clinic')->where('clinic_id', $clinic->id)->where('visit_date', $date)->firstOrFail();
    }

    protected function callNext(User $staff, Clinic $clinic): TestResponse
    {
        return $this->send($staff, 'POST', "staff/clinics/{$clinic->id}/call-next", ['expected_day_revision' => $this->day($clinic)->revision]);
    }

    protected function act(User $staff, string $ticketId, string $action, array $body = []): TestResponse
    {
        $version = Ticket::where('public_id', $ticketId)->value('version');

        return $this->send($staff, 'POST', "staff/tickets/$ticketId/$action", $body + ['expected_ticket_version' => $version]);
    }

    protected function queue(): QueueService
    {
        return app(QueueService::class);
    }

    /** Invarian NFR-6 yang harus berlaku setelah skenario apa pun. */
    protected function assertIntegrity(): void
    {
        foreach (ServiceDay::all() as $day) {
            $tickets = Ticket::where('service_day_id', $day->id)->get();
            $this->assertSame($tickets->count(), $day->last_number, 'penghitung nomor');
            $this->assertSame($tickets->count(), $tickets->unique('queue_number')->count(), 'nomor unik');
            $this->assertSame($tickets->where('status', '!=', 'cancelled')->count(), $day->used_slots, 'slot terpakai');
            $this->assertLessThanOrEqual($day->quota, $day->used_slots, 'kuota');
            $active = $tickets->filter(fn ($t) => ! $t->status_detail && in_array($t->status, ['waiting', 'called', 'skipped'], true));
            $this->assertEqualsCanonicalizing($active->pluck('id')->all(), DB::table('active_tickets')->where('service_day_id', $day->id)->pluck('ticket_id')->all(), 'tiket aktif');
            $this->assertSame($active->count(), $active->unique('patient_id')->count(), 'satu tiket aktif per pasien');
            $this->assertEqualsCanonicalizing($active->where('status', 'called')->pluck('id')->all(), DB::table('current_calls')->where('service_day_id', $day->id)->pluck('ticket_id')->all(), 'panggilan aktif');
        }
    }
}
