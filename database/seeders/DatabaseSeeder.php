<?php

namespace Database\Seeders;

use App\Domain\Calendar\CalendarService;
use App\Domain\Queue\QueueService;
use App\Domain\Support\Clock;
use App\Models\Clinic;
use App\Models\Patient;
use App\Models\ServiceClosure;
use App\Models\ServiceDay;
use App\Models\Ticket;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/** Data sintetis untuk mencoba aplikasi. Semua NIK, nama, dan nomor HP adalah rekaan. */
class DatabaseSeeder extends Seeder
{
    public const PASSWORD = 'antrian123';

    private const NAMES = ['Budi Santoso', 'Dewi Lestari', 'Ahmad Fauzi', 'Rahmawati', 'Joko Prasetyo', 'Nur Hidayah', 'Agus Setiawan', 'Sri Wahyuni', 'Hendra Gunawan', 'Maya Sari', 'Eko Nugroho', 'Lina Marlina', 'Yusuf Ibrahim', 'Tuti Alawiyah', 'Bambang Susilo', 'Ratna Dewi'];

    public function run(CalendarService $calendar, QueueService $queue): void
    {
        DB::transaction(fn () => $this->seed($calendar, $queue)); // satu commit, jauh lebih cepat
    }

    private function seed(CalendarService $calendar, QueueService $queue): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('Data demo hanya untuk APP_ENV=local.');
        }
        mt_srand(27);
        $clinics = $this->clinics();
        [$patients, $siti, $rina] = $this->people($clinics);

        $christmas = CarbonImmutable::parse(Clock::today())->setDate((int) substr(Clock::today(), 0, 4), 12, 25);
        ServiceClosure::create(['closure_date' => $christmas->toDateString(), 'clinic_id' => null, 'reason' => 'Hari Natal']);

        $this->history($clinics, $patients, $siti, $rina);
        $calendar->publish();
        $this->today($clinics, $patients, $siti, $rina);
        $queue->evaluateOpenDays();
    }

    private function clinics(): array
    {
        $everyday = range(1, 6);
        $out = [];
        foreach ([
            ['U', 'Poli Umum', 'Pemeriksaan kesehatan umum untuk dewasa.', 7, '07:30', '14:00', 70, $everyday],
            ['G', 'Poli Gigi', 'Pemeriksaan dan perawatan gigi serta mulut.', 12, '08:00', '13:00', 35, $everyday],
            ['K', 'Poli KIA & KB', 'Kesehatan ibu dan anak serta keluarga berencana.', 10, '07:30', '12:00', 12, $everyday],
            ['L', 'Poli Lansia', 'Layanan kesehatan untuk usia 60 tahun ke atas.', 8, '07:30', '12:00', 35, $everyday],
            ['A', 'Poli Anak', 'Pemeriksaan kesehatan bayi dan anak.', 10, '08:00', '11:30', 25, $everyday],
            ['Z', 'Poli Gizi', 'Konsultasi gizi. Jadwal khusus Rabu dan Jumat.', 15, '08:00', '11:00', 12, [3, 5]],
        ] as $i => [$prefix, $name, $description, $avg, $opens, $closes, $quota, $weekdays]) {
            $clinic = Clinic::create(['prefix' => $prefix, 'name' => $name, 'description' => $description, 'avg_minutes' => $avg, 'sort_order' => $i + 1]);
            foreach ($weekdays as $weekday) {
                $clinic->schedules()->create(['weekday' => $weekday, 'opens_at' => "$opens:00", 'closes_at' => "$closes:00", 'quota' => $quota]);
            }
            $out[$prefix] = $clinic;
        }

        return $out;
    }

    private function people(array $clinics): array
    {
        $hash = Hash::make(self::PASSWORD);
        User::create(['name' => 'Admin Puskesmas', 'login_phone' => '081200000001', 'password_hash' => $hash, 'role' => 'admin']);
        $rina = User::create(['name' => 'Rina Kartika', 'login_phone' => '081200000002', 'password_hash' => $hash, 'role' => 'staff']);
        $rina->clinics()->sync([$clinics['U']->id, $clinics['L']->id, $clinics['K']->id]);
        $dedi = User::create(['name' => 'Dedi Kurniawan', 'login_phone' => '081200000003', 'password_hash' => $hash, 'role' => 'staff']);
        $dedi->clinics()->sync([$clinics['G']->id]);

        $sitiPatient = Patient::create(['nik' => '9900000000000001', 'full_name' => 'Siti Aminah', 'birth_date' => '1992-06-05', 'sex' => 'P', 'phone' => '081200000010', 'address' => 'Jl. Contoh No. 1']);
        $siti = User::create(['patient_id' => $sitiPatient->id, 'name' => 'Siti Aminah', 'login_phone' => '081200000010', 'password_hash' => $hash, 'role' => 'patient']);

        $patients = [];
        for ($i = 0; $i < 60; $i++) {
            $patients[] = Patient::create([
                'nik' => sprintf('99000000000001%02d', $i),
                'full_name' => self::NAMES[$i % 16].($i >= 16 ? ' '.chr(65 + intdiv($i, 16)) : ''),
                'birth_date' => sprintf('%d-%02d-%02d', 1950 + ($i * 7) % 60, 1 + $i % 12, 1 + $i % 28),
            ]);
        }

        return [$patients, $siti, $rina];
    }

    private function history(array $clinics, array $patients, User $siti, User $rina): void
    {
        for ($back = 45; $back >= 1; $back--) {
            $date = CarbonImmutable::parse(Clock::today())->subDays($back);
            foreach ($clinics as $prefix => $clinic) {
                $s = $clinic->schedules()->where('weekday', $date->isoWeekday())->first();
                if (! $s) {
                    continue;
                }
                $day = ServiceDay::create([
                    'clinic_id' => $clinic->id, 'visit_date' => $date->toDateString(), 'opens_at' => $s->opens_at, 'closes_at' => $s->closes_at,
                    'prefix' => $prefix, 'avg_minutes' => $clinic->avg_minutes, 'quota' => $s->quota,
                    'ended_at' => Clock::at($date->toDateString(), $s->closes_at), 'end_reason' => 'Jam layanan berakhir',
                ]);
                $count = mt_rand(4, min(16, $s->quota));
                for ($n = 1; $n <= $count; $n++) {
                    $roll = mt_rand(1, 100);
                    $kind = match (true) {
                        $roll <= 80 => 'completed', $roll <= 88 => 'cancelled', $roll <= 95 => 'expired', default => 'day_closed'
                    };
                    $own = $n === 3 && $back % 11 === 0 && $prefix === 'U';
                    $this->ticket($day, $own ? $siti->patient : $patients[($n * 3 + $back) % 60], $n, $kind, $own ? $siti : null, $rina);
                }
            }
        }
    }

    /** Antrian berjalan menyerupai contoh pada desain: satu panggilan aktif, sisanya menunggu. */
    private function today(array $clinics, array $patients, User $siti, User $rina): void
    {
        $plan = [
            'U' => ['completed', 'completed', 'completed', 'skipped', 'completed', 'called', 'arrived', 'waiting', 'SITI', 'waiting', 'arrived'],
            'G' => ['completed', 'called', 'waiting', 'waiting'],
            'K' => ['completed', 'completed', 'called', ...array_fill(0, 9, 'waiting')],
            'L' => ['completed', 'called', 'arrived', 'waiting'],
        ];
        foreach ($plan as $prefix => $kinds) {
            $day = ServiceDay::where('clinic_id', $clinics[$prefix]->id)->where('visit_date', Clock::today())->first();
            if ($day->opens_at === null) {
                continue; // Minggu
            }
            foreach ($kinds as $i => $kind) {
                $own = $kind === 'SITI';
                $this->ticket($day, $own ? $siti->patient : $patients[$i + ord($prefix) % 7 * 5], $i + 1, $own ? 'waiting' : $kind, $own ? $siti : null, $rina);
            }
        }
    }

    private function ticket(ServiceDay $day, Patient $patient, int $n, string $kind, ?User $booker, User $staff): void
    {
        $opens = $day->opensAt();
        $called = $day->isToday() ? $opens->addMinutes(8 * $n) : $opens->addMinutes(18 * $n);
        if ($kind === 'called') {
            $called = Clock::now()->subMinutes(4)->max($opens);
        }
        $arrived = $called->subMinutes(mt_rand(8, 30));
        $started = $called->addMinute();
        $online = $booker !== null || $n % 3 !== 0;
        $base = [
            'public_id' => (string) Str::ulid(), 'service_day_id' => $day->id, 'patient_id' => $patient->id,
            'booked_by_user_id' => $booker?->id, 'created_by_user_id' => $booker->id ?? $staff->id, 'channel' => $online ? 'online' : 'counter',
            'queue_number' => $n, 'queue_order' => $n, 'label' => sprintf('%s-%03d', $day->prefix, $n), 'issued_at' => $opens->subHours(12)->addMinutes($n * 5),
        ];
        $first = ['cycle' => 1, 'first_called_at' => $called, 'cycle_started_at' => $called, 'last_called_at' => $called];
        $ticket = Ticket::create($base + match ($kind) {
            'completed' => $first + ['status' => 'completed', 'checked_in_at' => $arrived, 'service_started_at' => $started, 'completed_at' => $started->addMinutes(max(2, $day->avg_minutes - 2 + $n % 4))],
            'cancelled' => ['status' => 'cancelled', 'cancelled_at' => $opens],
            'expired' => ['cycle' => 2] + $first + ['status' => 'skipped', 'status_detail' => 'expired', 'skip_count' => 2, 'ended_at' => $called->addMinutes(40), 'end_reason' => 'Dilewati dua kali'],
            'day_closed' => ['status' => 'waiting', 'status_detail' => 'service_day_closed', 'ended_at' => $day->ended_at, 'end_reason' => $day->end_reason],
            'skipped' => $first + ['status' => 'skipped', 'skip_count' => 1],
            'called' => $first + ['status' => 'called', 'checked_in_at' => $arrived],
            'arrived' => ['status' => 'waiting', 'checked_in_at' => Clock::now()->subMinutes(5)],
            default => ['status' => 'waiting'],
        });
        DB::table('ticket_qr_tokens')->insert(['ticket_id' => $ticket->id, 'token' => Str::random(40)]);
        if (in_array($kind, ['skipped', 'expired'], true)) {
            DB::table('ticket_events')->insert(['ticket_id' => $ticket->id, 'type' => 'skipped', 'actor_user_id' => $staff->id, 'from_status' => 'called', 'to_status' => 'skipped', 'created_at' => $called->addMinutes(15)]);
        }
        if (in_array($kind, ['waiting', 'arrived', 'called', 'skipped'], true)) {
            DB::table('active_tickets')->insert(['ticket_id' => $ticket->id, 'service_day_id' => $day->id, 'patient_id' => $patient->id]);
        }
        if ($kind === 'called') {
            DB::table('current_calls')->insert(['service_day_id' => $day->id, 'ticket_id' => $ticket->id, 'called_at' => $called]);
        }
        $day->update(['last_number' => $n, 'last_queue_order' => $n, 'used_slots' => $day->used_slots + ($kind === 'cancelled' ? 0 : 1)]);
    }
}
