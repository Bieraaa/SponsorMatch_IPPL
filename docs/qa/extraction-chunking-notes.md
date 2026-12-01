# Catatan QA — Pembagian Dokumen Ekstraksi (Tahap 2b C/D/F)

Dokumen ini merangkum perilaku baru yang diuji oleh
`tests/Feature/PdfExtractionTest.php`, `tests/Feature/ExtractionStage3Test.php`,
`tests/Feature/ExtractionReviewContractTest.php`, dan
`tests/Qa/ExtractionScenarioMatrixTest.php`.

## Batas lokal dan batas kirim

- `extraction.limits.max_pages` default **60**. Seluruh halaman dibaca oleh
  parser lokal sampai batas ini. Dokumen di atas batas ditolak lebih awal dengan
  kode `TOO_MANY_PAGES` dan pesan pengisian manual; Gemini tidak dipanggil.
- `extraction.limits.send_char_limit` default **0**. Batas kirim efektif
  mengikuti `max_text_chars` (default **30000**). Nilai `send_char_limit > 0`
  dapat dipakai untuk menguji/menyesuaikan batas pengiriman tanpa mengubah
  batas lama.
- Kunci lama `truncated`, `text_limit`, `textLength`, `send_text_length`, dan
  `send_text_limit` tetap dikirim. `textLength` dan `send_text_length`
  sekarang menyatakan panjang teks yang benar-benar dikirim.

## Pemilihan bagian

1. Teks pendek (≤ batas kirim) dikirim utuh. Semua bagian ditandai dibaca.
2. Teks panjang tanpa heading yang dikenali mengirim **awalan + akhiran**.
   Alokasi dihitung dari belakang sehingga total tidak pernah melebihi batas
   kirim. RAB/rundown di halaman terakhir tidak lagi hilang.
3. Teks panjang dengan heading yang dikenali
   (`opening`, `rundown`, `rab`, `sponsorship_packages`, `participant_target`)
   dikirim sebagai potongan sesuai urutan dokumen, lalu digabung dan dipangkas
   sampai batas kirim.
4. Untuk dokumen panjang, `rab` dan/atau `rundown` yang **tidak** ditemukan dari
   heading dapat ditambahkan dari halaman dengan kepadatan pola isi tertinggi
   (lihat "Fallback kepadatan isi" di bawah). Potongan ini tetap digabung/
   dipangkas oleh `joinSegments` sehingga `send_text_length ≤ batas kirim`.
5. Respons menyertakan `read_sections` dan `skipped_sections` supaya UI dapat
   menjelaskan mengapa suatu field kosong; `skipped_sections` dihitung ulang
   setelah potongan fallback ditambahkan.

`document_end` dipakai saat akhir dokumen turut dikirim. `scanned_pdf` dipakai
saat berkas pindai dikirim (hanya bila fitur diizinkan).

## Heading bagian yang dikenali

Daftar kata kunci heading sekarang dibaca dari `config/extraction.php` key
`sections`, dengan fallback ke bawaan lama di `PdfExtractionService` bila config
tidak ada/kosong. Pencocokan dilakukan pada baris heading yang dinormalisasi
(lowercase + ascii), dengan guard lama: baris kosong/>80 char ditolak; tanpa
titik dua hanya baris pendek tanpa angka yang diterima.

Heading yang **sekarang dikenali** (deterministik, diuji):

- `Bab III Pelaksanaan Kegiatan:` → `rundown` (termasuk isi rundown di prompt saat dokumen panjang butuh seleksi bagian).
- `Susunan Panitia dan Kegiatan:` → `rundown`.
- `Rincian Biaya:` → `rab`.
- `Jalannya Acara:`, `Rancangan Acara:`, `Susunan Kegiatan:` → `rundown`.
- `Kebutuhan Dana:`, `Kebutuhan Dana Operasional:`, `Anggaran Dana:`,
  `Rencana Anggaran:`, `Estimasi Biaya:`, `Rincian Dana:`, `Budget:`,
  `Proposed Budget:` → `rab`.
- `Paket Kerjasama:`, `Bentuk Kerjasama:`, `Benefit Sponsor:`,
  `Sponsorship Package:` → `sponsorship_packages`.

Catatan koreksi: `Kebutuhan Dana Operasional` **sekarang dikenali** sebagai
`rab` dan `Jalannya Acara` **sekarang dikenali** sebagai `rundown` — keduanya
bukan lagi contoh heading yang tidak dikenali. Kata kunci baru juga
ditambahkan: `jalannya acara`, `rancangan acara`, `kebutuhan dana`,
`kebutuhan dana operasional`, `anggaran dana`, `rincian dana`,
`proposed budget`, `bentuk kerjasama`, dan `bentuk kerja sama`. Kata kunci lama
tidak dihapus dan fallback config-driven di service tetap dipertahankan.

## Fallback kepadatan isi

Berlaku hanya untuk dokumen panjang (> batas kirim) dan hanya untuk kategori
`rab`/`rundown` yang **tidak** ditemukan dari heading:

- Halaman dibaca dari array asli `PdfProposalExtractor::pages()` (1-indexed);
  posisi tiap halaman dihitung ulang agar potongan bisa digabung di urutan
  dokumen yang benar.
- Pola RAB: `Rp` + jumlah, `juta`/`jt`, dan angka ribuan bertitik
  (mis. `1.500.000`, `Rp50.000.000`). Ambang minimum 3 kecocokan/halaman.
- Pola rundown: jam seperti `08.00` / `08:00`, rentang `08:00-10:00`, dan
  `WIB`. Ambang minimum 2 kecocokan/halaman.
- Halaman terbaik dipilih dari kepadatan tertinggi (jumlah pola per 500
  karakter); potongan diambil dari awal halaman itu, dibatasi ±25% batas kirim,
  lalu ikut `joinSegments` yang memaksa total tetap ≤ batas kirim.
- Dokumen pendek yang dikirim utuh dan PDF pindai **tidak berubah**.

Konsekuensi umum saat heading tidak dikenali pada dokumen panjang:

- Jika tidak ada heading yang dikenali sama sekali, service tetap memakai
  fallback `opening + document_end` (awal dan akhir dokumen dikirim), lalu
  menambahkan potongan RAB/rundown bila ada halaman yang cukup padat.
- Warning `"tidak terdeteksi atau tidak ikut terbaca"` **hanya** muncul bila
  kedua heuristic gagal untuk kategori itu: tidak ada heading yang dikenali
  DAN tidak ada halaman dengan kepadatan isi yang memadai. Teks warning tidak
  diubah dan tetap memuat `RAB/anggaran`, `rundown/rangkaian acara`, dan
  `periksa manual`.
- Warning ini **tidak** muncul untuk dokumen pendek yang dikirim utuh.

## Fixture akurasi ekstraksi

Semua fixture di bawah memakai `StubGeminiClient`, `Http::preventStrayRequests()`,
dan dijalankan oleh `tests/Feature/PdfExtractionTest.php`. Hasil: **17/17 fixture
sesuai expected (PASS)**.

| #   | Fixture (judul/kondisi)                                                                    | Expected                                                                                                               | Hasil |
| --- | ------------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------- | ----- |
| 1   | `Jalannya Acara:` di akhir dokumen panjang                                                 | `rundown` di `read_sections`, judul di prompt, tanpa warning `rundown/rangkaian acara`                                 | PASS  |
| 2   | `Rancangan Acara:` di akhir dokumen panjang                                                | `rundown` di `read_sections`, judul di prompt, tanpa warning `rundown/rangkaian acara`                                 | PASS  |
| 3   | `Susunan Kegiatan:` di akhir dokumen panjang                                               | `rundown` di `read_sections`, judul di prompt, tanpa warning `rundown/rangkaian acara`                                 | PASS  |
| 4   | `Kebutuhan Dana:` di akhir dokumen panjang                                                 | `rab` di `read_sections`, judul di prompt, tanpa warning `RAB/anggaran`                                                | PASS  |
| 5   | `Kebutuhan Dana Operasional:` di akhir dokumen panjang                                     | `rab` di `read_sections`, judul di prompt, tanpa warning `RAB/anggaran`                                                | PASS  |
| 6   | `Anggaran Dana:` di akhir dokumen panjang                                                  | `rab` di `read_sections`, judul di prompt, tanpa warning `RAB/anggaran`                                                | PASS  |
| 7   | `Rencana Anggaran:` di akhir dokumen panjang                                               | `rab` di `read_sections`, judul di prompt, tanpa warning `RAB/anggaran`                                                | PASS  |
| 8   | `Estimasi Biaya:` di akhir dokumen panjang                                                 | `rab` di `read_sections`, judul di prompt, tanpa warning `RAB/anggaran`                                                | PASS  |
| 9   | `Rincian Dana:` di akhir dokumen panjang                                                   | `rab` di `read_sections`, judul di prompt, tanpa warning `RAB/anggaran`                                                | PASS  |
| 10  | `Budget:` di akhir dokumen panjang                                                         | `rab` di `read_sections`, judul di prompt, tanpa warning `RAB/anggaran`                                                | PASS  |
| 11  | `Proposed Budget:` di akhir dokumen panjang                                                | `rab` di `read_sections`, judul di prompt, tanpa warning `RAB/anggaran`                                                | PASS  |
| 12  | `Paket Kerjasama:` di akhir dokumen panjang                                                | `sponsorship_packages` di `read_sections`, judul di prompt                                                             | PASS  |
| 13  | `Bentuk Kerjasama:` di akhir dokumen panjang                                               | `sponsorship_packages` di `read_sections`, judul di prompt                                                             | PASS  |
| 14  | `Benefit Sponsor:` di akhir dokumen panjang                                                | `sponsorship_packages` di `read_sections`, judul di prompt                                                             | PASS  |
| 15  | `Sponsorship Package:` di akhir dokumen panjang                                            | `sponsorship_packages` di `read_sections`, judul di prompt                                                             | PASS  |
| 16  | Multi-halaman `withPages` tanpa heading: halaman nominal + halaman jam/WIB + pengisi       | `rab` dan `rundown` di `read_sections`, baris khas di prompt, `send_text_length ≤ 1500`, tanpa warning missing-section | PASS  |
| 17  | Heading tak dikenali (`Catatan Penutup`, `Ucapan Terima Kasih`) tanpa densitas nominal/jam | `rab` dan `rundown` **tidak** di `read_sections`; warning `RAB/anggaran`, `rundown/rangkaian acara`, `periksa manual`  | PASS  |

## PDF hasil pindai

- `extraction.allow_scanned_upload` default **false**.
- Saat false, PDF tanpa lapisan teks ditolak dengan `SCANNED_CONSENT_REQUIRED`,
  pesan "isi form secara manual", dan `allow_scanned_upload: false`. Tidak ada
  prompt persetujuan khusus yang ditampilkan.
- Saat true, persetujuan khusus **per aksi** (`scanned_pdf_consent`) tetap
  wajib. Pesan error menyebut persetujuan khusus dan
  `allow_scanned_upload: true`; UI baru menampilkan checkbox consent setelah
  mengetahui konfigurasi dari respons server.
- Kedua endpoint (proposal dan campaign) memakai kontrak yang sama.

## Kontrak error UI

Semua kegagalan ekstraksi mengembalikan `code` dan `message`. Kode yang dipakai:
`AI_UNAVAILABLE`, `EMPTY_TEXT`, `SCANNED_CONSENT_REQUIRED`, `RATE_LIMIT_USER`,
`RATE_LIMIT_GLOBAL`, `FILE_TOO_LARGE`, `TOO_MANY_PAGES`, `EXTRACTION_FAILED`,
`SESSION_EXPIRED`, dan `NETWORK_ERROR` (dua terakhir dibuat di sisi klien).
`NO_FIELDS_FOUND` juga menyertakan `read_sections` dan `skipped_sections`.

Panel peninjauan menampilkan:

- status loading dengan teks bahwa pembacaan dapat memakan puluhan detik;
- alasan hasil kosong berdasarkan bagian yang dibaca/dilewati;
- pesan error dari server plus panduan ringkas sesuai `code`;
- status `read_sections` / `skipped_sections`;
- catatan bahwa isian manual tetap tersedia pada semua kondisi.

## Cara menjalankan

```bash
php artisan test --filter=PdfExtractionTest
php artisan test --filter=ExtractionStage3Test
php artisan test --filter=ExtractionReviewContractTest
php artisan test tests/Qa/ExtractionScenarioMatrixTest.php
npm run types:check
```

Harness QA hanya menulis `docs/qa/extraction-scenario-matrix.md`. Berkas JSON
dan varian Gemini sengaja tidak ditulis agar tidak mengubah berkas di luar
ruang lingkup perubahan. Semua pengujian memakai stub dan `Http::preventStrayRequests()`.

## Catatan

- `tests/Fixtures/baseline/extraction.json` tidak diubah dan tetap LF.
- `docs/qa/qa-report.md` tidak disentuh.
- Perilaku "awal + akhir" menggantikan pemotongan awal saja pada dokumen tanpa
  heading; test lama yang mengharapkan akhiran hilang telah diperbarui.
