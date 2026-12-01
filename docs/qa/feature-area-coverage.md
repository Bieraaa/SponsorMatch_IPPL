# Pemetaan cakupan fitur Bagian 5.2 (Tahap 3)

Tabel ini melengkapi `docs/qa/qa-report.md` dan `docs/qa/route-test-gaps.md`.
Yang dicatat di sini adalah **celah uji**, bukan daftar ulang seluruh fitur.

## Ringkasan route yang sebelumnya belum disebut secara literal

| Route                             | File uji baru                               | Edge yang ditegaskan                                                      |
| --------------------------------- | ------------------------------------------- | ------------------------------------------------------------------------- |
| `collaborations.report.download`  | `tests/Feature/Stage3RouteCoverageTest.php` | peserta vs non-peserta, laporan tanpa `file_path`, file hilang            |
| `companies.report`                | `tests/Feature/Stage3RouteCoverageTest.php` | self-report 403, `reason` kosong, status `pending`                        |
| `recommendations.refresh`         | `tests/Feature/Stage3RouteCoverageTest.php` | `force: true` mengubah `input_hash`, proposal asing 404                   |
| `company.recommendations.refresh` | `tests/Feature/Stage3RouteCoverageTest.php` | hash berubah after input change, peran EO 403                             |
| `notifications.read`              | `tests/Feature/Stage3RouteCoverageTest.php` | already-read idempotent, notifikasi asing 403, redirect non-JSON          |
| `notifications.read-all`          | `tests/Feature/Stage3RouteCoverageTest.php` | `unread_count` menjadi 0                                                  |
| `company.campaigns.destroy`       | `tests/Feature/Stage3RouteCoverageTest.php` | soft delete, hilang dari daftar owner & profil publik, owner lain 403     |
| `proposals.events.reorder`        | `tests/Feature/Stage3RouteCoverageTest.php` | urutan sukses, ids kurang/duplikat, proposal terkunci 423, owner lain 403 |

## Bagian 5.2 — area → cakupan

| Area                   | Sudah diuji di                                                                         | Tambahan Tahap 3                                              | Catatan sisa                                                                        |
| ---------------------- | -------------------------------------------------------------------------------------- | ------------------------------------------------------------- | ----------------------------------------------------------------------------------- |
| Registrasi / akun      | `Auth/RegistrationTest.php`, `Auth/LoginTest.php`                                      | spoof `verification_status`/`account_status` ditimpa server   | Fortify POST lanjutan (reset password, 2FA) tidak diuji di sini                     |
| Verifikasi             | `Auth/EmailVerificationTest.php`, `Otp*Test.php`                                       | batas TTL tepat: valid pada `expiredAt`, expire setelah `+1s` | SMTP nyata tidak dipakai; memakai `issueForConsole()`                               |
| Admin                  | `AdminRoleAccessTest.php`, `VerificationHardeningTest.php`, `Stage4bHardeningTest.php` | —                                                             | moderasi laporan admin belum punya test khusus; approval manual mengandalkan seeder |
| Status akun            | `AccountStatusServiceTest.php`, `AccountAccessTest.php`                                | registration tidak bisa memilih `banned`                      | transisi suspended/banned sudah di `AccountStatusServiceTest.php`                   |
| Profil / pencarian     | `Settings/ProfileUpdateTest.php`, `IdentityLockTest.php`, `AccountSearchTest.php`      | lock `nib`/`npwp` pada `UpdateCompanyProfileRequest`          | unggah avatar/logo nyata perlu storage fake bila ditambah                           |
| Review / rating        | `AccountReviewReportTest.php`, `CollaborationTest.php`                                 | ulasan kedua ditolak (accounts + companies route)             | rata-rata rating diverifikasi ikut berubah sekali                                   |
| Proposal               | `ProposalLifecycleTest.php`, `ProposalEventsTest.php`, `ProposalDeletionTest.php`      | reorder: ids kurang/duplikat, locked 423                      | ekstraksi PDF sudah di `PdfExtractionTest.php`                                      |
| Campaign               | `CampaignExtensionTest.php`, `SubscriptionGateTest.php`                                | destroy → tidak tampil di index & profil publik               | campaign berakhir otomatis sesuai tanggal sudah di `CampaignExtensionTest.php`      |
| Penawaran              | `OfferNegotiationTest.php`, `OfferEventTargetingTest.php`                              | —                                                             | tidak diulang; reorder hanya menyentuh event saat offer accepted mengunci proposal  |
| Kolaborasi / pelacakan | `CollaborationTest.php`, `CrossOwnerAccessTest.php`                                    | unduh laporan: tanpa laporan / tanpa file / non-peserta       | pelacakan stage masih memakai fixture yang sama                                     |
| Langganan / pembayaran | `SubscriptionGateTest.php`, `BillingGateTest.php`, `XenditPaymentTest.php`             | —                                                             | webhook idempotensi sudah ada; gateway Xendit nyata tidak dipakai                   |
| Notifikasi             | `AccountAccessTest.php`, `CrossOwnerAccessTest.php`                                    | already-read, read-all, redirect non-JSON, notifikasi asing   | notification class uji sengaja dinamai agar serialisasi stabil                      |
| Laporan akun           | `AccountReviewReportTest.php`, `CrossOwnerAccessTest.php`                              | self-report 403 & `reason` wajib untuk `companies.report`     | laporan `accounts.report` sudah diuji di file lama                                  |
| Pengaturan             | `Settings/ProfileUpdateTest.php`, `Settings/SecurityTest.php`                          | hapus akun ditolak saat masih ada kolaborasi aktif            | password/appearance endpoints Fortify tidak diulang                                 |
| Bantuan / FAQ          | `CollaborationTest.php` (`help.index`)                                                 | —                                                             | konten statis, cakupan cukup dengan role-specific links                             |
| Penanganan error       | `tests/Feature/*` (assertForbidden/NotFound)                                           | JSON hanya saat `expectsJson()`, HTML/redirect sebaliknya     | pesan error UI visual tetap perlu cek manual                                        |

## Tumpang tindih yang disengaja dihindari

- `tests/Feature/CrossOwnerAccessTest.php` menguji IDOR lintas pemilik secara
  menyeluruh. Test Tahap 3 hanya memuat **minimal wrong-owner assertion** pada
  route yang memang belum tersentuh (report file, notifikasi, campaign,
  reorder, refresh). Ini bukan duplikasi matriks IDOR, melainkan pengunci
  bahwa route baru tidak mengabaikan kepemilikan.
- Idempotensi webhook Xendit sudah ada di
  `XenditPaymentTest::test_paid_webhook_activates_premium_once_and_is_idempotent()`.
- TTL pendek/reuse OTP, resend cooldown, dan lock nama EO/perusahaan sudah
  ada di `Auth/EmailVerificationTest.php` dan `IdentityLockTest.php`.

## Yang sengaja tidak diuji otomatis

- Endpoint Fortify bawaan yang tidak dipakai produk (reset password lanjutan,
  konfirmasi 2FA).
- Pengiriman email/SMTP sungguhan, OAuth Google live, dan gateway Xendit live.
- Tampilan/visual Inertia (FAQ, toast, pagination UI) — perlu QA manual.
