@extends('layouts.pasien')
@section('title', 'Ambil antrian')
@section('script', 'ambil')
@section('content')
@php $p = auth()->user()->patient; @endphp
<a href="/" class="btn btn-secondary btn-sm self-start"><x-icon name="back" /> Kembali ke jadwal</a>
<h1 class="page-title">Ambil antrian</h1>
<section id="summary" data-clinic="{{ $clinicId }}" data-date="{{ $date }}" aria-label="Ringkasan poli dan tanggal" class="card flex flex-col gap-space-3 p-space-4"><p>Memuat jadwal poli…</p></section>
<section id="blocked" hidden role="alert" tabindex="-1" class="flex flex-col gap-space-3 rounded-card border border-error bg-error-container p-space-4 text-error"></section>
<form id="booking" hidden novalidate class="card flex flex-col gap-space-6 p-space-4">
  <fieldset class="flex flex-col gap-space-3">
    <legend class="mb-space-2 text-label-lg">Antrian ini untuk siapa?</legend>
    <label class="choice"><input type="radio" name="visitor" value="self" checked><span><span class="block text-label-lg">Untuk saya</span><span class="block text-body-sm text-on-surface-variant tabular-nums">{{ $p->full_name }} · NIK {{ \App\Domain\Support\Format::maskNik($p->nik) }}</span></span></label>
    <label class="choice"><input type="radio" name="visitor" value="family"><span><span class="block text-label-lg">Untuk anggota keluarga</span><span class="block text-body-sm text-on-surface-variant">Anak, orang tua, atau anggota keluarga lainnya</span></span></label>
  </fieldset>
  <div id="family" hidden class="flex flex-col gap-space-4 border-t border-outline-variant pt-space-4">
    <x-field name="family.full_name" label="Nama lengkap anggota keluarga" hint="Sesuai KTP, KIA, atau KK" autocomplete="off" />
    <x-field name="family.nik" label="NIK anggota keluarga" hint="16 digit angka" inputmode="numeric" maxlength="16" autocomplete="off" />
    <x-field name="family.birth_date" label="Tanggal lahir" type="date" autocomplete="off" />
    <div class="field" data-field="consent">
      <label class="choice items-start"><input type="checkbox" name="consent" value="1"><span>Saya berwenang mengisi data ini dan sudah membaca <a class="link" href="/privasi" target="_blank">pemberitahuan privasi</a>.</span></label>
      <p class="field-error" data-error hidden></p>
    </div>
  </div>
  <button class="btn btn-primary w-full" data-busy="Mengambil antrian…">Ambil antrian</button>
</form>
@endsection
