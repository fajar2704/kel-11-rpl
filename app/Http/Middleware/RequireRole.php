<?php

namespace App\Http\Middleware;

use App\Domain\Support\DomainError;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Penggunaan: role:patient, role:staff, role:admin, atau role:any. */
class RequireRole
{
    public function handle(Request $request, Closure $next, string $role)
    {
        $user = Auth::user();
        $api = $request->is('api/*');
        if (! $user) {
            if ($api) {
                throw new DomainError('UNAUTHENTICATED', 'Sesi berakhir. Masuk kembali untuk melanjutkan.', 401);
            }

            return redirect('/masuk?'.http_build_query(array_filter([
                'lanjut' => $request->getRequestUri(), 'berakhir' => $request->attributes->get('session_expired') ? 1 : null,
            ])));
        }
        if ($user->must_change_password && ! $request->is('ganti-sandi', 'api/v1/auth/*')) {
            if ($api) {
                throw new DomainError('PASSWORD_CHANGE_REQUIRED', 'Ganti kata sandi sementara sebelum melanjutkan.', 403);
            }

            return redirect('/ganti-sandi');
        }
        if ($role !== 'any' && $user->role !== $role) {
            throw new DomainError('FORBIDDEN', 'Akun Anda tidak memiliki akses ke bagian ini.', 403);
        }

        return $next($request);
    }
}
