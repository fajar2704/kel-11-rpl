@extends('layouts.base')
@section('body')
@php
  $menu = ['/admin' => 'Ringkasan', '/admin/laporan' => 'Laporan', '/admin/poli' => 'Poli dan jadwal', '/admin/penutupan' => 'Penutupan', '/admin/akun' => 'Akun'];
  $here = '/'.trim(request()->path(), '/');
@endphp
<div class="flex min-h-screen flex-col lg:flex-row">
  <aside class="flex w-full shrink-0 flex-col gap-space-4 border-b border-outline-variant bg-surface p-space-4 lg:w-[260px] lg:border-b-0 lg:border-r">
    <div class="flex items-center justify-between gap-space-3">
      <div>
        <p class="text-label-md text-primary">Antrian Puskesmas</p>
        <p class="text-body-sm text-on-surface-variant">Admin · {{ config('puskesmas.name') }}</p>
      </div>
      <button type="button" id="menu-toggle" aria-expanded="false" aria-controls="menu" class="btn btn-secondary btn-sm lg:hidden">Menu</button>
    </div>
    <div id="menu" class="hidden flex-1 flex-col justify-between gap-space-6 lg:flex">
      <nav aria-label="Menu dasbor admin" class="flex flex-col gap-space-2">
        @foreach ($menu as $href => $label)
          <a href="{{ $href }}" @if($here === $href) aria-current="page" @endif class="btn justify-start px-space-3 {{ $here === $href ? 'btn-primary' : 'hover:bg-surface-container' }}">{{ $label }}</a>
        @endforeach
      </nav>
      <div class="flex flex-col gap-space-2 border-t border-outline-variant pt-space-4">
        <a href="/ganti-sandi" class="btn btn-sm justify-start hover:bg-surface-container">Ganti sandi</a>
        <button type="button" data-logout class="btn btn-secondary btn-sm justify-start">Keluar</button>
      </div>
    </div>
  </aside>
  <main id="konten" tabindex="-1" class="flex min-w-0 max-w-[1100px] flex-1 flex-col gap-space-6 p-space-4 md:p-space-8">@yield('content')</main>
</div>
@endsection
