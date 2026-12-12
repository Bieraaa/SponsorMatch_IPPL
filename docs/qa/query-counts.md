# Jumlah Query per Halaman (Harness QA)

Dibuat oleh `php artisan test tests/Qa/QaQueryCountTest.php`.
Angka = jumlah query SQL selama satu request GET (termasuk query
middleware Inertia). Data dibuat sintetis di SQLite `:memory:`, tanpa jaringan.

| Halaman | Status | Query | Baca | Tulis | Query berulang terbanyak |
| --- | ---: | ---: | ---: | ---: | --- |
| Dashboard EO | 200 | 18 | 17 | 1 | 2× `select CASE WHEN p.status = 'draft' THEN 'draft' WHEN EXISTS ( SELECT 1 FROM trackingpipeline t WHERE t.idProposal = p.idProposal…` |
| Dashboard Perusahaan | 200 | 26 | 23 | 3 | 2× `select * from "kategori" where "kategori"."idKategori" in (1)` |
| Rekomendasi EO | 200 | 27 | 20 | 7 | 5× `insert into "matches" ("idProposal", "idCampaign", "company_user_id", "score", "reason", "factors", "source", "event_scores", "pa…` |
| Rekomendasi Perusahaan | 200 | 16 | 15 | 1 | 2× `select * from "kategori" where "kategori"."idKategori" in (1)` |
| Daftar proposal EO | 200 | 27 | 25 | 2 | 3× `select * from "users" where "users"."id" in (2)` |
| Daftar proposal sponsor | 200 | 9 | 7 | 2 | 2× `update "users" set "status_subscription" = ?, "updated_at" = ? where "users"."id" = ? and "status_subscription" != ? and "users".…` |
| Penawaran (offers) | 200 | 17 | 15 | 2 | 2× `update "users" set "status_subscription" = ?, "updated_at" = ? where "users"."id" = ? and "status_subscription" != ? and "users".…` |
| Kolaborasi | 200 | 5 | 4 | 1 | — |
| Pencarian global (JSON) | 200 | 6 | 5 | 1 | — |
| Profil perusahaan publik | 200 | 11 | 10 | 1 | — |
| Profil akun publik | 302 | 3 | 2 | 1 | — |
| Dashboard admin | 200 | 8 | 7 | 1 | 2× `select count(*) as "aggregate" from "users" where "verification_status" = ? and "users"."deleted_at" is null` |
| Notifikasi | 200 | 4 | 3 | 1 | 2× `select count(*) as "aggregate" from "notifications" where "notifications"."notifiable_type" = ? and "notifications"."notifiable_i…` |
| Dashboard EO (data besar) | 200 | 22 | 21 | 1 | 2× `select CASE WHEN p.status = 'draft' THEN 'draft' WHEN EXISTS ( SELECT 1 FROM trackingpipeline t WHERE t.idProposal = p.idProposal…` |
| Rekomendasi EO (data besar) | 200 | 43 | 20 | 23 | 21× `insert into "matches" ("idProposal", "idCampaign", "company_user_id", "score", "reason", "factors", "source", "event_scores", "pa…` |
| Daftar proposal EO (data besar) | 200 | 24 | 22 | 2 | 2× `update "users" set "status_subscription" = ?, "updated_at" = ? where "users"."id" = ? and "status_subscription" != ? and "users".…` |
| Daftar proposal sponsor (data besar) | 200 | 9 | 7 | 2 | 2× `update "users" set "status_subscription" = ?, "updated_at" = ? where "users"."id" = ? and "status_subscription" != ? and "users".…` |

## Catatan

- Status 403/302 berarti halaman tidak ditujukan untuk peran tsb;
  jumlah query-nya tidak relevan.
- Query berulang dengan SQL identik dan jumlahnya tumbuh seiring
  jumlah baris adalah indikasi N+1.
