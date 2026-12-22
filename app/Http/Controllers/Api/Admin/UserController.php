<?php

namespace App\Http\Controllers\Api\Admin;

use App\Domain\Access\AccountService;
use App\Domain\Access\Audit;
use App\Domain\Support\DomainError;
use App\Domain\Support\Format;
use App\Http\Controllers\Controller;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function __construct(private AccountService $accounts) {}

    public function index(Request $request)
    {
        $filter = $request->validate(['role' => ['nullable', 'in:patient,staff,admin'], 'q' => ['nullable', 'string', 'max:60']]);
        $q = trim($filter['q'] ?? '');
        $digits = preg_replace('/\D+/', '', $q);
        $page = User::with(['patient', 'clinics'])
            ->when($filter['role'] ?? null, fn ($query, $role) => $query->where('role', $role))
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w
                ->where('name', 'like', '%'.addcslashes($q, '%_\\').'%')
                ->when($digits !== '', fn ($w) => $w->orWhere('login_phone', $digits)->orWhereHas('patient', fn ($p) => $p->where('nik', $digits)))))
            ->orderByRaw("FIELD(role, 'admin', 'staff', 'patient')")->orderBy('name')->orderBy('id')->simplePaginate(20);

        return response()->json([
            'data' => collect($page->items())->map($this->present(...)),
            'page' => $page->currentPage(), 'has_more' => $page->hasMorePages(),
        ]);
    }

    /** Akun pasien di sini menautkan NIK yang sudah tercatat setelah KTP diperiksa (D-04). */
    public function store(Request $request)
    {
        $request->merge(['phone' => Format::phone($request->input('phone'))]);
        $role = $request->validate(['role' => ['required', 'in:patient,staff,admin']])['role'];
        $data = $request->validate(['phone' => ['required', 'regex:/^0\d{8,13}$/', 'unique:users,login_phone']] + ($role === 'patient'
            ? $this->identityRules() + ['identity_verified' => ['accepted']]
            : ['name' => ['required', 'string', 'min:2', 'max:120'], 'clinic_ids' => ['array'], 'clinic_ids.*' => ['integer', 'exists:clinics,id']]));

        [$user, $password] = DB::transaction(function () use ($role, $data) {
            $patient = null;
            if ($role === 'patient') {
                $patient = Patient::firstOrNew(['nik' => $data['nik']]);
                if ($patient->exists && $patient->user()->exists()) {
                    throw new DomainError('VALIDATION_FAILED', 'NIK ini sudah memiliki akun.', 422, ['errors' => ['nik' => ['NIK ini sudah memiliki akun. Gunakan Atur ulang sandi.']]]);
                }
                $patient->fill(['full_name' => Format::name($data['full_name']), 'birth_date' => $data['birth_date'], 'phone' => $data['phone']])->save();
            }
            $user = User::create([
                'patient_id' => $patient?->id, 'name' => $patient->full_name ?? Format::name($data['name']),
                'login_phone' => $data['phone'], 'password_hash' => '!'.Str::random(40), 'role' => $role,
            ]);
            if ($role === 'staff') {
                $user->clinics()->sync($data['clinic_ids'] ?? []);
            }
            $password = $this->accounts->issueTemporaryPassword($user);
            Audit::record($this->user(), 'user.created', 'user', $user->id, ['role' => $role]);

            return [$user, $password];
        });

        return response()->json($this->present($user->fresh(['patient', 'clinics'])) + ['temporary_password' => $password], 201);
    }

    public function update(Request $request, User $user)
    {
        $request->merge(['phone' => Format::phone($request->input('phone'))]);
        $data = $request->validate([
            'phone' => ['required', 'regex:/^0\d{8,13}$/', Rule::unique('users', 'login_phone')->ignore($user)],
            'name' => [Rule::requiredIf($user->role !== 'patient'), 'string', 'min:2', 'max:120'],
            'clinic_ids' => ['array'], 'clinic_ids.*' => ['integer', 'exists:clinics,id'],
        ]);
        DB::transaction(function () use ($user, $data) {
            $user->login_phone = $data['phone'];
            if ($user->role !== 'patient') {
                $user->name = Format::name($data['name']); // nama pasien mengikuti identitas KTP
            }
            $user->save();
            if ($user->role === 'staff') {
                $user->clinics()->sync($data['clinic_ids'] ?? []);
            }
            Audit::record($this->user(), 'user.updated', 'user', $user->id, $user->role === 'staff' ? ['clinic_ids' => $data['clinic_ids'] ?? []] : []);
        });

        return response()->json($this->present($user->fresh(['patient', 'clinics'])));
    }

    public function setStatus(User $user, string $action)
    {
        if ($user->is($this->user())) {
            throw new DomainError('SELF_ACTION', 'Anda tidak dapat menonaktifkan akun yang sedang digunakan.');
        }
        DB::transaction(function () use ($user, $action) {
            $user->update(['status' => $action === 'disable' ? 'disabled' : 'active']);
            $this->accounts->revokeSessions($user);
            Audit::record($this->user(), "user.$action", 'user', $user->id);
        });

        return response()->json($this->present($user->fresh(['patient', 'clinics'])));
    }

    public function resetPassword(User $user)
    {
        if ($user->is($this->user())) {
            throw new DomainError('SELF_ACTION', 'Gunakan menu Ganti sandi untuk akun Anda sendiri.');
        }
        $password = $this->accounts->issueTemporaryPassword($user);
        Audit::record($this->user(), 'user.password_reset', 'user', $user->id);

        return response()->json(['temporary_password' => $password, 'valid_hours' => config('puskesmas.temporary_password_hours')]);
    }

    private function present(User $u): array
    {
        return [
            'id' => $u->id, 'name' => $u->name, 'role' => $u->role, 'status' => $u->status, 'phone' => $u->login_phone,
            'nik_masked' => $u->patient ? Format::maskNik($u->patient->nik) : null,
            'clinics' => $u->clinics->map(fn ($c) => ['id' => $c->id, 'name' => $c->name]),
            'is_self' => $u->is($this->user()),
        ];
    }
}
