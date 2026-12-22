@extends('layouts.pasien')
@section('title', 'Ganti kata sandi')
@section('script', 'masuk')
@section('content')
<h1 class="page-title">Ganti kata sandi</h1>
@if (auth()->user()->must_change_password)
  <p class="notice notice-warning">Anda masuk dengan kata sandi sementara. Buat kata sandi baru untuk melanjutkan.</p>
@endif
<form id="form-password" novalidate class="card flex flex-col gap-space-4 p-space-4">
  <x-field name="current_password" label="Kata sandi saat ini" type="password" autocomplete="current-password" required />
  <x-field name="password" label="Kata sandi baru" hint="Minimal 8 karakter" type="password" autocomplete="new-password" required />
  <button class="btn btn-primary w-full" data-busy="Menyimpan…">Simpan kata sandi</button>
</form>
@endsection
