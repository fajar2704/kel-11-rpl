<?php

namespace App\Http\Middleware;

use App\Domain\Access\AccountService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * FR-6: sesi berakhir setelah 30 menit tanpa interaksi. Permintaan polling membawa
 * header X-Background-Poll dan tidak memperpanjang batas tersebut. Sesi yang barisnya
 * sudah dihapus (logout, akun dinonaktifkan, kata sandi diganti) langsung gugur.
 */
class EnforceSession
{
    public function __construct(private AccountService $accounts) {}

    public function handle(Request $request, Closure $next)
    {
        if (Auth::check()) {
            $id = $request->session()->get('login_session');
            $row = $id ? DB::table('login_sessions')->where('id', $id)->where('user_id', Auth::id())->first() : null;
            $limit = now()->subMinutes(config('puskesmas.idle_minutes'));
            if (! $row || $limit->gt($row->last_interaction_at) || Auth::user()->status !== 'active') {
                $this->accounts->endSession($request);
                $request->attributes->set('session_expired', true);
            } elseif (! $request->headers->has('X-Background-Poll') && now()->subSeconds(20)->gt($row->last_interaction_at)) {
                DB::table('login_sessions')->where('id', $id)->update(['last_interaction_at' => now()]);
            }
        }

        return $next($request);
    }
}
