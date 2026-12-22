<?php

namespace App\Domain\Queue;

use App\Domain\Support\Clock;
use App\Domain\Support\Format;
use App\Models\CurrentCall;
use App\Models\ServiceDay;
use App\Models\Ticket;
use Illuminate\Support\Facades\DB;

/** Bentuk JSON tiket. Tampilan pemesan dan petugas dipisah agar field yang keluar selalu eksplisit. */
final class TicketPresenter
{
    public const QR_PREFIX = 'AP1:';

    /** Riwayat: tanpa posisi langsung maupun QR. */
    public function summary(Ticket $t): array
    {
        $day = $t->serviceDay;

        return [
            'id' => $t->public_id,
            'number' => $t->label,
            'patient_name' => $t->patient->full_name,
            'clinic' => ['id' => $day->clinic_id, 'name' => $day->clinic->name],
            'visit_date' => $day->visit_date,
            'status' => $t->status,
            'status_detail' => $t->status_detail,
            'issued_at' => $t->issued_at->toIso8601ZuluString(),
            'version' => $t->version,
        ];
    }

    public function forOwner(Ticket $t): array
    {
        $day = $t->serviceDay;
        $waiting = $t->status === 'waiting' && ! $t->status_detail;
        $ahead = $waiting ? $this->ahead($t) : null;
        $now = Clock::now();
        $opened = $day->opensAt() && $now >= $day->opensAt();
        $active = ! $t->status_detail && in_array($t->status, ['waiting', 'called', 'skipped'], true);

        return $this->summary($t) + [
            'is_today' => $day->isToday(),
            'hours' => $day->hoursLabel(),
            'opens_at' => Format::hour($day->opens_at),
            'ahead' => $ahead,
            'estimated_wait_minutes' => $ahead === null ? null : $ahead * $day->avg_minutes,
            'estimate_basis' => $opened ? 'now' : 'opening',
            'current_number' => $day->isToday() ? CurrentCall::with('ticket')->find($day->id)?->ticket->label : null,
            'checked_in_at' => $t->checked_in_at?->toIso8601ZuluString(),
            'service_started' => $t->service_started_at !== null,
            'can_cancel' => $t->canBeCancelled(),
            'can_return' => $t->canReturn(),
            'notice' => $active ? $this->notice($day) : null,
            'qr_payload' => $active ? $this->qrPayload($t) : null,
        ];
    }

    private function notice(ServiceDay $day): ?string
    {
        return match (true) {
            $day->closure_scope !== null => "Jadwal berubah. Layanan ditutup pada tanggal ini: {$day->closure_reason}. Nomor Anda tetap tercatat; hubungi loket untuk kunjungan berikutnya.",
            $day->opens_at === null => 'Jadwal berubah. Poli tidak melayani pada tanggal ini. Hubungi loket untuk kunjungan berikutnya.',
            $day->paused_at !== null => 'Layanan sedang dijeda sementara. Nomor Anda tetap berlaku.',
            default => null,
        };
    }

    public function qrPayload(Ticket $t): string
    {
        return self::QR_PREFIX.DB::table('ticket_qr_tokens')->where('ticket_id', $t->id)->value('token');
    }

    /** Tiket Menunggu yang urutannya lebih awal, ditambah satu bila ada tiket lain yang sedang dipanggil. */
    public function ahead(Ticket $t): int
    {
        $before = Ticket::where('service_day_id', $t->service_day_id)->where('status', 'waiting')->whereNull('status_detail')
            ->where(fn ($q) => $q->where('priority_rank', '<', $t->priority_rank)
                ->orWhere(fn ($q) => $q->where('priority_rank', $t->priority_rank)->where('queue_order', '<', $t->queue_order)))
            ->count();

        return $before + (CurrentCall::whereKey($t->service_day_id)->where('ticket_id', '!=', $t->id)->exists() ? 1 : 0);
    }

    /** Nama, tanggal lahir, dan empat digit akhir NIK diperlukan petugas untuk memverifikasi identitas. */
    public function forStaff(Ticket $t): array
    {
        return [
            'id' => $t->public_id,
            'number' => $t->label,
            'patient_name' => $t->patient->full_name,
            'birth_date' => $t->patient->birth_date->toDateString(),
            'nik_hint' => substr($t->patient->nik, -4),
            'channel' => $t->channel,
            'status' => $t->status,
            'status_detail' => $t->status_detail,
            'priority' => $t->priority,
            'priority_label' => $t->priority ? Ticket::PRIORITIES[$t->priority] : null,
            'skip_count' => $t->skip_count,
            'recall_count' => $t->recall_count,
            'can_return' => $t->canReturn(),
            'checked_in_at' => $t->checked_in_at?->toIso8601ZuluString(),
            'cycle_started_at' => $t->cycle_started_at?->toIso8601ZuluString(),
            'skippable_at' => $t->status === 'called' ? $t->skippableAt()?->toIso8601ZuluString() : null,
            'service_started_at' => $t->service_started_at?->toIso8601ZuluString(),
            'completed_at' => $t->completed_at?->toIso8601ZuluString(),
            'version' => $t->version,
        ];
    }
}
