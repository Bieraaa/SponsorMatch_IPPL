# Usulan 01 — Disk `public` dengan root dari env

**Status: BELUM DITERAPKAN. Hanya usulan.**

## Masalah

Avatar, logo, dan banner disimpan di disk `public`
(`config/sponsormatch.php:21,36,44`) lalu diakses lewat
`Storage::disk('public')->url()` (`app/Models/User.php:116`,
`app/Models/CompanyProfile.php:103`, `app/Models/Campaign.php:219`).
Di Hostinger, `public_path()` diarahkan ke `public_html` lewat
`$app->usePublicPath(__DIR__)` pada template `public_html/index.php`, tetapi
root disk `public` tetap `storage_path('app/public')` = `laravel_app/storage/app/public`.
Jalur utama tetap **symlink** `public_html/storage -> laravel_app/storage/app/public`.

Usulan ini adalah **fallback** bila symlink tidak mungkin (mis. tanpa SSH dan
File Manager tidak bisa membuat symlink). Jangan terapkan bila symlink berhasil.

## Diff usulan

```diff
--- a/config/filesystems.php
+++ b/config/filesystems.php
@@
     'disks' => [
@@
         'public' => [
             'driver' => 'local',
-            'root' => storage_path('app/public'),
+            'root' => env('PUBLIC_DISK_ROOT', storage_path('app/public')),
             'url' => rtrim((string) env('APP_URL', 'http://localhost'), '/').'/storage',
             'visibility' => 'public',
             'throw' => false,
         ],
```

Tambahan di `.env` server (nilai absolut, bukan relatif):

```dotenv
PUBLIC_DISK_ROOT=/home/<user>/public_html/storage
```

Catatan:

- `env()` hanya dibaca saat config dimuat. Setelah `config:cache`, ubah `.env`
  lalu jalankan `config:clear && config:cache`.
- Tidak perlu mengubah `public_html/index.php`; template sudah memakai
  `usePublicPath(__DIR__)`.
- Folder `public_html/storage` harus dibuat dan dapat ditulis. Salin
  `deploy/hostinger/storage.htaccess` untuk mematikan eksekusi PHP.
- Disk privat (`local`) **tidak** berubah dan tetap di `storage/app/private`.

## Tes usulan

Berkas baru: `tests/Feature/PublicDiskRootTest.php`

```php
<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PublicDiskRootTest extends TestCase
{
    public function test_public_disk_uses_configured_root(): void
    {
        $root = sys_get_temp_dir().'/sponsormatch-public-disk-test-'.uniqid();
        config(['filesystems.disks.public.root' => $root]);

        Storage::disk('public')->put('probe.txt', 'ok');

        $this->assertFileExists($root.'/probe.txt');
        $this->assertSame('ok', Storage::disk('public')->get('probe.txt'));

        Storage::disk('public')->delete('probe.txt');
        @rmdir($root);
    }

    public function test_public_disk_defaults_to_storage_app_public_when_env_absent(): void
    {
        // Jalankan di proses terpisah agar env() tidak ter-cache oleh config test lain,
        // atau cukup pastikan default config saat ini adalah storage_path('app/public').
        $this->assertSame(
            storage_path('app/public'),
            config('filesystems.disks.public.root')
        );
    }
}
```

Tes kedua hanya valid bila `PUBLIC_DISK_ROOT` tidak di-set saat tes. Bila CI
menyetel variabel itu, sesuaikan menjadi tes eksplisit untuk nilai env.

## Risiko

- File publik menjadi berada di web root; hardening `.htaccess` wajib.
- Bila `PUBLIC_DISK_ROOT` salah/relatif, upload gagal atau file tidak tersaji.
- Menyimpang dari konvensi Laravel; dokumentasikan agar tidak membingungkan.
