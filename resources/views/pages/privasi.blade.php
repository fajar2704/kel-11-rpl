@extends('layouts.pasien')
@section('title', 'Pemberitahuan privasi')
@section('content')
<h1 class="page-title">Pemberitahuan privasi</h1>
<p class="notice notice-warning">Draf untuk masa uji coba. Dasar pemrosesan, masa simpan, dan kontak penanggung jawab data perlu disahkan Puskesmas sebelum dipakai dengan data nyata.</p>
<section class="card flex flex-col gap-space-4 p-space-4">
  <div><h2 class="text-title-lg">Data yang dikumpulkan</h2><p>Untuk akun: NIK, nama, tanggal lahir, jenis kelamin, nomor HP, dan alamat. Untuk tiket keluarga atau loket: NIK, nama, dan tanggal lahir.</p></div>
  <div><h2 class="text-title-lg">Kegunaan data</h2><p>Data dipakai untuk mengenali pasien, mencegah tiket ganda, memverifikasi kedatangan, dan menyusun laporan jumlah kunjungan per poli.</p></div>
  <div><h2 class="text-title-lg">Siapa yang dapat melihat</h2><p>Akun pemesan melihat tiket yang dibuatnya. Petugas melihat nama, tanggal lahir, dan empat digit akhir NIK pasien di poli tempatnya bertugas. Layar ruang tunggu hanya menampilkan nama poli dan nomor antrian.</p></div>
  <div><h2 class="text-title-lg">Permintaan Anda</h2><p>Untuk memperbaiki data atau menanyakan penggunaannya, hubungi loket {{ config('puskesmas.name') }} dengan membawa KTP.</p></div>
</section>
@endsection
