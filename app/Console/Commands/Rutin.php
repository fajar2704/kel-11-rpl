<?php

namespace App\Console\Commands;

use App\Domain\Calendar\CalendarService;
use App\Domain\Queue\QueueService;
use Illuminate\Console\Command;

class Rutin extends Command
{
    protected $signature = 'antrian:rutin';

    protected $description = 'Menutup hari lampau, menyiapkan hari ini dan besok, lalu mengevaluasi notifikasi giliran';

    public function handle(CalendarService $calendar, QueueService $queue): int
    {
        $closed = $queue->closePastDays();
        $created = $calendar->publish();
        $queue->evaluateOpenDays();
        $this->info("Hari ditutup: $closed. Hari diterbitkan: $created.");

        return self::SUCCESS;
    }
}
