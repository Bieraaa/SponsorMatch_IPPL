# Ekspektasi Akses Tahap 2b A

Dokumen ini menjadi kontrak ekspektasi untuk regression test akses Tahap 2b A.
Sumbernya adalah `docs/qa/access-matrix.md` (113 route teruji, 13 kondisi, 0
mismatch middleware), `docs/qa/route-test-gaps.md` (120 route mentah → 117 route
aplikasi, 8 celah aplikasi), dan pembacaan langsung terhadap controller/service.

Semua ekspektasi di bawah diuji dengan SQLite `:memory:` melalui
`RefreshDatabase`. Tidak ada akses jaringan: endpoint yang berpotensi memanggil
Midtrans diuji hanya pada cabang penolakan sebelum klien dipanggil atau dengan
`Http::fake()` tanpa jaringan.

## 1. Inventaris route dan pengecualian

Dari 120 route mentah, 4 route dikeluarkan sehingga tersisa 117 route aplikasi.
Keempat pengecualian itu adalah:

| Route            | Alasan dikeluarkan                                                                  |
| ---------------- | ----------------------------------------------------------------------------------- |
| `_inertia/*`     | Route devtools/internal Inertia, bukan endpoint bisnis dan bukan objek otorisasi.   |
| `.well-known/*`  | Dokumentasi penemuan passkey; respons publik berisi tautan, bukan state milik user. |
| `up`             | Endpoint health check framework, bukan endpoint aplikasi.                           |
| `storage/{path}` | Route storage bawaan Laravel; akses berkas diuji lewat controller, bukan URL ini.   |

Dari 117 route aplikasi, matrix Tahap 1 menguji 113 route. Selisih 4 route bukan
pengecualian di atas, melainkan route bertanda tangan (signed). Route signed
**sengaja dilewati** dalam test akses langsung karena memanggilnya tanpa
`?signature=` yang valid akan menghasilkan gagal verifikasi signature, bukan
keputusan otorisasi pemilik. Mengujinya dengan URL signed yang sah juga tidak
menambah bukti wrong-owner, karena signature sudah membatasi akses. Jadi tidak
ada nol-wrong-owner yang disembunyikan: route signed berada di luar populasi
yang bisa dinilai ekspektasi 403/404-nya.

Delapan celah aplikasi yang tercatat di `docs/qa/route-test-gaps.md` kini menjadi
bagian dari regression test:

1. `GET collaborations/{tracking}/report-file`
2. `POST companies/{company}/report`
3. `POST company/recommendations/refresh`
4. `POST notifications/read-all`
5. `POST notifications/{notification}/read`
6. `POST proposals/{proposal}/events/reorder`
7. `POST recommendations/refresh`
8. `DELETE company/campaigns/{campaign}`

## 2. Matriks ekspektasi wrong-owner / wrong-scope

Kode yang diharapkan:

- **403** bila controller/middleware menolak peran atau kepemilikan secara eksplisit.
- **404** bila route memakai `firstOrFail()` atau pengecekan belongs-to yang
  menyamarkan objek orang lain agar tidak bisa dibedakan dari objek yang tidak ada.
- **423** bukan ekspektasi wrong-owner; itu kunci domain (proposal sudah deal)
  dan bukan cacat otorisasi.

Setiap request ditutup dengan assertion bahwa tabel domain terkait tidak berubah.
Yang dimaksud "tidak berubah" adalah jumlah baris dan/atau nilai kolom kunci
(state) tetap sama seperti sebelum request.

| Kelompok route                                                                                                                     | Ekspektasi                                                                     | Bukti tidak ada state change                                                      |
| ---------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------ | --------------------------------------------------------------------------------- |
| `proposals.publish`, `proposals.send`, `proposals.send.store`, `proposals.destroy`, `proposals.dokumen`, `proposals.tindak-lanjut` | 403                                                                            | `proposal.status`, `proposal.deleteAt`, `trackingpipeline`, `follow_up_logs`      |
| `proposals.store` (spoof `idUser`)                                                                                                 | 201/redirect dengan `idUser` = user login                                      | Baris baru hanya dimiliki user yang login; input `idUser` tidak dipakai           |
| `proposals.events.index/store/update/destroy/reorder`                                                                              | 403 untuk wrong-owner; 404 untuk event yang bukan milik proposal               | `proposal_events` count, `title`, `sort_order`, `deleteAt`                        |
| `collaborations.report`, `.feedback`, `.review`, `.report.download`                                                                | 403                                                                            | `event_reports`, `collaboration_feedbacks`, `riviews`                             |
| `companies.report`                                                                                                                 | 403 untuk lapor ke diri sendiri                                                | `reports` count                                                                   |
| `company.campaigns.update/status/destroy`                                                                                          | 403                                                                            | `campaign.status`, `deleteAt`                                                     |
| `company.recommendations.refresh`                                                                                                  | 403 untuk non-company                                                          | `matches` count tidak berubah                                                     |
| `company.recommendations.interest`                                                                                                 | 403 bila proposal bukan rekomendasi company itu; 404 bila proposal unpublished | `trackingpipeline`, `offer`, `support_confirmations`                              |
| `notifications.read`                                                                                                               | 403                                                                            | `notifications.read_at` tetap null                                                |
| `notifications.read-all`                                                                                                           | 200/redirect dan hanya notifikasi user login yang berubah                      | Notifikasi user lain tetap unread                                                 |
| `recommendations.index/refresh`                                                                                                    | 403 untuk non-EO; 404 untuk proposal EO lain pada refresh                      | `matches` count tidak berubah                                                     |
| `sponsor.proposals.*`                                                                                                              | 403 untuk company bukan penerima tracking                                      | `proposalviewlogs`, `offer`, `support_confirmations`                              |
| `offers.respond`                                                                                                                   | 403 untuk outsider dan untuk pengirim penawaran sendiri                        | `offer.status`, `parent_offer_id`                                                 |
| `billing.payments.check`                                                                                                           | 403                                                                            | `payments.status` tetap `pending`, tidak ada klien Midtrans                       |
| `verification.documents.show`                                                                                                      | 403 untuk submission orang lain; 404 untuk document mismatch                   | Tidak ada file diakses                                                            |
| `admin.verifications.*`                                                                                                            | 403 untuk non-admin                                                            | Middleware `admin` menolak sebelum controller                                     |
| `admin.reports.*`                                                                                                                  | 403 untuk non-admin                                                            | Middleware `admin` menolak sebelum controller; tidak ada `account_sanctions` baru |
| `reports.evidences.show`                                                                                                           | 403 untuk selain pengunggah dan admin                                          | File privat tidak dikirim; tidak ada `admin_activity_logs` baru untuk non-admin   |
| `company.profile.edit`                                                                                                             | 403 untuk non-company                                                          | Redirect tidak terjadi                                                            |

Catatan penting: `POST recommendations/refresh` dengan proposal milik EO lain
menghasilkan **404**, bukan 403, karena controller menggunakan
`where('idUser', $user->id)->firstOrFail()`. Ini disengaja dan sudah sesuai
dengan ekspektasi "404 where route uses firstOrFail/belongs-to check".

## 3. Tulisan pada `matching->ensure()` bukan cacat

Pembacaan `GET recommendations` (EO) dan `GET company/recommendations`
(perusahaan) memanggil `SponsorMatchingService::ensure()` /
`CompanyMatchingService::ensure()`. Layanan ini boleh menulis ke tabel `matches`
pada **pembacaan pertama** atau saat hash input berubah; itu by-design dan sudah
dicatat di `docs/qa/qa-report.md`. Oleh karena itu regression test tidak
menuntut "nol write" pada GET. Yang diuji adalah:

1. GET ulang dengan data tidak berubah tidak menambah duplikat baris `matches`.
2. `COUNT(*)` dan snapshot `idMatches` identik setelah GET kedua/ketiga.
3. Tulisan terjadi sekali pada kondisi awal, lalu idempoten.

Pengukuran waktu dan jumlah write ada di `docs/qa/access-gaps-2b.md` dan di
stdout test `tests/Qa/RecommendationGetWriteTest.php`.

## 4. Bukti autentikasi webhook Midtrans

Webhook sengaja berada di luar middleware `auth`/`verified`. Autentikasinya ada
di `MidtransWebhookController::notification()` dengan signature
`SHA512(order_id + status_code + gross_amount + SIGNATURE_SECRET_KEY)` yang
dibandingkan memakai `hash_equals`. Server Key **tidak** dipakai memverifikasi
signature.

Bukti test di `tests/Feature/MidtransPaymentTest.php`:

- `test_correct_signature_is_accepted_and_wrong_or_empty_signature_is_rejected`:
  signature salah dan kosong keduanya `assertForbidden()` (403), serta
  `payments.status` tetap `pending`, `subscriptions` 0,
  `payment_webhook_events` 0.
- `test_webhook_fails_closed_when_signature_secret_is_missing`: bila
  `subscription.midtrans.signature_secret_key` dikosongkan, webhook
  mengembalikan 500 (fail-closed), bukan mengizinkan request; status tetap
  `pending`.
- `test_server_key_signature_is_rejected_when_signature_secret_differs`: saat
  Signature Secret Key berbeda dari Server Key, signature yang dihitung dengan
  Server Key ditolak, sedangkan signature dengan signature secret diterima.
- `test_webhook_accepts_signature_when_signature_secret_equals_server_key`:
  bila Signature Secret Key sama dengan Server Key (kasus akun lama), signature
  yang dihitung dengan nilai tersebut diterima dan tetap diverifikasi dengan
  `hash_equals`.
- `test_settlement_activates_premium_once_and_duplicate_is_idempotent`: dengan
  signature benar, dua notifikasi settlement tetap menghasilkan satu
  subscription, satu webhook event, dan satu notifikasi.

Kesimpulan: tidak ada jalur "webhook tanpa signature sah" yang dianggap sah.

## 5. Temuan `.gitattributes` A(5)

Pembacaan `.gitattributes` menghasilkan lima temuan konfigurasi:

1. `* text=auto eol=lf` — normalisasi akhir baris LF untuk semua file teks,
   menghindari diff bising akibat CRLF di Windows.
2. `*.blade.php diff=html` — template Blade dibaca sebagai HTML saat diff.
3. `*.css diff=css` — stylesheet memakai driver diff CSS.
4. `*.html diff=html` — file HTML statis memakai driver diff HTML.
5. `*.md diff=markdown` dan `*.php diff=php` — dokumentasi dan kode PHP memakai
   driver diff masing-masing, sehingga blok prose/fungsi tidak tumpang tindih.

Selain kelima temuan tersebut, ada tiga entri `export-ignore`:
`CHANGELOG.md`, `README.md`, dan `.github/workflows/browser-tests.yml`. Entri
ini memengaruhi isi arsip `git archive`, bukan otorisasi aplikasi, jadi tidak
masuk cakapan wrong-owner.

## 6. Status temuan otorisasi

Berdasarkan pembacaan controller dan ekspektasi di atas, **tidak ditemukan bug
otorisasi Critical/High** yang memerlukan perubahan kode produksi. Bila test
menemukan penyimpangan dari matriks ini, perbaikan produksi hanya boleh
minimal dan wajib dicatat di `docs/qa/access-gaps-2b.md`.

## 7. Moderasi laporan akun (Pekerjaan 1 — Tahap A)

Audit menemukan belum ada tindak lanjut laporan dan belum ada pembekuan
kolaborasi saat salah satu pihak disanksi. Tahap A menutupnya dengan perubahan
aditif; Tahap B (klarifikasi satu putaran sebelum sanksi) **tidak dikerjakan**.

| Objek / aksi                                                                                                  | Ekspektasi                                                                      | Bukti                                                                                       |
| ------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------- |
| `/admin/reports*` (index, detail, tandai diperiksa, tutup, peringatan, suspensi, blokir, cabut, buka kembali) | 403 untuk non-admin; admin tidak dapat menindak akun admin atau dirinya sendiri | `ModerationStageATest`, `QaModerationAccessTest`                                            |
| `GET reports/evidences/{evidence}`                                                                            | 403 untuk selain pengunggah dan admin; admin dicatat di `admin_activity_logs`   | `ModerationStageATest::test_evidence_is_only_downloadable_by_uploader_and_admin`            |
| `POST accounts/{user}/report`, `POST companies/{company}/report`                                              | lapor diri sendiri 403; laporan aktif ganda, jeda, dan batas laju ditolak       | `ModerationStageATest`, `CrossOwnerAccessTest`                                              |
| `POST offers/{offer}/respond`, `POST proposals/{tracking}/respond`                                            | 403 bila pihak lawan `suspended`/`banned`; riwayat tetap dapat dibaca           | `ModerationStageATest::test_offer_response_is_frozen_when_counterpart_is_suspended`         |
| `POST company/recommendations/{proposal}/interest`                                                            | 403 bila EO pemilik proposal disanksi                                           | `InteractionGuard` + test pembekuan                                                         |
| `POST collaborations/{tracking}/report`, `/feedback`, `/review`                                               | 403 bila pihak lawan disanksi; tidak ada baris domain baru                      | `ModerationStageATest::test_collaboration_feedback_is_frozen_when_counterpart_is_suspended` |

Pembekuan adalah keputusan minimal tanpa skema baru: hanya aksi yang mengubah
keadaan yang ditolak, sedangkan halaman riwayat/kolaborasi tetap read-only.
Begitu sanksi dicabut, aksi kembali tersedia. Ini juga menjadi usulan pembekuan
minimum untuk penawaran/kolaborasi pada laporan akhir.
