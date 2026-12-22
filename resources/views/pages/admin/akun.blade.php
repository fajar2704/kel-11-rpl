@extends('layouts.admin')
@section('title', 'Pengelolaan akun')
@section('script', 'admin-akun')
@section('content')
<header class="flex flex-wrap items-start justify-between gap-space-4">
  <div class="flex max-w-[640px] flex-col gap-space-1"><h1 class="page-title">Pengelolaan akun</h1><p class="text-on-surface-variant">Kelola akun petugas dan pasien, nonaktifkan akses, atau atur ulang kata sandi.</p></div>
  <button id="add" type="button" class="btn btn-primary"><x-icon name="plus" /> Tambah akun</button>
</header>
<div id="message" hidden role="status" tabindex="-1" class="notice"></div>
<form id="filters" role="search" class="flex flex-wrap items-end justify-between gap-space-4">
  <div id="roles" role="group" aria-label="Filter peran" class="flex flex-wrap gap-space-2">@foreach (['' => 'Semua', 'staff' => 'Petugas', 'patient' => 'Pasien', 'admin' => 'Admin'] as $r => $label)<button type="button" data-role="{{ $r }}" class="btn btn-secondary btn-sm">{{ $label }}</button>@endforeach</div>
  <label class="field w-full sm:w-[320px]"><span class="field-label">Cari nama, NIK, atau nomor HP lengkap</span><input name="q" type="search" class="input" autocomplete="off"></label>
</form>
<section id="list" class="card overflow-hidden"><p class="p-space-6">Memuat akun…</p></section>
<div id="pager" class="flex gap-space-2"></div>
<dialog id="editor" aria-labelledby="editor-title"><form novalidate class="flex flex-col gap-space-4 p-space-6">
  <h2 id="editor-title" class="text-title-lg"></h2>
  <div class="field" data-for="new"><label for="role" class="field-label">Peran</label><select id="role" name="role" class="input"><option value="staff">Petugas</option><option value="patient">Pasien</option><option value="admin">Admin</option></select></div>
  <div data-for="staff admin"><x-field name="name" label="Nama" autocomplete="off" /></div>
  <div data-for="patient" class="flex flex-col gap-space-4">
    <x-field name="full_name" label="Nama lengkap sesuai KTP" autocomplete="off" />
    <x-field name="nik" label="NIK" hint="16 digit angka" inputmode="numeric" maxlength="16" autocomplete="off" />
    <x-field name="birth_date" label="Tanggal lahir" type="date" autocomplete="off" />
  </div>
  <x-field name="phone" label="Nomor HP untuk masuk" type="tel" autocomplete="off" />
  <fieldset data-for="staff" class="flex flex-col gap-space-2"><legend class="field-label mb-space-2">Penugasan poli</legend><div id="assign" class="grid gap-space-2 sm:grid-cols-2"></div></fieldset>
  <div class="field" data-for="patient" data-field="identity_verified"><label class="choice items-start"><input type="checkbox" name="identity_verified" value="1"><span>KTP pasien sudah diperiksa. Jika NIK sudah tercatat, nama dan tanggal lahirnya diperbarui sesuai isian ini.</span></label><p class="field-error" data-error hidden></p></div>
  <div class="flex flex-wrap justify-end gap-space-3 pt-space-2"><button type="button" data-close class="btn btn-secondary">Kembali</button><button class="btn btn-primary" data-busy="Menyimpan…">Simpan</button></div>
</form></dialog>
@endsection
