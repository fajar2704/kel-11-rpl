<?php

namespace App\Http\Controllers\Api;

use App\Domain\Queue\QueueService;
use App\Domain\Queue\TicketPresenter;
use App\Domain\Support\Clock;
use App\Domain\Support\DomainError;
use App\Domain\Support\Format;
use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\ServiceDay;
use App\Models\Ticket;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TicketController extends Controller
{
    public function __construct(private QueueService $queue, private TicketPresenter $presenter) {}

    public function store(Request $request)
    {
        $data = $request->validate([
            'clinic_id' => ['required', 'integer'],
            'visit_date' => ['required', 'date_format:Y-m-d'],
            'visitor' => ['required', 'in:self,family'],
        ] + ($request->input('visitor') === 'family' ? $this->identityRules('family.') + ['consent' => ['accepted']] : []));
        $family = $data['family'] ?? null;
        if ($family) {
            $family['full_name'] = Format::name($family['full_name']);
            $family = ['birth_date' => $family['birth_date'], 'full_name' => $family['full_name'], 'nik' => $family['nik']];
        }
        try {
            $result = $this->queue->bookOnline($this->user(), $data['clinic_id'], $data['visit_date'], $family, $this->key($request));
        } catch (DomainError $e) {
            throw in_array($e->errorCode, ['QUOTA_FULL', 'BOOKING_CLOSED'], true)
                ? new DomainError($e->errorCode, $e->getMessage(), $e->status, ['alternative_date' => $this->alternative($data['clinic_id'], $data['visit_date'])])
                : $e;
        }

        return response()->json($this->presenter->forOwner($this->load($result['ticket_id'])), 201);
    }

    /** Tanggal lain hanya ditawarkan jika memang masih tersedia. */
    private function alternative(int $clinicId, string $date): ?string
    {
        $other = $date === Clock::today() ? Clock::tomorrow() : Clock::today();
        $day = ServiceDay::with('clinic')->where('clinic_id', $clinicId)->where('visit_date', $other)->first();

        return $day && $day->bookingStatus()[0] === 'open' ? $other : null;
    }

    public function index(Request $request)
    {
        $tickets = $this->owned()->with(['patient', 'serviceDay.clinic']);
        if ($request->query('scope') === 'active') {
            $list = $tickets->whereIn('id', DB::table('active_tickets')->select('ticket_id'))->get()
                ->sortBy(fn (Ticket $t) => [$t->serviceDay->visit_date, $t->status === 'called' ? 0 : 1, $t->id])->values();

            return response()->json([
                'data' => $list->map(fn (Ticket $t) => $this->presenter->forOwner($t)),
                'updated_at' => Clock::now()->toIso8601ZuluString(),
            ]);
        }
        $page = $tickets->orderByDesc('issued_at')->orderByDesc('id')->simplePaginate(10);

        return response()->json([
            'data' => collect($page->items())->map(fn (Ticket $t) => $this->presenter->summary($t)),
            'page' => $page->currentPage(), 'has_more' => $page->hasMorePages(),
        ]);
    }

    public function show(string $id)
    {
        return response()->json($this->presenter->forOwner($this->find($id)) + ['updated_at' => Clock::now()->toIso8601ZuluString()]);
    }

    public function qr(string $id)
    {
        $ticket = $this->find($id);
        abort_if($ticket->status_detail || in_array($ticket->status, ['completed', 'cancelled'], true), 404);
        $svg = (new Writer(new ImageRenderer(new RendererStyle(240, 2), new SvgImageBackEnd)))->writeString($this->presenter->qrPayload($ticket));

        return response($svg, 200, ['Content-Type' => 'image/svg+xml']);
    }

    public function cancel(Request $request, string $id)
    {
        $version = $request->validate(['expected_ticket_version' => ['required', 'integer']])['expected_ticket_version'];
        $ticket = $this->find($id);
        $this->queue->cancel($this->user(), $ticket, $version, $this->key($request));

        return response()->json($this->presenter->forOwner($this->load($ticket->id)));
    }

    public function notifications(Request $request)
    {
        $unread = Notification::where('user_id', $this->user()->id)->whereNull('read_at')->count();
        if ($request->boolean('count_only')) {
            return response()->json(['unread' => $unread]);
        }
        $page = Notification::with('ticket.serviceDay.clinic')->where('user_id', $this->user()->id)->orderByDesc('id')->simplePaginate(15);

        return response()->json([
            'data' => collect($page->items())->map(fn (Notification $n) => [
                'id' => $n->id, 'type' => $n->type, 'message' => $n->message,
                'ticket_id' => $n->ticket->public_id, 'number' => $n->ticket->label, 'clinic' => $n->ticket->serviceDay->clinic->name,
                'read' => $n->read_at !== null, 'created_at' => $n->created_at->toIso8601ZuluString(),
            ]),
            'unread' => $unread, 'page' => $page->currentPage(), 'has_more' => $page->hasMorePages(),
        ]);
    }

    public function readNotification(int $id)
    {
        $n = Notification::where('user_id', $this->user()->id)->findOrFail($id);
        $n->read_at ??= Clock::now();
        $n->save();

        return response()->json(['id' => $n->id, 'read' => true]);
    }

    private function owned()
    {
        return Ticket::where('booked_by_user_id', $this->user()->id);
    }

    /** Tiket milik akun lain dijawab 404 agar keberadaannya tidak terungkap. */
    private function find(string $publicId): Ticket
    {
        return $this->owned()->with(['patient', 'serviceDay.clinic'])->where('public_id', $publicId)->firstOrFail();
    }

    private function load(int $id): Ticket
    {
        return Ticket::with(['patient', 'serviceDay.clinic'])->findOrFail($id);
    }
}
