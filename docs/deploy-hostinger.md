# Deploy Staging SponsorMatch ke Hostinger Premium (Midtrans Sandbox)

Dokumen ini menggantikan `docs/deploy-staging.md` untuk target **Hostinger Web
Hosting Premium (shared, hPanel, LiteSpeed)**. Bila ada perbedaan antar keduanya,
**ikuti dokumen ini**. Dokumen ini adalah prosedur/rencana, bukan laporan deploy
yang sudah dijalankan.

> **Aturan aman (tetap berlaku)**
>
> - Backup database + `storage/app/private` sebelum migrasi.
> - Jangan jalankan `migrate:fresh`, `migrate:reset`, `db:wipe`, `DROP`,
>   `TRUNCATE`, atau `DELETE` tanpa `WHERE`.
> - Jangan mengubah migrasi lama.
> - Jangan mencetak isi `.env`, Server Key, Signature Secret Key, atau kredensial.
>   Laporkan hanya "terisi"/"kosong".
> - Jangan menebak. Tandai "perlu verifikasi" bila belum terbukti.

---

## 0. Ringkasan keputusan

| Hal            | Keputusan                                                                        |
| -------------- | -------------------------------------------------------------------------------- |
| Lingkungan     | Staging, Midtrans **sandbox**                                                    |
| Jalur utama    | **Jalur 1: SSH tersedia** (git + composer di server)                             |
| Jalur 2        | Tanpa SSH: hanya opsi + risiko, **tanpa** rute/aksi sementara                    |
| Storage publik | Symlink manual via SSH (`public_html/storage -> laravel_app/storage/app/public`) |
| Tanpa SSH      | Jangan ubah kode; diff usulan disediakan terpisah (belum diterapkan)             |
| SSR            | Dimatikan (`INERTIA_SSR_ENABLED=false`)                                          |
| Queue          | `sync` (tidak ada job antrean/scheduler)                                         |
| Cron           | Tidak wajib (tidak ada scheduler)                                                |
| PHP            | **>= 8.4.1** (lihat bagian 1; ini koreksi dari rekomendasi 8.3 sebelumnya)       |

---

## 1. Prasyarat di hPanel

### 1.1 Versi PHP (penting — koreksi audit)

`composer.json:12` menulis `"php": "^8.3"`, tetapi `vendor/composer/platform_check.php`
hasil `composer install --no-dev` mensyaratkan:

```php
if (!(PHP_VERSION_ID >= 80401)) { ... }   // PHP >= 8.4.1
```

Penyebab: paket Symfony 8.1 di `composer.lock` mensyaratkan `php >= 8.4.1`
antara lain `symfony/console`, `symfony/http-foundation`, `symfony/http-kernel`,
`symfony/mailer`, `symfony/routing`, `symfony/string`, `symfony/translation`,
`symfony/uid`, `symfony/var-dumper` (dan turunannya).

**Konsekuensi:** memilih PHP 8.3 di hPanel akan membuat aplikasi gagal boot
(`Composer detected issues in your platform`). Pilih **PHP 8.4.x** (atau 8.5
bila tersedia). Ini **berbeda** dari `docs/deploy-staging.md` yang lama.

Usulan `composer.json` `config.platform` (belum diterapkan) ada di
`deploy/hostinger/proposals/03-config-platform.md`. Bila Anda tetap harus PHP
8.3, satu-satunya jalan adalah regenerasi `composer.lock` ke dependency yang
mendukung 8.3 — perubahan besar dan berisiko, butuh keputusan terpisah.

### 1.2 Ekstensi PHP

Aktifkan di hPanel (Advanced → PHP Configuration):

- Wajib framework: `ctype`, `filter`, `hash`, `mbstring`, `openssl`, `session`,
  `tokenizer`
- Wajib runtime: `fileinfo`, `pdo`, `pdo_mysql`, `curl`, `json`
- Untuk PDF parser: `zlib`, `iconv`
- Untuk Composer di server (Jalur 1): `zip` (atau gunakan unggah `vendor/`)

Verifikasi di server:

```bash
php -v
php -m
composer check-platform-reqs --no-dev
```

### 1.3 Batas upload

Set `upload_max_filesize` dan `post_max_size` **>= 25 MB** (lebih longgar lebih
baik; aplikasi memakai batas PDF 30 MB dan laporan 30 MB, jadi 32–40 MB lebih
aman). Sesuaikan juga `memory_limit` (minimal 256 MB).

### 1.4 Database, domain, SSL

1. hPanel → Databases → MySQL Databases: buat database + user, catat
   **host, nama DB, user, password** (jangan tempel ke dokumen).
2. Klaim domain (domain gratis paket atau domain sementara).
3. Aktifkan SSL gratis dan tunggu status aktif. **Jangan** set
   `SESSION_SECURE_COOKIE=true` sebelum HTTPS benar-benar aktif.
4. Catat batas inode/disk paket Premium (perlu verifikasi di hPanel).

### 1.5 Yang perlu diverifikasi di hPanel (belum terbukti)

- SSH Access tersedia/tidak (Advanced → SSH Access).
- Versi PHP yang tersedia (apakah 8.4.x/8.5 tersedia).
- Composer tersedia di server.
- Batas inode dan disk.
- Domain sementara mendapat SSL atau tidak.

---

## 2. Struktur folder

```text
~/
├── laravel_app/                 # kode + vendor + .env + storage (DI LUAR web root)
│   ├── app/ bootstrap/ config/ database/ resources/ routes/
│   ├── storage/                 # termasuk app/private (bukti laporan)
│   ├── vendor/
│   ├── artisan
│   └── .env                     # tidak bisa diakses lewat web
└── public_html/                 # document root yang tidak bisa dipindah
    ├── index.php                # dari deploy/hostinger/index.php
    ├── .htaccess                # dari deploy/hostinger/.htaccess
    ├── build/                   # hasil npm run build
    ├── assets/                  # gambar statis dari public/assets
    ├── favicon.* robots.txt
    └── storage -> ../laravel_app/storage/app/public   # symlink
```

**Alasan keamanan:** `.env`, `vendor/`, kode aplikasi, dan `storage/app/private`
berada di `laravel_app` yang tidak berada di bawah document root. Hanya isi
`public/` yang diekspos. Jangan menaruh `.env` atau kode di `public_html`.

**Template yang disediakan (jangan ubah `public/index.php` repo):**

- `deploy/hostinger/index.php` → salin ke `public_html/index.php`
- `deploy/hostinger/.htaccess` → salin ke `public_html/.htaccess`
- `deploy/hostinger/storage.htaccess` → salin ke `public_html/storage/.htaccess`

`index.php` memakai `$app->usePublicPath(__DIR__)` sehingga `public_path()` dan
manifest Vite menunjuk ke `public_html` (build di `public_html/build`, bukan
`laravel_app/public/build`).

---

## 3. Build lokal (di komputer Anda, bukan server)

```powershell
composer install --no-dev --optimize-autoloader
npm ci
npm run build
```

Lalu buat paket ZIP dengan skrip yang disediakan:

```powershell
powershell -ExecutionPolicy Bypass -File deploy/hostinger/build-package.ps1 -TargetPhp 8.4.1
```

Skrip:

- menjalankan `composer install --no-dev` di direktori **sementara di luar repo**;
- menjalankan `package:discover` di staging sementara agar
  `bootstrap/cache/packages.php` ada;
- memverifikasi `vendor/composer/platform_check.php` dan **menolak** membuat ZIP
  bila target PHP lebih rendah dari syarat vendor;
- membuat ZIP di luar repo dan mencetak ukuran + jumlah file;
- **tidak menghapus apa pun di repo**.

> Catatan `package:discover` dan `bootstrap/cache/packages.php`:
> `composer install` normal menjalankan `post-autoload-dump` →
> `artisan package:discover`, sehingga `bootstrap/cache/packages.php` dibuat.
> Bila Anda memakai `--no-scripts`, file itu tidak dibuat oleh Composer; Laravel
> akan membangunnya otomatis saat boot pertama **hanya jika** `bootstrap/cache/`
> ada dan dapat ditulis (`PackageManifest.php:107-108,178-179`). Jika tidak,
> boot gagal. Paket ini sudah memuat `packages.php` hasil `package:discover` di
> staging sementara, jadi server tidak wajib menjalankannya. Setelah
> `composer install` normal di server, Composer membuatnya lagi otomatis.

### 3.1 Yang diunggah

- Seluruh isi ZIP (aplikasi + `vendor/` no-dev + `public/build` + `public/assets`)
- `laravel_app/` → unggah ke `~/laravel_app`
- `public/` → unggah isinya ke `~/public_html` (kecuali `public/index.php` dan
  `public/.htaccess` diganti dengan template Hostinger)
- `.env` dibuat **di server** dari `deploy/hostinger/.env.staging.example`

### 3.2 Yang TIDAK diunggah

- `.env` lokal, `.env.backup`, `.env.production`
- `.git/`, `node_modules/`, `tests/`, `docs/`, `deploy/`
- `public/hot`, `public/storage` (symlink lokal; dibuat manual di server)
- backup SQL, log lokal, `storage/app/private/*`, `storage/app/public/*` lokal
- `bootstrap/cache/*` lokal (kecuali `packages.php` hasil build paket)
- `database/database.sqlite`

---

## 4. JALUR 1 — SSH tersedia (jalur utama)

Ganti `<...>` sesuai hPanel. Jalankan sebagai user deploy (pemilik file).

### 4.1 Backup dulu

Lihat bagian 6. Jangan lanjut bila backup gagal.

### 4.2 Ambil kode

Opsi A (git):

```bash
cd ~
git clone <REPO_URL> laravel_app
cd laravel_app
git checkout <COMMIT_STABIL>
```

Opsi B (unggah ZIP): unggah hasil `build-package.ps1`, ekstrak ke `~/laravel_app`,
lalu unggah `public/` ke `~/public_html`.

### 4.3 Pasang dependensi & build

Bila `vendor/` tidak diunggah:

```bash
cd ~/laravel_app
composer install --no-dev --optimize-autoloader
```

Build aset dilakukan di **lokal** (server tidak perlu Node). Unggah
`public/build` dan `public/assets` ke `~/public_html/`.

### 4.4 Buat `.env` di server

```bash
cd ~/laravel_app
cp deploy/hostinger/.env.staging.example .env   # bila folder deploy ikut diunggah
# atau buat manual dari template
php artisan key:generate --show
```

Tempel hasil `key:generate --show` ke `APP_KEY` di `.env` server. **Jangan**
memakai `APP_KEY` dari `.env` lokal/dev, dan jangan mencetak kunci ke log.

Isi juga `IDENTITY_HASH_KEY` (lihat 4.5), DB, SMTP, dan Midtrans sesuai template.

### 4.5 `IDENTITY_HASH_KEY` — buat sekali, simpan salinan

Buat nilai acak panjang (contoh, jalankan **lokal**, jangan cetak ke log publik):

```bash
php -r "echo 'base64:'.base64_encode(random_bytes(32)).PHP_EOL;"
```

**Peringatan (bukti kode):** `app/Models/IdentityNumber.php` menghitung
`number_hash = hash_hmac('sha256', normalized, IDENTITY_HASH_KEY)`. Jika kunci
diganti **setelah ada data**, hash lama tidak cocok dan pencarian/duplikasi
identitas bisa gagal. Pemulihan memerlukan backup DB dan
`php artisan identity:rehash-numbers` (lihat
`app/Console/Commands/RehashIdentityNumbers.php`), yang mendekripsi
`number_encrypted` memakai `APP_KEY`. Karena itu:

- Simpan salinan `IDENTITY_HASH_KEY` di tempat aman **sebelum** dipakai.
- Jangan mengganti kunci ini tanpa backup dan tanpa prosedur rehash.
- Jangan menjalankan `identity:rehash-numbers` tanpa backup.

### 4.6 Migrasi, seed admin, baru cache (urutan WAJIB)

`AdminSeeder` memakai `env()` langsung (`database/seeders/AdminSeeder.php:28-30`).
Setelah `config:cache`, Laravel **tidak memuat `.env`**
(`vendor/.../LoadEnvironmentVariables.php:22-23`), sehingga `env()` kosong dan
seeder gagal. Urutan yang benar:

```bash
cd ~/laravel_app
php artisan migrate --force
php artisan db:seed --class=AdminSeeder
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

- **Jangan** menjalankan `db:seed` tanpa `--class` di staging.
- **Jangan** menjalankan `UserSeeder` di staging (guard-nya tidak menutup
  `APP_ENV=staging`; lihat `docs/deploy-staging.md` bagian ini).
- Setelah admin berhasil dibuat dan login diuji, **hapus `ADMIN_PASSWORD` dari
  `.env` server** (dan `ADMIN_NAME`/`ADMIN_EMAIL` bila diinginkan), lalu:

```bash
php artisan config:clear
php artisan config:cache
```

Diff usulan agar `AdminSeeder` memakai `config()` (bisa seed setelah
`config:cache`) ada di `deploy/hostinger/proposals/02-admin-seeder-config.md`.
**Belum diterapkan** dan menunggu persetujuan Anda.

### 4.7 Symlink storage (perintah persis)

```bash
cd ~/public_html
ln -s ../laravel_app/storage/app/public storage
```

Uji:

```bash
ls -l ~/public_html/storage
readlink -f ~/public_html/storage
# harus menunjuk ke /home/<user>/laravel_app/storage/app/public
```

Lalu salin hardening:

```bash
cp ~/laravel_app/deploy/hostinger/storage.htaccess ~/public_html/storage/.htaccess
```

Uji dari browser: unggah satu avatar/logo, lalu buka URL
`https://<DOMAIN-STAGING>/storage/...` yang muncul. Harus `200`, bukan `404/403`.

> Catatan: `php artisan storage:link` di `laravel_app` membuat link di
> `laravel_app/public/storage` (karena `public_path()` default), **bukan** di
> `public_html/storage`. Untuk Hostinger, gunakan `ln -s` di atas. Jika
> `usePublicPath(__DIR__)` dipakai di `public_html/index.php`, `storage:link`
> akan menargetkan `public_html/storage` — tetapi tetap verifikasi hasilnya.

### 4.8 Izin tulis

`storage/` dan `bootstrap/cache/` harus bisa ditulis user web server:

```bash
cd ~/laravel_app
chmod -R ug+rwX storage bootstrap/cache
# bila perlu, sesuaikan group ke user web server Hostinger
```

Jangan `chmod -R 777`. Pastikan `storage/app/private` dapat ditulis (parent
direktori bukti laporan/verifikasi).

### 4.9 Selesai

```bash
php artisan up
```

---

## 5. JALUR 2 — SSH TIDAK tersedia (opsi + risiko)

Sesuai aturan, **jangan** membuat rute web sementara, endpoint migrasi, atau
skrip akal-akalan untuk menjalankan artisan. Opsi yang tersedia:

| Opsi                              | Cara                                                                                  | Risiko                                                                                   |
| --------------------------------- | ------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------- |
| A. Naik paket ber-SSH             | Pindah ke paket Hostinger yang menyediakan SSH, lalu jalur 1                          | Biaya; downtime pindah                                                                   |
| B. Minta bantuan support          | Support menjalankan `migrate --force`, `db:seed`, `config:cache`                      | Tidak selalu disediakan; kredensial ke pihak lain                                        |
| C. Deploy dari lokal ke DB remote | Buka akses DB jarak jauh sementara, jalankan artisan dari lokal dengan `.env` staging | Mengekspos DB ke internet; wajib IP allowlist + segera ditutup; **perlu keputusan Anda** |
| D. Tanpa migrasi                  | Tidak deploy fitur baru                                                               | Tidak memenuhi tujuan staging                                                            |

**Keputusan diperlukan:** pilih A/B/C sebelum deploy. Jangan gunakan rute
sementara. Bila memilih C, dokumentasikan IP allowlist dan tutup akses setelah
selesai.

---

## 6. Backup sebelum migrasi

Backup otomatis Premium hanya **mingguan**, jadi backup manual wajib:

1. Ekspor database (hPanel → phpMyAdmin → Export, atau `mysqldump`):

```bash
mysqldump --single-transaction --routines --triggers \
  -h <DB_HOST> -u <DB_USER> -p <DB_NAME> \
  > ~/backup/sponsormatch_staging_$(date +%Y%m%d_%H%M%S).sql
```

2. Salin `storage/app/private` (dokumen verifikasi + bukti laporan):

```bash
tar -czf ~/backup/private_$(date +%Y%m%d_%H%M%S).tar.gz \
  -C ~/laravel_app/storage/app private
```

3. Catat ukuran + checksum (`sha256sum`). Jangan lanjut bila backup kosong.
   Simpan di luar document root.

---

## 7. Pasca-deploy: verifikasi

### 7.1 Query hitung (read-only)

```sql
-- Harus 2: kedua migrasi tercatat.
SELECT COUNT(*) AS applied_migrations FROM migrations
WHERE migration IN (
  '2026_12_05_000003_create_reports_tables',
  '2026_12_05_000004_add_midtrans_columns_to_payments'
);

-- Harus 3: tabel reports baru ada.
SELECT COUNT(*) AS report_tables FROM information_schema.tables
WHERE table_schema = DATABASE()
  AND table_name IN ('reports','report_histories','report_evidences');

-- Harus 3: kolom Midtrans aditif ada.
SELECT COUNT(*) AS midtrans_columns FROM information_schema.columns
WHERE table_schema = DATABASE() AND table_name = 'payments'
  AND column_name IN ('provider','snap_token','midtrans_transaction_id');

-- Harus 0.
SELECT COUNT(*) AS payments_without_provider FROM payments WHERE provider IS NULL;

-- Informasional: legacy vs salinan.
SELECT COUNT(*) AS legacy_account_reports FROM account_reports;
SELECT COUNT(*) AS migrated_reports FROM reports WHERE migrated_from_legacy = 1;

-- Distribusi.
SELECT provider, COUNT(*) AS total FROM payments GROUP BY provider;
SELECT COUNT(*) AS report_evidences FROM report_evidences;
SELECT COUNT(*) AS active_sessions FROM sessions;
```

`account_reports` harus **tetap ada** dan jumlahnya tidak berkurang.

### 7.2 Cek izin tulis disk bukti

Unggah satu bukti laporan kecil lewat UI, lalu:

```bash
php artisan tinker --execute="var_export(Storage::disk('local')->exists('report-evidences'));"
```

File harus ada di `storage/app/private/report-evidences` dan bisa diunduh lewat
route ber-Policy. Jangan mengandalkan URL publik.

### 7.3 Cek inode

```bash
df -i ~
# atau
find ~/laravel_app ~/public_html -type f | wc -l
```

Perkiraan paket: ±9.206 file + 1.296 direktori (total ±10.502 inode). Bandingkan
dengan batas paket.

### 7.4 Cek dasar lain

```bash
php artisan about
curl -I https://<DOMAIN-STAGING>/
curl -I https://<DOMAIN-STAGING>/login
```

Environment harus `production`, debug `false`, dan tidak ada `500`.

---

## 8. HTTPS di belakang proxy (diagnosis, jangan asal terapkan)

Repo **tidak** memanggil `trustProxies(...)` (`bootstrap/app.php`). Secara default
`TrustProxies` tidak mempercayai proxy mana pun
(`vendor/.../TrustProxies.php:54,69`). Di LiteSpeed, HTTPS biasanya diterminasi
di server yang sama, tetapi ini **perlu diverifikasi**.

### 8.1 Diagnosis

Buat file sementara di `laravel_app` (bukan di `public_html`), misalnya
`check-https.php`, jalankan via `php artisan tinker` atau `php check-https.php`
setelah boot, dan periksa (tanpa mencetak kredensial):

```php
request()->isSecure();          // harus true di HTTPS
request()->getScheme();         // harus 'https'
url('/');                       // harus https://<domain>
request()->header('X-Forwarded-Proto'); // apakah ada 'https'
```

Cek di browser: cookie sesi harus punya tanda `Secure` (DevTools → Application →
Cookies) dan tidak ada mixed content.

### 8.2 Bila salah

Baru pertimbangkan (kondisional, **belum diterapkan**):

```php
// bootstrap/app.php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->trustProxies(at: '*');
    // ...
})
```

**Peringatan:** `at: '*'` mempercayai header `X-Forwarded-*` dari **siapa pun**.
Penyerang bisa memalsukan skema/IP. Lebih aman batasi ke IP proxy Hostinger bila
diketahui, misalnya `$middleware->trustProxies(at: ['203.0.113.10'])`. Jangan
terapkan tanpa bukti diagnosis.

---

## 9. Midtrans sandbox

### 9.1 URL notifikasi

Daftarkan di dashboard **Midtrans Sandbox** → Settings → Payment → Notification
URL (nama menu bisa berbeda):

```text
https://<DOMAIN-STAGING>/webhooks/midtrans/notification
```

Route: `POST /webhooks/midtrans/notification` (`routes/web.php:58`). Satu-satunya
route yang dikecualikan CSRF (`bootstrap/app.php:27`). Signature diverifikasi
dengan `MIDTRANS_SIGNATURE_SECRET_KEY` memakai `hash_equals`.

Syarat: HTTPS valid, tanpa basic auth/IP allowlist yang memblokir callback.

### 9.2 Uji satu pembayaran sandbox

1. Login sebagai user company/EO, buka Billing.
2. Pastikan pesan "Pembayaran belum dikonfigurasi" tidak muncul.
3. Buat transaksi; SNAP harus menghasilkan token/redirect.
4. Selesaikan pembayaran dengan kartu uji sandbox Midtrans.
5. Pastikan webhook masuk (dashboard Midtrans → Notification log) dan status
   pembayaran berubah. Aplikasi harus membalas `2xx`.

### 9.3 Diagnosa signature

Simpan body JSON notifikasi ke `payload.json`, lalu:

```bash
php artisan midtrans:diagnose-signature --file=payload.json
```

Perintah ini read-only (tidak mengirim request, tidak menulis DB) dan tidak
mencetak kunci. Interpretasi:

- `Signature cocok dengan Signature Secret Key.` → benar.
- `Signature cocok dengan Server Key, tetapi TIDAK cocok dengan Signature Secret
Key.` → samakan `MIDTRANS_SIGNATURE_SECRET_KEY` dengan dashboard.
- `Signature tidak cocok dengan kandidat mana pun.` → periksa `order_id`,
  `status_code`, `gross_amount`, mode sandbox, dan nilai kunci.

**Belum terbukti:** pengiriman webhook asli dan kecocokan Signature Secret masih
menunggu uji manual pemilik.

---

## 10. Cron dan queue

Audit Fase A: **tidak ada** `ShouldQueue`, `dispatch()`, `Queue::`, `Bus::`, atau
scheduler (`routes/console.php` hanya `inspire`). Semua Notification mengirim
sinkron. Karena itu:

- `QUEUE_CONNECTION=sync` aman; worker tidak perlu.
- **Cron tidak wajib.** Tidak ada tugas terjadwal yang harus didaftarkan.
- `recommendations:recompute` bersifat manual, bukan scheduler.

Bila nanti menambah job/scheduler, daftarkan cron hPanel
(`* * * * * cd ~/laravel_app && php artisan schedule:run >> /dev/null 2>&1`) dan
worker terpisah — tetapi itu di luar cakupan staging saat ini.

---

## 11. Rollback

### 11.1 Kode

1. Catat commit bermasalah (`git rev-parse HEAD`).
2. Checkout commit stabil (`git checkout <commit-stabil>`) — **jangan**
   `git reset --hard` di server.
3. `composer install --no-dev --optimize-autoloader`, unggah build stabil.
4. `php artisan optimize:clear && php artisan config:cache && php artisan route:cache && php artisan view:cache`.

### 11.2 Database (destruktif)

`down()` migrasi **menghapus data**, bukan mengembalikan:

- `2026_12_05_000003_create_reports_tables.php::down()` menghapus
  `report_evidences`, `report_histories`, `reports`. `account_reports` tidak
  disentuh.
- `2026_12_05_000004_add_midtrans_columns_to_payments.php::down()` menghapus
  kolom `provider`, `snap_token`, `midtrans_transaction_id` (token/ID Midtrans
  hilang).

Sebelum rollback: backup ulang + ekspor `reports`, `report_histories`,
`report_evidences`. File bukti di `storage/app/private/report-evidences`
**tidak** ikut terhapus oleh migrasi; metadata DB yang hilang. Jangan
`migrate:reset`/`db:wipe`. Bila perlu, pulihkan dari backup SQL (restore juga
destruktif terhadap data setelah backup).

---

## 12. Keterbatasan staging

- Premium hanya mendukung proses **sinkron**; tidak ada supervisor/queue
  worker/SSR.
- Pembayaran memakai **sandbox**, artinya **Premium gratis** bagi siapa pun yang
  bisa membuka situs dan menyelesaikan pembayaran sandbox. Jangan gunakan data
  nyata/pelanggan asli.
- Backup otomatis hanya mingguan.
- Email/SMTP dan Gemini belum diuji sungguhan.
- Domain sementara mungkin tidak mendapat SSL — perlu verifikasi.

---

## 13. Berkas terkait

- `deploy/hostinger/.env.staging.example` — template env staging.
- `deploy/hostinger/build-package.ps1` — pembuat ZIP + verifikasi PHP.
- `deploy/hostinger/index.php`, `.htaccess`, `storage.htaccess` — template web root.
- `deploy/hostinger/proposals/` — diff usulan (belum diterapkan):
    - `01-public-disk-root-env.md` — disk `public` dengan root dari env (fallback tanpa symlink).
    - `02-admin-seeder-config.md` — `env()` → `config()` + tes.
    - `03-config-platform.md` — `config.platform.php` 8.4.1.

## 14. Yang belum terbukti

- SSH/Composer/PHP 8.4.x/batas inode/SSL di hPanel.
- Kecocokan Signature Secret Midtrans dan webhook asli.
- Pengiriman email nyata, Gemini.
- Seluruh langkah di dokumen ini belum dijalankan di server staging.
