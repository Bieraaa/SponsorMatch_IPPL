# Laporan QA SponsorMatch — Tahap 1, 1b, 2, 2b, dan 3

**Tanggal:** 2026-11-30
**Lingkup:** inventaris, baseline, matriks akses, celah cakupan, kueri per halaman, audit penghapusan postingan, ekstraksi dokumen, verifikasi rekomendasi, dan gate akhir.
**Status:** Tahap 1, 1b, 2, **2b A–G**, dan **3 selesai**. Tahap 3 diterima pemilik. Lima penutup pasca-penerimaan (matriks IDOR eksplisit, skor independen, detektor bagian, batasan redaksi, kesiapan rilis) selesai, lalu tiga penutup kecil tambahan (sinonim judul, cadangan isi RAB/rundown, pengaman `DatabaseSeeder`) juga selesai. Gate akhir lolos. Tahap 4 (integrasi laporan final) selesai dengan dokumen ini.

## 1. Ringkasan eksekutif

| Item                         | Hasil                                                                                                          | Bukti                                                                            |
| ---------------------------- | -------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------- |
| Inventaris route             | 120 route mentah; 117 route aplikasi setelah mengecualikan devtools, `.well-known`, `up`, `storage/{path}`     | `php artisan route:list --json`; `docs/qa/route-test-gaps.md`                    |
| Halaman Inertia              | 38 berkas `.vue` di `resources/js/pages`                                                                       | `Get-ChildItem resources/js/pages -Recurse`                                      |
| Suite test default           | **525/525 lolos, 3452 assertion** (sebelum tiga penutup kecil 504/504, 3341 assertion; baseline 412/412, 2665) | `php artisan test`                                                               |
| Harness `tests/Qa`           | 4 berkas, **7 test / 36 assertion**, semua lolos                                                               | lihat bagian 13                                                                  |
| PHPStan                      | **445 error**, sama dengan baseline; **0 error baru**                                                          | `php -d memory_limit=2G vendor/bin/phpstan analyse --no-progress`                |
| `pint --test`                | lolos seluruh berkas (4 berkas perlu format lalu diperbaiki)                                                   | `vendor/bin/pint --test`                                                         |
| `types:check`                | lolos                                                                                                          | `npm run types:check` dengan `NODE_OPTIONS=--max-old-space-size=4096`            |
| `check`                      | lolos: 142 berkas terformat, 121 berkas tanpa lint error                                                       | `npm run check` dengan `NODE_OPTIONS=--max-old-space-size=8192`                  |
| `build`                      | lolos                                                                                                          | `npm run build`                                                                  |
| Matriks akses                | 113 route × 13 kondisi = 1469 pemeriksaan; **0 ketidaksesuaian middleware**                                    | `tests/Qa/QaAccessMatrixTest.php`                                                |
| Kueri per halaman            | 17 skenario; **tidak ada N+1 nyata**                                                                           | `tests/Qa/QaQueryCountTest.php`                                                  |
| Akses lintas pemilik (2b A)  | 27 test / 180 assertion; **0 bug otorisasi Critical/High**; 10 sel IDOR dulu kosong kini teruji                | `tests/Feature/CrossOwnerAccessTest.php`; `docs/qa/access-gaps-2b.md`            |
| Ekstraksi (2b C/D/F)         | 44 + 20 + 8 test feature lolos; harness 15 skenario + 6 varian Gemini; 17/17 fixture sesuai expected           | `docs/qa/extraction-chunking-notes.md`, `docs/qa/extraction-scenario-matrix.md`  |
| Rekomendasi & teks (Tahap 3) | 51 test / 419 assertion lolos; 4 skor manual independen dari config                                            | `docs/qa/recommendation-verification.md`                                         |
| Pengaman `DatabaseSeeder`    | 5 test / 13 assertion; `db:seed` tanpa syarat ditolak sebelum truncate; `AdminSeeder` tetap lolos              | `tests/Feature/DatabaseSeederGuardTest.php`, `tests/Feature/AdminSeederTest.php` |
| Cacat                        | 11 temuan (QA-01…QA-11): 9 selesai, 2 dengan catatan produk                                                    | lihat bagian 8                                                                   |

Harness QA sengaja berada di `tests/Qa/` dan **tidak** masuk suite default (`phpunit.xml` hanya memuat `tests/Unit` dan `tests/Feature`).

## 2. Metode dan batasan

- Semua test memakai SQLite `:memory:` (`phpunit.xml`). Database asli tidak disentuh; tidak ada `migrate`, `migrate:fresh`, `db:wipe`, `db:seed`, atau `recommendations:recompute` tanpa `--dry-run`.
- Semua harness memanggil `Http::preventStrayRequests()`; yang memakai client HTTP juga memakai `Http::fake()`, sedangkan harness ekstraksi menyuntik `StubGeminiClient`. `GEMINI_API_KEY` dikosongkan oleh `phpunit.xml`. Tidak ada permintaan jaringan keluar.
- Matriks akses menguji **komposisi middleware** dengan route sementara ber-middleware identik. Gate di dalam controller (role, kepemilikan baris, Premium/token) diuji terpisah di Tahap 2b A.
- Celah cakupan route bersifat **perkiraan statis** (pencarian literal nama route / kelas controller / URI). Delapan celah aplikasi sudah ditutup dengan test literal pada Tahap 3.
- Penghitungan kueri memakai `DB::listen` pada data sintetis; angka mencakup query middleware Inertia dan tulisan yang memang terjadi saat halaman dibuka.
- Tidak ada commit atau push. Seluruh perubahan tetap berada di working tree.

## 3. Inventaris fitur (dari `route:list`, bukan dari dokumen)

| Modul                                                          | Route | Halaman/entri utama                                                                 |
| -------------------------------------------------------------- | ----: | ----------------------------------------------------------------------------------- |
| Autentikasi, OTP, 2FA, passkey, sandi, verifikasi email        |    36 | `auth/login`, `auth/register/*`, `auth/otp`, `auth/two-factor`, `auth/verify-email` |
| Proposal EO                                                    |    14 | `proposals/Index.vue`, `proposals/Send.vue`                                         |
| Campaign & profil perusahaan                                   |    11 | `company/campaigns/Index.vue`, `companies/Edit.vue`                                 |
| Pengaturan                                                     |     7 | `profile/Index.vue`, `settings/Security.vue`, `settings/Appearance.vue`             |
| Proposal sisi sponsor                                          |     7 | `sponsor/proposals/Index.vue`, `sponsor/proposals/Show.vue`                         |
| Admin                                                          |     6 | `admin/Dashboard.vue`, `admin/verifications/*`                                      |
| Profil publik & review                                         |     6 | `accounts/Show.vue`, `companies/Show.vue`                                           |
| Kolaborasi                                                     |     5 | `collaborations/Index.vue`                                                          |
| Langganan & pembayaran                                         |     4 | `billing/Index.vue`, webhook Midtrans                                               |
| Lain-lain (beranda, `user-password`, `security`, `appearance`) |     4 | `Welcome.vue`, halaman pengaturan                                                   |
| Notifikasi                                                     |     3 | `HandleInertiaRequests` + endpoint baca                                             |
| Verifikasi identitas                                           |     3 | `verification/Pending.vue`                                                          |
| Berkas (`storage/*`, unggah)                                   |     2 | —                                                                                   |
| Rekomendasi dua arah                                           |     2 | `recommendations/Index.vue`, `company/recommendations/Index.vue`                    |
| Penawaran                                                      |     2 | `offers/Index.vue`                                                                  |
| Webhook, pencarian, status akun, dashboard, bantuan, health    |     6 | masing-masing 1 route                                                               |

Fitur "Postingan" tidak ada lagi di kode maupun `route:list`; penghapusannya disengaja menurut pemilik audit pada bagian 10.1.

## 4. Matriks akses otomatis

Kondisi diuji (13): tamu; EO gratis; Perusahaan gratis; admin; email belum verifikasi; `unsubmitted`; `pending`; `revision`; `rejected`; `suspended`; `banned`; EO premium; Perusahaan premium.

| Grup middleware (tanpa `web`/`throttle`)                               | Route | Hasil  |
| ---------------------------------------------------------------------- | ----: | ------ |
| `(publik)`                                                             |     4 | sesuai |
| `auth`                                                                 |     6 | sesuai |
| `auth, verified:otp.show`                                              |     1 | sesuai |
| `auth, verified:otp.show, account.not-banned`                          |     5 | sesuai |
| `auth, verified:otp.show, account.not-banned, RequirePassword`         |     1 | sesuai |
| `auth, verified:otp.show, account.not-banned, account.active`          |    12 | sesuai |
| `auth, verified:otp.show, admin`                                       |     6 | sesuai |
| `auth, verified:otp.show, not-admin, account.active, account.verified` |    46 | sesuai |
| `auth:web`                                                             |     8 | sesuai |
| `auth:web, password.confirm`                                           |    10 | sesuai |
| `guest`                                                                |     2 | sesuai |
| `guest:web`                                                            |    12 | sesuai |

**Anomali middleware: tidak ada.** Empat route sengaja dikecualikan: `_inertia/*`, `.well-known/*`, `up`, `storage/{path}`; route signed dilewati karena tanda tangan yang sah bukan keputusan wrong-owner. Rincian kontrak: `docs/qa/access-expectations.md`.

Gate dalam controller sudah diuji terpisah:

| Gate                                                     | Bukti                                                    |
| -------------------------------------------------------- | -------------------------------------------------------- |
| Admin tidak memakai fitur EO/Perusahaan                  | `AdminRoleAccessTest` (5 test)                           |
| Suspended/banned hanya halaman tertentu                  | `AccountAccessTest` (9 test), `BillingGateTest` (5 test) |
| Premium vs gratis, kuota 5/3/3, counter EO wajib Premium | `SubscriptionGateTest` (19 test)                         |
| Visibilitas akun dan filter rekomendasi                  | `VisibilityCoverageTest` (8 test)                        |
| Role pada halaman rekomendasi                            | `RecommendationMatchingTest`, `Stage3RouteCoverageTest`  |
| Gate **level baris** / wrong-owner                       | `CrossOwnerAccessTest` (17 test, Tahap 2b A)             |

## 5. Pemakaian LLM dan layanan eksternal

| Lokasi                                                                                     | Tujuan                                                                               | Catatan                                                          |
| ------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------ | ---------------------------------------------------------------- |
| `app/Services/GeminiClient.php`, `config/services.php`                                     | Satu-satunya klien LLM: `generateContent` Gemini untuk ekstraksi PDF                 | Kunci tidak pernah dicetak; tidak dipakai untuk skor rekomendasi |
| `app/Services/PdfExtractionService.php`                                                    | Orkestrasi ekstraksi, pemilihan bagian, redaksi PII, validasi silang, fallback lokal | Hanya dipanggil bila ada persetujuan eksplisit                   |
| `app/Services/PdfProposalExtractor.php`, `app/Support/ExtractionField.php`                 | Parser lokal & nilai field                                                           | Tidak ada jaringan                                               |
| `app/Console/Commands/ExtractionEvaluateCommand.php`, `tests/Support/StubGeminiClient.php` | Evaluator offline; `--simulate-llm` memakai stub + konfirmasi                        | `Http::preventStrayRequests()` aktif                             |
| `app/Services/MidtransClient.php`, `config/subscription.php`                               | Transaksi Midtrans **sandbox**                                                       | Menolak mode/kunci non-sandbox; kunci disaring dari error        |
| `app/Services/OtpService.php`                                                              | OTP email via mailer array saat test                                                 | Tidak ada SMTP sungguhan                                         |

Tidak ditemukan OpenAI, Anthropic, embedding, OpenRouter, Mistral, Groq, atau DeepSeek di `app/`, `config/`, maupun `tests/`.

## 6. Kueri per halaman dan N+1

| Halaman                  | Query (baca/tulis) | Data besar | Penafsiran                                        |
| ------------------------ | ------------------ | ---------- | ------------------------------------------------- |
| Dashboard EO             | 18 (17/1)          | 22 (21/1)  | Stabil; tumbuh 4 query untuk 18 proposal tambahan |
| Dashboard Perusahaan     | 26 (23/3)          | —          | Termasuk `companyMatching->ensure()`              |
| Rekomendasi EO           | 27 (20/7)          | 43 (20/23) | Baca konstan 20; tulisan saat generate pertama    |
| Rekomendasi Perusahaan   | 16 (15/1)          | —          | stabil                                            |
| Daftar proposal EO       | 27 (25/2)          | 24 (22/2)  | Menurun saat data bertambah → bukan N+1           |
| Daftar proposal sponsor  | 9 (7/2)            | 9 (7/2)    | konstan                                           |
| Penawaran                | 17 (15/2)          | —          | konstan                                           |
| Kolaborasi               | 5 (4/1)            | —          | konstan                                           |
| Pencarian JSON           | 6 (5/1)            | —          | eager loading berfungsi                           |
| Profil publik perusahaan | 12 (11/1)          | —          | konstan                                           |
| Dashboard admin          | 8 (7/1)            | —          | konstan                                           |
| Notifikasi               | 4 (3/1)            | —          | konstan                                           |

**Kesimpulan:** tidak ada N+1 nyata pada halaman yang diukur.

**Catatan desain, bukan cacat:** GET pertama rekomendasi menulis baris `matches` oleh `matching->ensure()`. Pengukuran Tahap 2b A (`tests/Qa/RecommendationGetWriteTest.php`) membuktikan GET kedua/ketiga **0 write ke `matches`**, jumlah baris dan snapshot identik, tanpa pair duplikat. Satu write DB tambahan per GET berasal dari `SubscriptionService::syncStatusColumn()`, bukan `matches`.

## 7. Celah cakupan route — sudah ditutup

Delapan route aplikasi yang sebelumnya tidak memiliki referensi literal kini diuji di `tests/Feature/Stage3RouteCoverageTest.php`: `collaborations.report.download`, `companies.report`, `recommendations.refresh`, `company.recommendations.refresh`, `notifications.read`, `notifications.read-all`, `company.campaigns.destroy`, `proposals.events.reorder`. Detail metode dan pemetaan Bagian 5.2: `docs/qa/route-test-gaps.md` dan `docs/qa/feature-area-coverage.md`.

Route bawaan Fortify (passkey, 2FA POST, konfirmasi sandi, verifikasi email signed) masih belum diuji pada level endpoint; sebagian perilaku UI-nya diuji tidak langsung. Ini sengaja tidak ditambah karena di luar permintaan.

## 8. Daftar cacat

| No    | Tahap | Keparahan | Temuan dan dampak                                                                                                                                                                                            | Perbaikan / bukti regresi                                                                                                                                                                                                                                                                                                                                                                        | Status                                                                                                             |
| ----- | ----- | --------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------ |
| QA-01 | 1     | Rendah    | Penulis snapshot `tests/Fixtures/baseline/extraction.json` memakai `PHP_EOL` → CRLF di Windows                                                                                                               | `ExtractionEvaluateCommand` dan `BaselineEvaluationTest` menulis `"\n"`; snapshot tetap LF. `npm run check` lolos                                                                                                                                                                                                                                                                                | **Selesai**                                                                                                        |
| QA-02 | 1b    | Sedang    | Teks di `Faq.vue` dan `supportingDataSeeder.php` menjanjikan fitur Postingan yang sudah dihapus                                                                                                              | Teks diselaraskan; `NoDanglingPostReferencesTest` memindai `README.md`, `app/`, `config/`, seeder, dan `resources/js/`                                                                                                                                                                                                                                                                           | **Selesai**                                                                                                        |
| QA-03 | 1b    | Rendah    | `.env.example` dan `README.md` masih memuat `POST_IMAGE_MAX_KB` serta klaim "Rekomendasi AI"                                                                                                                 | Dihapus dari sumber aktif; README/FAQ menyebut pencocokan deterministik. `.env` lokal sengaja tidak diubah                                                                                                                                                                                                                                                                                       | **Selesai** untuk sumber aktif; `.env` lokal catatan pemilik                                                       |
| QA-04 | 2     | Sedang    | Teks PDF dipotong diam-diam; Rundown/RAB di akhir bisa hilang                                                                                                                                                | Sekarang semua halaman dibaca lokal sampai `max_pages=60`; Gemini menerima bagian relevan dalam batas kirim 30000 karakter; tanpa heading baku dikirim awal **dan** akhir; UI menampilkan `read_sections`/`skipped_sections`. Regresi: `test_rundown_and_rab_at_the_end_are_still_sent_within_char_limit`, `test_send_char_limit_is_never_exceeded_even_with_many_headings`, skenario harness 10 | **Selesai** (strategi disetujui pemilik sebagai 2b C)                                                              |
| QA-05 | 2     | Tinggi    | Email/telepon/NIK/NPWP ikut masuk prompt dan muncul di `fields`, `source.snippet`, `unmapped`                                                                                                                | Redaksi diterapkan sebelum prompt **dan** pada nilai/kutipan hasil; log hanya metadata. PDF pindai **tidak dikirim secara bawaan** (`allow_scanned_upload=false`), sehingga tidak ada byte dokumen pindai ke layanan eksternal pada konfigurasi default. Jika saklar diaktifkan, redaksi byte sebelum `generateJsonFromPdf()` masih perlu keputusan keamanan terpisah                            | **Final untuk kondisi bawaan**; catatan produk bila saklar pindai diaktifkan                                       |
| QA-06 | 2     | Sedang    | Kegagalan Gemini tidak dibedakan; isi respons berisiko masuk log                                                                                                                                             | `GeminiClient::lastError()` menghasilkan kode spesifik; `aiErrorMessage()` memberi pesan awam + fallback lokal; log tanpa body/kunci                                                                                                                                                                                                                                                             | **Selesai**                                                                                                        |
| QA-07 | 2     | Sedang    | Jalur PDF pindai bisa memanggil Gemini tanpa pembatasan                                                                                                                                                      | `ExtractionRateLimiter` dipakai kedua jalur: 10/user/jam + 200 global/hari; `RATE_LIMIT_*` → 429                                                                                                                                                                                                                                                                                                 | **Selesai**; konkurensi lintas proses tidak terukur di SQLite `:memory:`                                           |
| QA-08 | 2     | Sedang    | Batas unggah 30 MB membuat dokumen baru gagal setelah diproses                                                                                                                                               | `extraction.limits.max_file_kb=20480` dipakai validasi; storage tetap 30 MB                                                                                                                                                                                                                                                                                                                      | **Selesai**                                                                                                        |
| QA-09 | 2     | Sedang    | Sumber hasil tidak dinyatakan; AI mati terasa seperti ekstraksi kosong                                                                                                                                       | Respons memuat `source`, `ai_error`, `prompt_version`, status/confidence, halaman/kutipan. Panel kini punya state loading, empty (dengan alasan), error per kode, dan ringkasan bagian dibaca/dilewati                                                                                                                                                                                           | **Selesai** untuk state panel; sorot kutipan di dokumen **tidak dikerjakan** sesuai keputusan pemilik (2b E)       |
| QA-10 | 3     | Sedang    | Teks UI/config tidak mengikuti fitur: klaim Premium "prioritas rekomendasi"/"laporan lengkap", kuota hardcode, OTP TTL 60s vs 300s, klaim gateway terputus, klaim ekstraksi AI wajib, komentar "AI matching" | `UiTextAccuracyTest` (6 test) memindai teks; nilai kuota dibaca dari config; harga/default tidak diubah; OTP seragam `300 detik / 05:00`                                                                                                                                                                                                                                                         | **Selesai**; komentar OTP lama di 3 berkas di luar lingkup tetap ada (dicatat di `recommendation-verification.md`) |
| QA-11 | 4     | Rendah    | Gate akhir menemukan 6 error PHPStan baru dari shape `read_sections`/`skipped_sections`, 4 berkas Pint, dan 8 berkas format `vp check`                                                                       | PHPDoc shape hasil ekstraksi dilengkapi; `?? []` yang redundant dihapus; `pint` dan `check:fix` dijalankan. Kini PHPStan 445 (0 baru), Pint dan check lolos                                                                                                                                                                                                                                      | **Selesai**                                                                                                        |

Tidak ada cacat **Kritis** terkonfirmasi. QA-05 adalah satu-satunya temuan **Tinggi** dan sudah memiliki mitigasi penuh pada konfigurasi bawaan.

**Catatan angka pemilik:** angka 412 test/453 error PHPStan tidak bisa dibuktikan dari artefak git yang tersedia. Baseline kerja yang dijaga adalah **412 test / 2665 assertion** dan **445 error PHPStan**, dengan **0 error baru**. Angka 412 kebetulan sama dengan angka pemilik tetapi berasal dari penambahan regresi, bukan rekonstruksi.

## 9. Hal yang tidak teruji (dan alasannya)

| Hal                                                          | Alasan                                                                                                  |
| ------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------- |
| Tampilan visual/layout di browser                            | Perlu pemeriksaan manusia; ada di `docs/qa/manual-test-checklist.md`                                    |
| Kualitas Gemini sungguhan dengan dokumen asli                | Wajib izin pemilik; agen dilarang mengirim dokumen pengguna                                             |
| `extraction:diagnose --live`                                 | Perintah diuji dengan stub tetapi **tidak dijalankan** agen; hanya pemilik setelah konfirmasi eksplisit |
| Redaksi byte PDF pindai sebelum dikirim                      | Relevan hanya bila `allow_scanned_upload=true`; butuh keputusan keamanan pemilik (QA-05)                |
| Sorot kutipan di dokumen asli                                | Tidak dikerjakan sesuai keputusan pemilik (2b E)                                                        |
| Render visual dua kolom                                      | Harness memakai urutan teks pipih dari parser                                                           |
| Gateway Midtrans / webhook internet / OAuth / SMTP sungguhan | Perlu akun, kredensial, dan jaringan pemilik                                                            |
| MySQL terpisah (`*_test`)                                    | Semua pengujian memakai SQLite `:memory:`                                                               |
| Konkurensi rate limit lintas proses                          | Tidak andal di SQLite in-memory                                                                         |
| Endpoint Fortify POST lanjutan                               | Di luar permintaan; hanya halaman yang teruji                                                           |
| Precision@3/@5 terhadap label relevansi asli                 | Label pemilik belum tersedia; evaluator memakai label sintetis                                          |

## 10. Audit penghapusan Postingan (Tahap 1b/2b B) dan alur ekstraksi

### 10.1 Penghapusan Postingan

- Penghapusan **disengaja** menurut pemilik; tidak ada upaya memulihkannya.
- 13 test di `tests/Feature/PostTest.php` hilang; 5 berkas aktif terhapus: `PostController.php`, `Post.php`, `posts/Index.vue`, `post.ts`, `PostTest.php`.
- Migrasi lama dan `database/migrations/2026_11_29_000001_drop_post_table.php` **tidak dijalankan, diubah, dipindah, atau dihapus**. Audit lengkap: `docs/qa/post-migration-audit.md`.
- Tidak ada tabel/kunci asing lain yang merujuk `post.idPost` sebagai parent. `down()` hanya mengembalikan struktur kosong tanpa data lama.
- Rujukan aktif yang menyesatkan dibersihkan (QA-02/QA-03) dan dijaga `NoDanglingPostReferencesTest`.

### 10.2 Alur ekstraksi setelah 2b C/D/F

| #   | Tahap              | Perilaku saat ini                                                                                                                                                                                     |
| --- | ------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1   | Unggah             | MIME PDF divalidasi; batas ekstraksi 20 MB (storage tetap 30 MB)                                                                                                                                      |
| 2   | Validasi halaman   | Seluruh halaman dibaca lokal sampai `max_pages=60`; di atasnya `TOO_MANY_PAGES` + pesan manual, Gemini tidak dipanggil                                                                                |
| 3   | Pembacaan teks     | `PdfProposalExtractor` membaca teks; kosong → `EMPTY_TEXT` atau terdeteksi pindai                                                                                                                     |
| 4   | Deteksi PDF pindai | Teks sangat pendek dianggap pindai; `allow_scanned_upload=false` bawaan → pesan manual tanpa prompt consent khusus                                                                                    |
| 5   | Persetujuan        | `ai_extraction_consent` wajib untuk Gemini pada PDF teks; consent khusus pindai hanya muncul bila saklar `true`                                                                                       |
| 6   | Rate limit         | 10/user/jam + 200 global/hari; `RATE_LIMIT_*` → 429                                                                                                                                                   |
| 7   | Redaksi PII        | Email/telepon/NIK/NPWP dibuang sebelum prompt dan dari hasil/kutipan                                                                                                                                  |
| 8   | Pemilihan bagian   | Bagian dikenali: `opening`, `rundown`, `rab`, `sponsorship_packages`, `participant_target`; tanpa heading → awal + akhir                                                                              |
| 9   | Batas kirim        | `send_char_limit` (bila >0) atau `max_text_chars` default 30000; tidak pernah terlampaui                                                                                                              |
| 10  | Panggilan Gemini   | Suhu 0.2, skema JSON, timeout 45 s (teks)/90 s (PDF), SSL terverifikasi di luar `local`                                                                                                               |
| 11  | Parsing & validasi | Kode error spesifik; nilai tanpa dasar jadi `ambiguous`, di luar taksonomi jadi `unmapped`                                                                                                            |
| 12  | Hasil kanonik      | Kunci lama dipertahankan (`truncated`, `text_limit`, `textLength`, `desctiption`) + baru (`read_sections`, `skipped_sections`, `send_text_length`, `send_text_limit`, `code`, `allow_scanned_upload`) |
| 13  | Panel → simpan     | Loading, empty, error per kode, ringkasan bagian; nilai hanya usulan, pengguna menyimpan manual                                                                                                       |

### 10.3 Perintah `extraction:diagnose`

`php artisan extraction:diagnose` menampilkan status kunci (terisi/kosong, tanpa nilai), model, `extraction.enabled`, SSL, batas **30000 karakter / 60 halaman / 20 MB**, rate limit, `prompt_version`, dan kolom consent. Tanpa koneksi keluar pada mode default.

`--pdf=<path> --expected=<json>` meneruskan ke `extraction:evaluate` (parser lokal). `--live` meminta konfirmasi eksplisit dengan teks tepat `Kirim teks uji bawaan ke Gemini? (tanpa data pengguna)`. **Agen tidak menjalankan `--live`.**

## 11. Tahap 2b A–G — hasil per poin

| Poin  | Keputusan pemilik                                                                                                                             | Hasil QA                                                                                                                           | Bukti                                                                                                                                              |
| ----- | --------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------- |
| **A** | Audit akses lintas pemilik, GET rekomendasi, webhook, `.gitattributes`                                                                        | 17 test IDOR + 3 test idempotensi lolos; 0 bug Critical/High; tidak ada perubahan kode produksi; GET #2/#3 tidak menulis `matches` | `docs/qa/access-expectations.md`, `docs/qa/access-gaps-2b.md`, `tests/Feature/CrossOwnerAccessTest.php`, `tests/Qa/RecommendationGetWriteTest.php` |
| **B** | Audit migrasi `drop_post_table.php`                                                                                                           | Migrasi hanya dibaca; tidak dijalankan/diubah; risiko data dijelaskan                                                              | `docs/qa/post-migration-audit.md`                                                                                                                  |
| **C** | Baca seluruh PDF sampai 60 halaman; kirim bagian relevan ≤30000 karakter; tanpa heading kirim awal+akhir; UI tampilkan bagian dibaca/dilewati | 24 + 20 + 6 test lolos; harness 15 skenario + 6 varian; `types:check` lolos                                                        | `config/extraction.php`, `PdfExtractionService.php`, kedua controller, `docs/qa/extraction-chunking-notes.md`                                      |
| **D** | `allow_scanned_upload=false` bawaan; consent khusus hanya bila saklar true; dua keadaan diuji                                                 | Lolos: saat mati pesan manual tanpa prompt; saat hidup consent khusus tetap wajib                                                  | `ExtractionReviewContractTest`, `docs/qa/extraction-chunking-notes.md`                                                                             |
| **E** | Sorot kutipan di dokumen **tidak dikerjakan**                                                                                                 | Tidak ada perubahan; dicatat sebagai keputusan pemilik                                                                             | Bagian 9 dan QA-09                                                                                                                                 |
| **F** | State panel: loading "puluhan detik", empty dengan alasan, error per kode, isian manual selalu tersedia                                       | Kontrak JSON dan panel Vue diperbarui; 6 test kontrak lolos                                                                        | `ExtractionReviewPanel.vue`, `types/extraction.ts`, `ExtractionReviewContractTest.php`                                                             |
| **G** | Laporan wajib memuat QA-05 final dan hasil A–F                                                                                                | Bagian 8 dan 11 ini memenuhinya                                                                                                    | `docs/qa/qa-report.md`                                                                                                                             |

## 12. Tahap 3 — hasil per area

| Area                                                                                                                                                                | Test                                                                                         | Hasil                                               | Bukti                                    |
| ------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------- | --------------------------------------------------- | ---------------------------------------- |
| 8 route literal yang sebelumnya kosong                                                                                                                              | `Stage3RouteCoverageTest.php`                                                                | 19 test lolos (normal + edge + wrong-owner minimal) | `docs/qa/feature-area-coverage.md`       |
| Bagian 5.2 (registrasi, verifikasi, admin, status, profil, review, proposal, campaign, offer, kolaborasi, billing, notifikasi, laporan, pengaturan, bantuan, error) | `Stage3FeatureAreasTest.php`                                                                 | 7 test lolos                                        | `docs/qa/feature-area-coverage.md`       |
| Rekomendasi dua arah, refresh, fallback, empty, taksonomi, wilayah, skor manual, cold-start, evaluator                                                              | `RecommendationMatchingTest.php`, `RecommendationStage4Test.php`, `Stage4bHardeningTest.php` | 22 + 15 + 7 test lolos                              | `docs/qa/recommendation-verification.md` |
| Akurasi teks UI/config                                                                                                                                              | `UiTextAccuracyTest.php`                                                                     | 8 test lolos                                        | `docs/qa/recommendation-verification.md` |

Empat perhitungan skor manual terverifikasi: **100, 95, 68, 88**. Setelah penutup 2, keempatnya dihitung oleh `handScore()` yang hanya memakai konstanta lokal di dalam test (`EXPECTED_WEIGHTS`, `EXPECTED_LEVELS`), bukan `config/recommendation.php`; guard `assertConfigContract()` menggagalkan test dan menampilkan selisih bila bobot/ambang config berubah. Taksonomi yang belum dipetakan (`tekhnologi`, `teknolgi`, `musiik`, `olympiade`, `lomba`, `ngopi`, `Politik`) dilaporkan sebagai **data kurang**, bukan skor nol.

Precision@3/@5 terhadap data asli **tidak terukur** karena label relevansi pemilik belum tersedia.

## 13. Gate akhir — angka sebelum/sesudah

| Gate                                        | Sebelum (baseline Tahap 1/1b/2) |                       Sesudah | Catatan                                                                                                      |
| ------------------------------------------- | ------------------------------: | ----------------------------: | ------------------------------------------------------------------------------------------------------------ |
| `php artisan test`                          |       412 test / 2665 assertion | **525 test / 3452 assertion** | +113 test, +787 assertion dari baseline; +21/+111 dari sebelum tiga penutup kecil; semua lolos               |
| `tests/Qa/QaAccessMatrixTest.php`           |            1 test / 1 assertion |                         1 / 1 | lolos                                                                                                        |
| `tests/Qa/QaQueryCountTest.php`             |            1 test / 1 assertion |                         1 / 1 | lolos                                                                                                        |
| `tests/Qa/ExtractionScenarioMatrixTest.php` |            2 test / 2 assertion |                         2 / 2 | 15 skenario + 6 varian Gemini                                                                                |
| `tests/Qa/RecommendationGetWriteTest.php`   |                        — (baru) |         3 test / 32 assertion | lolos                                                                                                        |
| PHPStan                                     |                       445 error |                 **445 error** | Sempat 451 saat detektor bagian dan 446 saat guard seeder ditambahkan; keduanya diperbaiki jadi 0 error baru |
| `vendor/bin/pint --test`                    |                           lolos |                         lolos | 4 berkas diformat ulang                                                                                      |
| `npm run types:check`                       |                           lolos |                         lolos | —                                                                                                            |
| `npm run check`                             |   lolos (dengan `NODE_OPTIONS`) |                         lolos | 142 berkas terformat, 121 lint-clean; `check:fix` dipakai untuk format ulang                                 |
| `npm run build`                             |                           lolos |                         lolos | —                                                                                                            |

Perintah gate:

```bash
php artisan test
php -d memory_limit=2G vendor/bin/phpstan analyse --no-progress
vendor/bin/pint --test
npm run types:check
npm run check
npm run build

# Harness QA (di luar suite default)
php artisan test tests/Qa/QaAccessMatrixTest.php
php artisan test tests/Qa/QaQueryCountTest.php
php artisan test tests/Qa/ExtractionScenarioMatrixTest.php
php artisan test tests/Qa/RecommendationGetWriteTest.php

# Diagnosis/evaluasi (tanpa jaringan)
php artisan extraction:diagnose
php artisan extraction:evaluate
# php artisan extraction:diagnose --live   # HANYA pemilik, setelah konfirmasi eksplisit
```

### File yang diubah pada Tahap 2b/3/final

**Dokumen QA (baru):** `docs/qa/access-expectations.md`, `access-gaps-2b.md`, `post-migration-audit.md`, `extraction-chunking-notes.md`, `recommendation-verification.md`, `feature-area-coverage.md`.
**Dokumen QA (diperbarui):** `qa-report.md`, `manual-test-checklist.md`, `extraction-scenario-matrix.md`, `route-test-gaps.md`.

**Test (baru):** `CrossOwnerAccessTest.php`, `RecommendationGetWriteTest.php`, `ExtractionReviewContractTest.php`, `Stage3RouteCoverageTest.php`, `Stage3FeatureAreasTest.php`, `UiTextAccuracyTest.php`.
**Test/support (dimodifikasi):** `PdfExtractionTest.php`, `ExtractionStage3Test.php`, `ExtractionScenarioMatrixTest.php`, `tests/Support/FakePdf.php`, `RecommendationMatchingTest.php`, `RecommendationStage4Test.php`, `Stage4bHardeningTest.php`.

**Produksi/config (dimodifikasi):** `config/extraction.php`, `config/services.php`, `app/Services/PdfExtractionService.php`, `app/Services/OtpService.php`, `app/Http/Controllers/ProposalController.php`, `CompanyCampaignController.php`, `BillingController.php`, `HelpController.php`.
**Frontend (baru/dimodifikasi):** `resources/js/types/extraction.ts`, `components/ExtractionReviewPanel.vue`, `components/layout/UpgradeBanner.vue`, `components/proposals/ProposalCreateDialog.vue`, `components/company/CampaignFormModal.vue`, `components/landing/Pricing.vue`, `Faq.vue`, `pages/auth/otp/Index.vue`, `pages/auth/register/Index.vue`.

Seluruh perubahan **uncommitted**; tidak ada commit/push. Working tree juga memuat perubahan dari Tahap 1/1b/2 yang memang belum di-commit.

## 13a. Lima penutup pasca-penerimaan Tahap 3

| Poin                      | Hasil                                                                                                                                                                                                                                                                                                                                                                                                | Bukti                                                                                                                                                                                     |
| ------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1. Matriks IDOR eksplisit | Tabel 13 sumber daya × 4 operasi (`baca`/`ubah`/`hapus`/`unduh`) di `docs/qa/access-gaps-2b.md`, setiap sel memuat status HTTP dan nama tes. 10 sel yang dulu kosong kini diuji; `CrossOwnerAccessTest` 17→**27 test**, 82→**180 assertion**. Sel tanpa route ditandai `N/A (tidak ada route)` beserta alasannya.                                                                                    | `docs/qa/access-gaps-2b.md` bagian 3a/3b; `tests/Feature/CrossOwnerAccessTest.php`                                                                                                        |
| 2. Skor independen        | Bobot (0.28/0.24/0.16/0.12/0.08/0.12) dan ambang (78/58) menjadi konstanta lokal di test. `handScore()` tidak membaca config; `assertConfigContract()` menunjukkan nilai config, kontrak, dan selisih bila diubah. Meta-test membuktikan guard mendeteksi perubahan `category` menjadi `0.99` (selisih `+0.7100`). `RecommendationStage4Test` 15→**16 test**, 118→**144 assertion**.                 | `tests/Feature/RecommendationStage4Test.php`; `docs/qa/recommendation-verification.md`                                                                                                    |
| 3. Detektor bagian        | Kata kunci judul pindah ke `config/extraction.php` `sections` (sinonim ID/EN). Fixture `Bab III Pelaksanaan Kegiatan`, `Susunan Panitia dan Kegiatan`, `Rincian Biaya` dikenali. Pada tahap ini `Kebutuhan Dana Operasional:` dan `Jalannya Acara:` juga dikenali; dokumen panjang dengan `rab`/`rundown` tidak terbaca memunculkan warning eksplisit di panel.                                      | `config/extraction.php`, `PdfExtractionService.php`, `ExtractionReviewPanel.vue`, `docs/qa/extraction-chunking-notes.md`, `PdfExtractionTest` 44/302, `ExtractionReviewContractTest` 8/82 |
| 4. Batasan redaksi        | README dan teks consent kedua form menyatakan redaksi hanya berbasis pola untuk email/telepon/NIK/NPWP; **nama kontak dan alamat tidak dihapus**, tidak ada jaminan setiap format terdeteksi. Tidak ada redaksi nama berbasis tebakan yang ditambahkan.                                                                                                                                              | `README.md` bagian "Ekstraksi dokumen"; `ProposalCreateDialog.vue`, `CampaignFormModal.vue`                                                                                               |
| 5. Kesiapan rilis         | README memuat `## Kesiapan rilis dan peluncuran`: `.env` wajib (`APP_ENV`, `APP_DEBUG=false`, `APP_KEY`, `APP_URL`, `DB_*`, `IDENTITY_HASH_KEY`, `ADMIN_*`, Midtrans sandbox), Gemini opsional, urutan backup→uji salinan→`migrate --force`→`db:seed --class=AdminSeeder`, larangan `db:seed` tanpa `--class` (27 tabel dikosongkan), peringatan `drop_post_table.php`, dan daftar yang belum diuji. | `README.md` bagian "Kesiapan rilis dan peluncuran"                                                                                                                                        |

Tidak ada fitur baru di luar kelima poin ini; tidak ada perubahan kode produksi untuk otorisasi (IDOR), dan tidak ada akses database asli, jaringan, commit, atau push.

## 13b. Tiga penutup kecil setelah penerimaan penutup

| Poin                         | Hasil                                                                                                                                                                                                                                                                                                                                                                                                                                                                    | Bukti                                                                                                                                                                                                                                  |
| ---------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1. Sinonim judul bagian      | 15 judul yang diminta kini punya fixture dan tes: `Jalannya Acara`, `Rancangan Acara`, `Susunan Kegiatan` → `rundown`; `Kebutuhan Dana`, `Kebutuhan Dana Operasional`, `Anggaran Dana`, `Rencana Anggaran`, `Estimasi Biaya`, `Rincian Dana`, `Budget`, `Proposed Budget` → `rab`; `Paket Kerjasama`, `Bentuk Kerjasama`, `Benefit Sponsor`, `Sponsorship Package` → `sponsorship_packages`. Kata kunci baru (ID/EN) ada di config; tidak ada keyword lama yang dihapus. | `config/extraction.php` `sections`; `tests/Feature/PdfExtractionTest.php` data-provider; `docs/qa/extraction-chunking-notes.md`                                                                                                        |
| 2. Cadangan berbasis isi     | Untuk dokumen panjang, `rab`/`rundown` yang tidak ditemukan lewat judul diambil dari halaman dengan kepadatan pola nominal (`Rp`, `juta`, `jt`, ribuan bertitik) atau jam (`08.00`, `08:00-10:00`, `WIB`). Potongan tetap melalui `joinSegments()` sehingga batas kirim tidak terlampaui. Peringatan tetap muncul bila judul **dan** cadangan isi gagal. Akurasi: **17/17 fixture sesuai expected** (15 judul + 1 fixture tanpa judul + 1 fixture negatif).              | `app/Services/PdfExtractionService.php` (`prepareForSending`, `contentFallbacks`, `densestPage`), `docs/qa/extraction-chunking-notes.md` bagian "Fixture akurasi ekstraksi"; `PdfExtractionTest` 28→**44 test**, 204→**302 assertion** |
| 3. Pengaman `DatabaseSeeder` | Bukti kondisi awal: `run()` langsung memanggil `clearDomainTables()` (baris 50–52 lama) tanpa guard. Kini `run()` menolak kecuali `APP_ENV=local/testing` **dan** `ALLOW_DEMO_SEED=true`, sebelum `Schema::disableForeignKeyConstraints()`/`truncate()`. Daftar tabel tidak diubah. `AdminSeeder` dan seeder `--class` lain tidak terpengaruh.                                                                                                                           | `database/seeders/DatabaseSeeder.php`; `tests/Feature/DatabaseSeederGuardTest.php` (**5 test / 13 assertion**); `tests/Feature/AdminSeederTest.php` tetap **2 test / 5 assertion**; `README.md`                                        |

Tidak ada fitur baru di luar ketiga poin ini; tidak ada database asli, jaringan di test, commit, atau push.

## 13c. Pekerjaan 1 — moderasi akun (Tahap A)

Audit awal menemukan: `AccountStatusService` sudah menjadi satu-satunya jalur status, tetapi belum ada tindak lanjut laporan admin, belum ada tabel `reports`/`report_histories` (hanya `account_reports` legacy), dan belum ada pembekuan penawaran/kolaborasi saat pihak lain disanksi. Tahap B (klarifikasi satu putaran) tidak dikerjakan.

| Poin | Hasil                                                                                                                                                                                                                                        | Bukti                                                                                                           |
| ---: | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------- |
|    1 | Tabel aditif `reports`, `report_histories`, `report_evidences`; bukti di disk privat dengan route ber-Policy, `no-store`, `nosniff`; baris `account_reports` lama disalin tanpa menghapus tabel/route lama                                   | `2026_12_05_000003_create_reports_tables.php`, `ReportEvidencePolicy`, `ModerationStageATest`                   |
|    2 | Form kategori tetap, kronologi 30–3000, maksimal 5 bukti 5 MB, konfirmasi, disclaimer; aturan verified/active, bukan diri sendiri/admin, satu laporan aktif, jeda 7 hari, batas 5/24 jam, cek duplikat dalam transaksi                       | `StoreReportRequest`, `ReportService`, `ReportForm.vue`                                                         |
|    3 | `/admin/reports` dengan filter status, cari nama/email, paginasi backend, urut terbaru; detail memuat pihak, kategori, kronologi, bukti, riwayat status, sanksi, statistik pelapor; tautan dashboard admin                                   | `Admin\ReportController`, `admin/reports/Index.vue`, `Show.vue`, `AdminLayout.vue`                              |
|    4 | Semua aksi admin lewat `AccountStatusService`; status dan catatan wajib sesuai spesifikasi; konfirmasi nama untuk blokir; admin/admin lain tidak dapat disanksi                                                                              | `Admin\ReportController`, `AccountStatusService::liftSanction`                                                  |
|    5 | Blokir menghapus sesi database dan `remember_token`; suspensi/blokir membekukan aksi penawaran/kolaborasi lewat `InteractionGuard`; halaman status menampilkan jenis, alasan publik, tanggal mulai/berakhir; pemulihan mengikuti aturan lama | `AccountStatusService`, `InteractionGuard`, `AccountStatusController`, `Status.vue`                             |
|    6 | Setiap aksi admin menulis `admin_activity_logs` dan `report_histories`; metadata tidak memuat isi dokumen/data pribadi                                                                                                                       | `AdminActivityLog`, `ModerationStageATest`                                                                      |
|    7 | Notifikasi pelapor netral saat diterima/ditutup; terlapor hanya menerima `reason_public`; identitas pelapor dan `internal_note` tidak muncul                                                                                                 | `ReportReceivedNotification`, `ReportClosedNotification`, `AccountSanctionNotification`, `ModerationStageATest` |
|    8 | 16 test moderasi / 116 assertion; skenario QA baru untuk akses admin, bukti lintas pemilik, dan sasaran admin; matriks akses diregenerasi                                                                                                    | `tests/Feature/ModerationStageATest.php`, `tests/Qa/QaModerationAccessTest.php`, `docs/qa/access-matrix.md`     |
|    9 | `qa-report.md`, `manual-test-checklist.md`, `access-expectations.md` diperbarui untuk moderasi                                                                                                                                               | dokumen ini dan `manual-test-checklist.md`                                                                      |

**Penyimpangan audit dan usulan minimal pembekuan.** Belum ada mekanisme pembekuan sebelum pekerjaan ini. Perubahan minimal yang dipakai: `InteractionGuard` menolak aksi yang mengubah keadaan (`offers.respond`, `proposals.respond`, `proposals.proof.store`, `company.recommendations.interest`, `collaborations.report/feedback/review`) bila pihak lawan `suspended`/`banned`; tidak ada skema baru, status tracking tidak diubah, dan riwayat tetap read-only. Begitu sanksi dicabut, aksi kembali tersedia. Ini usulan minimum untuk penawaran/kolaborasi, bukan pembekuan seluruh akun.

## 13d. Pekerjaan 2 — ganti Xendit ke Midtrans (sandbox)

Audit awal menemukan seluruh jejak Xendit: `config/subscription.php` bagian `xendit`, `XenditClient`, `XenditConfigurationException`, `XenditRequestException`, `WebhookController`, route `webhooks.xendit.invoice`, CSRF exemption, kolom `payments.xendit_invoice_id`/`invoice_url`, teks Billing/README/.env.example, `XenditPaymentTest`, serta dokumen QA. Semua diganti ke Midtrans tanpa menghapus kolom/tabel/migrasi lama.

| Poin | Hasil                                                                                                                                                                                                                                                                                                                                                                                              | Bukti                                                                                                       |
| ---: | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------- |
|    1 | Config `midtrans` (mode, server key, client key opsional, signature secret wajib, `verify_with_status_api`, `expiry_hours`); `.env.example` hanya placeholder kosong; penjaga menolak mode bukan sandbox atau server key tanpa awalan `SB-Mid-server-`; `payment_ready` juga mensyaratkan signature secret                                                                                         | `config/subscription.php`, `MidtransClient`, `.env.example`, `SubscriptionGateTest`                         |
|    2 | `MidtransClient` memakai Basic auth (server key + password kosong), SNAP `POST` sandbox, Status API `GET`, redirect_url tanpa snap.js, expiry 24 jam, `callbacks.finish`, payload minimal tanpa data pribadi, order_id `SM-{payment_id}-{acak}` ≤50 karakter                                                                                                                                       | `MidtransClient`, `PaymentService`, `MidtransPaymentTest`                                                   |
|    3 | Route `POST /webhooks/midtrans/notification` di luar auth/status akun dan satu-satunya pengecualian CSRF; signature SHA512 + `hash_equals`; secret kosong 500, signature salah/kosong 403; order tak dikenal 200; Status API opsional; validasi nominal/IDR; hanya settlement atau capture+accept yang aktif; status maju dan idempoten dengan `lockForUpdate` + unique `subscriptions.payment_id` | `MidtransWebhookController`, `PaymentService`, `bootstrap/app.php`, `routes/web.php`, `MidtransPaymentTest` |
|    4 | `billing.payments.check` memakai Status API dan jalur aktivasi yang sama; halaman finish tidak mengaktifkan Premium; baris Xendit lama ditolak 422 dengan pesan jelas                                                                                                                                                                                                                              | `BillingController`, `PaymentService`, `MidtransPaymentTest`                                                |
|    5 | Migrasi aditif `payments.provider` default `xendit`, `snap_token`, `midtrans_transaction_id`; kolom/tabel/migrasi Xendit lama tidak diubah                                                                                                                                                                                                                                                         | `2026_12_05_000004_add_midtrans_columns_to_payments.php`, `Payment`                                         |
|    6 | `XenditClient`, dua exception Xendit, `WebhookController`, route/section config/env Xendit dihapus; tidak ada rujukan menggantung; kolom dan baris lama tetap ada                                                                                                                                                                                                                                  | `MidtransPaymentTest` (skenario legacy), `rg Xendit` hanya menyisakan kolom legacy dan dokumen riwayat      |
|    7 | Teks Billing, README, `.env.example`, notifikasi, dan dokumen QA menyebut Midtrans sandbox; tidak ada janji di luar fitur; `UiTextAccuracyTest` diperbarui                                                                                                                                                                                                                                         | `billing/Index.vue`, `README.md`, `UiTextAccuracyTest`                                                      |
|    8 | 26 test / 218 assertion khusus Midtrans memakai `Http::fake`/`preventStrayRequests`, termasuk penjaga sandbox, signature benar/salah/kosong dengan SHA512, kasus Signature Secret Key sama dengan Server Key, penolakan signature Server Key saat secret berbeda, transisi status, idempotensi, nominal, Status API, perpanjangan, akun disanksi setelah bayar, IDOR, dan penolakan akun           | `tests/Feature/MidtransPaymentTest.php`                                                                     |
|    9 | `qa-report.md` dan `manual-test-checklist.md` diperbarui dengan alur uji Midtrans sandbox via tunnel; matriks akses diregenerasi                                                                                                                                                                                                                                                                   | dokumen ini dan `manual-test-checklist.md`                                                                  |

**Gate akhir setelah Pekerjaan 2:** `php artisan test` **565 test / 3900 assertion** (Pekerjaan 1: 552/3744; termasuk 5 test diagnosis signature dan 1 test guard `UserSeeder`), `tests/Qa` **10 test / 47 assertion**, PHPStan **389 error total** (tidak bertambah; **0 error pada berkas yang diubah**), serta `types:check`, `check`, `build`, dan Pint lolos.

**Penyimpangan audit.** Tidak ada. Kolom `payments.xendit_invoice_id` dan baris Xendit lama dipertahankan sesuai aturan; pengecekan status manual untuk baris lama sengaja dinonaktifkan (422) agar tidak memanggil klien yang sudah dihapus.

## 13e. Fase 2–3 — kesiapan staging Midtrans sandbox

Lingkup: database lokal target `SponsorMatch` (bukan produksi), Midtrans **sandbox**, tanpa jaringan nyata.

| Poin | Hasil                                                                                                                                                                                                                                                                                  | Bukti                                                                                                                 |
| ---: | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------- |
|    1 | Backup penuh dibuat sebelum perubahan: 50 tabel, dump berakhir `Dump completed`, ukuran 124.315 byte, SHA256 `bbc16cd434e8a4e981019d3907f6a6ca32deaddd30bc0185b11880fc9c26f4a4`                                                                                                        | `C:\Users\LOQ\AppData\Local\Temp\opencode\SponsorMatch_backup_20261206_112859.sql`                                    |
|    2 | Hitung read-only sebelum migrasi: `account_reports=0`, `reports` belum ada, `payments=0`, payment Xendit pending `=0`, payment provider NULL `=0`, orphan user `=0`; tidak ada kondisi berhenti                                                                                        | skrip hitung read-only pada DB target                                                                                 |
|    3 | Migrasi `000003` dan `000004` diuji pada salinan database, termasuk 3 baris legacy sintetis (1 orphan): `reports=2`, orphan dilewati dan dicatat di log; rollback menghapus tabel/kolom baru tetapi `account_reports` tetap 3 baris; migrasi ulang menghasilkan angka yang sama        | salinan `SponsorMatch_phase2_copy_20261206_113458`; log `migrated=2, skipped_orphan_users=1`                          |
|    4 | Setelah salinan lolos, migrasi diterapkan ke DB lokal target pada batch 24; `account_reports=0` tetap dipertahankan, `reports=0`, `report_evidences=0`, `payments=0`, kolom `provider`/`snap_token`/`midtrans_transaction_id` tersedia                                                 | `php artisan migrate --force`, `php artisan migrate:status`                                                           |
|    5 | Aturan “signature secret wajib berbeda dari Server Key” dihapus dari dokumentasi; nilai sama adalah sah untuk akun lama. Signature tetap `SHA512(order_id+status_code+gross_amount+secret)` dengan `hash_equals`; secret kosong tetap 500, signature salah/kosong tetap 403            | `config/subscription.php`, `README.md`, `.env.example`, `docs/qa/manual-test-checklist.md`, `MidtransPaymentTest`     |
|    6 | Perintah diagnosis read-only menerima payload JSON sandbox dan hanya melaporkan cocok/tidak dengan Signature Secret Key dan Server Key; tidak mencetak kunci. 5 test / 30 assertion                                                                                                    | `app/Console/Commands/MidtransSignatureDiagnoseCommand.php`, `tests/Feature/MidtransSignatureDiagnoseCommandTest.php` |
|    7 | `UserSeeder` menolak `APP_ENV=production` sebelum menulis apa pun dan mengisi `provider='xendit'` eksplisit; SSR dimatikan di test lewat `INERTIA_SSR_ENABLED=false`; `.env.example` memuat `ADMIN_*` dan disk privat                                                                  | `UserSeeder`, `DatabaseSeederGuardTest`, `config/inertia.php`, `phpunit.xml`, `.env.example`                          |
|    8 | Gate: `php artisan test` **565/565, 3900 assertion**; test signature **5/5, 39 assertion**; PHPStan total **389** (sama, **0** pada berkas yang diubah); Pint, `npm run check`, `npm run types:check`, `npm run build` lolos; `config:cache` + `route:cache` berhasil lalu dibersihkan | keluaran perintah pada sesi ini                                                                                       |

**Catatan operasional.** Salinan database uji `SponsorMatch_phase2_copy_20261206_113458` sengaja belum dihapus karena aturan melarang `DROP`. Salinan berisi data sintetis tanpa data pengguna nyata dan dapat dihapus manual setelah pemilik mengizinkan. Tidak ada `migrate:fresh`, `migrate:reset`, `db:wipe`, `TRUNCATE`, atau `DELETE` tanpa `WHERE` yang dijalankan.

## 14. Ringkasan untuk pemilik

1. Ekstraksi yang dulu "rancu" kini dipisahkan penanganannya: pemotongan (QA-04), kebocoran PII (QA-05), error Gemini (QA-06), PDF pindai (QA-07), batas ukuran (QA-08), sumber hasil (QA-09), dan state panel (QA-09/F).
2. Hasil selalu menyatakan sumber, status tiap field, kode error yang bisa ditindaklanjuti, peringatan awam, versi prompt, serta bagian dokumen yang dibaca/dilewati. Pengguna tetap bisa mengisi manual.
3. PDF pindai **tidak dikirim ke Gemini secara bawaan**; consent khusus hanya ada bila pemilik mengaktifkan saklar. Jika diaktifkan, redaksi byte sebelum pengiriman masih perlu keputusan keamanan.
4. Akses lintas pemilik tidak menemukan bug Critical/High; GET rekomendasi pertama menulis oleh desain dan setelah itu idempoten.
5. Rekomendasi terverifikasi secara deterministik pada 4 kasus skor manual; akurasi terhadap data asli masih menunggu label relevansi pemilik.
6. Gate akhir setelah tiga penutup kecil lolos semua: **525/525 test, 3452 assertion** (sebelum penutup 504/504, 3341 assertion), harness `tests/Qa` **7 test / 36 assertion**, PHPStan **445 error tanpa penambahan**, Pint, `types:check`, `check`, dan `build`. Checklist untuk hal yang perlu pemeriksaan manusia ada di `docs/qa/manual-test-checklist.md`.
