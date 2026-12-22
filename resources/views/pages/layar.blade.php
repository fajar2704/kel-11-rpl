@extends('layouts.base')
@section('title', 'Layar ruang tunggu')
@section('script', 'layar')
@section('body')
<div class="mx-auto flex min-h-screen flex-col p-space-4 md:p-space-8 lg:h-screen">
  <header class="flex flex-wrap items-baseline justify-between gap-space-4 border-b-2 border-outline-variant pb-space-4">
    <div>
      <p class="text-label-lg text-primary">Antrian Puskesmas</p>
      <h1 class="page-title">Panggilan antrian · {{ config('puskesmas.name') }}</h1>
    </div>
    <div class="md:text-right">
      <p id="tv-date" class="text-body-md text-on-surface-variant"></p>
      <p id="tv-clock" class="page-title tabular-nums"></p>
    </div>
  </header>
  <div id="stale" hidden role="status" class="notice notice-warning mt-space-4 text-title-lg"></div>
  <main id="konten" tabindex="-1" class="flex min-h-0 flex-1 flex-col py-space-4"><p class="card p-space-8 text-title-lg">Memuat nomor panggilan…</p></main>
  <footer class="flex flex-wrap items-center justify-between gap-space-4 border-t border-outline-variant pt-space-3">
    <p id="updated" class="text-on-surface-variant tabular-nums"></p>
    <button id="fullscreen" type="button" class="btn btn-secondary btn-sm">Layar penuh</button>
  </footer>
</div>
@endsection
