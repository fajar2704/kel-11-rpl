@extends('layouts.base')
@section('title', 'Panel petugas')
@section('script', 'petugas')
@section('body')
@php $clinics = auth()->user()->clinics()->orderBy('sort_order')->get(['clinics.id', 'name', 'prefix']); @endphp
<div class="mx-auto flex min-h-screen max-w-[1440px] flex-col">
  <header class="flex flex-wrap items-center justify-between gap-space-4 border-b border-outline-variant bg-surface px-space-4 py-space-4 md:px-space-8">
    <div>
      <p class="text-label-md text-primary">Antrian Puskesmas · Panel Petugas · {{ auth()->user()->name }}</p>
      <h1 class="page-title">Antrian harian</h1>
    </div>
    <div class="flex flex-wrap items-center gap-space-3">
      <button id="open-verify" type="button" class="btn btn-secondary"><x-icon name="camera" /> Verifikasi kedatangan</button>
      <button id="open-walkin" type="button" class="btn btn-primary"><x-icon name="plus" /> Buat tiket loket</button>
      <a href="/layar" target="_blank" class="btn btn-quiet btn-sm">Layar TV</a>
      <a href="/ganti-sandi" class="btn btn-quiet btn-sm">Ganti sandi</a>
      <button type="button" data-logout class="btn btn-quiet btn-sm">Keluar</button>
    </div>
  </header>
  @if ($clinics->isEmpty())
    <main id="konten" class="p-space-8"><p class="card p-space-6">Anda belum ditugaskan ke poli mana pun. Hubungi admin untuk menambahkan penugasan.</p></main>
  @else
  <section aria-label="Pemilih poli dan tanggal" class="flex flex-wrap items-end justify-between gap-space-4 border-b border-outline-variant bg-surface px-space-4 py-space-4 md:px-space-8">
    <div class="flex w-full flex-wrap items-end gap-space-4 sm:w-auto">
      <label class="field w-full sm:w-auto sm:min-w-[220px]"><span class="field-label">Poli</span>
        <select id="clinic" class="input">@foreach ($clinics as $c)<option value="{{ $c->id }}">{{ $c->name }} (Kode {{ $c->prefix }})</option>@endforeach</select></label>
      <label class="field w-full sm:w-auto sm:min-w-[270px]"><span class="field-label">Tanggal layanan</span><select id="date" class="input tabular-nums"></select></label>
    </div>
    <div id="day-controls" class="flex flex-wrap items-center gap-space-3"></div>
  </section>
  <div class="flex flex-col gap-space-4 px-space-4 pt-space-4 empty:hidden md:px-space-8" id="banners"></div>
  <div id="message" hidden role="alert" tabindex="-1" class="notice notice-error mx-space-4 mt-space-4 md:mx-space-8"></div>
  <main id="konten" tabindex="-1" class="grid flex-1 grid-cols-1 items-start gap-space-6 px-space-4 py-space-6 md:px-space-8 lg:grid-cols-12">
    <section id="current" aria-labelledby="current-title" class="card flex flex-col gap-space-4 p-space-6 lg:col-span-5"><p>Memuat antrian…</p></section>
    <section id="queue" aria-labelledby="queue-title" class="card overflow-hidden lg:col-span-7"><p class="p-space-6">Memuat antrian…</p></section>
  </main>
  <p id="updated" class="hint px-space-4 pb-space-6 tabular-nums md:px-space-8"></p>
  @endif
</div>
<dialog id="verify" aria-labelledby="verify-title"><div class="flex flex-col gap-space-4 p-space-6">
  <div class="flex items-center justify-between"><h2 id="verify-title" class="text-title-lg">Verifikasi kedatangan</h2><button type="button" data-close aria-label="Tutup" class="btn btn-secondary px-space-2"><x-icon name="close" /></button></div>
  <p class="hint" data-context></p>
  <form id="verify-form" novalidate class="flex flex-col gap-space-3">
    <x-field name="code" label="Nomor tiket" hint="Contoh: U-029. Pemindai QR eksternal juga dapat dipakai di kolom ini." autocomplete="off" autocapitalize="characters" />
    <button class="btn btn-primary" data-busy="Memeriksa tiket…">Catat kedatangan</button>
  </form>
  <button id="scan" type="button" class="btn btn-secondary"><x-icon name="camera" /> <span>Pindai QR</span></button>
  <div id="scanner" hidden class="flex flex-col gap-space-2"><video id="video" playsinline muted class="aspect-square w-full rounded-control bg-on-background object-cover"></video><p class="hint">Arahkan kamera ke kode QR pada tiket pasien.</p></div>
  <div id="verify-result" role="status"></div>
</div></dialog>
<dialog id="walkin" aria-labelledby="walkin-title"><div class="flex flex-col gap-space-4 p-space-6">
  <div class="flex items-center justify-between"><h2 id="walkin-title" class="text-title-lg">Buat tiket loket</h2><button type="button" data-close aria-label="Tutup" class="btn btn-secondary px-space-2"><x-icon name="close" /></button></div>
  <p class="hint" data-context></p>
  <form id="walkin-form" novalidate class="flex flex-col gap-space-4">
    <x-field name="full_name" id="w-name" label="Nama pasien sesuai KTP" autocomplete="off" />
    <x-field name="nik" id="w-nik" label="NIK" hint="16 digit angka" inputmode="numeric" maxlength="16" autocomplete="off" />
    <x-field name="birth_date" id="w-birth" label="Tanggal lahir" type="date" autocomplete="off" />
    <button class="btn btn-primary" data-busy="Menerbitkan tiket…">Terbitkan tiket loket</button>
  </form>
  <div id="walkin-result" role="status" hidden class="flex flex-col gap-space-4"></div>
</div></dialog>
<div id="print-area" hidden></div>
@endsection
