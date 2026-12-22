<?php

namespace App\Console\Commands;

use App\Domain\Support\Clock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Masa simpan identitas, tiket, audit, dan notifikasi menunggu keputusan D-09, jadi tidak dihapus di sini. */
class Bersihkan extends Command
{
    protected $signature = 'antrian:bersihkan';

    protected $description = 'Menghapus kunci idempotensi lebih dari 7 hari dan sesi yang sudah kedaluwarsa';

    public function handle(): int
    {
        $keys = DB::table('request_keys')->where('created_at', '<', Clock::now()->subDays(7))->delete();
        $sessions = DB::table('login_sessions')->where('last_interaction_at', '<', now()->subDay())->delete();
        DB::table('sessions')->where('last_activity', '<', now()->subDay()->timestamp)->delete();
        $this->info("Kunci dihapus: $keys. Sesi dihapus: $sessions.");

        return self::SUCCESS;
    }
}
