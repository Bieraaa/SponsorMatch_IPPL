<?php

/*
 |--------------------------------------------------------------------------
 | Konfigurasi seeder admin
 |--------------------------------------------------------------------------
 |
 | Nilai untuk Database\Seeders\AdminSeeder. Dibaca dari env saat config
 | dimuat, lalu tersedia lewat config() sehingga tetap bekerja setelah
 | `php artisan config:cache`. Tidak ada nilai default untuk email/password:
 | seeder gagal (fail-closed) bila kosong.
 |
 */

return [
    'seed' => [
        'name' => (string) env('ADMIN_NAME', ''),
        'email' => (string) env('ADMIN_EMAIL', ''),
        'password' => (string) env('ADMIN_PASSWORD', ''),
    ],
];
