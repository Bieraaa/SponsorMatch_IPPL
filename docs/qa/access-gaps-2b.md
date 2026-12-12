# Hasil QA Tahap 2b A — Akses dan Idempotensi GET Rekomendasi

Dokumen ini menutup celah yang tercatat di `docs/qa/route-test-gaps.md` dan
memberi bukti terukur untuk catatan "write by design" di `docs/qa/qa-report.md`.
Kontrak ekspektasinya ada di `docs/qa/access-expectations.md`.

## 1. Perintah yang dijalankan

```
php artisan test tests/Feature/CrossOwnerAccessTest.php
php artisan test tests/Qa/RecommendationGetWriteTest.php
```

Keduanya memakai konfigurasi `phpunit.xml`: `APP_ENV=testing`, SQLite `:memory:`,
`CACHE_STORE=array`, `SESSION_DRIVER=array`, `QUEUE_CONNECTION=sync`, dan
`MAIL_MAILER=array`. Test rekomendasi juga memakai `Http::fake()` +
`Http::preventStrayRequests()` dan `services.gemini.key = null`, sehingga tidak
ada request jaringan.

## 2. Hasil test

| File test                                 | Test | Assertion | Status |
| ----------------------------------------- | ---: | --------: | ------ |
| `tests/Feature/CrossOwnerAccessTest.php`  |   27 |       180 | PASS   |
| `tests/Qa/RecommendationGetWriteTest.php` |    3 |        32 | PASS   |

Catatan: `tests/Qa` tidak termasuk suite default `phpunit.xml`, sehingga file
kedua memang dijalankan eksplisit dengan perintah di atas. Angka
`CrossOwnerAccessTest` di atas adalah hasil setelah penambahan 10 test cakupan
IDOR; `tests/Qa/RecommendationGetWriteTest.php` tidak dijalankan ulang pada
penutupan Task 1 ini.

## 3. Cakupan wrong-owner / wrong-scope

`CrossOwnerAccessTest` menguji 27 skenario berikut:

1. EO lain tidak bisa publish, buka form send, kirim proposal, atau hapus proposal.
2. User lain tidak bisa unduh dokumen proposal atau follow-up tracking orang lain.
3. `proposals.store` mengabaikan `idUser` yang dispoof; baris baru tetap
   dimiliki user yang login.
4. EO lain tidak bisa index/store/reorder/update/destroy event; event yang tidak
   belongs-to proposal dikembalikan 404.
5. Outsider tidak bisa report/feedback/review/unduh laporan kolaborasi.
6. Perusahaan tidak bisa melaporkan dirinya sendiri.
7. Perusahaan lain tidak bisa update/ubah status/akhiri campaign.
8. Non-company tidak bisa refresh rekomendasi perusahaan.
9. Perusahaan yang tidak menerima rekomendasi tidak bisa konfirmasi interest.
10. Notifikasi hanya bisa ditandai dibaca oleh pemiliknya; read-all hanya
    menyentuh notifikasi user login.
11. Rekomendasi EO menolak non-EO dan mengembalikan 404 untuk proposal EO lain
    pada refresh.
12. Perusahaan lain tidak bisa melihat, menawar, merespons, mengunggah/melihat
    bukti, atau mengunduh proposal sponsor.
13. Pengirim penawaran dan outsider tidak bisa merespons penawaran.
14. User lain tidak bisa mengecek pembayaran orang lain (ditolak sebelum klien
    Midtrans dipanggil).
15. User lain tidak bisa membuka dokumen verifikasi; document mismatch 404.
16. Non-admin tidak bisa memakai seluruh route verifikasi admin.
17. Non-company tidak bisa membuka edit profil perusahaan.
18. `proposals.index?selected=` tidak membocorkan proposal EO lain.
19. `company.campaigns.index` hanya memuat campaign milik company login.
20. `offers.index` hanya memuat penawaran dari tracking milik user login.
21. `collaborations.index` tidak membocorkan kolaborasi/metadata PDF orang lain.
22. `sponsor.proposals.index` hanya memuat tracking penerimanya.
23. `verification` tidak menampilkan submission user lain.
24. `billing.index` hanya memuat invoice user login (tanpa request Midtrans).
25. EO tidak bisa melaporkan dirinya sendiri lewat `accounts.report`.
26. `notifications.index` hanya memuat notifikasi user login.
27. Review lewat `accounts.reviews.store` / `companies.reviews.store` tanpa
    kolaborasi selesai tidak menulis baris `riviews` maupun rating.

Semua penolakan disertai assertion state: tidak ada baris `trackingpipeline`,
`follow_up_logs`, `proposal_events`, `event_reports`, `collaboration_feedbacks`,
`riviews`, `account_reports`, `offer`, `support_confirmations`,
`proposalviewlogs`, atau perubahan `status`/`deleteAt`/`read_at`/`rating` yang
tidak sah. Untuk route index, assertion memakai `assertInertia` agar daftar
milik orang lain benar-benar kosong pada props.

## 3a. Tabel cakupan IDOR eksplisit

Kolom `baca` = GET detail/index, `ubah` = mutasi (termasuk pembuatan laporan/
review karena tabel ini tidak punya kolom "buat"), `hapus` = DELETE, `unduh` =
unduhan berkas. Angka di setiap sel adalah HTTP status aktual untuk aktor
wrong-owner/wrong-scope, diikuti route dan nama method test pembuktinya.
`N/A (tidak ada route)` berdasarkan pembacaan `routes/web.php` dan controller.

| Resource                   | baca                                                                                                                                                                                                                                                                                                                               | ubah                                                                                                                                                                                                                                                                                                                                                 | hapus                                                                                                                                                                                                         | unduh                                                                                                                                                                                             |
| -------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| proposal                   | 403 `GET proposals/{proposal}/send` — `test_other_organizer_cannot_publish_send_or_delete_proposal`; 200 + `selectedProposal=null` `GET proposals?selected=` — `test_other_user_cannot_select_foreign_proposal_in_index`                                                                                                           | 403 `POST proposals.publish`, `POST proposals.send.store` — `test_other_organizer_cannot_publish_send_or_delete_proposal`                                                                                                                                                                                                                            | 403 `DELETE proposals.destroy` — `test_other_organizer_cannot_publish_send_or_delete_proposal`                                                                                                                | 403 `GET proposals.dokumen` — `test_other_user_cannot_download_or_follow_up_proposal`; 403 `GET sponsor.proposals.dokumen` — `test_other_company_cannot_access_sponsor_proposal_tracking`         |
| proposal event             | 403 `GET proposals.events.index` — `test_other_owner_cannot_manage_events_and_mismatched_event_is_404`                                                                                                                                                                                                                             | 403 `POST proposals.events.store`, `POST proposals.events.reorder`, `PATCH proposals.events.update` — `test_other_owner_cannot_manage_events_and_mismatched_event_is_404`; 404 update event mismatch — `test_other_owner_cannot_manage_events_and_mismatched_event_is_404`                                                                           | 403 `DELETE proposals.events.destroy` — `test_other_owner_cannot_manage_events_and_mismatched_event_is_404`; 404 destroy event mismatch — `test_other_owner_cannot_manage_events_and_mismatched_event_is_404` | N/A (tidak ada route unduhan; event adalah baris JSON, bukan berkas)                                                                                                                              |
| campaign                   | 200 + `campaigns=[]` `GET company.campaigns.index` — `test_other_company_cannot_see_foreign_campaign_in_index`                                                                                                                                                                                                                     | 403 `PATCH company.campaigns.update`, `POST company.campaigns.status` — `test_other_company_cannot_modify_or_end_campaign`                                                                                                                                                                                                                           | 403 `DELETE company.campaigns.destroy` — `test_other_company_cannot_modify_or_end_campaign`                                                                                                                   | N/A (tidak ada route unduhan berkas campaign; `storage/{path}` dikecualikan)                                                                                                                      |
| offer                      | 200 + `items=[]` `GET offers.index` — `test_outsider_cannot_see_foreign_offers_in_index`                                                                                                                                                                                                                                           | 403 `POST offers.respond` (pengirim sendiri & outsider) — `test_offer_sender_and_outsider_cannot_respond`; 403 `POST sponsor.proposals.offer` — `test_other_company_cannot_access_sponsor_proposal_tracking`                                                                                                                                         | N/A (tidak ada route DELETE offer; `reject`/`counter` mengubah status, bukan menghapus)                                                                                                                       | N/A (tidak ada route unduhan offer)                                                                                                                                                               |
| tracking/kolaborasi        | 403 `GET sponsor.proposals.show` — `test_other_company_cannot_access_sponsor_proposal_tracking`; 200 + `items=[]` `GET sponsor.proposals.index` — `test_company_cannot_see_foreign_tracking_in_sponsor_index`; 200 + `items=[]` `GET collaborations.index` — `test_outsider_cannot_see_foreign_collaborations_and_report_metadata` | 403 `POST sponsor.proposals.offer`, `POST sponsor.proposals.respond` — `test_other_company_cannot_access_sponsor_proposal_tracking`; 403 `POST proposals.tindak-lanjut` — `test_other_user_cannot_download_or_follow_up_proposal`; 403 `POST collaborations.feedback` — `test_outsider_cannot_report_feedback_review_or_download_collaboration_file` | N/A (tidak ada route DELETE tracking; tracking ikut dibersihkan saat EO menghapus proposalnya)                                                                                                                | 403 `GET sponsor.proposals.dokumen` — `test_other_company_cannot_access_sponsor_proposal_tracking`                                                                                                |
| support confirmation       | 403 `GET sponsor.proposals.show` (bagian `support`) — `test_other_company_cannot_access_sponsor_proposal_tracking`                                                                                                                                                                                                                 | 403 `POST sponsor.proposals.proof.store`, `POST sponsor.proposals.respond` — `test_other_company_cannot_access_sponsor_proposal_tracking`                                                                                                                                                                                                            | N/A (tidak ada route DELETE konfirmasi bantuan)                                                                                                                                                               | 403 `GET sponsor.proposals.proof.show` — `test_other_company_cannot_access_sponsor_proposal_tracking`                                                                                             |
| verification submission    | 200 + `submission=null` `GET verification` — `test_user_cannot_see_foreign_verification_submission`; 403 `GET admin.verifications.show` — `test_non_admin_cannot_use_admin_verification_routes`                                                                                                                                    | 403 `POST admin.verifications.review`, `POST admin.verifications.reveal-number` — `test_non_admin_cannot_use_admin_verification_routes`; `POST verification` tanpa ID objek (selalu user login) bukan permukaan IDOR                                                                                                                                 | N/A (tidak ada route DELETE submission)                                                                                                                                                                       | N/A (tidak ada route unduhan submission; dokumen ada di baris terpisah)                                                                                                                           |
| verification document      | 403 `GET verification.documents.show` (submission orang lain) — `test_other_user_cannot_open_verification_document`; 404 document mismatch — `test_other_user_cannot_open_verification_document`; 403 `GET admin.verifications.documents.show` — `test_non_admin_cannot_use_admin_verification_routes`                             | 403 `POST admin.verifications.review` (`document_statuses` mengubah `review_status` dokumen) — `test_non_admin_cannot_use_admin_verification_routes`                                                                                                                                                                                                 | N/A (tidak ada route DELETE dokumen verifikasi)                                                                                                                                                               | 403 `GET verification.documents.show` — `test_other_user_cannot_open_verification_document`; 403 `GET admin.verifications.documents.show` — `test_non_admin_cannot_use_admin_verification_routes` |
| payment                    | 200 + `invoices=[]` `GET billing.index` — `test_other_user_cannot_see_foreign_payment_in_billing_index`                                                                                                                                                                                                                            | 403 `POST billing.payments.check` — `test_other_user_cannot_check_someones_payment`; `POST billing.subscribe` tanpa ID pembayaran bukan permukaan IDOR                                                                                                                                                                                               | N/A (tidak ada route DELETE payment)                                                                                                                                                                          | N/A (tidak ada route unduhan invoice)                                                                                                                                                             |
| report (account + company) | N/A (tidak ada route baca detail laporan; dashboard admin hanya menghitung `open_reports`)                                                                                                                                                                                                                                         | 403 `POST companies.report` (self-report) — `test_company_cannot_report_itself`; 403 `POST accounts.report` (self-report) — `test_event_organizer_cannot_report_itself`                                                                                                                                                                              | N/A (tidak ada route DELETE laporan)                                                                                                                                                                          | N/A (tidak ada route unduhan laporan)                                                                                                                                                             |
| notification               | 200 + `notifications=[]`, `unread_count=0` `GET notifications.index` — `test_user_cannot_see_foreign_notifications_in_index`                                                                                                                                                                                                       | 403 `POST notifications.read` — `test_notifications_are_owner_scoped`; 200 + hanya notifikasi login berubah `POST notifications.read-all` — `test_notifications_are_owner_scoped`                                                                                                                                                                    | N/A (tidak ada route DELETE notifikasi)                                                                                                                                                                       | N/A (tidak ada route unduhan notifikasi)                                                                                                                                                          |
| review                     | N/A (tidak ada route baca review per-ID; review tampil di profil publik `accounts.show`/`companies.show`)                                                                                                                                                                                                                          | 403 `POST collaborations.review` — `test_outsider_cannot_report_feedback_review_or_download_collaboration_file`; 302 redirect tanpa baris `riviews` `POST accounts.reviews.store`, `POST companies.reviews.store` — `test_non_participant_cannot_create_review_without_completed_collaboration`                                                      | N/A (tidak ada route DELETE review)                                                                                                                                                                           | N/A (tidak ada route unduhan review)                                                                                                                                                              |
| event report PDF           | 200 + `groups=[]`, `items=[]` (metadata tidak bocor) `GET collaborations.index` — `test_outsider_cannot_see_foreign_collaborations_and_report_metadata`                                                                                                                                                                            | 403 `POST collaborations.report` — `test_outsider_cannot_report_feedback_review_or_download_collaboration_file`                                                                                                                                                                                                                                      | N/A (tidak ada route DELETE laporan; unggah ulang menimpa)                                                                                                                                                    | 403 `GET collaborations.report.download` — `test_outsider_cannot_report_feedback_review_or_download_collaboration_file`                                                                           |

## 3b. Sel yang dulu BELUM DIUJI

Sepuluh sel dengan route nyata sebelumnya belum punya pembuktian dan kini
tercover (lihat tabel di atas untuk HTTP status dan method pembuktinya):

1. proposal / baca (`proposals.index?selected=`) —
   `test_other_user_cannot_select_foreign_proposal_in_index`.
2. campaign / baca (`company.campaigns.index`) —
   `test_other_company_cannot_see_foreign_campaign_in_index`.
3. offer / baca (`offers.index`) —
   `test_outsider_cannot_see_foreign_offers_in_index`.
4. tracking/kolaborasi / baca (`collaborations.index`) —
   `test_outsider_cannot_see_foreign_collaborations_and_report_metadata`.
5. tracking/kolaborasi / baca (`sponsor.proposals.index`) —
   `test_company_cannot_see_foreign_tracking_in_sponsor_index`.
6. verification submission / baca (`verification`) —
   `test_user_cannot_see_foreign_verification_submission`.
7. payment / baca (`billing.index`) —
   `test_other_user_cannot_see_foreign_payment_in_billing_index`.
8. report / ubah (`accounts.report` self-report) —
   `test_event_organizer_cannot_report_itself`.
9. notification / baca (`notifications.index`) —
   `test_user_cannot_see_foreign_notifications_in_index`.
10. review / ubah (`accounts.reviews.store`, `companies.reviews.store`) —
    `test_non_participant_cannot_create_review_without_completed_collaboration`.

Tidak ada sel bertanda `BELUM DIUJI` yang tersisa. Sel bertanda
`N/A (tidak ada route)` sengaja tidak diuji karena operasinya memang tidak
tersedia di aplikasi; alasan tiap sel tercantum di tabel.

Delapan celah aplikasi dari `docs/qa/route-test-gaps.md` semuanya tersentuh oleh
test ini. Empat route infrastruktur (`_inertia/*`, `.well-known/*`, `up`,
`storage/{path}`) tetap dikecualikan, dan route signed dilewati karena signature
yang sah bukan merupakan keputusan wrong-owner. Rinciannya ada di
`docs/qa/access-expectations.md`.

## 4. Pengukuran GET rekomendasi (idempotensi tulisan)

Tiga skenario sintetik dijalankan tiga kali berturut-turut. `Write matches`
adalah jumlah statement SQL INSERT/UPDATE/DELETE yang menyentuh tabel `matches`;
`Write DB` adalah semua statement tulis.

| Skenario                         | Baris matches | GET #1 (ms) | GET #2 (ms) | GET #3 (ms) | Write DB #1 | Write DB #2+#3 | Write matches #1 | Write matches #2+#3 |
| -------------------------------- | ------------: | ----------: | ----------: | ----------: | ----------: | -------------: | ---------------: | ------------------: |
| EO / kecil (6 perusahaan)        |             6 |        99.8 |        13.3 |        13.3 |           8 |              2 |                7 |                   0 |
| EO / besar (24 perusahaan)       |            24 |        42.5 |        37.6 |        56.6 |          26 |              2 |               25 |                   0 |
| Perusahaan / besar (24 proposal) |            24 |        63.8 |        34.2 |        42.3 |          26 |              2 |               25 |                   0 |

Interpretasi angka:

- GET pertama memang menulis: 7 write matches untuk 6 baris (1 DELETE + 6 INSERT)
  dan 25 write matches untuk 24 baris (1 DELETE + 24 INSERT). Ini sesuai dengan
  `matching->ensure()` dan **bukan cacat**.
- GET kedua dan ketiga tidak menulis sama sekali ke `matches` (0 write).
- `COUNT(*)` dan snapshot `idMatches`, `idProposal`, `company_user_id`,
  `idCampaign`, `score`, `source`, `input_hash`, dan `direction` identik pada
  ketiga GET. Pair `(idProposal, company_user_id)` juga unik—tidak ada duplikat.
- Selisih `Write DB` dengan `Write matches` (1 per GET) berasal dari
  `SubscriptionService::syncStatusColumn()`, yang melakukan UPDATE bersyarat pada
  kolom turunan `users.status_subscription`. Ini tidak menyentuh `matches` dan
  tidak mengubah jumlah rekomendasi.
- Waktu di atas adalah ukuran dalam proses SQLite `:memory:` pada mesin QA;
  dipakai sebagai baseline relatif, bukan SLA produksi.

Dengan demikian, pertanyaan "apakah GET berulang menduplikasi baris?" jawabannya
**tidak**. Tulisan pertama bersifat materialisasi cache dan setelah itu idempoten.

## 5. Temuan otorisasi

**Tidak ditemukan bug otorisasi Critical/High.** Wrong-owner/wrong-scope
menghasilkan 403, 404 untuk route dengan `firstOrFail()` / belongs-to check,
atau 200 dengan daftar kosong pada route index yang memang owner-scoped
(`proposals`, `company.campaigns`, `offers`, `collaborations`,
`sponsor.proposals`, `verification`, `billing`, `notifications`). Review tanpa
kolaborasi selesai menghasilkan redirect 302 tanpa tulisan. Semuanya tanpa
perubahan state yang tidak sah. Karena itu **tidak ada perubahan kode produksi**
yang dibuat.

Bukti pendukung lain yang tetap dipakai:

- Webhook Midtrans: `hash_equals` atas signature SHA512, signature salah/kosong
  → 403, secret tidak dikonfigurasi → 500 fail-closed, dan notifikasi
  settlement dua kali tetap satu subscription
  (`tests/Feature/MidtransPaymentTest.php`). Rincian ada di
  `docs/qa/access-expectations.md`.
- `.gitattributes` A(5): normalisasi LF dan lima pengaturan driver diff;
  tiga `export-ignore` tidak relevan dengan otorisasi.

## 6. File yang diubah

Hanya empat file yang dibuat/dimodifikasi dalam tugas ini:

1. `docs/qa/access-expectations.md` (baru)
2. `docs/qa/access-gaps-2b.md` (baru)
3. `tests/Feature/CrossOwnerAccessTest.php` (baru)
4. `tests/Qa/RecommendationGetWriteTest.php` (baru)

Pada penutupan Task 1, hanya dua file dari daftar di atas yang disunting lagi:
`docs/qa/access-gaps-2b.md` (tabel cakupan IDOR dan angka test) dan
`tests/Feature/CrossOwnerAccessTest.php` (10 test tambahan). Tidak ada commit,
tidak ada push, tidak ada perubahan production code, database nyata,
`docs/qa/qa-report.md`, `README.md`, atau file agen lain.
