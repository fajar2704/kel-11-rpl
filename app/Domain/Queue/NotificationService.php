<?php

namespace App\Domain\Queue;

use App\Domain\Support\Clock;
use App\Models\ServiceDay;
use App\Models\Ticket;
use Illuminate\Support\Facades\DB;

/** Kotak masuk dalam aplikasi (FR-21, D-05). Kunci unik tiket, jenis, dan siklus mencegah duplikasi. */
final class NotificationService
{
    public function called(ServiceDay $day, Ticket $ticket): void
    {
        $this->push($ticket, 'called', $ticket->cycle, "Nomor {$ticket->label} dipanggil. Silakan menuju {$day->clinic->name} sekarang dan tunjukkan tiket Anda.");
    }

    /** Dievaluasi dalam transaksi setiap kali urutan berubah, dan setiap menit oleh penjadwal saat layanan dibuka. */
    public function evaluateNear(ServiceDay $day): void
    {
        if (! $day->isToday() || $day->ended_at || $day->closure_scope || ! $day->withinServiceHours()) {
            return;
        }
        $threshold = config('puskesmas.near_threshold');
        $busy = DB::table('current_calls')->where('service_day_id', $day->id)->exists() ? 1 : 0;
        $front = Ticket::where('service_day_id', $day->id)->where('status', 'waiting')->whereNull('status_detail')
            ->orderBy('priority_rank')->orderBy('queue_order')->limit($threshold + 1 - $busy)->get();
        foreach ($front as $index => $ticket) {
            $ahead = $index + $busy;
            $this->push($ticket, 'near', 0, $ahead === 0
                ? 'Anda berada di urutan berikutnya. Harap bersiap di ruang tunggu.'
                : "Tersisa $ahead antrian di depan Anda. Harap bersiap di ruang tunggu.");
        }
    }

    private function push(Ticket $ticket, string $type, int $cycle, string $message): void
    {
        if ($ticket->booked_by_user_id === null) {
            return;
        }
        DB::table('notifications')->insertOrIgnore([
            'user_id' => $ticket->booked_by_user_id, 'ticket_id' => $ticket->id, 'type' => $type,
            'cycle' => $cycle, 'message' => $message, 'created_at' => Clock::now(),
        ]);
    }
}
