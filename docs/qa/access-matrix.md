# Matriks Akses Otomatis (middleware)

Dibuat oleh `php artisan test tests/Qa/QaAccessMatrixTest.php`.

- Route diuji: 122
- Kondisi: tamu, eo_gratis, perusahaan_gratis, admin, email_belum_verifikasi, identitas_belum_diajukan, pending, revision, rejected, suspended, banned, eo_premium, perusahaan_premium
- Ketidaksesuaian: 0

## Ringkasan per kelompok middleware

| Middleware (tanpa web/throttle) | Jumlah route | Hasil |
| --- | ---: | --- |
| `(publik)` | 2 | sesuai |
| `auth` | 7 | sesuai |
| `auth, verified:otp.show` | 1 | sesuai |
| `auth, verified:otp.show, account.not-banned` | 5 | sesuai |
| `auth, verified:otp.show, account.not-banned, Illuminate\Auth\Middleware\RequirePassword` | 1 | sesuai |
| `auth, verified:otp.show, account.not-banned, account.active` | 12 | sesuai |
| `auth, verified:otp.show, admin` | 15 | sesuai |
| `auth, verified:otp.show, not-admin, account.active, account.verified` | 47 | sesuai |
| `auth:web` | 8 | sesuai |
| `auth:web, password.confirm` | 10 | sesuai |
| `guest` | 2 | sesuai |
| `guest:web` | 12 | sesuai |
