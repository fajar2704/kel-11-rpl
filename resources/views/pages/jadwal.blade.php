@extends('layouts.pasien')
@section('title', 'Jadwal poli')
@section('script', 'jadwal')
@section('content')
<section class="flex flex-col gap-space-4">
  <div class="flex flex-col gap-space-1">
    <h1 class="page-title">Jadwal poli</h1>
    <p class="text-on-surface-variant">Pilih hari kunjungan dan poli yang tersedia untuk mengambil nomor antrian.</p>
  </div>
  <div id="dates" role="group" aria-label="Pilih tanggal kunjungan" class="grid grid-cols-2 gap-space-2"></div>
</section>
<div id="stale" hidden role="status" class="notice notice-warning"></div>
<section id="list" aria-label="Daftar poli" aria-busy="true"><p class="card p-space-4">Memuat jadwal poli…</p></section>
<p id="updated" class="hint tabular-nums"></p>
@endsection
