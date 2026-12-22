<?php

namespace App\Domain\Calendar;

use App\Domain\Support\Clock;
use App\Domain\Support\DomainError;
use App\Domain\Support\Format;
use App\Models\Clinic;
use App\Models\ServiceClosure;
use App\Models\ServiceDay;
use App\Models\Ticket;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Menerbitkan hari layanan dan menerapkan perubahan jadwal.
 *
 * Urutan penguncian: calendar_lock, lalu service_days menurut ID. Pemesanan hanya
 * mengunci service_days, sehingga hasilnya mengikuti urutan commit.
 */
final class CalendarService
{
    public function lock(): void
    {
        DB::table('calendar_lock')->where('id', 1)->lockForUpdate()->first();
    }

    /** Menyiapkan hari ini dan besok untuk semua poli aktif. Aman dipanggil berulang. */
    public function publish(): int
    {
        $dates = [Clock::today(), Clock::tomorrow()];
        $clinics = Clinic::active()->count();
        $published = ServiceDay::whereIn('visit_date', $dates)
            ->whereHas('clinic', fn ($q) => $q->whereNull('archived_at'))->count();
        if ($published >= $clinics * count($dates)) {
            return 0;
        }

        return DB::transaction(function () use ($dates) {
            $this->lock();
            $created = 0;
            foreach (Clinic::active()->with('schedules')->get() as $clinic) {
                foreach ($dates as $date) {
                    if (! ServiceDay::where('clinic_id', $clinic->id)->where('visit_date', $date)->exists()) {
                        ServiceDay::create(['clinic_id' => $clinic->id, 'visit_date' => $date] + $this->effective($clinic, $date));
                        $created++;
                    }
                }
            }

            return $created;
        }, 3);
    }

    /** Aturan yang berlaku untuk satu poli pada satu tanggal. */
    public function effective(Clinic $clinic, string $date): array
    {
        $schedule = $clinic->schedules->firstWhere('weekday', CarbonImmutable::parse($date)->isoWeekday());
        $closure = ServiceClosure::where('closure_date', $date)
            ->where(fn ($q) => $q->whereNull('clinic_id')->orWhere('clinic_id', $clinic->id))
            ->orderByRaw('clinic_id IS NOT NULL')->orderBy('id')->first();

        return [
            'opens_at' => $schedule?->opens_at,
            'closes_at' => $schedule?->closes_at,
            'quota' => $schedule->quota ?? 0,
            'avg_minutes' => $clinic->avg_minutes,
            'prefix' => $clinic->prefix,
            'closure_scope' => $closure ? ($closure->clinic_id ? 'clinic' : 'global') : null,
            'closure_reason' => $closure?->reason,
        ];
    }

    /** Hari yang sudah terbit dan masih bisa dipengaruhi perubahan aturan, terkunci menurut ID. */
    private function lockedDays(?int $clinicId, ?string $date = null): Collection
    {
        return ServiceDay::with('clinic.schedules')
            ->where('visit_date', '>=', Clock::today())->whereNull('ended_at')
            ->when($clinicId, fn ($q) => $q->where('clinic_id', $clinicId))
            ->when($date, fn ($q) => $q->where('visit_date', $date))
            ->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * Menerapkan aturan terbaru ke hari yang sudah terbit. Panggil di dalam transaksi yang memegang lock().
     *
     * Jika jam atau penutupan berubah pada hari yang sudah memiliki tiket aktif, perubahan
     * dibatalkan dengan CONFIRMATION_REQUIRED sampai admin mengonfirmasi dampaknya.
     */
    public function refresh(?int $clinicId, bool $confirmed, ?string $date = null): int
    {
        $affected = [];
        foreach ($this->lockedDays($clinicId, $date) as $day) {
            $new = $this->effective($day->clinic, $day->visit_date);
            if ($day->last_number > 0) {
                unset($new['prefix']); // awalan yang sudah dipakai tetap berlaku pada hari itu
            }
            if ($new['opens_at'] === null && $day->used_slots > 0) {
                $new['quota'] = $day->quota; // jadwal dihapus, slot yang sudah dipakai tetap tercatat
            }
            if ($new['quota'] < $day->used_slots) {
                $message = "Kuota {$day->clinic->name} pada ".Format::date($day->visit_date)." tidak boleh di bawah {$day->used_slots} slot yang sudah digunakan.";
                throw new DomainError('QUOTA_BELOW_USED', $message, 422);
            }
            $scheduleChanged = $day->opens_at !== $new['opens_at'] || $day->closes_at !== $new['closes_at']
                || $day->closure_scope !== $new['closure_scope'] || $day->closure_reason !== $new['closure_reason'];
            $day->fill($new);
            if (! $day->isDirty()) {
                continue;
            }
            $day->revision++;
            $day->save();
            if ($scheduleChanged) {
                $tickets = $this->activeTickets($day->id);
                if ($tickets->isNotEmpty()) {
                    $affected[] = ['clinic' => $day->clinic->name, 'visit_date' => $day->visit_date, 'tickets' => $tickets->count()];
                    $this->notifyScheduleChange($day, $tickets);
                }
            }
        }
        $total = array_sum(array_column($affected, 'tickets'));
        if ($total > 0 && ! $confirmed) {
            throw new DomainError('CONFIRMATION_REQUIRED', "$total tiket terdampak oleh perubahan ini.", 409, ['affected' => $affected, 'affected_tickets' => $total]);
        }

        return $total;
    }

    public function impact(string $date, ?int $clinicId): int
    {
        return DB::table('active_tickets')->join('service_days', 'service_days.id', '=', 'active_tickets.service_day_id')
            ->where('visit_date', $date)->when($clinicId, fn ($q) => $q->where('clinic_id', $clinicId))->count();
    }

    public function activeTickets(int $dayId): Collection
    {
        return Ticket::whereIn('id', DB::table('active_tickets')->where('service_day_id', $dayId)->select('ticket_id'))->get();
    }

    private function notifyScheduleChange(ServiceDay $day, Collection $tickets): void
    {
        $date = Format::date($day->visit_date);
        $message = match (true) {
            $day->closure_scope !== null => "{$day->clinic->name} tutup pada $date: {$day->closure_reason}. Nomor Anda tetap tercatat. Hubungi loket untuk kunjungan berikutnya.",
            $day->opens_at === null => "{$day->clinic->name} tidak lagi membuka layanan pada $date. Hubungi loket untuk kunjungan berikutnya.",
            default => "Jam pelayanan {$day->clinic->name} pada $date menjadi {$day->hoursLabel()}.",
        };
        foreach ($tickets->whereNotNull('booked_by_user_id') as $ticket) {
            DB::table('notifications')->insertOrIgnore([
                'user_id' => $ticket->booked_by_user_id, 'ticket_id' => $ticket->id,
                'type' => 'schedule_changed', 'cycle' => $day->revision,
                'message' => mb_substr($message, 0, 255), 'created_at' => Clock::now(),
            ]);
        }
    }

    /** @param array<int, array{weekday:int, opens_at:string, closes_at:string, quota:int}> $schedules */
    public function replaceSchedules(Clinic $clinic, array $schedules): void
    {
        $clinic->schedules()->delete();
        foreach ($schedules as $s) {
            $clinic->schedules()->create([
                'weekday' => $s['weekday'], 'opens_at' => $s['opens_at'].':00', 'closes_at' => $s['closes_at'].':00', 'quota' => $s['quota'],
            ]);
        }
        $clinic->unsetRelation('schedules');
    }

    public function addClosure(User $actor, string $date, ?int $clinicId, string $reason, bool $confirmed): array
    {
        return DB::transaction(function () use ($actor, $date, $clinicId, $reason, $confirmed) {
            $this->lock();
            if (ServiceClosure::where('closure_date', $date)->where('clinic_id', $clinicId)->exists()) {
                throw new DomainError('CLOSURE_EXISTS', 'Penutupan dengan cakupan dan tanggal yang sama sudah tercatat.');
            }
            $closure = ServiceClosure::create([
                'closure_date' => $date, 'clinic_id' => $clinicId, 'reason' => $reason, 'created_by_user_id' => $actor->id,
            ]);

            return [$closure, $this->refresh($clinicId, $confirmed, $date)];
        }, 3);
    }

    public function removeClosure(ServiceClosure $closure): void
    {
        DB::transaction(function () use ($closure) {
            $this->lock();
            $date = $closure->closure_date->toDateString();
            $closure->delete();
            $this->refresh($closure->clinic_id, true, $date);
        }, 3);
    }
}
