# Deploy Staging SponsorMatch (Midtrans Sandbox)

> **DIGANTIKAN untuk target Hostinger Premium.** Gunakan
> [`docs/deploy-hostinger.md`](deploy-hostinger.md). Dokumen ini dipertahankan
> sebagai arsip prosedur umum (VPS/Nginx). **Bila ada perbedaan, ikuti
> `deploy-hostinger.md`.** Perbedaan penting: versi PHP lock saat ini
> mensyaratkan **minimal 8.4.1** (bukan 8.3), dan staging Hostinger memakai
> `QUEUE_CONNECTION=sync` (bukan `database`).

Dokumen ini adalah prosedur deploy **staging**, bukan produksi. Gateway yang
dipakai hanya Midtrans **sandbox**. Jangan pernah memakai Server Key produksi
(`Mid-...`) di staging; kode menolak key yang tidak berawalan
`SB-Mid-server-`.

> Aturan aman:
>
> - Backup database sebelum menjalankan migrasi.
> - Jangan menjalankan `migrate:fresh`, `migrate:reset`, `db:wipe`, `DROP`,
>   `TRUNCATE`, atau `DELETE` tanpa `WHERE` di staging/produksi.
> - Jangan mengubah migrasi lama. Migrasi reports dan Midtrans bersifat aditif.
> - Jangan mencetak isi `.env`, Server Key, Signature Secret Key, atau
>   kredensial lain ke terminal, tiket, atau log. Cukup laporkan
>   "terisi"/"kosong".

## 1. Prasyarat

| Komponen   | Kebutuhan                                                                                                                                                    |
| ---------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| PHP        | `^8.3` (lihat `composer.json`), ekstensi umum Laravel: `mbstring`, `openssl`, `pdo_mysql`, `tokenizer`, `xml`, `ctype`, `json`, `bcmath`, `fileinfo`, `curl` |
| Composer   | Versi 2.x, mengikuti `composer.lock`                                                                                                                         |
| Node.js    | LTS yang kompatibel dengan Vite 8 dan `package.json` (minimal Node 20; gunakan LTS terbaru)                                                                  |
| MySQL      | MySQL 8 / MariaDB yang mendukung `json`, foreign key, dan index yang dipakai migrasi                                                                         |
| Web server | Nginx/Apache dengan document root ke `public/`; PHP-FPM                                                                                                      |
| Lain       | Git, akses tulis ke `storage/` dan `bootstrap/cache/`                                                                                                        |

Untuk build aset, `npm ci` memakai `package-lock.json`. Pastikan file lock ikut
ter-deploy agar versi dependensi konsisten.

## 2. Variabel `.env` yang wajib diisi

Isi nama variabel berikut di `.env` staging. Nilai **tidak** ditulis di
dokumen ini. Gunakan `php artisan key:generate --show` sekali, lalu simpan
hasilnya hanya di `.env` server.

### Wajib untuk aplikasi bisa jalan

```dotenv
APP_NAME
APP_ENV
APP_KEY
APP_DEBUG
APP_URL
APP_LOCALE
APP_FALLBACK_LOCALE
APP_FAKER_LOCALE
INERTIA_SSR_ENABLED

DB_CONNECTION
DB_HOST
DB_PORT
DB_DATABASE
DB_USERNAME
DB_PASSWORD

SESSION_DRIVER
SESSION_LIFETIME
SESSION_ENCRYPT
SESSION_DOMAIN

CACHE_STORE
QUEUE_CONNECTION
FILESYSTEM_DISK
LOG_CHANNEL
LOG_LEVEL
```

Nilai yang disarankan untuk staging:

- `APP_ENV=staging` (jangan `local`).
- `APP_DEBUG=false`.
- `APP_URL=https://<domain-staging>` (harus HTTPS dan tanpa garis miring di akhir).
- `INERTIA_SSR_ENABLED=false` (lihat bagian 3).
- `SESSION_DRIVER=database` (lihat bagian 6).
- `SESSION_SECURE_COOKIE=true` bila tersedia di `config/session.php` dan
  staging memakai HTTPS.
- `CACHE_STORE=database`, `QUEUE_CONNECTION=database`,
  `FILESYSTEM_DISK=local`.
- `LOG_LEVEL=warning` atau `error` agar log tidak terlalu ramai.

### Wajib untuk fitur yang dipakai staging

```dotenv
# Email (verifikasi, OTP, notifikasi)
MAIL_MAILER
MAIL_HOST
MAIL_PORT
MAIL_USERNAME
MAIL_PASSWORD
MAIL_ENCRYPTION
MAIL_FROM_ADDRESS
MAIL_FROM_NAME

# Blind index nomor identitas (NIB/NPWP/NIK)
IDENTITY_HASH_KEY

# Batas unggahan dan disk privat
PDF_MAX_KB
EVENT_REPORT_MAX_KB
REPORT_EVIDENCE_DISK
VERIFICATION_DOCUMENT_DISK

# Midtrans sandbox
MIDTRANS_MODE
MIDTRANS_SERVER_KEY
MIDTRANS_SIGNATURE_SECRET_KEY
MIDTRANS_CLIENT_KEY                 # opsional; lihat catatan di bawah
MIDTRANS_VERIFY_WITH_STATUS_API     # punya nilai bawaan true
MIDTRANS_EXPIRY_HOURS               # punya nilai bawaan 24
```

`MIDTRANS_CLIENT_KEY` tidak dipakai penjaga pembayaran dan saat ini transaksi
memakai URL redirect dari SNAP. Isi bila integrasi Snap.js membutuhkannya;
kalau tidak, biarkan sesuai `.env.example`.

Catatan:

- `IDENTITY_HASH_KEY` wajib diisi dan disimpan terpisah dari `APP_KEY`.
  Jangan menjalankan `identity:rehash-numbers` tanpa backup database.
- `REPORT_EVIDENCE_DISK=local` dan `VERIFICATION_DOCUMENT_DISK=local`. Disk
  `local` berada di `storage/app/private`; **jangan** diganti ke disk publik.
- Harga dan kuota (`SUBSCRIPTION_PRICE_EO`, `SUBSCRIPTION_PRICE_COMPANY`,
  `FREE_EO_PROPOSAL_TOKENS`, `FREE_COMPANY_OFFER_TOKENS`,
  `FREE_COMPANY_CAMPAIGN_TOKENS`) punya nilai bawaan dan boleh tidak diisi.
- `ADMIN_NAME`, `ADMIN_EMAIL`, `ADMIN_PASSWORD` hanya wajib bila akan
  menjalankan `php artisan db:seed --class=AdminSeeder`. Seeder ini gagal bila
  salah satu kosong. Jangan menjalankan `db:seed` tanpa `--class` di staging.
- **Jangan menjalankan `php artisan db:seed --class=UserSeeder` di staging.**
  `UserSeeder` hanya menolak `APP_ENV=production`; dengan
  `APP_ENV=staging` seeder itu tetap bisa membuat akun demo berpassword sama.
  `DatabaseSeeder` sendiri sudah menolak karena `APP_ENV` staging bukan
  `local`/`testing`, tetapi guard `UserSeeder` tidak menutup pemanggilan
  langsung. Bila ingin guard yang sama aktif, pertimbangkan
  `APP_ENV=production` untuk staging atau tambahkan penolakan eksplisit untuk
  staging sebelum menjalankan seeder apa pun.
- Gemini bersifat opsional. Bila dipakai, isi `GEMINI_API_KEY` dan biarkan
  `GEMINI_VERIFY_SSL=true`. Tanpa key, jalur AI mati dan parser lokal dipakai.

### Nilai yang harus disalin dari dashboard Midtrans

Salin dari dashboard **Midtrans Sandbox** (bukan dibuat sendiri, bukan
dikarang, dan bukan dari mode produksi):

| Variabel `.env`                  | Lokasi di dashboard Midtrans                                              |
| -------------------------------- | ------------------------------------------------------------------------- |
| `MIDTRANS_SERVER_KEY`            | Settings → Access Keys → Server Key (sandbox, berawalan `SB-Mid-server-`) |
| `MIDTRANS_CLIENT_KEY` (opsional) | Settings → Access Keys → Client Key (sandbox, berawalan `SB-Mid-client-`) |
| `MIDTRANS_SIGNATURE_SECRET_KEY`  | Settings → Access Keys → Signature Secret Key                             |

`MIDTRANS_SIGNATURE_SECRET_KEY` **wajib disalin** dari dashboard. Nilainya boleh
sama dengan Server Key untuk akun lama; webhook hanya memakai variabel ini untuk
memverifikasi signature. Jangan mengubah verifikasi ke Server Key.

`MIDTRANS_MODE=sandbox` dan
`MIDTRANS_VERIFY_WITH_STATUS_API=true` dipertahankan. Halaman Billing dan
pembuatan transaksi akan menolak pembayaran bila salah satu syarat berikut
tidak terpenuhi:

- mode bukan `sandbox`, atau
- Server Key tidak berawalan `SB-Mid-server-`, atau
- Signature Secret Key kosong.

## 3. Server Side Rendering (SSR)

`config/inertia.php` membaca:

```php
'enabled' => (bool) env('INERTIA_SSR_ENABLED', true),
```

Staging **tidak** menjalankan server SSR Node. Karena itu set:

```dotenv
INERTIA_SSR_ENABLED=false
```

Variabel ini sudah ditambahkan ke `.env.example`. Bukti perilaku konfigurasi
(dijalankan read-only, tanpa menebak):

```text
INERTIA_SSR_ENABLED=false  -> config('inertia.ssr.enabled') = false
INERTIA_SSR_ENABLED absen  -> config('inertia.ssr.enabled') = true (default)
```

Halaman tetap dirender sebagai Inertia client-side biasa. Pada pengecekan
lokal, port SSR `127.0.0.1:13714` tidak mendengarkan dan halaman `route('home')`
tetap merespons `200`. Jangan menyalakan opsi ini kecuali ada proses SSR
(`npm run build:ssr` + server Node) yang benar-benar hidup di staging.

## 4. Urutan deploy

Jalankan dari direktori aplikasi di server staging, sebagai user deploy yang
sama dengan pemilik file. Ganti `<...>` sesuai lingkungan.

### 4.1 Backup database staging

```bash
mysqldump --single-transaction --routines --triggers \
  -h <DB_HOST> -u <DB_USERNAME> -p <DB_DATABASE> \
  > /path/backup/sponsormatch_staging_$(date +%Y%m%d_%H%M%S).sql
```

Simpan file di luar document root. Catat ukuran dan checksum-nya. Jangan
lanjut bila backup gagal atau kosong.

### 4.2 Aktifkan maintenance mode

```bash
php artisan down --retry=60
```

`php artisan down` menulis `storage/framework/down`, jadi `storage/` harus
sudah bisa ditulis. Gunakan `--secret="<token>"` bila perlu akses internal
saat maintenance.

### 4.3 Ambil kode terbaru

```bash
git pull --ff-only
```

Jangan memakai `git reset --hard` atau memaksa checkout yang membuang
perubahan server. Catat commit yang terpasang (`git rev-parse HEAD`) untuk
rollback.

### 4.4 Pasang dependensi PHP

```bash
composer install --no-dev --optimize-autoloader
```

### 4.5 Build aset frontend

```bash
npm ci
npm run build
```

Jangan menjalankan `npm run build:ssr` untuk staging bila SSR dimatikan.

### 4.6 Jalankan migrasi

```bash
php artisan migrate --force
```

Yang diharapkan pada deploy ini:

- `2026_12_05_000003_create_reports_tables.php` membuat `reports`,
  `report_histories`, `report_evidences`, lalu menyalin baris
  `account_reports` lama ke `reports` (kategori `Lainnya`,
  `migrated_from_legacy=true`) **tanpa menghapus `account_reports`**.
  Baris dengan user sumber yang sudah tidak ada dilewati dan dicatat di log.
- `2026_12_05_000004_add_midtrans_columns_to_payments.php` menambah kolom
  `payments.provider` (default `xendit` untuk baris lama), `payments.snap_token`,
  dan `payments.midtrans_transaction_id`. Kolom Xendit lama tidak diubah.

Jangan menjalankan `migrate:fresh`, `migrate:reset`, atau `db:wipe`.

### 4.7 Cache konfigurasi, route, dan view

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

Jalankan **setelah** `.env` final. Setiap kali `.env` berubah, jalankan ulang
`config:cache` (atau `config:clear` sementara).

Bila aplikasi memakai logo/banner/avatar dari disk publik, buat symlink sekali
per server:

```bash
php artisan storage:link
```

### 4.8 Matikan maintenance mode

```bash
php artisan up
```

### 4.9 Izin storage

Web server (mis. `www-data`) harus bisa menulis ke:

- `storage/` (log, framework cache, session bila memakai driver file)
- `bootstrap/cache/`
- `storage/app/private/report-evidences/` (bukti laporan)
- `storage/app/private/` (dokumen verifikasi)

Contoh (sesuaikan user web server):

```bash
sudo chown -R <deploy-user>:www-data storage bootstrap/cache
sudo find storage bootstrap/cache -type d -exec chmod 775 {} \;
sudo find storage bootstrap/cache -type f -exec chmod 664 {} \;
```

Jangan memakai `chmod -R 777`. Direktori bukti laporan sengaja berada di disk
privat dan hanya dibuka lewat route ber-Policy, bukan lewat URL publik.
Direktori dibuat otomatis oleh aplikasi saat unggahan pertama; pastikan parent
`storage/app/private` dapat ditulis.

## 5. Notifikasi Midtrans dan uji lewat tunnel

### 5.1 URL yang didaftarkan

Daftarkan URL berikut di dashboard Midtrans Sandbox
(Settings → Payment → Notification URL, atau menu setara pada akun sandbox):

```text
https://<domain-staging>/webhooks/midtrans/notification
```

Route ini adalah `POST /webhooks/midtrans/notification`, sengaja berada di luar
auth dan CSRF (hanya route ini yang dikecualikan). Signature diverifikasi oleh
controller memakai `MIDTRANS_SIGNATURE_SECRET_KEY`.

Persyaratan:

- HTTPS dengan sertifikat valid (Midtrans harus bisa menjangkau URL).
- Tidak ada basic auth, IP allowlist, atau firewall yang memblokir callback.
- Jangan mendaftarkan URL lokal `localhost` kecuali lewat tunnel.

### 5.2 Uji lokal lewat tunnel

1. Jalankan aplikasi lokal:

    ```bash
    php artisan serve --host=127.0.0.1 --port=8000
    ```

2. Buka tunnel HTTPS ke port tersebut, misalnya:

    ```bash
    cloudflared tunnel --url http://127.0.0.1:8000
    ```

    atau:

    ```bash
    ngrok http 8000
    ```

3. Daftarkan URL notifikasi sementara di dashboard Midtrans Sandbox:

    ```text
    https://<host-tunnel>/webhooks/midtrans/notification
    ```

4. Buat transaksi sandbox atau gunakan tombol kirim ulang notifikasi dari
   dashboard Midtrans. Pastikan aplikasi membalas HTTP `2xx` dan tidak mencatat
   `403` (signature salah) atau `500` (secret kosong).

5. Simpan body JSON notifikasi yang diterima ke file, misalnya
   `payload.json`, lalu jalankan:

    ```bash
    php artisan midtrans:diagnose-signature --file=payload.json
    ```

    Perintah ini **read-only**: tidak mengirim request dan tidak menulis
    database. Keluarannya hanya cocok/tidak dan status kunci "terisi"/"kosong";
    tidak pernah mencetak Server Key, Signature Secret Key, atau nilai signature.

6. Interpretasi hasil:

    - `Signature cocok dengan Signature Secret Key.` → benar.
    - `Signature cocok dengan Server Key, tetapi TIDAK cocok dengan Signature
Secret Key.` → nilai kedua variabel berbeda; samakan dengan nilai dari
      dashboard.
    - `Signature tidak cocok dengan kandidat mana pun.` → periksa kembali
      `order_id`, `status_code`, `gross_amount`, mode sandbox, dan nilai kunci.

7. Setelah selesai, kembalikan Notification URL di dashboard ke URL staging
   yang sebenarnya.

**Belum terbukti:** pengiriman webhook Midtrans asli dan kecocokan Signature
Secret masih menunggu uji manual pemilik. Jangan menganggap pembayaran staging
lulus sampai langkah 5–6 dijalankan dengan payload nyata.

## 6. Catatan worker, session, dan notifikasi

### Notifikasi tidak di-queue

Semua notifikasi in-app di `app/Notifications/` mengirim lewat kanal `database`
dan **tidak** memakai `ShouldQueue`. Artinya:

- Notifikasi pembayaran dan notifikasi aplikasi lain dikirim sinkron.
- Queue worker **tidak wajib** dijalankan hanya untuk notifikasi/webhook.
- `QUEUE_CONNECTION=database` tetap aman dan tabel `jobs` sudah ada. Bila nanti
  ada job yang di-queue, jalankan `php artisan queue:work` sebagai service
  terpisah dan pantau `failed_jobs`.

### `SESSION_DRIVER=database` diperlukan untuk pencabutan sesi

`AccountStatusService::revokeSessions()` hanya menghapus sesi pengguna bila
`config('session.driver') === 'database'`:

```php
if (config('session.driver') !== 'database') {
    return;
}
```

Tanpa `SESSION_DRIVER=database`, pemblokiran/pensuspensian akun tidak langsung
mencabut sesi yang masih hidup; pengguna yang sudah login dapat terus memakai
sesi lamanya sampai kedaluwarsa. Karena itu staging **wajib** memakai
`SESSION_DRIVER=database` dan tabel `sessions` harus ada (dibuat migrasi awal).

## 7. Rollback

### 7.1 Rollback kode (aman, tanpa menyentuh data)

1. Catat commit bermasalah (`git rev-parse HEAD`).
2. Checkout commit/tag stabil sebelumnya:

    ```bash
    git checkout <commit-stabil>
    ```

    Atau deploy ulang artefak rilis sebelumnya. Jangan memakai
    `git reset --hard` pada working tree server.

3. Pasang dependensi dan build ulang:

    ```bash
    composer install --no-dev --optimize-autoloader
    npm ci
    npm run build
    ```

4. Bersihkan dan bangun ulang cache:

    ```bash
    php artisan optimize:clear
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
    ```

5. Restart PHP-FPM/queue worker bila ada, lalu `php artisan up`.

### 7.2 Rollback database (destruktif — hati-hati)

`down()` migrasi bersifat **menghapus data**, bukan mengembalikannya:

- `2026_12_05_000003_create_reports_tables.php::down()` menjalankan
  `dropIfExists` pada `report_evidences`, `report_histories`, dan `reports`.
  Seluruh laporan baru, riwayat status, dan metadata bukti **hilang**.
  Tabel legacy `account_reports` tidak disentuh oleh `down()` ini.
- `2026_12_05_000004_add_midtrans_columns_to_payments.php::down()` menghapus
  kolom `payments.midtrans_transaction_id`, `payments.snap_token`, dan
  `payments.provider`. Token SNAP dan ID transaksi Midtrans **hilang**.

Rollback dua migrasi terakhir (hanya bila benar-benar diperlukan):

```bash
php artisan migrate:rollback --step=2 --force
```

Atau per file:

```bash
php artisan migrate:rollback \
  --path=database/migrations/2026_12_05_000004_add_midtrans_columns_to_payments.php \
  --force

php artisan migrate:rollback \
  --path=database/migrations/2026_12_05_000003_create_reports_tables.php \
  --force
```

Sebelum rollback database:

1. Backup ulang database staging.
2. Ekspor `reports`, `report_histories`, dan `report_evidences` bila datanya
   masih dibutuhkan.
3. Sadari bahwa file bukti di `storage/app/private/report-evidences` tidak
   dihapus oleh migrasi; metadata di database yang hilang.
4. Jangan menjalankan `migrate:reset` atau `db:wipe`.

Bila rollback migrasi tidak memungkinkan, pulihkan dari backup SQL bagian 4.1.
Restore juga bersifat destruktif terhadap data setelah backup diambil.

## 8. Query hitung pasca-deploy

Jalankan sebagai read-only. Ganti nama database bila perlu; query memakai
`DATABASE()` agar aman di staging.

```sql
-- Harus 2: kedua migrasi tercatat.
SELECT COUNT(*) AS applied_migrations
FROM migrations
WHERE migration IN (
  '2026_12_05_000003_create_reports_tables',
  '2026_12_05_000004_add_midtrans_columns_to_payments'
);

-- Harus 3: tabel reports baru ada.
SELECT COUNT(*) AS report_tables
FROM information_schema.tables
WHERE table_schema = DATABASE()
  AND table_name IN ('reports', 'report_histories', 'report_evidences');

-- Harus 3: kolom Midtrans aditif ada.
SELECT COUNT(*) AS midtrans_columns
FROM information_schema.columns
WHERE table_schema = DATABASE()
  AND table_name = 'payments'
  AND column_name IN ('provider', 'snap_token', 'midtrans_transaction_id');

-- Harus 0: tidak ada payments legacy tanpa provider.
SELECT COUNT(*) AS payments_without_provider
FROM payments
WHERE provider IS NULL;

-- Informasional: jumlah laporan legacy vs hasil salinan.
SELECT COUNT(*) AS legacy_account_reports FROM account_reports;
SELECT COUNT(*) AS migrated_reports
FROM reports
WHERE migrated_from_legacy = 1;

-- Informasional: distribusi provider dan bukti laporan.
SELECT provider, COUNT(*) AS total FROM payments GROUP BY provider;
SELECT COUNT(*) AS report_evidences FROM report_evidences;

-- Harus > 0 setelah ada user login, bila SESSION_DRIVER=database.
SELECT COUNT(*) AS active_sessions FROM sessions;
```

Arti hasil:

- `applied_migrations = 2`, `report_tables = 3`, `midtrans_columns = 3`, dan
  `payments_without_provider = 0` adalah syarat minimal skema berhasil.
- `migrated_reports` boleh lebih kecil dari `legacy_account_reports` bila ada
  baris orphan (user sumber sudah tidak ada). Cek log migrasi untuk
  `skipped_orphan_users`.
- `account_reports` harus **tetap ada** dan jumlah barisnya tidak berkurang
  karena migrasi baru.

## 9. Cara memastikan deploy berhasil

1. **Aplikasi hidup dan environment benar**

    ```bash
    php artisan about
    ```

    Pastikan environment `staging`, debug `false`, dan tidak ada error koneksi
    database.

2. **Migrasi tercatat**

    ```bash
    php artisan migrate:status
    ```

    Kedua migrasi `2026_12_05_000003` dan `2026_12_05_000004` berstatus `Ran`.

3. **SSR sesuai keputusan** (read-only, tidak mencetak kredensial)

    ```bash
    php artisan tinker --execute="var_export(config('inertia.ssr.enabled'));"
    ```

    Harus `false`.

4. **Halaman utama dan login merespons**

    ```bash
    curl -I https://<domain-staging>/
    curl -I https://<domain-staging>/login
    ```

    Keduanya `200`/`302` sesuai route, bukan `500`.

5. **Aset terbangun**

    Halaman memuat bundle Vite hasil `npm run build` (tidak ada error 404 aset di
    console browser). `public/build/manifest.json` ada dan bukan dari dev server.

6. **Cache produksi aktif**

    `php artisan about` menunjukkan config/route/view ter-cache, dan tidak ada
    perubahan `.env` setelah `config:cache`.

7. **Storage privat berfungsi**

    Unggah satu bukti laporan kecil melalui UI, lalu:

    ```bash
    php artisan tinker --execute="var_export(Storage::disk('local')->exists('report-evidences'));"
    ```

    File harus muncul di `storage/app/private/report-evidences` dan dapat diunduh
    lewat route ber-Policy oleh pengunggah/admin. Jangan mengandalkan URL publik.

8. **Billing siap Midtrans sandbox**

    Buka halaman Billing. Pesan "Pembayaran belum dikonfigurasi" tidak muncul,
    dan pembuatan transaksi sandbox berhasil menghasilkan SNAP token. Bila masih
    muncul, periksa `MIDTRANS_MODE`, awalan `MIDTRANS_SERVER_KEY`, dan
    `MIDTRANS_SIGNATURE_SECRET_KEY` (tanpa mencetak nilainya).

9. **Session database**

    Login satu akun, lalu query `SELECT COUNT(*) FROM sessions;` harus > 0.
    Blokir akun uji dan pastikan sesi lama langsung tidak berlaku.

10. **Webhook**

    Jalankan uji tunnel bagian 5. Ini **belum terbukti** sampai pemilik
    mengirim notifikasi Midtrans sandbox asli dan
    `midtrans:diagnose-signature` menyatakan cocok.

## 10. Yang belum terbukti

- Pengiriman webhook Midtrans sandbox asli ke URL staging/tunnel.
- Kecocokan `MIDTRANS_SIGNATURE_SECRET_KEY` dengan nilai di dashboard Midtrans;
  menunggu uji manual pemilik memakai payload nyata.
- Pengiriman email SMTP sungguhan dan kualitas Gemini
  dengan dokumen asli (di luar cakupan deploy ini).
- Tampilan visual di browser sungguhan; perlu pemeriksaan manusia.
- Seluruh langkah di dokumen ini belum dijalankan di server staging. Dokumen
  ini adalah rencana/prosedur, bukan laporan deploy yang sudah selesai.
