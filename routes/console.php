<?php

use Illuminate\Support\Facades\Schedule;

// Publikasi hari layanan, penutupan hari lampau, dan notifikasi saat layanan dibuka.
Schedule::command('antrian:rutin')->everyMinute()->withoutOverlapping(5);

// NFR-7: di luar jam layanan.
Schedule::command('backup:database')->dailyAt('01:00')->timezone(config('puskesmas.timezone'))->withoutOverlapping();
Schedule::command('antrian:bersihkan')->dailyAt('02:00')->timezone(config('puskesmas.timezone'));
