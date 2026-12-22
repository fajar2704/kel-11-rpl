<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="csrf-token" content="{{ csrf_token() }}">
  <title>@yield('title') · Antrian Puskesmas</title>
  <link rel="icon" href="/icon.svg" type="image/svg+xml">
  <link rel="preload" href="/fonts/atkinson-hyperlegible-next.woff2" as="font" type="font/woff2" crossorigin>
  <link rel="stylesheet" href="/css/app.css?v={{ @filemtime(public_path('css/app.css')) }}">
</head>
<body data-role="{{ $me?->role }}" data-tz="{{ config('puskesmas.timezone') }}" data-tz-label="{{ config('puskesmas.timezone_label') }}">
  <a href="#konten" class="btn btn-primary sr-only z-50 focus:not-sr-only focus:fixed focus:left-space-4 focus:top-space-4 focus:inline-flex focus:px-space-4 focus:py-space-2">Lewati ke konten utama</a>
  @if ($demoClock)
    <p class="bg-warning-container px-space-4 py-space-1 text-center text-body-sm text-warning">Mode demo · jam antrian digeser ke {{ $demoClock }} {{ config('puskesmas.timezone_label') }}, bukan jam sebenarnya.</p>
  @endif
  @yield('body')
  <div id="live" class="sr-only" role="status" aria-live="polite"></div>
  @hasSection('script')
    <script type="module" src="/js/pages/@yield('script').js?v={{ @filemtime(public_path('js/pages/'.trim($__env->yieldContent('script')).'.js')) }}"></script>
  @else
    <script type="module" src="/js/core.js"></script>
  @endif
</body>
</html>
