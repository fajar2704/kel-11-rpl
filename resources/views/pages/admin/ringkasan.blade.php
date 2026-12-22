@extends('layouts.admin')
@section('title', 'Ringkasan layanan')
@section('script', 'admin-ringkasan')
@section('content')
<header class="flex flex-col gap-space-1"><h1 class="page-title">Ringkasan layanan</h1><p id="updated" class="text-on-surface-variant tabular-nums">Memuat ringkasan…</p></header>
<form id="filters" aria-label="Filter ringkasan" class="card flex flex-wrap items-end gap-space-4 p-space-4">
  <label class="field w-full sm:w-auto sm:min-w-[200px]"><span class="field-label">Poli</span><select name="clinic_id" class="input"><option value="">Semua poli</option></select></label>
  <label class="field w-full sm:w-auto"><span class="field-label">Tanggal kunjungan</span><input type="date" name="date" class="input"></label>
</form>
<div id="stale" hidden role="status" class="notice notice-warning"></div>
<section id="metrics" aria-label="Metrik antrian" class="grid grid-cols-1 items-stretch gap-space-4 sm:grid-cols-2 lg:grid-cols-4"></section>
<section id="clinics" aria-labelledby="clinics-title" class="card overflow-hidden"></section>
@endsection
