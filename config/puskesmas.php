<?php

return [
    // Identitas resmi belum tersedia. Nama ini mengikuti contoh pada desain Stitch.
    'name' => env('PUSKESMAS_NAME', 'Puskesmas Melati Jaya'),

    // Zona IANA untuk tanggal kunjungan dan jam layanan. Waktu kejadian disimpan dalam UTC.
    'timezone' => env('PUSKESMAS_TIMEZONE', 'Asia/Jakarta'),
    'timezone_label' => env('PUSKESMAS_TIMEZONE_LABEL', 'WIB'),

    'online_cutoff_minutes' => 60,   // BR-3
    'skip_after_minutes' => 15,      // BR-5
    'max_skips' => 2,                // BR-5
    'near_threshold' => 3,           // FR-21
    'idle_minutes' => 30,            // FR-6
    'login_max_failures' => 5,       // NFR-13
    'login_lock_minutes' => 15,      // NFR-13, D-08
    'temporary_password_hours' => 24,

    'backup' => [
        'mysqldump' => env('MYSQLDUMP_PATH', 'mysqldump'),
        'directory' => env('BACKUP_DIR', storage_path('app/backups')),
        'keep_days' => (int) env('BACKUP_KEEP_DAYS', 14),
    ],
];
