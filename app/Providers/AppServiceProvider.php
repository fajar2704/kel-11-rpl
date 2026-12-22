<?php

namespace App\Providers;

use App\Domain\Support\Clock;
use App\Models\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Model::preventLazyLoading(false);
        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }
        // NFR-5: /up juga memeriksa koneksi basis data.
        Event::listen(DiagnosingHealth::class, fn () => DB::select('SELECT 1'));

        View::composer('layouts.*', function ($view) {
            $user = Auth::user();
            $view->with([
                'me' => $user,
                'unread' => $user?->role === 'patient' ? Notification::where('user_id', $user->id)->whereNull('read_at')->count() : 0,
                'demoClock' => Clock::offset() !== 0 ? Clock::local()->format('H.i') : null,
            ]);
        });
    }
}
