# Usulan 02 — `AdminSeeder` memakai `config()`

**Status: BELUM DITERAPKAN. Hanya usulan. Menunggu persetujuan.**

## Masalah

`database/seeders/AdminSeeder.php:28-30` membaca `env('ADMIN_NAME')`,
`env('ADMIN_EMAIL')`, `env('ADMIN_PASSWORD')` secara langsung. Setelah
`php artisan config:cache`, Laravel tidak memuat `.env`
(`vendor/laravel/framework/src/Illuminate/Foundation/Bootstrap/LoadEnvironmentVariables.php:22-23`),
sehingga `env()` kosong dan seeder gagal. Urutan deploy yang didokumentasikan
adalah `migrate --force` → `db:seed --class=AdminSeeder` → `config:cache`.
Usulan ini membuat seeder tetap bekerja meski dijalankan setelah cache.

## Diff usulan

### 1) Berkas baru `config/admin.php`

```diff
--- /dev/null
+++ b/config/admin.php
@@
+<?php
+
+return [
+    /*
+     | Nilai untuk Database\Seeders\AdminSeeder.
+     | Dibaca dari env saat config dimuat, lalu tersedia lewat config()
+     | sehingga tetap bekerja setelah config:cache.
+     */
+    'seed' => [
+        'name' => env('ADMIN_NAME', ''),
+        'email' => env('ADMIN_EMAIL', ''),
+        'password' => env('ADMIN_PASSWORD', ''),
+    ],
+];
```

### 2) `database/seeders/AdminSeeder.php`

```diff
--- a/database/seeders/AdminSeeder.php
+++ b/database/seeders/AdminSeeder.php
@@
-        $name = trim((string) env('ADMIN_NAME', ''));
-        $email = trim((string) env('ADMIN_EMAIL', ''));
-        $password = (string) env('ADMIN_PASSWORD', '');
+        $name = trim((string) config('admin.seed.name', ''));
+        $email = trim((string) config('admin.seed.email', ''));
+        $password = (string) config('admin.seed.password', '');
```

## Tes usulan

Ubah `tests/Feature/AdminSeederTest.php` agar mengeset config, bukan `putenv`.
Contoh:

```php
public function test_admin_seeder_fails_when_password_is_empty(): void
{
    config([
        'admin.seed.name' => 'Admin',
        'admin.seed.email' => 'admin@example.test',
        'admin.seed.password' => '',
    ]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('ADMIN_PASSWORD');

    $this->seed(\Database\Seeders\AdminSeeder::class);
}

public function test_admin_seeder_sets_email_verified_and_admin_role(): void
{
    config([
        'admin.seed.name' => 'Admin SponsorMatch',
        'admin.seed.email' => 'admin@example.test',
        'admin.seed.password' => 'secret-password-123',
    ]);

    $this->seed(\Database\Seeders\AdminSeeder::class);

    $user = \App\Models\User::where('email', 'admin@example.test')->firstOrFail();
    $this->assertSame(\App\Enums\UserRole::Admin, $user->role);
    $this->assertNotNull($user->email_verified_at);
}
```

Tes tambahan yang disarankan: jalankan `config:cache` di proses terpisah, lalu
`db:seed --class=AdminSeeder` memakai config cache yang memuat nilai uji, dan
pastikan user dibuat. Jangan memakai kredensial nyata.

## Peringatan keamanan

`config:cache` menulis nilai config (termasuk `ADMIN_PASSWORD`) ke
`bootstrap/cache/config.php`. Karena itu:

1. Setelah admin dibuat, **hapus `ADMIN_PASSWORD` dari `.env` server**.
2. Jalankan `php artisan config:clear && php artisan config:cache` agar nilai
   lama tidak tertinggal di cache.
3. Jangan membagikan `bootstrap/cache/config.php`.

## Risiko

- Password sempat tersimpan di cache config (mitigasi di atas).
- Perubahan perilaku tes (dari `putenv` ke `config`).
- Bila `config/admin.php` lupa diunggah, seeder membaca string kosong dan gagal
  (fail-closed, tidak membuat admin tanpa password).
