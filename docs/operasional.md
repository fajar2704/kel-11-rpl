# Operasional

## Pemasangan produksi

Perlu PHP 8.4 (`pdo_mysql`, `mbstring`, `intl`, `gd`, `zip`), MySQL 8.0, server web dengan HTTPS, dan document root ke folder `public`. Jangan memakai `artisan serve` atau `mulai.ps1`.

1. `composer install --no-dev --optimize-autoloader`
2. Salin `.env.example` ke `.env`, lalu atur:
   - `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://...`
   - `SESSION_SECURE_COOKIE=true`
   - `PUSKESMAS_NAME`, `PUSKESMAS_TIMEZONE`, `PUSKESMAS_TIMEZONE_LABEL`
   - `DB_*` dengan pengguna khusus aplikasi, bukan `root`
   - `MYSQLDUMP_PATH`, dan `BACKUP_DIR` di media lain
3. `php artisan key:generate`, lalu `php artisan migrate --force`. Jangan menjalankan seeder.
4. `php artisan admin:buat "Nama Admin" 08xxxxxxxxxx`. Masuk dengan sandi sementara dan segera ganti.
5. Jalankan penjadwal setiap menit: `* * * * * php /lokasi/artisan schedule:run`.
6. `php artisan optimize`

Pemindaian QR memakai kamera hanya berfungsi lewat HTTPS atau `127.0.0.1`.

## Tugas terjadwal

| Perintah | Waktu | Fungsi |
|---|---|---|
| `antrian:rutin` | Setiap menit | Menerbitkan hari layanan, menutup hari yang lewat, mengirim notifikasi |
| `backup:database` | 01.00 | Cadangan terkompresi, disimpan 14 hari |
| `antrian:bersihkan` | 02.00 | Membersihkan data teknis kedaluwarsa |

## Memulihkan cadangan

Pulihkan ke basis data **baru**, periksa, baru arahkan `DB_DATABASE` ke sana:

```bash
mysql -u root -p -e "CREATE DATABASE antrian_pulih CHARACTER SET utf8mb4"
gunzip -c antrian-TANGGAL.sql.gz | mysql -u root -p antrian_pulih
```

Cadangan memuat data pribadi (NIK). Batasi aksesnya dan uji pemulihan secara berkala. Cadangan harian berarti data hingga 24 jam terakhir dapat hilang; bila tidak dapat diterima, aktifkan binary log MySQL.

## Basis data

Waktu kejadian disimpan dalam UTC, tanggal kunjungan dalam zona Puskesmas.

| Tabel | Isi |
|---|---|
| `users`, `patients`, `login_sessions` | Akun, identitas pasien, sesi masuk |
| `clinics`, `clinic_schedules`, `staff_clinic_assignments`, `service_closures` | Poli, jadwal mingguan, penugasan petugas, penutupan |
| `service_days` | Poli pada satu tanggal: kuota, jam, nomor terakhir, status jeda/tutup |
| `tickets`, `ticket_events`, `ticket_qr_tokens` | Tiket, riwayat perubahan, token QR |
| `active_tickets`, `current_calls` | Penjaga satu tiket aktif per pasien dan satu panggilan per poli |
| `request_keys` | Kunci idempotensi agar permintaan ulang tidak menggandakan tiket |
| `notifications`, `admin_audit_events`, `service_day_events` | Notifikasi pasien, jejak tindakan admin dan perubahan hari layanan |

Skema lengkap ada di `database/migrations`.

## Bila terjadi masalah

Pesan galat menyertakan `request_id`; cari nilainya di `storage/logs`. Pemeriksaan hidup tersedia di `/up`.
