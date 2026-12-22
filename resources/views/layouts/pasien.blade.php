@extends('layouts.base')
@section('body')
<div class="mx-auto flex min-h-screen max-w-[560px] flex-col bg-background">
  <header class="border-b border-outline-variant bg-surface px-space-4 pb-space-3 pt-space-4">
    <div class="flex items-center justify-between gap-space-2">
      <div>
        <p class="text-label-md text-primary">Antrian Puskesmas</p>
        <p class="text-body-sm text-on-surface-variant">{{ config('puskesmas.name') }}</p>
      </div>
      @if ($me)
        <span class="text-right text-body-sm text-on-surface-variant">{{ $me->name }}</span>
      @else
        <a href="/masuk" class="btn btn-secondary btn-sm">Masuk</a>
      @endif
    </div>
    <nav aria-label="Navigasi utama" class="-mx-space-1 mt-space-3 flex items-center gap-space-2 overflow-x-auto px-space-1 py-space-1">
      @php
        $links = ['/' => 'Jadwal poli'];
        if ($me?->role === 'patient') $links += ['/tiket' => 'Tiket saya', '/notifikasi' => 'Notifikasi'];
        elseif ($me) $links += [$me->homePath() => 'Panel kerja'];
        $here = '/'.trim(request()->path(), '/');
      @endphp
      @foreach ($links as $href => $label)
        @php $current = $href === '/' ? $here === '/' : str_starts_with($here, $href); @endphp
        <a href="{{ $href }}" @if($current) aria-current="page" @endif class="btn btn-sm whitespace-nowrap {{ $current ? 'btn-primary' : 'btn-quiet' }}">{{ $label }}
          @if ($href === '/notifikasi')
            <span id="unread-badge" @if(!$unread) hidden @endif class="inline-flex h-6 min-w-6 items-center justify-center rounded-full px-space-1 text-label-md tabular-nums {{ $current ? 'bg-surface text-primary' : 'bg-primary text-on-primary' }}"><span data-count>{{ $unread }}</span><span class="sr-only"> belum dibaca</span></span>
          @endif
        </a>
      @endforeach
      @if ($me)
        <button type="button" data-logout class="btn btn-quiet btn-sm whitespace-nowrap">Keluar</button>
      @endif
    </nav>
  </header>
  <main id="konten" tabindex="-1" class="flex flex-1 flex-col gap-space-6 px-space-4 py-space-6">@yield('content')</main>
  <footer class="border-t border-outline-variant px-space-4 py-space-4 text-body-sm text-on-surface-variant"><a class="link" href="/privasi">Pemberitahuan privasi</a></footer>
</div>
@endsection
