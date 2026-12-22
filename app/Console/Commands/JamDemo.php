<?php

namespace App\Console\Commands;

use App\Domain\Support\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class JamDemo extends Command
{
    protected $signature = 'demo:jam {jam : HH:MM, +menit untuk memajukan, atau asli}';

    protected $description = 'Menggeser jam antrian pada APP_ENV=local untuk mencoba alur di luar jam layanan';

    public function handle(): int
    {
        if (! app()->environment('local')) {
            $this->error('Hanya tersedia pada APP_ENV=local.');

            return self::FAILURE;
        }
        $value = $this->argument('jam');
        $real = CarbonImmutable::now(Clock::zone());
        if ($value === 'asli') {
            $offset = 0;
        } elseif (preg_match('/^\+(\d{1,4})$/', $value, $m)) {
            $offset = Clock::offset() + (int) $m[1] * 60;
        } elseif (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value)) {
            $offset = (int) $real->diffInSeconds($real->setTimeFromTimeString($value));
        } else {
            $this->error('Gunakan HH:MM, +menit, atau asli.');

            return self::FAILURE;
        }
        file_put_contents(Clock::offsetFile(), json_encode(['offset' => $offset]));
        $this->info('Jam antrian sekarang: '.$real->addSeconds($offset)->format('Y-m-d H:i').' '.config('puskesmas.timezone_label'));

        return self::SUCCESS;
    }
}
