# Celah Cakupan Test per Route

Dibuat pada Tahap 1 QA (statis). Dokumen ini memetakan route aplikasi yang
**tidak** memiliki referensi literal di suite test aplikasi.

## Metode

1. Sumber daftar route: `php artisan route:list --json` (120 route mentah).
2. Route infrastruktur dikeluarkan: `_inertia/devtools/*`,
   `.well-known/passkey-endpoints`, `up`.
3. Tersisa 117 route aplikasi; route `storage/*` dan route bertanda tangan
   (signed) tidak bisa dipanggil langsung oleh test biasa.
4. Untuk tiap route, isi seluruh `tests/Feature` dan `tests/Unit` dicari
   dengan pencocokan literal pada tiga penanda:
    - nama route (mis. `proposals.index`),
    - nama kelas controller (mis. `ProposalController`),
    - potongan URI (mis. `proposals/{proposal}/events/reorder`).

Ini **perkiraan statis**, bukan bukti cakupan. Tidak ada driver coverage
(Xdebug/PCOV) yang aktif, sehingga route yang "tersentuh" pun belum tentu
seluruh cabang kodenya diuji.

## Celah pada kode aplikasi

| Route                                                                          | Controller                                | Penanganan akses              | Catatan                                                         |
| ------------------------------------------------------------------------------ | ----------------------------------------- | ----------------------------- | --------------------------------------------------------------- |
| `GET collaborations/{tracking}/report-file` (`collaborations.report.download`) | `CollaborationController@downloadReport`  | peserta tracking + berkas ada | Tidak ada test unduh laporan.                                   |
| `POST companies/{company}/report` (`companies.report`)                         | `CompanyProfileController@report`         | bukan diri sendiri            | Hanya `accounts.report` yang diuji (`AccountReviewReportTest`). |
| `POST company/recommendations/refresh` (`company.recommendations.refresh`)     | `CompanyRecommendationController@refresh` | khusus perusahaan             | Tidak ada test hitung ulang rekomendasi perusahaan.             |
| `POST notifications/read-all` (`notifications.read-all`)                       | `NotificationController@markAllAsRead`    | pemilik notifikasi            | Tidak ada test tandai semua dibaca.                             |
| `POST notifications/{notification}/read` (`notifications.read`)                | `NotificationController@markAsRead`       | pemilik notifikasi            | Tidak ada test tandai satu dibaca.                              |
| `POST proposals/{proposal}/events/reorder` (`proposals.events.reorder`)        | `ProposalEventController@reorder`         | pemilik proposal              | `ProposalEventsTest` menguji CRUD dan batas dana, bukan urutan. |
| `POST recommendations/refresh` (`recommendations.refresh`)                     | `SponsorRecommendationController@refresh` | khusus EO                     | Tidak ada test hitung ulang rekomendasi EO.                     |
| `DELETE company/campaigns/{campaign}` (`company.campaigns.destroy`)            | `CompanyCampaignController@destroy`       | pemilik campaign              | Tidak ada test hapus campaign.                                  |

## Route bawaan Fortify (bukan kode aplikasi)

Route berikut disediakan paket `laravel/fortify` dan tidak punya referensi
literal di test aplikasi:

- `email/verify/{id}/{hash}` (`verification.verify`)
- `passkeys/*` (6 route: login, konfirmasi, pendaftaran, hapus)
- `two-factor-challenge` (POST)
- `user/confirm-password` (POST), `user/confirmed-password-status`
- `user/confirmed-two-factor-authentication`
- `user/two-factor-*` (7 route)

Beberapa perilaku Fortify sudah diuji secara tidak langsung:
`AuthenticationTest` (redirect ke `two-factor.login`), `TwoFactorChallengeTest`
(halaman challenge), dan `SecurityTest` (status passkey pada halaman
keamanan). Endpoint aksi (POST/DELETE) belum diuji.

## Rekomendasi Tahap 3

Tambahkan test regresi untuk delapan celah aplikasi di atas bila ditemukan
cacat saat pengujian manual, minimal untuk:
`notifications.read*`, `collaborations.report.download`,
`companies.report`, dan `recommendations.refresh` (kedua arah).
