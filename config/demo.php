<?php

/*
|--------------------------------------------------------------------------
| Seeder data contoh
|--------------------------------------------------------------------------
|
| Semua pembacaan environment untuk seeder data contoh HANYA terjadi di
| file ini. Setelah `php artisan config:cache`, file `.env` tidak lagi
| dibaca saat runtime, sehingga seeder harus memakai `config()` agar nilai
| yang sudah di-cache tetap tersedia di staging.
|
| - `allow_seed`    : opt-in eksplisit untuk mengizinkan seeder berjalan.
| - `force_seed`    : izin membersihkan HANYA baris `data_origin=dummy`.
| - `user_password` : password akun contoh; TIDAK ada nilai bawaan di kode.
|
*/

return [
    'allow_seed' => (bool) env('ALLOW_DEMO_SEED', false),
    'force_seed' => (bool) env('DEMO_SEED_FORCE', false),
    'user_password' => (string) env('DEMO_USER_PASSWORD', ''),
];
