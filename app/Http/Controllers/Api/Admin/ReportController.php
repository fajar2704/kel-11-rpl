<?php

namespace App\Http\Controllers\Api\Admin;

use App\Domain\Access\Audit;
use App\Domain\Calendar\CalendarService;
use App\Domain\Reporting\ReportExporter;
use App\Domain\Reporting\ReportService;
use App\Domain\Support\Clock;
use App\Domain\Support\DomainError;
use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\ServiceDay;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function __construct(private ReportService $reports) {}

    public function dashboard(Request $request, CalendarService $calendar)
    {
        $filter = $request->validate(['date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.Clock::tomorrow()], 'clinic_id' => ['nullable', 'integer', 'exists:clinics,id']]);
        $calendar->publish();
        $date = $filter['date'] ?? Clock::today();
        $clinicId = isset($filter['clinic_id']) ? (int) $filter['clinic_id'] : null;
        $report = $this->reports->report($date, $date, $clinicId, 'day');
        $numbers = collect($report['rows'])->keyBy('clinic_id');
        $empty = array_fill_keys(['issued', 'completed', 'skipped', 'expired', 'cancelled', 'day_closed', 'open', 'wait_samples'], 0) + ['avg_wait_minutes' => null];
        $days = ServiceDay::with('clinic')->where('visit_date', $date)->when($clinicId, fn ($q) => $q->where('clinic_id', $clinicId))->get()
            ->filter(fn ($d) => ! $d->clinic->archived_at || $numbers->has($d->clinic_id))->sortBy(fn ($d) => [$d->clinic->sort_order, $d->clinic_id])->values();

        return response()->json([
            'date' => $date, 'today' => Clock::today(), 'updated_at' => $report['generated_at'], 'total' => $report['total'],
            'clinics' => $days->map(fn (ServiceDay $d) => ['id' => $d->clinic_id, 'name' => $d->clinic->name, 'status' => $d->bookingStatus()[0], 'quota' => $d->quota]
                + ($numbers->get($d->clinic_id) ?? $empty)),
        ]);
    }

    public function index(Request $request)
    {
        return response()->json($this->reports->report(...$this->filters($request)));
    }

    public function export(Request $request, ReportExporter $exporter)
    {
        $format = $request->validate(['format' => ['required', 'in:pdf,xlsx,csv']])['format'];
        [$from, $to, $clinicId, $group] = $this->filters($request);
        $path = $exporter->write($this->reports->report($from, $to, $clinicId, $group), $clinicId ? Clinic::find($clinicId)->name : 'Semua poli', $format);
        Audit::record($this->user(), 'report.exported', 'clinic', $clinicId, compact('from', 'to', 'group', 'format'));

        return response()->download($path, "laporan-antrian-$from-sd-$to.$format", ['Content-Type' => [
            'pdf' => 'application/pdf', 'csv' => 'text/csv; charset=UTF-8',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ][$format]])->deleteFileAfterSend();
    }

    /** @return array{0:string,1:string,2:?int,3:string} */
    private function filters(Request $request): array
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d', 'after:2000-01-01'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', 'before:2100-01-01'],
            'clinic_id' => ['nullable', 'integer', 'exists:clinics,id'],
            'group' => ['nullable', 'in:day,month,year'],
        ]);
        $group = $data['group'] ?? 'day';
        if ($group === 'day' && CarbonImmutable::parse($data['from'])->diffInDays($data['to']) > 366) {
            throw new DomainError('RANGE_TOO_WIDE', 'Rentang laporan harian paling lama satu tahun. Pilih Bulanan atau Tahunan untuk rentang lebih panjang.', 422);
        }

        return [$data['from'], $data['to'], isset($data['clinic_id']) ? (int) $data['clinic_id'] : null, $group];
    }
}
