<?php

namespace App\Http\Controllers\Api\Staff;

use App\Domain\Calendar\CalendarService;
use App\Domain\Queue\QueueService;
use App\Domain\Queue\TicketPresenter;
use App\Domain\Support\Clock;
use App\Domain\Support\DomainError;
use App\Domain\Support\Format;
use App\Http\Controllers\Controller;
use App\Models\CurrentCall;
use App\Models\ServiceDay;
use App\Models\Ticket;
use Illuminate\Http\Request;

class QueueController extends Controller
{
    public function __construct(private QueueService $queue, private TicketPresenter $presenter) {}

    public function queue(Request $request, int $clinicId, CalendarService $calendar)
    {
        $this->authorizeClinic($clinicId);
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.Clock::tomorrow()]]);
        $calendar->publish();
        $date = $request->query('date', Clock::today());
        $day = ServiceDay::with('clinic')->where('clinic_id', $clinicId)->where('visit_date', $date)->first();
        $followUps = Ticket::with(['serviceDay', 'patient'])->whereNotNull('service_started_at')->where('status', 'called')->whereNull('status_detail')
            ->whereHas('serviceDay', fn ($q) => $q->where('clinic_id', $clinicId)->where('visit_date', '<', Clock::today()))->get()
            ->map(fn (Ticket $t) => $this->presenter->forStaff($t) + ['visit_date' => $t->serviceDay->visit_date]);
        $base = [
            'today' => Clock::today(), 'tomorrow' => Clock::tomorrow(),
            'updated_at' => Clock::now()->toIso8601ZuluString(), 'follow_ups' => $followUps,
        ];
        if (! $day) {
            return response()->json($base + ['day' => null, 'current' => null, 'tickets' => [], 'next_number' => null]);
        }
        $tickets = $day->tickets()->with('patient')->get();
        $currentId = CurrentCall::whereKey($day->id)->value('ticket_id');
        $rank = fn (Ticket $t) => match (true) {
            $t->id === $currentId => 0,
            $t->status === 'waiting' && ! $t->status_detail => 1,
            $t->canReturn() => 2,
            default => 3,
        };
        $sorted = $tickets->sortBy(fn (Ticket $t) => [$rank($t), $rank($t) === 1 ? $t->priority_rank : 0, $rank($t) === 3 ? -$t->queue_number : $t->queue_order])->values();
        [$status, $reason] = $day->bookingStatus();

        return response()->json($base + [
            'day' => [
                'clinic_id' => $clinicId, 'clinic' => $day->clinic->name, 'prefix' => $day->prefix, 'visit_date' => $day->visit_date,
                'hours' => $day->hoursLabel(), 'booking_status' => $status, 'booking_reason' => $reason,
                'paused' => $day->paused_at !== null, 'pause_reason' => $day->pause_reason,
                'ended' => $day->ended_at !== null, 'end_reason' => $day->end_reason,
                'operating' => $day->isToday() && ! $day->paused_at && ! $day->ended_at && ! $day->closure_scope && $day->withinServiceHours(),
                'quota' => $day->quota, 'used_slots' => $day->used_slots, 'revision' => $day->revision,
            ],
            'current' => ($c = $tickets->firstWhere('id', $currentId)) ? $this->presenter->forStaff($c) : null,
            'next_number' => $sorted->first(fn (Ticket $t) => $rank($t) === 1)?->label,
            'tickets' => $sorted->map(fn (Ticket $t) => $this->presenter->forStaff($t)),
        ]);
    }

    public function walkIn(Request $request, int $clinicId)
    {
        $this->authorizeClinic($clinicId);
        $data = $request->validate($this->identityRules());
        $data['full_name'] = Format::name($data['full_name']);

        return $this->respond($this->queue->issueWalkIn($this->user(), $clinicId, $data, $this->key($request)), 201);
    }

    public function checkIn(Request $request, int $clinicId)
    {
        $this->authorizeClinic($clinicId);
        $code = $request->validate(['code' => ['required', 'string', 'max:80']])['code'];

        return $this->respond($this->queue->checkIn($this->user(), $clinicId, $code, $this->key($request)));
    }

    public function callNext(Request $request, int $clinicId)
    {
        $this->authorizeClinic($clinicId);
        $revision = $request->validate(['expected_day_revision' => ['required', 'integer']])['expected_day_revision'];

        return $this->respond($this->queue->callNext($this->user(), $clinicId, $revision, $this->key($request)));
    }

    public function ticketAction(Request $request, string $id, string $action)
    {
        $ticket = Ticket::with('serviceDay')->where('public_id', $id)->firstOrFail();
        $this->authorizeClinic($ticket->serviceDay->clinic_id);
        $data = $request->validate([
            'expected_ticket_version' => ['required', 'integer'],
            'reason' => ['nullable', 'string', 'max:160'],
            'category' => ['nullable', 'in:'.implode(',', array_keys(Ticket::PRIORITIES))],
        ]);
        $args = [$this->user(), $ticket, $data['expected_ticket_version']];
        $key = $this->key($request);

        return $this->respond(match ($action) {
            'recall' => $this->queue->recall(...[...$args, $key]),
            'start' => $this->queue->start(...[...$args, $key]),
            'complete' => $this->queue->complete(...[...$args, $key]),
            'requeue' => $this->queue->requeue(...[...$args, $key]),
            'skip' => $this->queue->skip(...[...$args, $data['reason'] ?? null, $key]),
            'priority' => $this->queue->prioritize(...[...$args, $data['category'] ?? null, $key]),
        });
    }

    public function dayAction(Request $request, int $clinicId, string $action)
    {
        $this->authorizeClinic($clinicId);
        $data = $request->validate([
            'expected_day_revision' => ['required', 'integer'],
            'reason' => [$action === 'resume' ? 'nullable' : 'required', 'string', 'max:160'],
        ]);
        $args = [$this->user(), $clinicId, $data['expected_day_revision'], $data['reason'] ?? null, $this->key($request)];
        match ($action) {
            'pause' => $this->queue->pause(...$args),
            'resume' => $this->queue->resume(...$args),
            'close-day' => $this->queue->closeDay(...$args),
        };

        return response()->json(['ok' => true]);
    }

    private function respond(array $result, int $status = 200)
    {
        $load = fn (?int $id) => $id ? $this->presenter->forStaff(Ticket::with('patient')->findOrFail($id)) : null;

        return response()->json([
            'ticket' => $load($result['ticket_id']),
            'called' => $load($result['called_ticket_id'] ?? null),
            'already_checked_in' => $result['already'] ?? false,
        ], $status);
    }
}
