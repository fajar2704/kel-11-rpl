<?php

namespace App\Domain\Access;

use App\Domain\Support\DomainError;
use App\Domain\Support\Format;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

final class AccountService
{
    private const BAD_CREDENTIALS = 'NIK, nomor HP, atau kata sandi tidak sesuai.';

    /** FR-1, FR-2. Profil yang sudah ada ditautkan lewat verifikasi petugas atau admin (D-04). */
    public function register(array $data): User
    {
        try {
            return DB::transaction(function () use ($data) {
                if (Patient::where('nik', $data['nik'])->exists()) {
                    throw $this->nikTaken();
                }
                $patient = Patient::create([
                    'nik' => $data['nik'], 'full_name' => Format::name($data['full_name']),
                    'birth_date' => $data['birth_date'], 'sex' => $data['sex'],
                    'phone' => $data['phone'], 'address' => $data['address'],
                ]);

                return User::create([
                    'patient_id' => $patient->id, 'name' => $patient->full_name, 'login_phone' => $data['phone'],
                    'password_hash' => Hash::make($data['password']), 'role' => 'patient',
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw $this->nikTaken();
        }
    }

    private function nikTaken(): DomainError
    {
        $message = 'NIK ini sudah tercatat. Masuk dengan akun yang ada, atau bawa KTP ke loket untuk mengaktifkan akun.';

        return new DomainError('VALIDATION_FAILED', $message, 422, ['errors' => ['nik' => [$message]]]);
    }

    /** FR-3, FR-4, NFR-13. Penghitung kegagalan melekat pada akun, sehingga NIK dan telepon berbagi batas. */
    public function attempt(string $identifier, string $password): User
    {
        $digits = Format::phone($identifier) ?? '';
        $raw = preg_replace('/\D+/', '', $identifier);
        $userId = User::query()
            ->when(strlen($raw) === 16,
                fn ($q) => $q->whereHas('patient', fn ($p) => $p->where('nik', $raw)),
                fn ($q) => $q->where('login_phone', $digits))
            ->value('id');

        if (! $userId) {
            // Perlakuan yang sama untuk pengenal yang tidak terdaftar agar keberadaan akun tidak terbaca.
            $bucket = 'login-unknown:'.hash_hmac('sha256', $raw, config('app.key'));
            if (RateLimiter::tooManyAttempts($bucket, config('puskesmas.login_max_failures'))) {
                throw $this->locked(RateLimiter::availableIn($bucket));
            }
            Hash::make($password);
            RateLimiter::hit($bucket, config('puskesmas.login_lock_minutes') * 60);
            if (RateLimiter::attempts($bucket) >= config('puskesmas.login_max_failures')) {
                throw $this->locked(RateLimiter::availableIn($bucket));
            }
            throw new DomainError('INVALID_CREDENTIALS', self::BAD_CREDENTIALS, 422);
        }

        // Penolakan dikembalikan sebagai nilai supaya penghitung kegagalan ikut ter-commit.
        $result = DB::transaction(function () use ($userId, $password) {
            $user = User::whereKey($userId)->lockForUpdate()->first();
            $now = now()->toImmutable();
            if ($user->locked_until && $user->locked_until > $now) {
                return $this->locked((int) $now->diffInSeconds($user->locked_until));
            }
            if (! Hash::check($password, $user->password_hash)) {
                $expired = ! $user->first_failed_at || $user->first_failed_at < $now->subMinutes(config('puskesmas.login_lock_minutes'));
                $failures = $expired ? 1 : $user->failed_logins + 1;
                $lock = $failures >= config('puskesmas.login_max_failures');
                $user->update([
                    'failed_logins' => $lock ? 0 : $failures,
                    'first_failed_at' => $lock ? null : ($expired ? $now : $user->first_failed_at),
                    'locked_until' => $lock ? $now->addMinutes(config('puskesmas.login_lock_minutes')) : null,
                ]);

                return $lock
                    ? $this->locked(config('puskesmas.login_lock_minutes') * 60)
                    : new DomainError('INVALID_CREDENTIALS', self::BAD_CREDENTIALS, 422);
            }
            if ($user->status !== 'active') {
                return new DomainError('ACCOUNT_DISABLED', 'Akun ini tidak aktif. Hubungi admin Puskesmas.', 403);
            }
            if ($user->must_change_password && $user->temporary_password_expires_at < $now) {
                return new DomainError('TEMPORARY_PASSWORD_EXPIRED', 'Kata sandi sementara sudah kedaluwarsa. Hubungi admin Puskesmas.', 403);
            }
            $user->update(['failed_logins' => 0, 'first_failed_at' => null, 'locked_until' => null]);

            return $user;
        });

        return $result instanceof DomainError ? throw $result : $result;
    }

    private function locked(int $seconds): DomainError
    {
        $minutes = max(1, (int) ceil($seconds / 60));

        return new DomainError('LOGIN_LOCKED', "Terlalu banyak percobaan masuk. Coba lagi dalam $minutes menit.", 429);
    }

    public function startSession(Request $request, User $user): void
    {
        Auth::login($user); // merotasi ID sesi
        $id = Str::random(40);
        DB::table('login_sessions')->insert([
            'id' => $id, 'user_id' => $user->id, 'last_interaction_at' => now(), 'created_at' => now(),
        ]);
        $request->session()->put('login_session', $id);
    }

    public function endSession(Request $request): void
    {
        DB::table('login_sessions')->where('id', $request->session()->get('login_session'))->delete();
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    public function revokeSessions(User $user): void
    {
        DB::table('login_sessions')->where('user_id', $user->id)->delete();
    }

    public function changePassword(User $user, string $password): void
    {
        DB::transaction(function () use ($user, $password) {
            $user->update([
                'password_hash' => Hash::make($password), 'must_change_password' => false,
                'temporary_password_expires_at' => null,
            ]);
            $this->revokeSessions($user);
        });
    }

    /** FR-32. Kredensial sekali pakai yang tampil satu kali kepada admin dan memutus semua sesi. */
    public function issueTemporaryPassword(User $user): string
    {
        $plain = $this->temporaryPassword();
        DB::transaction(function () use ($user, $plain) {
            $user->update([
                'password_hash' => Hash::make($plain), 'must_change_password' => true,
                'temporary_password_expires_at' => now()->addHours(config('puskesmas.temporary_password_hours')),
                'failed_logins' => 0, 'first_failed_at' => null, 'locked_until' => null,
            ]);
            $this->revokeSessions($user);
        });

        return $plain;
    }

    private function temporaryPassword(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789'; // tanpa karakter yang mirip
        $chars = '';
        for ($i = 0; $i < 12; $i++) {
            $chars .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return implode('-', str_split($chars, 4));
    }
}
