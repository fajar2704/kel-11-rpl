@extends('layouts.admin')
@section('title', 'Laporan layanan')
@section('script', 'admin-laporan')
@section('content')
<header class="flex flex-wrap items-start justify-between gap-space-4">
  <div class="flex flex-col gap-space-1"><h1 class="page-title">Laporan layanan</h1><p class="text-on-surface-variant">Bandingkan tiket terbit dan kunjungan selesai menurut poli dan periode.</p></div>
  <div class="flex flex-wrap items-center gap-space-2">
    @foreach (['pdf' => 'Unduh PDF', 'xlsx' => 'Unduh Excel', 'csv' => 'Unduh CSV'] as $format => $label)
      <button type="button" data-export="{{ $format }}" data-busy="Menyiapkan…" class="btn btn-secondary btn-sm"><x-icon name="download" /> <span>{{ $label }}</span></button>
    @endforeach
  </div>
</header>
<form id="filters" aria-label="Filter laporan" class="card flex flex-wrap items-end gap-space-4 p-space-4">
  <label class="field w-full sm:w-auto sm:min-w-[180px]"><span class="field-label">Poli</span><select name="clinic_id" class="input"><option value="">Semua poli</option></select></label>
  <fieldset class="field"><legend class="field-label mb-space-2">Kelompokkan</legend><div id="group" class="flex flex-wrap gap-space-2">
    @foreach (['day' => 'Harian', 'month' => 'Bulanan', 'year' => 'Tahunan'] as $g => $label)<button type="button" data-group="{{ $g }}" class="btn btn-secondary btn-sm">{{ $label }}</button>@endforeach
  </div></fieldset>
  <label class="field w-full sm:w-auto"><span class="field-label">Dari tanggal</span><input type="date" name="from" class="input"></label>
  <label class="field w-full sm:w-auto"><span class="field-label">Sampai tanggal</span><input type="date" name="to" class="input"></label>
</form>
<div id="message" hidden role="alert" class="notice notice-error"></div>
<div id="report" class="flex flex-col gap-space-6"><p class="card p-space-6">Memuat laporan…</p></div>
@endsection
