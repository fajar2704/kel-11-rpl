<?php

namespace App\Domain\Support;

use Carbon\CarbonImmutable;

/**
 * Jam domain antrian. Waktu kejadian memakai UTC, aturan kalender memakai zona Puskesmas.
 *
 * Pada APP_ENV=local, `php artisan demo:jam` dapat menggeser jam ini agar alur
 * layanan bisa dicoba di luar jam buka. Lingkungan lain selalu memakai jam server.
 */
final class Clock
{
    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->addSeconds(self::offset())->startOfSecond();
    }

    public static function local(): CarbonImmutable
    {
        return self::now()->setTimezone(self::zone());
    }

    /** Tanggal kunjungan hari ini (Y-m-d) menurut zona Puskesmas. */
    public static function today(): string
    {
        return self::local()->toDateString();
    }

    public static function tomorrow(): string
    {
        return self::local()->addDay()->toDateString();
    }

    public static function zone(): string
    {
        return config('puskesmas.timezone');
    }

    /** Mengubah tanggal dan jam setempat menjadi waktu UTC. */
    public static function at(string $date, string $time): CarbonImmutable
    {
        return CarbonImmutable::parse("$date $time", self::zone())->utc();
    }

    public static function offset(): int
    {
        static $cached = null;
        if (! app()->environment('local')) {
            return 0;
        }
        if ($cached === null) {
            $file = self::offsetFile();
            $cached = is_file($file) ? (int) (json_decode(file_get_contents($file), true)['offset'] ?? 0) : 0;
        }

        return $cached;
    }

    public static function offsetFile(): string
    {
        return storage_path('app/demo-clock.json');
    }
}
