<?php

namespace App\Domain\Queue;

use App\Domain\Support\Clock;
use App\Domain\Support\DomainError;
use App\Domain\Support\Format;
use App\Models\CurrentCall;
use App\Models\Patient;
use App\Models\ServiceDay;
use App\Models\Ticket;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Semua perubahan antrian. Setiap mutasi mengunci baris service_days lebih dulu,
 * membaca ulang keadaan, lalu menaikkan revisi hari dan versi tiket.
 */
final class QueueService
{
    public function __construct(private Idempotency $idempotency, private NotificationService $notifications) {}

    // ---------------------------------------------------------------- Penerbitan

    /** @param array{nik:string, full_name:string, birth_date:string}|null $family null berarti untuk pemilik akun */
    public function bookOnline(User $actor, int $clinicId, string $date, ?array $family, string $key): array
    {
        $payload = ['clinic' => $clinicId, 'date' => $date, 'family' => $family];

        return $this->idempotency->run($actor, 'book', $key, $payload, function () use ($actor, $clinicId, $date, $family) {
            if (! in_array($date, [Clock::today(), Clock::tomorrow()], true)) {
                throw new DomainError('INVALID_DATE', 'Tanggal kunjungan hanya hari ini atau besok.', 422);
            }
            $day = $this->lockDayByDate($clinicId, $date);
            [$status, $reason] = $day->bookingStatus();
            if (in_array($status, ['holiday', 'closed'], true)) {
                throw DomainError::closed($reason);
            }
            $patient = $family ? $this->resolvePatient($family) : $actor->patient;

            return $this->issue($day, $patient, $actor, 'online');
        });
    }

    public function issueWalkIn(User $actor, int $clinicId, array $identity, string $key): array
    {
        return $this->idempotency->run($actor, "walk-in:$clinicId", $key, $identity, function () use ($actor, $clinicId, $identity) {
            $day = $this->lockDayByDate($clinicId, Clock::today());
            $this->assertOperating($day, 'Tiket loket');

            return $this->issue($day, $this->resolvePatient($identity), $actor, 'counter');
        });
    }

    private function issue(ServiceDay $day, Patient $patient, User $actor, string $channel): array
    {
        $active = DB::table('active_tickets')->where('service_day_id', $day->id)->where('patient_id', $patient->id)->first();
        if ($active) {
            $ticket = Ticket::find($active->ticket_id);
            $own = $ticket->booked_by_user_id === $actor->id || $channel === 'counter';
            throw new DomainError('ACTIVE_TICKET_EXISTS',
                $own ? "Pasien ini sudah memiliki tiket aktif {$ticket->label} di {$day->clinic->name} pada tanggal tersebut."
                    : 'Pasien ini sudah memiliki tiket aktif di poli dan tanggal tersebut. Hubungi loket jika memerlukan bantuan.',
                409, $ticket->booked_by_user_id === $actor->id ? ['ticket_id' => $ticket->public_id] : []);
        }
        if ($day->remaining() === 0) {
            throw new DomainError('QUOTA_FULL', "Kuota {$day->clinic->name} pada ".Format::date($day->visit_date).' sudah habis.');
        }

        $day->last_number++;
        $day->last_queue_order++;
        $day->used_slots++;
        $ticket = Ticket::create([
            'public_id' => (string) Str::ulid(),
            'service_day_id' => $day->id, 'patient_id' => $patient->id,
            'booked_by_user_id' => $channel === 'online' ? $actor->id : null,
            'created_by_user_id' => $actor->id, 'channel' => $channel,
            'queue_number' => $day->last_number, 'queue_order' => $day->last_queue_order,
            'label' => sprintf('%s-%03d', $day->prefix, $day->last_number),
            'status' => 'waiting', 'issued_at' => Clock::now(),
            // Pasien loket sudah berada di lokasi saat tiketnya terbit.
            'checked_in_at' => $channel === 'counter' ? Clock::now() : null,
        ]);
        DB::table('active_tickets')->insert(['ticket_id' => $ticket->id, 'service_day_id' => $day->id, 'patient_id' => $patient->id]);
        DB::table('ticket_qr_tokens')->insert(['ticket_id' => $ticket->id, 'token' => Str::random(40)]);
        $this->event($ticket, 'issued', $actor, null);
        $this->commitDay($day);

        return ['ticket_id' => $ticket->id];
    }

    /** Ketidakcocokan identitas tidak membuka data profil yang tersimpan (D-04). */
    private function resolvePatient(array $identity): Patient
    {
        $name = Format::name($identity['full_name']);
        DB::table('patients')->insertOrIgnore([
            'nik' => $identity['nik'], 'full_name' => $name, 'birth_date' => $identity['birth_date'],
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $patient = Patient::where('nik', $identity['nik'])->first();
        if (! $patient->matches($name, $identity['birth_date'])) {
            throw new DomainError('IDENTITY_MISMATCH', 'Data pasien tidak dapat dicocokkan. Periksa NIK, nama, dan tanggal lahir sesuai KTP atau KK, atau minta verifikasi di loket.');
        }

        return $patient;
    }

    // ---------------------------------------------------------------- Pembatalan oleh pemesan

    public function cancel(User $actor, Ticket $ticket, int $version, string $key): array
    {
        return $this->onTicket($actor, $ticket, 'cancel', $version, $key, [], function (ServiceDay $day, Ticket $t) use ($actor) {
            if (! $t->canBeCancelled()) {
                throw DomainError::transition('Tiket hanya dapat dibatalkan saat masih menunggu dan belum pernah dipanggil.');
            }
            $t->fill(['status' => 'cancelled', 'cancelled_at' => Clock::now()]);
            $this->release($t);
            $day->used_slots--;
            $this->saveTicket($t, 'cancelled', $actor);
        });
    }

    // ---------------------------------------------------------------- Operasi petugas

    /** Check-in kedua mengembalikan hasil yang sudah tercatat. */
    public function checkIn(User $actor, int $clinicId, string $code, string $key): array
    {
        return $this->idempotency->run($actor, "check-in:$clinicId", $key, ['code' => $code], function () use ($actor, $clinicId, $code) {
            $day = $this->lockDayByDate($clinicId, Clock::today());
            $ticket = $this->findByCode($day, $code);
            if ($ticket->canReturn()) {
                throw DomainError::transition("Tiket {$ticket->label} pernah dilewati. Gunakan Kembalikan pada daftar antrian.");
            }
            if ($ticket->status_detail || ! in_array($ticket->status, ['waiting', 'called'], true)) {
                throw DomainError::transition("Tiket {$ticket->label} sudah berakhir dan tidak dapat diverifikasi.");
            }
            if ($ticket->checked_in_at) {
                return ['ticket_id' => $ticket->id, 'already' => true];
            }
            $ticket->checked_in_at = Clock::now();
            $this->saveTicket($ticket, 'checked_in', $actor);
            $this->commitDay($day);

            return ['ticket_id' => $ticket->id, 'already' => false];
        });
    }

    private function findByCode(ServiceDay $day, string $code): Ticket
    {
        $code = trim($code);
        if (str_starts_with($code, TicketPresenter::QR_PREFIX)) {
            $ticketId = DB::table('ticket_qr_tokens')->where('token', substr($code, strlen(TicketPresenter::QR_PREFIX)))->value('ticket_id');
            $ticket = $ticketId ? Ticket::find($ticketId) : null;
        } else {
            $ticket = preg_match('/^([A-Za-z]{1,3})[\s-]*0*(\d{1,6})$/', $code, $m) && strtoupper($m[1]) === $day->prefix
                ? Ticket::where('service_day_id', $day->id)->where('queue_number', (int) $m[2])->first() : null;
        }
        if (! $ticket || $ticket->service_day_id !== $day->id) {
            throw new DomainError('TICKET_CONTEXT_MISMATCH', "Tiket tidak ditemukan untuk {$day->clinic->name} hari ini. Periksa poli, tanggal, dan nomor tiket.");
        }

        return $ticket;
    }

    public function callNext(User $actor, int $clinicId, int $revision, string $key): array
    {
        return $this->idempotency->run($actor, "call-next:$clinicId", $key, ['revision' => $revision], function () use ($actor, $clinicId, $revision) {
            $day = $this->lockDayByDate($clinicId, Clock::today());
            $this->assertRevision($day, $revision);
            $this->assertOperating($day, 'Panggilan');
            if (CurrentCall::whereKey($day->id)->exists()) {
                throw DomainError::transition('Selesaikan atau lewati panggilan aktif terlebih dahulu.');
            }
            $ticket = $this->callFirstWaiting($day, $actor);
            if ($ticket) {
                $this->commitDay($day);
            }

            return ['ticket_id' => $ticket?->id];
        });
    }

    private function callFirstWaiting(ServiceDay $day, User $actor): ?Ticket
    {
        $ticket = Ticket::where('service_day_id', $day->id)->where('status', 'waiting')->whereNull('status_detail')
            ->orderBy('priority_rank')->orderBy('queue_order')->first();
        if (! $ticket) {
            return null;
        }
        $now = Clock::now();
        $ticket->fill([
            'status' => 'called', 'cycle' => $ticket->cycle + 1, 'recall_count' => 0,
            'first_called_at' => $ticket->first_called_at ?? $now, 'cycle_started_at' => $now, 'last_called_at' => $now,
        ]);
        CurrentCall::create(['service_day_id' => $day->id, 'ticket_id' => $ticket->id, 'called_at' => $now]);
        $this->saveTicket($ticket, 'called', $actor);
        $this->notifications->called($day, $ticket);

        return $ticket;
    }

    /** Batas 15 menit tetap dihitung dari cycle_started_at. */
    public function recall(User $actor, Ticket $ticket, int $version, string $key): array
    {
        return $this->onTicket($actor, $ticket, 'recall', $version, $key, [], function (ServiceDay $day, Ticket $t) use ($actor) {
            $this->assertCalledNotStarted($t);
            $t->last_called_at = Clock::now();
            $t->recall_count++;
            CurrentCall::whereKey($day->id)->update(['called_at' => $t->last_called_at]);
            $this->saveTicket($t, 'recalled', $actor);
        });
    }

    public function start(User $actor, Ticket $ticket, int $version, string $key): array
    {
        return $this->onTicket($actor, $ticket, 'start', $version, $key, [], function (ServiceDay $day, Ticket $t) use ($actor) {
            $this->assertCalledNotStarted($t);
            if (! $t->checked_in_at) {
                throw DomainError::transition('Verifikasi kedatangan pasien sebelum memulai layanan.');
            }
            $t->service_started_at = Clock::now();
            $this->saveTicket($t, 'service_started', $actor);
        });
    }

    /** Berlaku juga untuk pelayanan hari sebelumnya yang belum diselesaikan. */
    public function complete(User $actor, Ticket $ticket, int $version, string $key): array
    {
        return $this->onTicket($actor, $ticket, 'complete', $version, $key, [], function (ServiceDay $day, Ticket $t) use ($actor) {
            if ($t->status !== 'called' || $t->status_detail || ! $t->service_started_at) {
                throw DomainError::transition('Mulai layanan terlebih dahulu sebelum menyelesaikannya.');
            }
            $t->fill(['status' => 'completed', 'completed_at' => Clock::now()]);
            CurrentCall::whereKey($day->id)->delete();
            $this->release($t);
            $this->saveTicket($t, 'completed', $actor);
        });
    }

    public function skip(User $actor, Ticket $ticket, int $version, ?string $reason, string $key): array
    {
        return $this->onTicket($actor, $ticket, 'skip', $version, $key, ['reason' => $reason], function (ServiceDay $day, Ticket $t) use ($actor, $reason) {
            $this->assertCalledNotStarted($t);
            if (Clock::now() < $t->skippableAt()) {
                throw DomainError::transition('Tiket baru dapat dilewati 15 menit setelah panggilan pertama, pukul '.$t->skippableAt()->setTimezone(Clock::zone())->format('H.i.s').'.');
            }
            if ($t->checked_in_at && ! $reason) {
                throw new DomainError('REASON_REQUIRED', 'Pasien sudah check-in. Tuliskan alasan melewati tiket ini.', 422, ['errors' => ['reason' => ['Alasan wajib diisi.']]]);
            }
            $t->fill(['status' => 'skipped', 'skip_count' => $t->skip_count + 1]);
            if ($t->skip_count >= config('puskesmas.max_skips')) {
                $t->fill(['status_detail' => 'expired', 'ended_at' => Clock::now(), 'end_reason' => 'Dilewati dua kali']);
                $this->release($t);
            }
            CurrentCall::whereKey($day->id)->delete();
            $this->saveTicket($t, 'skipped', $actor, $reason);

            $open = $day->isToday() && ! $day->paused_at && ! $day->ended_at && ! $day->closure_scope && $day->withinServiceHours();

            return ['called_ticket_id' => $open ? $this->callFirstWaiting($day, $actor)?->id : null];
        });
    }

    /** Petugas mengonfirmasi kedatangan; tiket masuk ke akhir kelompoknya dengan nomor lama. */
    public function requeue(User $actor, Ticket $ticket, int $version, string $key): array
    {
        return $this->onTicket($actor, $ticket, 'requeue', $version, $key, [], function (ServiceDay $day, Ticket $t) use ($actor) {
            if (! $t->canReturn() || ! $day->isToday() || $day->ended_at) {
                throw DomainError::transition('Tiket ini tidak dapat dikembalikan ke antrian.');
            }
            $day->last_queue_order++;
            $t->fill(['status' => 'waiting', 'queue_order' => $day->last_queue_order, 'checked_in_at' => $t->checked_in_at ?? Clock::now()]);
            $this->saveTicket($t, 'requeued', $actor);
        });
    }

    public function prioritize(User $actor, Ticket $ticket, int $version, ?string $category, string $key): array
    {
        return $this->onTicket($actor, $ticket, 'priority', $version, $key, ['category' => $category], function (ServiceDay $day, Ticket $t) use ($actor, $category) {
            if ($t->status !== 'waiting' || $t->status_detail) {
                throw DomainError::transition('Prioritas hanya dapat diatur pada tiket yang masih menunggu.');
            }
            $t->priority = $category;
            $this->saveTicket($t, $category ? 'priority_set' : 'priority_removed', $actor, $category);
        });
    }

    // ---------------------------------------------------------------- Keadaan hari layanan

    public function pause(User $actor, int $clinicId, int $revision, string $reason, string $key): array
    {
        return $this->onDay($actor, $clinicId, 'pause', $revision, $reason, $key, function (ServiceDay $day) use ($reason) {
            if ($day->ended_at || $day->paused_at) {
                throw DomainError::transition('Poli sudah dijeda atau layanan hari ini sudah ditutup.');
            }
            $day->fill(['paused_at' => Clock::now(), 'pause_reason' => $reason]);
        });
    }

    public function resume(User $actor, int $clinicId, int $revision, ?string $reason, string $key): array
    {
        return $this->onDay($actor, $clinicId, 'resume', $revision, $reason, $key, function (ServiceDay $day) {
            if ($day->ended_at || ! $day->paused_at) {
                throw DomainError::transition('Poli tidak sedang dijeda.');
            }
            $day->fill(['paused_at' => null, 'pause_reason' => null]);
        });
    }

    public function closeDay(User $actor, int $clinicId, int $revision, string $reason, string $key): array
    {
        return $this->onDay($actor, $clinicId, 'close-day', $revision, $reason, $key, function (ServiceDay $day) use ($actor, $reason) {
            if ($day->ended_at) {
                throw DomainError::transition('Layanan hari ini sudah ditutup.');
            }
            if ($day->currentCall?->ticket->service_started_at) {
                throw DomainError::transition('Selesaikan layanan yang sedang berjalan sebelum menutup hari.');
            }
            $this->endDay($day, $actor, $reason);
        });
    }

    /** Penjadwal: menutup hari lampau. Pelayanan yang sudah dimulai tetap menunggu tindak lanjut petugas. */
    public function closePastDays(): int
    {
        $ids = ServiceDay::where('visit_date', '<', Clock::today())->whereNull('ended_at')->orderBy('id')->pluck('id');
        foreach ($ids as $id) {
            DB::transaction(function () use ($id) {
                $day = $this->lockDay($id);
                if (! $day->ended_at) {
                    $this->endDay($day, null, 'Tanggal layanan berganti');
                    $this->dayEvent($day, 'close-day', null, 'Tanggal layanan berganti');
                    $this->commitDay($day);
                }
            }, 3);
        }

        return $ids->count();
    }

    private function endDay(ServiceDay $day, ?User $actor, string $reason): void
    {
        $now = Clock::now();
        $ids = DB::table('active_tickets')->where('service_day_id', $day->id)->pluck('ticket_id');
        foreach (Ticket::whereIn('id', $ids)->whereNull('service_started_at')->get() as $ticket) {
            CurrentCall::where('ticket_id', $ticket->id)->delete();
            $ticket->fill(['status_detail' => 'service_day_closed', 'ended_at' => $now, 'end_reason' => $reason]);
            $this->release($ticket);
            $this->saveTicket($ticket, 'day_closed', $actor, $reason);
        }
        $day->fill(['ended_at' => $now, 'end_reason' => $reason]);
    }

    /** Penjadwal: memunculkan notifikasi "Giliran hampir tiba" ketika jam layanan mulai. */
    public function evaluateOpenDays(): void
    {
        foreach (ServiceDay::where('visit_date', Clock::today())->whereNull('ended_at')->orderBy('id')->pluck('id') as $id) {
            DB::transaction(fn () => $this->notifications->evaluateNear($this->lockDay($id)), 3);
        }
    }

    // ---------------------------------------------------------------- Bantuan transaksi

    private function onTicket(User $actor, Ticket $ticket, string $action, int $version, string $key, array $payload, Closure $change): array
    {
        $payload += ['ticket' => $ticket->id, 'version' => $version];

        return $this->idempotency->run($actor, $action, $key, $payload, function () use ($ticket, $version, $change) {
            $day = $this->lockDay($ticket->service_day_id);
            $fresh = Ticket::find($ticket->id);
            if ($fresh->version !== $version) {
                throw DomainError::stale();
            }
            $extra = $change($day, $fresh) ?? [];
            $this->commitDay($day);

            return ['ticket_id' => $ticket->id] + $extra;
        });
    }

    private function onDay(User $actor, int $clinicId, string $action, int $revision, ?string $reason, string $key, Closure $change): array
    {
        return $this->idempotency->run($actor, "$action:$clinicId", $key, ['revision' => $revision, 'reason' => $reason],
            function () use ($actor, $clinicId, $action, $revision, $reason, $change) {
                $day = $this->lockDayByDate($clinicId, Clock::today());
                $this->assertRevision($day, $revision);
                $change($day);
                $this->dayEvent($day, $action, $actor, $reason);
                $this->commitDay($day);

                return ['service_day_id' => $day->id];
            });
    }

    private function lockDay(int $id): ServiceDay
    {
        return ServiceDay::with('clinic')->lockForUpdate()->findOrFail($id);
    }

    private function lockDayByDate(int $clinicId, string $date): ServiceDay
    {
        return ServiceDay::with('clinic')->where('clinic_id', $clinicId)->where('visit_date', $date)->lockForUpdate()->first()
            ?? throw DomainError::closed('Jadwal untuk tanggal ini belum tersedia. Coba lagi beberapa saat.');
    }

    private function commitDay(ServiceDay $day): void
    {
        $day->revision++;
        $day->save();
        $this->notifications->evaluateNear($day);
    }

    private function saveTicket(Ticket $ticket, string $event, ?User $actor, ?string $reason = null): void
    {
        $from = $ticket->getOriginal('status');
        $ticket->version++;
        $ticket->save();
        $this->event($ticket, $event, $actor, $from, $reason);
    }

    private function event(Ticket $ticket, string $type, ?User $actor, ?string $from, ?string $reason = null): void
    {
        DB::table('ticket_events')->insert([
            'ticket_id' => $ticket->id, 'type' => $type, 'actor_user_id' => $actor?->id,
            'from_status' => $from, 'to_status' => $ticket->status, 'reason' => $reason, 'created_at' => Clock::now(),
        ]);
    }

    private function dayEvent(ServiceDay $day, string $type, ?User $actor, ?string $reason): void
    {
        DB::table('service_day_events')->insert([
            'service_day_id' => $day->id, 'type' => $type, 'actor_user_id' => $actor?->id,
            'reason' => $reason, 'created_at' => Clock::now(),
        ]);
    }

    private function release(Ticket $ticket): void
    {
        DB::table('active_tickets')->where('ticket_id', $ticket->id)->delete();
    }

    private function assertRevision(ServiceDay $day, int $revision): void
    {
        if ($day->revision !== $revision) {
            throw DomainError::stale();
        }
    }

    private function assertCalledNotStarted(Ticket $t): void
    {
        if ($t->status !== 'called' || $t->status_detail || $t->service_started_at) {
            throw DomainError::transition('Tindakan ini hanya berlaku pada tiket yang dipanggil dan belum mulai dilayani.');
        }
    }

    /** Syarat bersama untuk tiket loket dan panggilan baru. */
    private function assertOperating(ServiceDay $day, string $what): void
    {
        $message = match (true) {
            $day->closure_scope !== null => "$what tidak tersedia. Poli ditutup: {$day->closure_reason}.",
            $day->ended_at !== null => "$what tidak tersedia. Layanan hari ini sudah ditutup.",
            $day->paused_at !== null => "$what dihentikan sementara karena poli dijeda.",
            ! $day->withinServiceHours() => "$what hanya tersedia selama jam pelayanan".($day->hoursLabel() ? " {$day->hoursLabel()}." : '.'),
            default => null,
        };
        if ($message) {
            throw DomainError::closed($message);
        }
    }
}
