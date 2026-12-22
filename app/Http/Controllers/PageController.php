<?php

namespace App\Http\Controllers;

use App\Domain\Support\Format;
use App\Models\Clinic;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Halaman hanya mengirim kerangka. Data diambil lewat API yang memeriksa akses di setiap permintaan. */
class PageController extends Controller
{
    public function auth(Request $request, string $tab)
    {
        if (Auth::check()) {
            return redirect(self::safePath($request->query('lanjut')) ?? $this->user()->homePath());
        }

        return view('pages.masuk', [
            'tab' => $tab,
            'next' => self::safePath($request->query('lanjut')),
            'expired' => $request->boolean('berakhir'),
            'pending' => self::pendingBooking($request->query('lanjut')),
        ]);
    }

    public function booking(Request $request)
    {
        return view('pages.ambil', [
            'clinicId' => (int) $request->query('poli'),
            'date' => (string) $request->query('tanggal'),
        ]);
    }

    public function ticket(?string $id = null)
    {
        return view('pages.tiket', ['ticketId' => $id]);
    }

    /** Ringkasan pemesanan yang akan dilanjutkan setelah masuk. */
    private static function pendingBooking(?string $path): ?string
    {
        $url = parse_url(self::safePath($path) ?? '');
        parse_str($url['query'] ?? '', $q);
        if (($url['path'] ?? '') !== '/ambil' || ! is_string($q['tanggal'] ?? null) || ! preg_match('/^\d{4}-\d\d-\d\d$/', $q['tanggal'])) {
            return null;
        }
        $clinic = Clinic::active()->find((int) ($q['poli'] ?? 0));

        return $clinic ? $clinic->name.' · '.Format::date($q['tanggal']) : null;
    }

    /** Hanya jalur lokal yang boleh menjadi tujuan setelah login. */
    public static function safePath(?string $path): ?string
    {
        return $path && preg_match('#^/(?![/\\\\])[^\\\\\x00-\x1f]*$#', $path) ? $path : null;
    }
}
