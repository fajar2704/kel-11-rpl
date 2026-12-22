@extends('layouts.pasien')
@section('title', 'Notifikasi')
@section('script', 'notifikasi')
@section('content')
<section class="flex flex-col gap-space-3">
  <h1 class="page-title">Notifikasi</h1>
  <div id="stale" hidden role="status" class="notice notice-warning"></div>
  <div id="notifications"><p class="card p-space-4">Memuat notifikasi…</p></div>
</section>
@include('pages.partials.riwayat')
@endsection
