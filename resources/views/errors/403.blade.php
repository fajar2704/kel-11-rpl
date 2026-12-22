@extends('layouts.pasien')
@section('title', 'Akses ditolak')
@section('content')
<h1 class="page-title">Akses ditolak</h1>
<p>{{ $message ?? 'Akun Anda tidak memiliki akses ke halaman ini.' }}</p>
<a href="{{ auth()->user()?->homePath() ?? '/' }}" class="btn btn-primary self-start">Buka halaman saya</a>
@endsection
