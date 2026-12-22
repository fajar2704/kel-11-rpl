<img src="assets/icon.svg" width="64" height="64" alt="">

# Kel 11 RPL

Created in [T3 Code](https://t3.codes).

**Antrian Puskesmas**: aplikasi web antrian online untuk pasien, petugas loket/poli, admin, dan layar TV ruang tunggu. Tampilan mengikuti desain Stitch, perilaku mengikuti PRD.

## Menjalankan di Windows

Perlu Windows 10/11, MySQL Server 8.0 di lokasi bawaan, dan internet saat pertama kali dijalankan.

```powershell
powershell -ExecutionPolicy Bypass -File .\mulai.ps1 -JamDemo 08:45
```

Buka <http://127.0.0.1:8000>. PHP portabel dan data MySQL (port 3307) disimpan di `.tools\`, jadi XAMPP dan service MySQL yang sudah ada tidak berubah.

| Perintah | Kegunaan |
|---|---|
| `.\mulai.ps1` | Jalankan; jam antrian mengikuti jam komputer |
| `.\mulai.ps1 -JamDemo 08:45` | Geser jam antrian agar poli terlihat buka |
| `.\mulai.ps1 -JamDemo asli` | Kembali ke jam sebenarnya |
| `.\mulai.ps1 -Reset` | **Hapus** isi basis data dan isi ulang data demo |
| `.\mulai.ps1 -Berhenti` | Hentikan aplikasi dan basis data proyek |

Akun demo, semuanya dengan kata sandi `antrian123`:

| Peran | Nomor HP | Keterangan |
|---|---|---|
| Admin | 081200000001 | |
| Petugas | 081200000002 | Poli Umum, Lansia, KIA & KB |
| Petugas | 081200000003 | Poli Gigi |
| Pasien | 081200000010 | Siti Aminah |

Layar TV: <http://127.0.0.1:8000/layar> (tanpa masuk).

Data demo dibuat relatif terhadap tanggal saat pengisian. Pada hari lain, jalankan dengan `-Reset` agar contoh antrian hari ini muncul lagi.

## Susunan kode

- `app/Domain`: aturan bisnis. Semua perubahan antrian melalui `Queue/QueueService.php`.
- `app/Http`: API `/api/v1`, halaman, dan pembatasan peran.
- `resources/views`, `public/js`, `resources/css/app.css`: antarmuka (Blade, modul JavaScript, Tailwind).
- `config/puskesmas.php`: nama Puskesmas, zona waktu, batas pemesanan, batas lewati, masa simpan cadangan.
- `tests/Feature`: uji aturan bisnis, hak akses, dan konkurensi.

Setelah mengubah kelas CSS, bangun ulang dengan Tailwind v3 standalone:

```powershell
tailwindcss -c tailwind.config.js -i resources/css/app.css -o public/css/app.css --minify
```

Uji otomatis (membuat ulang isi basis data `antrian_test`, bukan data demo; buat basis data itu lebih dulu bila belum ada):

```powershell
.tools\php\php.exe vendor\bin\phpunit
```

## Dokumen

- [Panduan pasien](docs/panduan-pasien.md)
- [SOP petugas dan admin](docs/sop-petugas.md)
- [Operasional: pemasangan, basis data, cadangan](docs/operasional.md)
- [Daftar black box testing](docs/Daftar_Black_Box_Testing_Antrian_Puskesmas.docx)
- [White box testing](docs/White_Box_Testing_Antrian_Puskesmas.docx)
