<?php

namespace App\Domain\Reporting;

use App\Domain\Support\Clock;
use App\Domain\Support\Format;
use Illuminate\Support\Facades\DB;

/** Satu sumber angka untuk dasbor, laporan, dan ekspor (FR-34 sampai FR-36). */
final class ReportService
{
    /**
     * Setiap tiket masuk tepat satu dari completed, skipped, cancelled, day_closed, atau open.
     * expired adalah bagian dari skipped. Rata-rata tunggu memakai tiket Selesai yang memiliki
     * waktu check-in dan mulai layanan.
     */
    private const AGGREGATES = <<<'SQL'
        COUNT(*) AS issued,
        SUM(channel = 'online') AS online,
        SUM(status = 'completed') AS completed,
        SUM(status = 'skipped' AND NOT (status_detail <=> 'service_day_closed')) AS skipped,
        SUM(status_detail <=> 'expired') AS expired,
        SUM(status = 'cancelled') AS cancelled,
        SUM(status_detail <=> 'service_day_closed') AS day_closed,
        SUM(status IN ('waiting','called') AND status_detail IS NULL) AS open,
        SUM(ever_skipped) AS ever_skipped,
        SUM(status = 'completed' AND checked_in_at IS NOT NULL AND service_started_at IS NOT NULL) AS wait_samples,
        COALESCE(SUM(IF(status = 'completed' AND checked_in_at IS NOT NULL, TIMESTAMPDIFF(SECOND, checked_in_at, service_started_at), 0)), 0) AS wait_seconds
        SQL;

    /** @param 'day'|'month'|'year' $group */
    public function report(string $from, string $to, ?int $clinicId, string $group): array
    {
        $format = ['day' => '%Y-%m-%d', 'month' => '%Y-%m', 'year' => '%Y'][$group];
        $rows = DB::query()
            ->fromSub($this->tickets($from, $to, $clinicId), 't')
            ->selectRaw("DATE_FORMAT(visit_date, '$format') AS period, clinic_id, clinic_name, ".self::AGGREGATES)
            ->groupBy('period', 'clinic_id', 'clinic_name', 'sort_order')
            ->orderByDesc('period')->orderBy('sort_order')->orderBy('clinic_id')->get()
            ->map(fn ($r) => ['period' => $r->period, 'period_label' => $this->periodLabel($r->period, $group), 'clinic_id' => $r->clinic_id, 'clinic' => $r->clinic_name] + $this->numbers($r))
            ->all();
        $total = DB::query()->fromSub($this->tickets($from, $to, $clinicId), 't')->selectRaw(self::AGGREGATES)->first();

        return [
            'from' => $from, 'to' => $to, 'group' => $group, 'clinic_id' => $clinicId,
            'rows' => $rows, 'total' => $this->numbers($total),
            'generated_at' => Clock::now()->toIso8601ZuluString(),
        ];
    }

    private function tickets(string $from, string $to, ?int $clinicId)
    {
        return DB::table('tickets')
            ->join('service_days', 'service_days.id', '=', 'tickets.service_day_id')
            ->join('clinics', 'clinics.id', '=', 'service_days.clinic_id')
            ->whereBetween('visit_date', [$from, $to])
            ->when($clinicId, fn ($q) => $q->where('service_days.clinic_id', $clinicId))
            ->select('service_days.visit_date', 'service_days.clinic_id', 'clinics.name as clinic_name', 'clinics.sort_order',
                'tickets.channel', 'tickets.status', 'tickets.status_detail', 'tickets.checked_in_at', 'tickets.service_started_at')
            ->selectRaw("EXISTS (SELECT 1 FROM ticket_events e WHERE e.ticket_id = tickets.id AND e.type = 'skipped') AS ever_skipped");
    }

    private function numbers(object $r): array
    {
        $out = [];
        foreach (['issued', 'online', 'completed', 'skipped', 'expired', 'cancelled', 'day_closed', 'open', 'ever_skipped', 'wait_samples'] as $key) {
            $out[$key] = (int) $r->$key;
        }
        $out['avg_wait_minutes'] = $out['wait_samples'] ? round($r->wait_seconds / $out['wait_samples'] / 60, 1) : null;

        return $out;
    }

    private function periodLabel(string $period, string $group): string
    {
        return match ($group) {
            'day' => Format::date($period, false),
            'month' => Format::month($period),
            default => $period,
        };
    }
}
