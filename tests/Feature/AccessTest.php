<?php

namespace Tests\Feature;

use App\Http\Controllers\PageController;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AccessTest extends TestCase
{
    use RefreshDatabase;

    private const FORM = ['nik' => '3273010101900001', 'full_name' => 'Pasien Baru', 'birth_date' => '1990-01-01', 'sex' => 'P', 'phone' => '+62 812-3456-7890', 'address' => 'Jl. Contoh 1', 'password' => 'rahasia-uji', 'consent' => true];

    private function login(string $id, string $password = 'rahasia-uji')
    {
        return $this->postJson('/api/v1/auth/login', ['identifier' => $id, 'password' => $password]);
    }

    public function test_pendaftaran_dan_masuk_dengan_nik_atau_telepon(): void
    {
        $this->postJson('/api/v1/auth/register', self::FORM + ['next' => '/ambil?poli=1&tanggal=2027-01-12'])->assertCreated()->assertJson(['redirect' => '/ambil?poli=1&tanggal=2027-01-12']);
        $user = User::first();
        $this->assertStringStartsWith('$argon2id$', $user->password_hash);
        foreach (['3273010101900001', '081234567890', '6281234567890'] as $id) {
            $this->app['auth']->forgetGuards();
            $this->login($id)->assertOk()->assertJson(['redirect' => '/tiket']);
            $this->assertAuthenticatedAs($user);
        }
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->login('081234567890', 'salah-sekali')->assertStatus(422)->assertJson(['code' => 'INVALID_CREDENTIALS']);
        $this->assertGuest();
    }

    /** Pasien di Wi-Fi yang sama tidak boleh ditolak mendaftar karena orang lain sedang masuk. */
    public function test_batas_login_dan_pendaftaran_dihitung_terpisah(): void
    {
        foreach (range(1, 12) as $n) {
            $this->login(sprintf('0899%08d', $n))->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/register', self::FORM)->assertCreated();
    }

    public function test_validasi_pendaftaran(): void
    {
        $this->postJson('/api/v1/auth/register', ['nik' => '12345'] + self::FORM)->assertStatus(422)->assertJsonPath('errors.nik.0', 'NIK harus terdiri dari 16 digit angka.');
        $this->postJson('/api/v1/auth/register', [])->assertJsonStructure(['errors' => ['nik', 'full_name', 'birth_date', 'sex', 'phone', 'address', 'password', 'consent'], 'request_id']);
        // Profil tanpa akun hanya dapat ditautkan lewat verifikasi admin (D-04).
        Patient::create(['nik' => self::FORM['nik'], 'full_name' => 'Pasien Baru', 'birth_date' => '1990-01-01']);
        $this->postJson('/api/v1/auth/register', self::FORM)->assertStatus(422)->assertJsonStructure(['errors' => ['nik']]);
        $this->send($this->admin(), 'POST', 'admin/users', ['role' => 'patient', 'identity_verified' => true] + self::FORM)->assertCreated()->assertJsonStructure(['temporary_password']);
        $this->assertSame(1, Patient::count());
    }

    public function test_pembekuan_setelah_lima_kegagalan_lintas_pengenal(): void
    {
        $user = $this->patientUser();
        for ($i = 0; $i < 4; $i++) {
            $this->login($i % 2 ? $user->login_phone : $user->patient->nik, 'salah-sekali')->assertStatus(422);
        }
        $this->login($user->patient->nik, 'salah-sekali')->assertStatus(429)->assertJson(['code' => 'LOGIN_LOCKED']);
        $this->login($user->login_phone)->assertStatus(429);
        $this->travel(16)->minutes();
        $this->login($user->login_phone)->assertOk();
        // Pengenal yang tidak terdaftar berperilaku sama.
        for ($i = 0; $i < 4; $i++) {
            $this->login('089999999999')->assertStatus(422);
        }
        $this->login('089999999999')->assertStatus(429);
    }

    public function test_sesi_menganggur_walau_polling(): void
    {
        $user = $this->patientUser();
        $this->login($user->login_phone)->assertOk();
        for ($i = 0; $i < 3; $i++) {
            $this->travel(9)->minutes();
            $this->getJson('/api/v1/tickets', ['X-Background-Poll' => '1'])->assertOk();
        }
        $this->travel(4)->minutes();
        $this->getJson('/api/v1/tickets')->assertStatus(401)->assertJson(['code' => 'UNAUTHENTICATED']);

        $this->app['auth']->forgetGuards();
        $this->login($user->login_phone)->assertOk();
        $this->travel(20)->minutes();
        $this->getJson('/api/v1/tickets')->assertOk(); // interaksi nyata memperpanjang
        $this->travel(20)->minutes();
        $this->getJson('/api/v1/tickets')->assertOk();
    }

    public function test_logout_dan_pencabutan_sesi(): void
    {
        $user = $this->patientUser();
        $this->login($user->login_phone);
        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertSame(0, DB::table('login_sessions')->count());
        $this->getJson('/api/v1/tickets')->assertUnauthorized();

        $this->login($user->login_phone)->assertOk();
        $user->update(['status' => 'disabled']);
        DB::table('login_sessions')->where('user_id', $user->id)->delete();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/tickets')->assertUnauthorized();
        $this->login($user->login_phone)->assertForbidden()->assertJson(['code' => 'ACCOUNT_DISABLED']);
    }

    public function test_reset_kata_sandi_oleh_admin(): void
    {
        $user = $this->patientUser();
        $this->as($user); // sesi lama
        $admin = $this->admin();
        $password = $this->send($admin, 'POST', "admin/users/{$user->id}/reset-password")->assertOk()->json('temporary_password');
        $this->assertSame(0, DB::table('login_sessions')->where('user_id', $user->id)->count());
        $this->app['auth']->forgetGuards();
        $this->login($user->login_phone, $password)->assertJson(['redirect' => '/ganti-sandi']);
        $this->getJson('/api/v1/tickets')->assertForbidden()->assertJson(['code' => 'PASSWORD_CHANGE_REQUIRED']);
        $this->get('/tiket')->assertRedirect('/ganti-sandi');
        $this->postJson('/api/v1/auth/password', ['current_password' => $password, 'password' => 'sandi-baru-uji'])->assertOk();
        $this->getJson('/api/v1/tickets')->assertOk();

        $password = $this->send($admin, 'POST', "admin/users/{$user->id}/reset-password")->json('temporary_password');
        $this->travel(25)->hours();
        $this->app['auth']->forgetGuards();
        $this->login($user->login_phone, $password)->assertForbidden();
        $this->assertStringNotContainsString($password, (string) DB::table('admin_audit_events')->pluck('details')->implode(''));
    }

    public function test_batas_peran_halaman_dan_api(): void
    {
        $this->get('/petugas')->assertRedirect('/masuk?lanjut=%2Fpetugas');
        $this->getJson('/api/v1/admin/users')->assertUnauthorized();
        $patient = $this->patientUser();
        foreach (['/petugas', '/admin', '/admin/akun'] as $page) {
            $this->as($patient)->get($page)->assertForbidden();
        }
        foreach (['users', 'dashboard', 'clinics', 'closures', 'reports'] as $api) {
            $this->as($patient)->getJson("/api/v1/admin/$api")->assertForbidden();
            $this->as($this->staff())->getJson("/api/v1/admin/$api")->assertForbidden();
        }
        $admin = $this->admin();
        $this->send($admin, 'POST', "admin/users/{$admin->id}/disable")->assertStatus(409);
    }

    public function test_tujuan_login_hanya_jalur_lokal(): void
    {
        foreach (['//jahat.example', '/\\jahat.example', 'https://jahat.example', "/a\nb", ''] as $bad) {
            $this->assertNull(PageController::safePath($bad), $bad);
        }
        $this->assertSame('/tiket', PageController::safePath('/tiket'));
    }

    public function test_cookie_dan_header(): void
    {
        $r = $this->get('/');
        $cookie = collect($r->headers->getCookies())->first(fn ($c) => $c->getName() === config('session.cookie'));
        $this->assertTrue($cookie->isHttpOnly() && $cookie->isSecure());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertStringContainsString("default-src 'self'", $r->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-store', $this->getJson('/api/v1/display')->headers->get('Cache-Control'));
    }
}
