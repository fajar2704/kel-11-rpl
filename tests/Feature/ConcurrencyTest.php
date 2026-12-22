<?php

namespace Tests\Feature;

use App\Models\Ticket;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** NFR-6 dengan proses dan koneksi basis data yang benar-benar terpisah. */
class ConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private function race(array $jobs): array
    {
        $now = now()->toIso8601String();
        $start = microtime(true) + 3.5; // waktu untuk memuat framework di semua proses
        $processes = [];
        foreach ($jobs as $job) {
            $file = tempnam(sys_get_temp_dir(), 'job');
            file_put_contents($file, json_encode($job + ['key' => Str::random(20)]));
            $p = new Process([PHP_BINARY, base_path('tests/worker.php'), $file, (string) $start, $now], base_path(), [
                'APP_ENV' => 'testing', 'DB_DATABASE' => config('database.connections.mysql.database'), 'CACHE_STORE' => 'array',
            ], null, 40);
            $p->start();
            $processes[] = [$p, $file];
        }

        return array_map(function ($pair) {
            [$p, $file] = $pair;
            $p->wait();
            unlink($file);
            $out = json_decode($p->getOutput(), true);
            $this->assertNotNull($out, $p->getOutput().$p->getErrorOutput());

            return $out;
        }, $processes);
    }

    public function test_sepuluh_pemesan_berebut_satu_slot(): void
    {
        $this->at('09:00');
        $clinic = $this->clinic(quota: 1);
        $staff = $this->staff($clinic);
        $jobs = [];
        for ($i = 0; $i < 10; $i++) {
            $jobs[] = $i % 3 === 0
                ? ['do' => 'walk-in', 'user' => $staff->id, 'clinic' => $clinic->id, 'identity' => ['nik' => "88000000000000$i$i", 'full_name' => "Loket $i", 'birth_date' => '1970-01-01']]
                : ['do' => 'book', 'user' => $this->patientUser()->id, 'clinic' => $clinic->id, 'date' => self::DAY];
        }
        $results = collect($this->race($jobs));
        $this->assertSame(1, $results->where('ok', true)->count());
        $this->assertSame(9, $results->where('code', 'QUOTA_FULL')->count());
        $this->assertSame(1, $this->day($clinic)->last_number);
        $this->assertIntegrity();
    }

    public function test_pasien_dan_kunci_yang_sama(): void
    {
        $this->at('09:00');
        $clinic = $this->clinic();
        $child = $this->patientUser('Anak Sama');
        $identity = ['nik' => $child->patient->nik, 'full_name' => 'Anak Sama', 'birth_date' => '1990-01-01'];
        $new = ['nik' => '7700000000000001', 'full_name' => 'Identitas Baru', 'birth_date' => '2001-01-01'];
        $staff = $this->staff($clinic);
        $repeat = ['do' => 'book', 'user' => $this->patientUser()->id, 'clinic' => $clinic->id, 'date' => self::DAY, 'key' => 'kunci-kirim-ulang'];
        $results = $this->race([
            ['do' => 'book', 'user' => $child->id, 'clinic' => $clinic->id, 'date' => self::DAY],
            ['do' => 'book', 'user' => $this->patientUser()->id, 'clinic' => $clinic->id, 'date' => self::DAY, 'family' => $identity],
            ['do' => 'walk-in', 'user' => $staff->id, 'clinic' => $clinic->id, 'identity' => $identity],
            ['do' => 'book', 'user' => $this->patientUser()->id, 'clinic' => $clinic->id, 'date' => self::DAY, 'family' => $new],
            ['do' => 'walk-in', 'user' => $staff->id, 'clinic' => $clinic->id, 'identity' => $new],
            $repeat, $repeat, $repeat,
        ]);
        $this->assertCount(1, array_filter(array_slice($results, 0, 3), fn ($r) => $r['ok']));
        $this->assertCount(1, array_filter(array_slice($results, 3, 2), fn ($r) => $r['ok']));
        $this->assertCount(1, array_unique(array_column(array_slice($results, 5), 'ticket_id')));
        $this->assertSame(3, Ticket::count());
        $this->assertIntegrity();
    }

    public function test_dua_petugas_memanggil_saat_pemesan_membatalkan(): void
    {
        $this->at('09:00');
        $clinic = $this->clinic();
        $staff = [$this->staff($clinic), $this->staff($clinic)];
        $owner = $this->patientUser();
        $this->book($owner, $clinic)->assertCreated();
        $this->book($this->patientUser(), $clinic)->assertCreated();
        $first = Ticket::where('queue_number', 1)->first();
        $revision = $this->day($clinic)->revision;
        [$cancel, $a, $b] = $this->race([
            ['do' => 'cancel', 'user' => $owner->id, 'ticket' => $first->id, 'version' => $first->version],
            ['do' => 'call', 'user' => $staff[0]->id, 'clinic' => $clinic->id, 'revision' => $revision],
            ['do' => 'call', 'user' => $staff[1]->id, 'clinic' => $clinic->id, 'revision' => $revision],
        ]);
        // Tepat satu yang menang; sisanya membawa versi atau revisi lama.
        $this->assertCount(1, array_filter([$cancel, $a, $b], fn ($r) => $r['ok']));
        foreach ([$cancel, $a, $b] as $r) {
            $this->assertTrue($r['ok'] || $r['code'] === 'STALE_STATE', json_encode($r));
        }
        $this->assertIntegrity();
    }
}
