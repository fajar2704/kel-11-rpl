@extends('layouts.pasien')
@section('title', $tab === 'masuk' ? 'Masuk' : 'Daftar akun pasien')
@section('script', 'masuk')
@section('content')
@php $q = $next ? '?'.http_build_query(['lanjut' => $next]) : ''; @endphp
<div class="flex flex-col gap-space-2">
  <h1 class="page-title">{{ $tab === 'masuk' ? 'Masuk' : 'Daftar akun pasien' }}</h1>
  <p class="text-on-surface-variant">{{ $tab === 'masuk' ? 'Masuk untuk mengambil nomor antrian atau melihat tiket Anda.' : 'Isi data sesuai KTP. Akun dipakai untuk mengambil antrian bagi Anda dan keluarga.' }}</p>
</div>
@if ($expired)
  <p class="notice notice-warning" role="status">Sesi berakhir. Masuk kembali untuk melanjutkan.</p>
@endif
@if ($pending)
  <div class="flex flex-col gap-space-1 rounded-card border border-primary bg-success-container p-space-4 text-success">
    <p class="text-label-md">Melanjutkan pemesanan Anda</p>
    <p class="text-body-sm">{{ $pending }}</p>
  </div>
@endif
<section class="card flex flex-col gap-space-6 p-space-4">
  <nav aria-label="Masuk atau daftar" class="grid grid-cols-2 gap-space-2 rounded-control bg-surface-container p-space-1">
    @foreach (['masuk' => 'Masuk', 'daftar' => 'Daftar akun'] as $key => $label)
      <a href="/{{ $key }}{{ $q }}" @if($tab === $key) aria-current="page" @endif class="btn {{ $tab === $key ? 'border-outline-variant bg-surface' : 'text-on-surface-variant hover:text-on-surface' }}">{{ $label }}</a>
    @endforeach
  </nav>
  @if ($tab === 'masuk')
    <form id="form-login" novalidate class="flex flex-col gap-space-4">
      <input type="hidden" name="next" value="{{ $next }}">
      <x-field name="identifier" label="NIK atau nomor HP" inputmode="numeric" autocomplete="username" required />
      <x-field name="password" label="Kata sandi" type="password" autocomplete="current-password" required />
      <button class="btn btn-primary w-full" data-busy="Memeriksa…">{{ $pending ? 'Masuk dan lanjutkan' : 'Masuk' }}</button>
      <p class="hint">Lupa kata sandi? Bawa KTP ke loket. Admin akan membuat kata sandi sementara.</p>
    </form>
  @else
    <form id="form-register" novalidate class="flex flex-col gap-space-4">
      <input type="hidden" name="next" value="{{ $next }}">
      <x-field name="full_name" label="Nama lengkap sesuai KTP" autocomplete="name" required />
      <x-field name="nik" label="Nomor Induk Kependudukan (NIK)" hint="16 digit angka" inputmode="numeric" maxlength="16" autocomplete="off" required />
      <x-field name="birth_date" label="Tanggal lahir" type="date" autocomplete="bday" required />
      <fieldset class="field" data-field="sex">
        <legend class="field-label mb-space-2">Jenis kelamin</legend>
        <div class="grid grid-cols-1 gap-space-2 min-[360px]:grid-cols-2">
          <label class="choice"><input type="radio" name="sex" value="P"> Perempuan</label>
          <label class="choice"><input type="radio" name="sex" value="L"> Laki-laki</label>
        </div>
        <p class="field-error" data-error hidden></p>
      </fieldset>
      <x-field name="phone" label="Nomor HP" hint="Dapat dipakai untuk masuk. Contoh: 081234567890" type="tel" inputmode="tel" autocomplete="tel" required />
      <x-field name="address" label="Alamat" autocomplete="street-address" required />
      <x-field name="password" label="Buat kata sandi" hint="Minimal 8 karakter" type="password" autocomplete="new-password" required />
      <div class="field" data-field="consent">
        <label class="choice items-start"><input type="checkbox" name="consent" value="1"><span>Saya sudah membaca <a class="link" href="/privasi" target="_blank">pemberitahuan privasi</a> dan menyetujui penggunaan data saya untuk layanan antrian.</span></label>
        <p class="field-error" data-error hidden></p>
      </div>
      <button class="btn btn-primary w-full" data-busy="Mendaftarkan akun…">{{ $pending ? 'Daftar dan lanjutkan' : 'Daftar akun pasien' }}</button>
    </form>
  @endif
</section>
@endsection
