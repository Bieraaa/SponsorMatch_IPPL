# Panduan Membuat atau Memperbarui Akun Admin Lokal

Dokumen ini ditujukan bagi pemilik proyek (bukan dokumen deploy) untuk membuat atau menyetel ulang kata sandi akun admin secara aman melalui `AdminSeeder`.

## Aturan Keamanan

- `AdminSeeder` membaca nilai dari `config('admin.seed.*')` (`ADMIN_NAME`, `ADMIN_EMAIL`, `ADMIN_PASSWORD`).
- Jika salah satu nilai kosong, seeder **gagal secara eksplisit (fail-closed)** dan tidak membuat akun apa pun.
- Jangan menaruh kata sandi nyata pada berkas yang di-track git (`.env.example`, dokumentasi, atau seeder).
- Jika `ADMIN_EMAIL` sudah terdaftar sebagai akun admin, `AdminSeeder` memperbarui nama dan kata sandi baris admin tersebut tanpa membuat duplikat. Jika email dipakai akun non-admin (EO/Perusahaan), seeder menolak berjalan.

## Langkah PowerShell (Tanpa Menulis Rahasia ke Repo)

1. Pastikan cache konfigurasi tidak aktif (bila `bootstrap/cache/config.php` ada, variabel sesi PowerShell akan diabaikan):

```powershell
Test-Path bootstrap/cache/config.php
```

2. Isi kredensial admin untuk sesi PowerShell saat ini saja (kata sandi diminta secara tersembunyi melalui `Read-Host -AsSecureString`):

```powershell
$env:ADMIN_NAME = "Admin SponsorMatch"
$env:ADMIN_EMAIL = "admin@example.com"
$sec = Read-Host "Masukkan ADMIN_PASSWORD baru (min 12 karakter kuat)" -AsSecureString
$bstr = [System.Runtime.InteropServices.Marshal]::SecureStringToBSTR($sec)
$env:ADMIN_PASSWORD = [System.Runtime.InteropServices.Marshal]::PtrToStringAuto($bstr)
[System.Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr)
```

3. Jalankan `AdminSeeder`:

```powershell
php artisan db:seed --class=AdminSeeder
```

4. Bersihkan variabel sensitif dari sesi PowerShell setelah selesai:

```powershell
Remove-Item Env:ADMIN_PASSWORD, Env:ADMIN_EMAIL, Env:ADMIN_NAME -ErrorAction SilentlyContinue
```

## Verifikasi Tanpa Mencetak Hash atau Kredensial

Periksa bahwa akun admin tersedia dan aktif pada database lokal:

```powershell
php artisan tinker --execute="dump(App\Models\User::where('role','admin')->get(['id','role','account_status','verification_status','email_verified_at','isActive'])->toArray());"
```

Lalu coba masuk melalui `/login` menggunakan email dan kata sandi baru tersebut. Setelah berhasil, Anda harus diarahkan langsung ke `/admin/dashboard`.

## Catatan Pengujian OTP / Reset Kata Sandi Lokal

- Jika `MAIL_MAILER=smtp` mengarah ke Mailtrap sandbox dan domain penerima ditolak, Anda dapat mengganti sementara `MAIL_MAILER=log` pada `.env` lokal Anda sendiri agar kode OTP dan tautan reset kata sandi tertulis di `storage/logs/laravel.log`.
- Untuk pengujian OTP lokal di terminal (`APP_ENV=local` saja), perintah `php artisan otp:code <email>` tersedia dan secara otomatis ditolak pada environment selain `local`/`testing`.
