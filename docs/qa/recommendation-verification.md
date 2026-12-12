# Verifikasi Rekomendasi Tahap 3/4 dan Akurasi Teks UI

Tanggal: 2026-11-30

## Ringkasan

Verifikasi ini memakai pengujian otomatis deterministik tanpa basis data nyata,
jaringan, atau layanan eksternal. Seluruh pengujian menjalankan
`Http::fake()` dan `Http::preventStrayRequests()` pada kelas yang relevan.
Permintaan ke Gemini/Midtrans tidak pernah dikirim.

Perintah reproduksi:

```bash
php artisan test \
  tests/Feature/RecommendationMatchingTest.php \
  tests/Feature/RecommendationStage4Test.php \
  tests/Feature/Stage4bHardeningTest.php \
  tests/Feature/UiTextAccuracyTest.php \
  --stop-on-failure
```

Hasil gabungan: **51 tests, 419 assertions, semuanya lulus**. Angka gabungan ini
memakai hasil Tahap 4 terbaru di bawah dan hasil tiga berkas lain dari eksekusi
sebelumnya (sekitar 7,8 detik); jalankan ulang perintah di atas bila berkas lain
berubah.

| Berkas test                                    | Tests | Assertions | Fokus                                                                                   |
| ---------------------------------------------- | ----: | ---------: | --------------------------------------------------------------------------------------- |
| `tests/Feature/RecommendationMatchingTest.php` |    22 |        171 | Refresh EO/perusahaan, idempotensi, otorisasi, fallback sumber, empty state, penjelasan |
| `tests/Feature/RecommendationStage4Test.php`   |    16 |        144 | Taksonomi, wilayah, skor manual independen, pengawas config, cold-start label           |
| `tests/Feature/Stage4bHardeningTest.php`       |     7 |         51 | Baris lama, recompute, evaluator synthetic rollback, precision berlabel                 |
| `tests/Feature/UiTextAccuracyTest.php`         |     6 |         53 | Klaim Premium, harga, OTP, pembayaran, teks ekstraksi                                   |

## Perilaku yang diverifikasi

- Rute refresh EO (`recommendations.refresh`) dan perusahaan
  (`company.recommendations.refresh`) menghitung ulang hanya baris milik
  pengguna yang berhak, mempertahankan hash yang sama untuk input identik,
  serta menampilkan toast sukses.
- Pengguna lain, role salah, dan admin ditolak tanpa mengubah baris.
- Kedua arah (`eo_to_company` dan `company_to_eo`) menghasilkan skor, alasan,
  faktor, `event_scores`, `partial_sponsorship`, dan sumber yang sama untuk
  pasangan proposal/perusahaan yang identik.
- Tanpa campaign aktif, label menjadi `Berdasarkan profil (lebih kasar)`;
  campaign aktif untuk kategori lain tidak memakai label fallback tersebut.
- Empty state melaporkan input yang kurang, bukan rekomendasi palsu.
- Penjelasan UI hanya memakai faktor yang dihitung scorer; penanda
  `Data kurang:` dipisahkan dari faktor positif/negatif.
- Baris lama (`recomputed_at = null`) menyembunyikan alasan lama di kedua
  halaman; recompute hanya menulis tabel `matches`.
- Mode evaluator `synthetic` menggulung seluruh data uji; mode `database`
  bersifat read-only; precision@3/@5 dihitung dari label CSV eksplisit dan
  dicetak memakai judul proposal serta nama akun.
- Slot cold-start mengikuti aturan kelayakan mutlak dan muncul sebagai
  `slot_label` di props Inertia kedua arah rekomendasi.

## Perhitungan skor manual

Verifikasi ini sekarang **independen dari konfigurasi**. Bobot kategori `0.28`,
anggaran `0.24`, audiens `0.16`, jadwal `0.12`, wilayah `0.08`, benefit `0.12`,
serta ambang level `78`/`58` ditulis sebagai konstanta lokal PHP di dalam
`RecommendationStage4Test` (`EXPECTED_WEIGHTS`, `EXPECTED_LEVELS`). Konstanta
tersebut tidak dibaca dari `config('recommendation.*')` untuk sisi ekspektasi.

Helper `handScore()` hanya memakai `EXPECTED_WEIGHTS` dan
`HAND_COMPONENT_FITS`: komponen bernilai `null` dibuang, bobot komponen yang
tersedia dinormalisasi ulang, hasilnya dibulatkan dengan `round()` ke bilangan
bulat. Empat skor lokal (100/95/68/88) lalu dibandingkan dengan skor layanan
memakai `assertSame`; input keempat skenario identik dengan input yang dikirim
ke `RecommendationScoringService`.

| Kasus                                     | Komponen tersedia                                                         | Perhitungan                                       |    Skor |
| ----------------------------------------- | ------------------------------------------------------------------------- | ------------------------------------------------- | ------: |
| Semua cocok                               | kategori, anggaran, audiens, jadwal, wilayah, benefit = `1`               | `(0.28+0.24+0.16+0.12+0.08+0.12) / 1.00 = 1.0000` | **100** |
| Jadwal sebagian + benefit kosong          | kategori/anggaran/audiens/wilayah = `1`, jadwal = `0.6`, benefit = `null` | `(0.28+0.24+0.16+0.12×0.6+0.08) / 0.88 = 0.9455`  |  **95** |
| Anggaran tidak overlap + audiens setengah | kategori/jadwal/wilayah/benefit = `1`, anggaran = `0`, audiens = `0.5`    | `0.28+0+0.16×0.5+0.12+0.08+0.12 = 0.6800`         |  **68** |
| Data jarang                               | kategori = `1`, anggaran = `0.75`, empat komponen lain `null`             | `(0.28×1+0.24×0.75) / 0.52 = 0.8846`              |  **88** |

Anggaran `0.75` diperoleh dari proposal `100–200 juta` versus sponsor
`225–325 juta`: jarak `25 juta` lebar rentang `100 juta`, sehingga
`1 − 0.25 = 0.75`. Audiens `0.5` diperoleh dari satu token yang sama dari dua
token unik pada tiap sisi.

### Pengawas kontrak konfigurasi

`assertConfigContract()` membandingkan keenam bobot dan kedua ambang level
tersebut dengan konfigurasi yang sedang aktif memakai `assertSame`. Pesan
kegagalannya memuat **nilai config, nilai kontrak, dan selisih** yang ditandatangani,
misalnya `bobot config berubah: category config=0.99, kontrak=0.28, selisih=+0.7100`;
untuk ambang dipakai awalan `ambang level config berubah: ...`. Nilai yang hilang
ditandai `selisih=n/a`. Pemeriksaan ini dijalankan lebih awal di
`test_manual_component_scores_match_configured_weights`, sehingga perubahan
`config/recommendation.php` langsung gagal dengan delta dan tidak pernah
menggeser baseline secara diam-diam.

Pembuktian tanpa menyisakan test yang gagal: `test_config_guard_detects_a_changed_weight`
adalah meta-test yang sengaja mengubah bobot `category` menjadi `0.99`,
menangkap `ExpectationFailedException` yang diharapkan, memastikan pesannya
memuat `0.99`, `0.28`, dan `+0.7100`, lalu mengembalikan config di blok `finally`
dan memverifikasi ulang kontrak. Meta-test ini sendiri lulus; file konfigurasi
produksi tidak diubah.

Eksekusi terarah (task ini):

```bash
php artisan test tests/Feature/RecommendationStage4Test.php
```

- Baseline sebelum perubahan: **15 tests, 118 assertions**.
- Sesudah perubahan: **16 tests, 144 assertions, semuanya lulus** (~1,2 detik).
- `test_manual_component_scores_match_configured_weights`: 1 test, 20 assertions.
- `test_config_guard_detects_a_changed_weight`: 1 test, 14 assertions
  (termasuk satu assertion yang gagal di dalam kontrak dan ditangkap meta-test).

## Taksonomi yang belum dipetakan

`normalizeCategory()` memakai pencocokan substring persis terhadap daftar
sinonim di `config/recommendation.php` (kasus diabaikan, aksara diubah ke
ASCII). Tidak ada fuzzy matching; oleh karena itu teks berikut masih
dilaporkan sebagai **data kurang**, bukan skor nol:

| Teks         | Status                               | Catatan                                             |
| ------------ | ------------------------------------ | --------------------------------------------------- |
| `tekhnologi` | belum dipetakan                      | salah eja dari `teknologi`                          |
| `teknolgi`   | belum dipetakan                      | salah eja dari `teknologi`                          |
| `musiik`     | belum dipetakan                      | salah eja dari `musik`                              |
| `olympiade`  | belum dipetakan                      | daftar memuat `olimpiade sains`                     |
| `lomba`      | belum dipetakan                      | tidak ada sinonim umum `lomba`                      |
| `ngopi`      | belum dipetakan                      | tidak ada sinonim `ngopi`                           |
| `Politik`    | `null` kecuali `allowSensitive=true` | kategori sensitif tidak disimpulkan dari teks bebas |

Sinonim yang sudah diverifikasi mencakup `konser`/`live music` → `musik`,
`tech`/`AI`/`IT` → `teknologi`, `marathon`/`football` → `olahraga`,
`kampus` → `pendidikan`, `sustainability` → `lingkungan`, dan
`fashion show` → `fashion`.

Hierarki wilayah juga diuji: kota → provinsi → pulau → nasional. `Bandung`
cocok dengan `Jabar`, `Jawa Barat`, maupun `Jawa`; `Samarinda` cocok dengan
`Nasional` tetapi tidak dengan `Jawa`. Lokasi kosong atau campaign tanpa
preferensi wilayah menghasilkan `data kurang`, bukan penalti nol.

## Perbaikan teks UI/config

- `BillingController.php`: kuota Gratis sekarang dibaca dari konfigurasi
  `subscription.free_limits`. Klaim Premium `prioritas rekomendasi` dan
  `laporan lengkap` dihapus.
- `Pricing.vue`, `Faq.vue`, `UpgradeBanner.vue`: harga dan durasi tidak
  di-hardcode lagi; keduanya diarahkan ke halaman Langganan. Klaim Premium
  yang belum diimplementasikan dihapus.
- `config/subscription.php`: default harga EO **Rp 99.000 / 30 hari** dan
  Sponsor **Rp 99.000 / 30 hari**; nilai tetap dapat ditimpa lewat env.
  Pengujian memverifikasi default dan memastikan props Billing mengikuti
  config.
- `OtpService.php` dan `otp/Index.vue`: masa berlaku konsisten **300 detik**
  atau **05:00**; cooldown kirim ulang tetap **60 detik** dan tidak diubah.
- `HelpController.php`: FAQ pembayaran kini menyebut gateway yang
  dikonfigurasi aplikasi dan konfirmasi gateway, bukan klaim gateway
  terputus.
- `register/Index.vue`: kartu EO sekarang bertuliskan unggah proposal PDF
  dengan ekstraksi opsional.
- `config/services.php`: komentar Gemini menegaskan ekstraksi opsional dan
  tidak dipakai untuk skor rekomendasi.

## Pemeriksaan frontend

- `npm run types:check` → **lulus** (`vue-tsc --noEmit`).
- `npm run check` → **gagal karena keterbatasan lingkungan**, bukan temuan
  kode: worker `vp check` kehabisan memori/paging file
  (`OS can't spawn worker thread ... os error 1455`) saat memeriksa seluruh
  repo.
- pemeriksaan ulang hanya pada 5 berkas Vue yang diubah → **lulus** (format
  dan lint bersih):

```bash
npx vp check \
  resources/js/components/landing/Pricing.vue \
  resources/js/components/landing/Faq.vue \
  resources/js/components/layout/UpgradeBanner.vue \
  resources/js/pages/auth/otp/Index.vue \
  resources/js/pages/auth/register/Index.vue
```

## Batasan

- Tidak ada basis data produksi, request jaringan, Gemini, Midtrans, atau
  pengiriman email sungguhan yang dijalankan.
- Label evaluator bersifat sintetis/fixture; precision bukan penilaian
  relevansi dari pemilik akun sungguhan.
- Salah eja taksonomi tidak dikoreksi otomatis; tindak lanjut produk
  diperlukan bila ingin fuzzy matching atau sinonim tambahan.
- Komentar OTP lama masih ada di
  `app/Listeners/SendOtpOnRegistration.php`, `app/Enums/OtpVerifyStatus.php`,
  dan `app/Http/Controllers/OtpController.php`. Berkas tersebut di luar daftar
  yang diizinkan untuk tugas ini, sehingga tidak diubah.
- `docs/qa/qa-report.md` tidak disentuh. Tidak ada commit atau push.
