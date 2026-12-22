<?php

namespace App\Domain\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

final class Format
{
    private const DAYS = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];

    public const MONTHS = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

    public static function date(string|CarbonInterface $date, bool $weekday = true): string
    {
        $d = CarbonImmutable::parse($date);

        return ($weekday ? self::DAYS[$d->dayOfWeek].', ' : '').$d->day.' '.self::MONTHS[$d->month].' '.$d->year;
    }

    public static function month(string $yearMonth): string
    {
        [$y, $m] = explode('-', $yearMonth);

        return self::MONTHS[(int) $m].' '.$y;
    }

    /** Jam layanan dari kolom TIME, misalnya 07.30. */
    public static function hour(?string $time): ?string
    {
        return $time ? str_replace(':', '.', substr($time, 0, 5)) : null;
    }

    public static function maskNik(string $nik): string
    {
        return substr($nik, 0, 4).'••••••••'.substr($nik, -4);
    }

    public static function name(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name));
    }

    public static function phone(?string $phone): ?string
    {
        if ($phone === null || $phone === '') {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $phone);

        return str_starts_with($digits, '62') ? '0'.substr($digits, 2) : $digits;
    }
}
