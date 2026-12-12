# SponsorMatch

**SponsorMatch** adalah aplikasi berbasis web yang membantu _Event Organizer_ (EO) mencari dan mengelola sponsor. Aplikasi ini mempermudah pencarian mitra sponsor yang tepat, pengelolaan proposal, serta negosiasi kerja sama sponsorship, dilengkapi dengan rekomendasi/pencocokan deterministik untuk mencocokkan EO dengan sponsor yang relevan. Skor rekomendasi dihitung dari aturan transparan di `config/recommendation.php`, tanpa Gemini/LLM/embedding. Istilah "AI" hanya dipakai untuk ekstraksi otomatis dokumen yang memakai Gemini dan memerlukan persetujuan eksplisit.

## Fitur Utama

- **Dua Peran**: Event Organizer dan Perusahaan/Sponsor
- **Autentikasi**: Email/Password, OTP, 2FA, Passkey
- **Rekomendasi / Pencocokan**: Pencocokan EO dengan sponsor yang sesuai kebutuhan acara, sepenuhnya deterministik dan transparan
- **Manajemen Proposal**: Buat, kirim, dan kelola proposal sponsorship
- **Penawaran Sponsor**: Ajukan & respon tawaran antar EO dan perusahaan
- **Tracking Pipeline**: Pantau status proposal secara bertahap
- **Follow Up Log**: Catatan tindak lanjut untuk setiap proposal
- **Notifikasi**: Update terkait aktivitas proposal
- **Pencarian**: Temukan EO atau perusahaan yang relevan
- **Ekstraksi PDF**: Isi form proposal otomatis dari file PDF

## Tech Stack

- **Backend**: Laravel 13, Inertia.js, Laravel Fortify, Wayfinder
- **Frontend**: Vue 3, TypeScript, Vite, Tailwind CSS v4, Reka UI, Lucide Vue Next

## Instalasi

```bash
git clone https://github.com/Bieraaa/SponsorMatch.git
cd SponsorMatch
composer install && npm install
cp .env.example .env
php artisan key:generate
php artisan migrate
composer run dev
```

Akses: http://localhost:8000

## Langganan Premium & pembayaran Midtrans (sandbox)

Aplikasi hanya menerima **Midtrans Sandbox**. `MIDTRANS_SERVER_KEY` wajib
berawalan `SB-Mid-server-`; kunci produksi ditolak dan halaman Billing
menampilkan "Pembayaran belum dikonfigurasi". `MIDTRANS_SIGNATURE_SECRET_KEY`
wajib terisi dan **disalin dari dashboard Midtrans (Access Keys → Signature
Secret Key)**, bukan dibuat sendiri. Untuk akun lama nilainya boleh sama dengan
Server Key; hanya nilai itu yang dipakai memverifikasi signature webhook.
Harga, durasi 30 hari, dan batas token Gratis ada di
`config/subscription.php`.

Variabel yang harus diisi di `.env`:

```dotenv
MIDTRANS_MODE=sandbox
MIDTRANS_SERVER_KEY=SB-Mid-server-...
MIDTRANS_CLIENT_KEY=SB-Mid-client-...        # opsional untuk redirect
MIDTRANS_SIGNATURE_SECRET_KEY=...
MIDTRANS_VERIFY_WITH_STATUS_API=true
MIDTRANS_EXPIRY_HOURS=24
```

Panduan uji manual:

1. Buat akun Midtrans dan aktifkan **mode Sandbox**.
2. Salin **Server Key** sandbox ke `MIDTRANS_SERVER_KEY`, lalu salin
   **Signature Secret Key** dari dashboard Midtrans (Access Keys) ke
   `MIDTRANS_SIGNATURE_SECRET_KEY`. Jangan membuat nilai sendiri. Pada akun
   lama Signature Secret Key boleh sama dengan Server Key.
   Untuk memeriksa payload notifikasi tanpa mencetak kunci, simpan JSON
   sandbox ke sebuah file lalu jalankan
   `php artisan midtrans:diagnose-signature --file=<path-json>`.
3. Jalankan tunnel ke aplikasi lokal, lalu arahkan **Payment Notification URL**
   Midtrans ke `https://<url-tunnel>/webhooks/midtrans/notification`.
4. Login sebagai EO/Perusahaan yang sudah `verified` dan `active`, buka
   **Billing**, tekan **Berlangganan**, lalu gunakan simulasi pembayaran
   Midtrans Sandbox. Pengguna diarahkan ke `redirect_url` SNAP tanpa snap.js.
5. Notifikasi `settlement` (atau `capture` dengan `fraud_status=accept`)
   mengaktifkan Premium. Jika notifikasi tidak sampai, tekan
   **Periksa status pembayaran** pada riwayat tagihan (`pending`); pengecekan
   ini memakai Status API dan logika aktivasi yang sama.
6. Baris pembayaran Xendit lama tetap tampil di riwayat, tetapi pengecekan
   status otomatisnya dinonaktifkan dengan pesan jelas.

Halaman redirect sukses **tidak** mengaktifkan Premium — aktivasi hanya terjadi
lewat webhook atau pengecekan server-ke-server yang memakai logika sama.

### Keterbatasan data lama

Kolom `offer.origin` ditambahkan pada Tahap 2 dan hanya diisi untuk offer baru
(`direct_offer`, `counter_offer`, `interest_confirmation`, `proposal_acceptance`).
**Offer yang sudah ada sebelum kolom ini ditambahkan ber-`origin = null`.**
Karena tidak ada penanda yang andal pada data lama, backfill token tetap
menghitung baris tersebut sebagai penawaran biasa. Hanya offer baru ber-origin
`interest_confirmation` dan `proposal_acceptance` yang dikecualikan.

## Berkas brief campaign

Kolom `campaign.file_path` dipakai ulang sebagai **berkas brief campaign**
(dokumen penjelas kebutuhan sponsorship). Di form field ini bernama
`brief_document`, tetapi yang disimpan ke database tetap `file_path`.
Berkas ini adalah sumber ekstraksi otomatis campaign. `banner_path` adalah
kolom terpisah untuk gambar banner dan tidak dipakai sebagai brief.

## Ekstraksi dokumen

Ekstraksi otomatis memakai Gemini hanya bila pengguna memberikan persetujuan
eksplisit dan `GEMINI_API_KEY` tersedia. Teks PDF dibaca lebih dulu dengan
parser lokal; parser lokal juga dipakai sebagai pemverifikasi dan cadangan
saat Gemini mati. PDF hasil pindai memerlukan persetujuan khusus terpisah —
tanpa itu aplikasi meminta pengisian manual dan tidak mengirim berkas penuh.

**Batasan redaksi PII:** redaksi bersifat **regex/pattern-based** dan hanya
mencakup empat jenis pola di `config/extraction.php`: email, nomor telepon,
NIK, dan NPWP. Pola itu diterapkan pada teks sebelum prompt dan pada
nilai/kutipan yang dikembalikan ke UI. Redaksi ini **tidak** menghapus nama
kontak, alamat jalan, atau identifier bebas bentuk lain dalam teks tidak
terstruktur, serta **tidak menjamin** setiap format terdeteksi. Karena itu,
**anonimkan dokumen sendiri sebelum mengunggah**, terutama nama dan alamat;
jangan mengandalkan redaksi otomatis sebagai satu-satunya pengaman. Bila
`AI_EXTRACTION_ALLOW_SCANNED_UPLOAD=true`, berkas PDF pindai dikirim ke layanan
eksternal dan redaksi teks di atas tidak membersihkan byte berkas tersebut.

Setiap field hasil ekstraksi memakai bentuk
`{value, status: found|not_found|ambiguous, confidence: tinggi|sedang|rendah,
source: {page, snippet}}`. Field yang tidak ada di dokumen bernilai `null`
dengan status `not_found`. Hasil ekstraksi hanya mengisi form sebagai
**usulan**; tidak ada simpan/publikasi otomatis dan tidak memakai token.

Perintah `php artisan extraction:evaluate` mengukur kualitas parser pada
fixture sintetis tanpa jaringan dan menampilkan tabel metrik sebelum/sesudah.
Opsi `--simulate-llm` tetap memakai fixture sintetis (StubGeminiClient), bukan
API sungguhan, dan meminta konfirmasi eksplisit. Kolom "Sebelum" selalu dibaca
dari `tests/Fixtures/baseline/*.original.json`, yang tidak pernah ditimpa.
Snapshot terbaru (`baseline.json`, `extraction.json`) hanya berubah bila
perintah/test dijalankan dengan `BASELINE_UPDATE_SNAPSHOT=1`.

**Kualitas Gemini yang sebenarnya tidak bisa diukur oleh perintah ini.**
Perintah di atas hanya menguji parser lokal dan stub; akurasi field, hallucinasi,
dan perilaku prompt terhadap dokumen nyata hanya bisa dinilai lewat **uji manual
dengan proposal asli** (dengan persetujuan eksplisit pengguna).

Baris Rencana Anggaran Biaya (venue, konsumsi, dekorasi, honor, perlengkapan,
dst.) bukan rangkaian acara. Parser lokal hanya mengambil rangkaian yang punya
jadwal/jenis kegiatan dari bagian berjudul salah satu variasi: Rangkaian Acara,
Susunan Acara, Rundown, Rangkaian Kegiatan, Agenda, Jadwal Kegiatan, Rencana
Kegiatan, Run Down, Event Schedule, atau Program. Baris biaya yang ragu ditandai
`ambiguous` pada `field_results` dan tidak dijadikan `proposal_events`.

## Rekomendasi deterministik

Skor rekomendasi **tidak memakai Gemini/LLM/embedding**. Semua bobot, ambang,
dan batas ada di `config/recommendation.php`:

| Komponen | Bobot default | Arti                                                      |
| -------- | ------------- | --------------------------------------------------------- |
| Kategori | 0.28          | Kategori proposal masuk minat/campaign perusahaan         |
| Dana     | 0.24          | Kebutuhan dana bersinggungan dengan rentang dukungan      |
| Audiens  | 0.16          | Token audiens bertumpang tindih                           |
| Waktu    | 0.12          | Jadwal acara berada dalam periode campaign                |
| Wilayah  | 0.08          | Sinyal lunak, hierarki kota → provinsi → pulau → nasional |
| Benefit  | 0.12          | Benefit yang diinginkan bertumpang tindih                 |

Komponen yang tidak ada datanya **dikeluarkan**, bukan dianggap nol; bobot
sisanya dinormalisasi ulang dan kartu menampilkan tanda **data kurang**. Skor
0–100 diterjemahkan ke level: `Sangat cocok` (≥78), `Cocok` (≥58), dan
`Cukup` (skor di bawah 58, termasuk 0). Kartu menampilkan level, bukan
persentase kecocokan. Ketiga ambang ini **hipotesis awal**: bobot dan ambang
dikalibrasi ulang setelah label dari hasil kampanye nyata tersedia; sebelum
itu evaluator hanya melaporkan "label belum tersedia" dan tidak mengklaim
akurasi.

Skor dihitung dua tingkat: proposal keseluruhan dan tiap rangkaian acara
menggunakan campaign aktif (atau profil bila tidak ada campaign). Bonus
rangkaian hanya dihitung dari **kategori kegiatan yang berbeda** dan dibatasi
`event_scoring.max_bonus`; menambah rangkaian dengan jenis yang sama tidak
menaikkan skor. Bila total dana proposal melebihi anggaran perusahaan tetapi
ada rangkaian berbudget dalam rentang, kartu menampilkan
`Cocok untuk disponsori sebagian: <rangkaian> (Rp X) [event_id=N]`. Penanda
`event_id` inilah yang dipakai untuk preselect, bukan pencocokan judul.

Dalam `series_band.delta`, urutan diputus oleh benih stabil
`hash(id akun + tanggal)`, sehingga tidak selalu menguntungkan akun yang sama.
Tombol **Refresh** hanya menghitung ulang aturan yang sama dan deterministik
untuk data yang sama. Satu slot di antara `cold_start.top_n` teratas diberi
label untuk akun yang jarang tampil dan tetap memenuhi syarat mutlak
(verified, active, bukan admin, profil lengkap). Premium, rating, usia akun,
nama penyelenggara, dan daerah tanpa preferensi wilayah **tidak masuk skor**.

Bila tidak ada kandidat, halaman menampilkan **empty state** yang menjelaskan
penyebabnya dan menawarkan dua jalan: **Lengkapi Profil** serta **Kelola
Campaign** (untuk perusahaan) atau kata kunci pencarian/proposal baru (untuk
EO). Tidak ada kartu dengan skor nol atau alasan rekaan. Rekomendasi yang
masih memakai profil karena perusahaan belum punya campaign aktif ditandai
**"berdasarkan profil (lebih kasar)"** — artinya sinyal campaign tidak ada,
bukan berarti perusahaan itu buruk.

Baris `matches` yang dibuat sebelum aturan deterministik Tahap 4 diberi
penanda `recomputed_at = null`. Alasan, faktor, dan skor rangkaian dari baris
lama **disembunyikan** di UI (kartu menampilkan catatan "Skor lama belum
dihitung ulang; alasan disembunyikan") sampai administrator menjalankan
`php artisan recommendations:recompute --dry-run` lalu, setelah backup,
`php artisan recommendations:recompute`. Perintah itu hanya menulis tabel
`matches`, tanpa Gemini/jaringan, dan **tidak dijalankan otomatis**.

Penawaran sponsor dan konfirmasi minat dapat menyasar satu atau lebih
rangkaian acara lewat `event_ids` yang **opsional**. Server menolak ID milik
proposal lain atau yang sudah dihapus; memakai banyak rangkaian tetap cukup
satu token `offer_send`. Counter tanpa `event_ids` mewarisi target induk,
`event_ids` berisi daftar baru menggantinya, dan `event_ids: []` mengosongkan
target. EO melihat target saat menerima/menolak; target akhir ikut tersimpan
di `support_confirmations.event_ids`. Rangkaian yang dipakai penawaran
`pending`/`accepted` tidak bisa dihapus, dan proposal yang sudah `deal`
tetap mengunci rangkaian dengan HTTP 423. Baris lama tanpa target tetap
dianggap "tanpa rangkaian".

Perintah `php artisan recommendations:evaluate` berjalan **offline tanpa
jaringan**. Secara default memakai fixture sintetis 12 proposal/6 perusahaan;
`--fixture=large` memakai fixture sintetis 36 proposal/36 perusahaan untuk
menguji skala. `--source=database` mengukur rekomendasi yang benar-benar
tersimpan di database **secara read-only** (hanya query baca, tanpa transaksi
penulisan) dan tanpa request jaringan. Precision@3/@5 dihitung bila berkas
label tersedia lewat `--labels=<path.csv>` atau di direktori
`tests/Fixtures/labels` (format: `judul proposal, nama perusahaan,
cocok|tidak|ragu`; baris yang judul/namanya tidak cocok dilaporkan terpisah
dan tidak dihitung; jika belum ada akan ditampilkan "label belum tersedia").
Evaluator juga melaporkan cakupan, konsentrasi paparan, stabilitas, dan uji
counterfactual keadilan. Tabel sebelum/sesudah selalu memakai
`tests/Fixtures/baseline/baseline.original.json` yang tidak pernah ditimpa.

`php artisan extraction:evaluate` juga offline. Untuk proposal pengguna,
jalankan `php artisan extraction:evaluate --pdf=<path> --expected=<file.json>`
— hanya parser lokal (`smalot/pdfparser` + regex) yang dipakai, tanpa Gemini
dan tanpa jaringan. Perintah mencetak perbandingan nilai field yang
diharapkan vs terbaca, total dana, dana per rangkaian, dan baris RAB yang
salah terbaca menjadi rangkaian; berkas PDF pengguna **tidak disalin** ke
repo, tidak diubah, dan dibaca langsung dari path yang diberikan.

**Keterbatasan:** taksonomi kategori dan alias wilayah bersifat buatan dan
perlu diperbarui bila ada kategori/daerah baru; pencocokan wilayah adalah
sinyal lunak, bukan data geospasial; AI hanya dipakai untuk ekstraksi dokumen
dan tidak berpengaruh pada skor rekomendasi.

## Kesiapan rilis dan peluncuran

Bagian ini merangkum apa yang harus diperiksa pemilik sebelum rilis. Pengujian
QA berjalan pada SQLite `:memory:` dengan permintaan jaringan dimatikan;
tidak ada migrasi pada database produksi, deploy, atau pengujian layanan
eksternal sungguhan. Bagian ini bukan pernyataan bahwa aplikasi siap produksi.

### Variabel `.env` produksi

Nilai wajib untuk aplikasi produksi:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_KEY=<64 karakter base64 dari php artisan key:generate>
APP_URL=https://<domain-produksi>

DB_CONNECTION=mysql
DB_HOST=<host-database-produksi>
DB_PORT=3306
DB_DATABASE=<nama-database-produksi>
DB_USERNAME=<pengguna-database-produksi>
DB_PASSWORD=<sandi-database-produksi>

IDENTITY_HASH_KEY=<rahasia HMAC, berbeda dari APP_KEY>
```

`IDENTITY_HASH_KEY` dipakai `IdentityNumber::hashFor()` sebagai kunci HMAC
blind index NIB/NPWP/NIK. Bila kosong di luar environment `testing`, pembuatan
hash identitas melempar `RuntimeException`, dan `php artisan identity:rehash-numbers`
menolak berjalan. Bila kunci diubah setelah data `identity_numbers` ada, hash
lama tidak lagi cocok; **backup database lebih dulu**, lalu periksa dengan
`php artisan identity:rehash-numbers --dry-run` dan hanya jalankan
`php artisan identity:rehash-numbers` setelah hasilnya diperiksa.

Kredensial Midtrans hanya boleh mode Sandbox:

```dotenv
MIDTRANS_MODE=sandbox
MIDTRANS_SERVER_KEY=SB-Mid-server-...
MIDTRANS_SIGNATURE_SECRET_KEY=...
```

`MIDTRANS_SERVER_KEY` wajib berawalan `SB-Mid-server-`; kunci produksi ditolak.
`MIDTRANS_SIGNATURE_SECRET_KEY` disalin dari dashboard Midtrans (Access Keys)
dan boleh sama dengan Server Key untuk akun lama. `config/subscription.php`
memuat `MIDTRANS_MODE`, `MIDTRANS_SERVER_KEY`, `MIDTRANS_CLIENT_KEY` (opsional),
`MIDTRANS_SIGNATURE_SECRET_KEY`, `MIDTRANS_VERIFY_WITH_STATUS_API`, dan
`MIDTRANS_EXPIRY_HOURS`. Halaman Billing dan pembuatan transaksi memakai
penjaga yang sama, sehingga pembayaran ditolak bila konfigurasi tidak lengkap
atau bukan sandbox. Untuk mendiagnosis payload notifikasi sandbox tanpa
mencetak kunci, jalankan
`php artisan midtrans:diagnose-signature --file=<path-json>`; perintah ini
read-only dan hanya melaporkan cocok/tidaknya signature.

Akun admin dibuat manual oleh `AdminSeeder`; ketiga variabel berikut wajib
diisi dan tidak memiliki nilai bawaan (seeder gagal bila ada yang kosong):

```dotenv
ADMIN_NAME="Admin SponsorMatch"
ADMIN_EMAIL=admin@sponsormatch.id
ADMIN_PASSWORD=...
```

Gemini bersifat **opsional**. Tanpa `GEMINI_API_KEY`, jalur AI mati dan parser
lokal dipakai; `AI_EXTRACTION_ENABLED=false` juga mematikan jalur AI secara
eksplisit. Persetujuan pengguna tetap wajib. Variabel yang tersedia:

```dotenv
AI_EXTRACTION_ENABLED=false
GEMINI_API_KEY=
AI_EXTRACTION_PROMPT_VERSION=1.0
AI_EXTRACTION_ALLOW_SCANNED_UPLOAD=false

AI_EXTRACTION_MAX_PAGES=60
AI_EXTRACTION_MAX_FILE_KB=20480
AI_EXTRACTION_MAX_TEXT_CHARS=30000
AI_EXTRACTION_SEND_CHAR_LIMIT=0
AI_EXTRACTION_PER_USER_PER_HOUR=10
AI_EXTRACTION_PER_USER_DECAY=3600
AI_EXTRACTION_GLOBAL_DAILY=200
```

`AI_EXTRACTION_ALLOW_SCANNED_UPLOAD` bawaan `false`; mengaktifkannya tetap
mensyaratkan persetujuan khusus dan belum melalui keputusan keamanan untuk
redaksi byte PDF pindai. `GEMINI_MODEL`, `GEMINI_TIMEOUT`,
`GEMINI_PDF_TIMEOUT`, dan `GEMINI_VERIFY_SSL` memiliki nilai bawaan di
`config/services.php`; `GEMINI_VERIFY_SSL=false` hanya diizinkan di lokal.

Sesuai `config/session.php` dan `config/queue.php`, `SESSION_DRIVER` dan
`QUEUE_CONNECTION` bawaan adalah `database` (tabel `sessions`, `jobs`,
`job_batches`, dan `failed_jobs` dibuat oleh migrasi). `MAIL_MAILER` bawaan
`log`: agar OTP/email sungguhan terkirim, konfigurasikan `MAIL_*` dan
`MAIL_FROM_ADDRESS` sesuai `config/mail.php`. Pengiriman SMTP sungguhan belum
diuji.

### Urutan migrasi dan seeding pada database asli

1. **Backup database terlebih dahulu**, termasuk salinan yang bisa dipulihkan
   sebelum ada perubahan skema atau data.
2. **Uji seluruh urutan migrasi pada salinan/copy database**, bukan pada
   database produksi.
3. Setelah urutan terverifikasi, jalankan `php artisan migrate --force` pada
   database produksi.
4. Buat admin hanya dengan `php artisan db:seed --class=AdminSeeder`.

**Jangan pernah menjalankan `php artisan db:seed` tanpa `--class` pada database
asli/produksi.** `DatabaseSeeder` menolak berjalan kecuali **kedua** syarat
terpenuhi: `APP_ENV=local` atau `APP_ENV=testing`, **dan** `ALLOW_DEMO_SEED=true`
(dibaca sebagai nilai boolean). Bila syarat tidak terpenuhi, seeder melempar
`RuntimeException` sebelum tabel mana pun dikosongkan. Perintah itu memanggil
`DatabaseSeeder`, yang mengosongkan (TRUNCATE) tabel domain
berikut sebelum mengisi data contoh, dengan foreign key constraints dimatikan:
`payment_webhook_events`, `usage_tokens`, `payments`, `subscriptions`,
`transaksi`, `subscription`, `subscriptionplans`, `riviews`, `offer`,
`trackingpipeline`, `matches`, `event_reports`, `follow_up_logs`,
`proposalviewlogs`, `campaignviewlogs`, `notification`, `bookmark`, `post`,
`loginattemp`, `otp_codes`, `usage_ai`, `proposal`, `campaign`, `kategori`,
`company_profiles`, `eo_profiles`, dan `users`.

### Peringatan migrasi `drop_post_table.php`

`database/migrations/2026_11_29_000001_drop_post_table.php` menjalankan
`Schema::dropIfExists('post')` di `up()`, yang **menghancurkan data tabel
`post` secara permanen**. `down()` hanya membuat ulang struktur tabel kosong,
tanpa memulihkan data lama. Agen **tidak menjalankan** migrasi ini dan juga
tidak mengubah atau memindahkannya. Pemilik wajib memutuskan sendiri apakah
migrasi boleh dijalankan, setelah backup dan pemeriksaan pada salinan database.

### Hal yang belum diuji

Berdasarkan `docs/qa/qa-report.md` bagian 9:

- Kualitas Gemini sungguhan dengan dokumen asli, termasuk dokumen yang
  memuat PII; agen dilarang mengirim dokumen pengguna.
- `php artisan extraction:diagnose --live` dengan permintaan sungguhan;
  agen tidak menjalankannya.
- Gateway Midtrans/webhook internet dan SMTP sungguhan.
- MySQL terpisah (`*_test`); seluruh pengujian memakai SQLite `:memory:`.
- Tampilan visual/layout pada browser sungguhan; perlu pemeriksaan manusia.
- Precision@3/@5 terhadap label relevansi asli pemilik; evaluator memakai
  label sintetis.
- Redaksi byte PDF pindai sebelum dikirim, bila
  `AI_EXTRACTION_ALLOW_SCANNED_UPLOAD=true`.
- Endpoint POST lanjutan bawaan Fortify.
- Konkurensi rate limit lintas proses; tidak andal di SQLite in-memory.

## Lisensi

MIT License
