@extends('layouts.pasien')
@section('title', $ticketId ? 'Detail tiket' : 'Tiket saya')
@section('script', 'tiket')
@section('content')
<div class="flex flex-wrap items-center justify-between gap-space-3">
  <h1 class="page-title">{{ $ticketId ? 'Detail tiket' : 'Tiket saya' }}</h1>
  <button id="pause" type="button" class="btn btn-secondary btn-sm">Jeda pembaruan</button>
</div>
<div id="stale" hidden role="status" class="notice notice-warning"></div>
<div id="tickets" data-id="{{ $ticketId }}" class="flex flex-col gap-space-6"><p class="card p-space-4">Memuat tiket…</p></div>
@if ($ticketId)
  <a href="/tiket" class="btn btn-secondary self-start">Lihat semua tiket</a>
@else
  @include('pages.partials.riwayat')
@endif
@endsection
