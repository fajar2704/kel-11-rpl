@extends('layouts.admin')
@section('title', 'Penutupan dan hari libur')
@section('script', 'admin-penutupan')
@section('content')
<header class="flex flex-col gap-space-1"><h1 class="page-title">Penutupan dan hari libur</h1><p class="text-on-surface-variant">Jadwalkan libur Puskesmas atau penutupan poli. Tiket yang sudah terbit tetap tercatat dan pemesannya diberi tahu.</p></header>
<div id="message" hidden role="status" tabindex="-1" class="notice"></div>
<div class="grid grid-cols-1 items-start gap-space-6 lg:grid-cols-12">
  <form id="closure" novalidate class="card flex flex-col gap-space-4 p-space-6 lg:col-span-5">
    <h2 class="text-title-lg">Buat jadwal penutupan</h2>
    <label class="field"><span class="field-label">Cakupan penutupan</span><select name="clinic_id" class="input"><option value="">Libur seluruh Puskesmas</option></select></label>
    <x-field name="date" label="Tanggal" type="date" />
    <x-field name="reason" label="Alasan penutupan" hint="Alasan ini tampil kepada publik." maxlength="160" />
    <p id="impact" role="status" class="rounded-control border border-warning bg-warning-container p-space-4 text-body-sm text-warning" hidden></p>
    <button class="btn btn-danger-soft" data-busy="Menyimpan…">Simpan penutupan</button>
  </form>
  <section class="card overflow-hidden lg:col-span-7"><h2 class="border-b border-outline-variant p-space-4 text-title-lg">Daftar libur dan penutupan</h2><div id="list"><p class="p-space-4">Memuat penutupan…</p></div></section>
</div>
@endsection
