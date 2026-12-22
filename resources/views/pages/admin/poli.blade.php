@extends('layouts.admin')
@section('title', 'Poli dan jadwal')
@section('script', 'admin-poli')
@section('content')
<header class="flex flex-wrap items-start justify-between gap-space-4">
  <div class="flex max-w-[640px] flex-col gap-space-1"><h1 class="page-title">Poli dan jadwal</h1><p class="text-on-surface-variant">Atur jam pelayanan, kuota harian, dan durasi rata-rata per pasien untuk perkiraan waktu tunggu.</p></div>
  <button id="add" type="button" class="btn btn-primary"><x-icon name="plus" /> Tambah poli</button>
</header>
<div id="message" hidden role="status" tabindex="-1" class="notice"></div>
<section id="list" class="card overflow-hidden"><p class="p-space-6">Memuat poli…</p></section>
<dialog id="editor" class="max-w-2xl" aria-labelledby="editor-title"><form novalidate class="flex flex-col gap-space-4 p-space-6">
  <h2 id="editor-title" class="text-title-lg"></h2>
  <div class="grid gap-space-4 sm:grid-cols-[1fr_120px]">
    <x-field name="name" label="Nama poli" />
    <x-field name="prefix" label="Awalan nomor" maxlength="3" autocapitalize="characters" />
  </div>
  <x-field name="description" label="Deskripsi singkat" />
  <x-field name="avg_minutes" label="Durasi rata-rata per pasien (menit)" type="number" min="1" max="240" />
  <fieldset class="flex flex-col gap-space-2"><legend class="field-label mb-space-2">Jadwal per hari</legend><div id="days" class="flex flex-col gap-space-2"></div><p id="schedule-error" class="field-error" role="alert" hidden></p></fieldset>
  <div class="flex flex-wrap justify-end gap-space-3 pt-space-2"><button type="button" data-close class="btn btn-secondary">Kembali</button><button class="btn btn-primary" data-busy="Menyimpan…">Simpan perubahan</button></div>
</form></dialog>
@endsection
