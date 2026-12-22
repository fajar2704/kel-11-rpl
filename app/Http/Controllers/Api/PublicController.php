<?php

namespace App\Http\Controllers\Api;

use App\Domain\Calendar\CalendarService;
use App\Domain\Support\Clock;
use App\Domain\Support\DomainError;
use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\ServiceDay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PublicController extends Controller
{
    public function clinics(Request $request, CalendarService $calendar)
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $date = $request->query('date', Clock::today());
        if (! in_array($date, [Clock::today(), Clock::tomorrow()], true)) {
            throw new DomainError('INVALID_DATE', 'Tanggal kunjungan hanya hari ini atau besok.', 422);
        }
        $calendar->publish();
        $days = ServiceDay::with('clinic')->where('visit_date', $date)->get()->keyBy('clinic_id');
        $clinics = Clinic::active()->get()->map(function (Clinic $c) use ($days) {
            $day = $days->get($c->id);
            [$status, $reason] = $day?->bookingStatus() ?? ['closed', 'Jadwal untuk tanggal ini belum tersedia.'];

            return [
                'id' => $c->id, 'name' => $c->name, 'description' => $c->description,
                'hours' => $day?->hoursLabel(), 'status' => $status, 'reason' => $reason,
                'remaining' => $day?->remaining() ?? 0,
            ];
        });

        return response()->json([
            'date' => $date, 'today' => Clock::today(), 'tomorrow' => Clock::tomorrow(),
            'clinics' => $clinics, 'updated_at' => Clock::now()->toIso8601ZuluString(),
        ]);
    }

    /** Daftar field publik dibatasi pada nama poli, nomor, dan waktu (NFR-14). */
    public function display()
    {
        $today = Clock::today();
        $clinics = DB::table('clinics')
            ->leftJoin('service_days', fn ($j) => $j->on('service_days.clinic_id', '=', 'clinics.id')->where('service_days.visit_date', $today))
            ->leftJoin('current_calls', 'current_calls.service_day_id', '=', 'service_days.id')
            ->leftJoin('tickets', 'tickets.id', '=', 'current_calls.ticket_id')
            ->where(fn ($q) => $q->whereNull('clinics.archived_at')->orWhereNotNull('current_calls.ticket_id'))
            ->orderBy('clinics.sort_order')->orderBy('clinics.id')
            ->get(['clinics.name', 'tickets.label as number', 'current_calls.called_at'])
            ->map(fn ($r) => [
                'name' => $r->name, 'number' => $r->number,
                'called_at' => $r->called_at ? str_replace(' ', 'T', $r->called_at).'Z' : null,
            ]);

        return response()->json(['visit_date' => $today, 'updated_at' => Clock::now()->toIso8601ZuluString(), 'clinics' => $clinics]);
    }
}
