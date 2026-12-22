<?php

namespace App\Http\Controllers\Api\Admin;

use App\Domain\Access\Audit;
use App\Domain\Calendar\CalendarService;
use App\Domain\Support\Clock;
use App\Domain\Support\Format;
use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\ServiceClosure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ClinicController extends Controller
{
    public function __construct(private CalendarService $calendar) {}

    public function index()
    {
        return response()->json(['data' => Clinic::with('schedules')->orderByRaw('archived_at IS NOT NULL')->orderBy('sort_order')->orderBy('id')->get()->map($this->present(...))]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request, null);
        $clinic = DB::transaction(function () use ($data) {
            $this->calendar->lock();
            $clinic = Clinic::create($data['clinic'] + ['sort_order' => Clinic::max('sort_order') + 1]);
            $this->calendar->replaceSchedules($clinic, $data['schedules']);
            Audit::record($this->user(), 'clinic.created', 'clinic', $clinic->id);

            return $clinic;
        });
        $this->calendar->publish();

        return response()->json($this->present($clinic->load('schedules')), 201);
    }

    public function update(Request $request, Clinic $clinic)
    {
        $data = $this->validated($request, $clinic);
        $affected = DB::transaction(function () use ($clinic, $data, $request) {
            $this->calendar->lock();
            $clinic->update($data['clinic']);
            $this->calendar->replaceSchedules($clinic, $data['schedules']);
            $affected = $this->calendar->refresh($clinic->id, $request->boolean('confirm'));
            Audit::record($this->user(), 'clinic.updated', 'clinic', $clinic->id, ['affected_tickets' => $affected]);

            return $affected;
        }, 3);

        return response()->json($this->present($clinic->fresh('schedules')) + ['affected_tickets' => $affected]);
    }

    /** FR-31: poli dengan riwayat diarsipkan, poli tanpa riwayat dihapus. */
    public function destroy(Clinic $clinic)
    {
        $archived = DB::transaction(function () use ($clinic) {
            $this->calendar->lock();
            $hasHistory = DB::table('service_days')->where('clinic_id', $clinic->id)->where('last_number', '>', 0)->exists();
            if ($hasHistory) {
                $clinic->update(['archived_at' => Clock::now()]);
            } else {
                $days = DB::table('service_days')->where('clinic_id', $clinic->id)->pluck('id');
                DB::table('service_day_events')->whereIn('service_day_id', $days)->delete();
                DB::table('service_days')->whereIn('id', $days)->delete();
                $clinic->delete();
            }
            Audit::record($this->user(), $hasHistory ? 'clinic.archived' : 'clinic.deleted', 'clinic', $clinic->id);

            return $hasHistory;
        }, 3);

        return response()->json(['archived' => $archived]);
    }

    public function restore(Clinic $clinic)
    {
        DB::transaction(function () use ($clinic) {
            $this->calendar->lock();
            $clinic->update(['archived_at' => null]);
            Audit::record($this->user(), 'clinic.restored', 'clinic', $clinic->id);
        });
        $this->calendar->publish();

        return response()->json($this->present($clinic->fresh('schedules')));
    }

    private function validated(Request $request, ?Clinic $clinic): array
    {
        $request->merge(['prefix' => strtoupper((string) $request->input('prefix')), 'name' => Format::name((string) $request->input('name'))]);
        $data = $request->validate([
            'prefix' => ['required', 'regex:/^[A-Z]{1,3}$/', Rule::unique('clinics')->ignore($clinic)],
            'name' => ['required', 'string', 'min:3', 'max:80', Rule::unique('clinics')->ignore($clinic)],
            'description' => ['nullable', 'string', 'max:255'],
            'avg_minutes' => ['required', 'integer', 'between:1,240'],
            'schedules' => ['present', 'array', 'max:7'],
            'schedules.*.weekday' => ['required', 'integer', 'between:1,7', 'distinct'],
            'schedules.*.opens_at' => ['required', 'date_format:H:i'],
            'schedules.*.closes_at' => ['required', 'date_format:H:i', 'after:schedules.*.opens_at'],
            'schedules.*.quota' => ['required', 'integer', 'between:0,999'],
        ]);

        return ['schedules' => $data['schedules'], 'clinic' => collect($data)->except('schedules')->all()];
    }

    private function present(Clinic $c): array
    {
        return [
            'id' => $c->id, 'prefix' => $c->prefix, 'name' => $c->name, 'description' => $c->description,
            'avg_minutes' => $c->avg_minutes, 'archived' => $c->archived_at !== null,
            'schedules' => $c->schedules->map(fn ($s) => [
                'weekday' => $s->weekday, 'opens_at' => substr($s->opens_at, 0, 5), 'closes_at' => substr($s->closes_at, 0, 5), 'quota' => $s->quota,
            ]),
        ];
    }

    // ---------------------------------------------------------------- Penutupan (FR-33)

    public function closures()
    {
        $list = ServiceClosure::with('clinic')->where('closure_date', '>=', Clock::today())->orderBy('closure_date')->orderBy('id')->get();

        return response()->json(['today' => Clock::today(), 'data' => $list->map(fn (ServiceClosure $c) => [
            'id' => $c->id, 'date' => $c->closure_date->toDateString(), 'clinic_id' => $c->clinic_id,
            'clinic' => $c->clinic?->name, 'reason' => $c->reason,
            'affected_tickets' => $this->calendar->impact($c->closure_date->toDateString(), $c->clinic_id),
        ])]);
    }

    public function closureImpact(Request $request)
    {
        $data = $this->closureScope($request);

        return response()->json(['affected_tickets' => $this->calendar->impact($data['date'], $data['clinic_id'] ?? null)]);
    }

    public function storeClosure(Request $request)
    {
        $data = $this->closureScope($request);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:160']])['reason'];
        [$closure, $affected] = $this->calendar->addClosure($this->user(), $data['date'], $data['clinic_id'] ?? null, $reason, $request->boolean('confirm'));
        Audit::record($this->user(), 'closure.created', 'service_closure', $closure->id, ['affected_tickets' => $affected]);

        return response()->json(['id' => $closure->id, 'affected_tickets' => $affected], 201);
    }

    public function destroyClosure(ServiceClosure $closure)
    {
        $this->calendar->removeClosure($closure);
        Audit::record($this->user(), 'closure.deleted', 'service_closure', $closure->id);

        return response()->json(['ok' => true]);
    }

    private function closureScope(Request $request): array
    {
        return $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.Clock::today()],
            'clinic_id' => ['nullable', 'integer', 'exists:clinics,id'],
        ]);
    }
}
