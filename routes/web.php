<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AccountStatusController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\ReportController as AdminReportController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\CollaborationController;
use App\Http\Controllers\CompanyCampaignController;
use App\Http\Controllers\CompanyProfileController;
use App\Http\Controllers\CompanyRecommendationController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FollowUpMuteController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\MidtransWebhookController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OfferController;
use App\Http\Controllers\OtpController;
use App\Http\Controllers\PartnerBookmarkController;
use App\Http\Controllers\ProposalController;
use App\Http\Controllers\ProposalEventController;
use App\Http\Controllers\ReportEvidenceController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\SavedFilterController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SponsorRecommendationController;
use App\Http\Controllers\VerificationController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Laravel\Fortify\Http\Controllers\RegisteredUserController;

Route::get('/', fn () => Inertia::render('landing/Index'))->name('home');

/*
|--------------------------------------------------------------------------
| Webhook Midtrans (sumber kebenaran pembayaran)
|--------------------------------------------------------------------------
| SENGAJA di luar auth, verified, dan middleware status akun. CSRF hanya
| dikecualikan untuk route ini (bootstrap/app.php); signature diverifikasi
| webhook controller dengan hash_equals memakai signature secret.
*/
Route::post('webhooks/midtrans/notification', [MidtransWebhookController::class, 'notification'])
    ->name('webhooks.midtrans.notification');

/*
|--------------------------------------------------------------------------
| Pendaftaran per peran (Blok A)
|--------------------------------------------------------------------------
| Alur: pengguna memilih peran di /register, lalu diarahkan ke form yang
| sesuai. Keduanya memakai controller Fortify yang sama (RegisteredUserController)
| agar Inertia merender halaman sesuai nama route (lihat FortifyServiceProvider).
| Form di setiap halaman tetap POST ke route `register.store` (/register).
*/
Route::middleware('guest')->group(function () {
    Route::get('register/eo', [RegisteredUserController::class, 'create'])
        ->name('register.eo');

    Route::get('register/perusahaan', [RegisteredUserController::class, 'create'])
        ->name('register.perusahaan');
});

/*
|--------------------------------------------------------------------------
| Grup A — semua status akun
|--------------------------------------------------------------------------
| Hanya butuh login. Halaman status wajib bisa dibuka suspended & banned
| (tanpa middleware status), dan Pusat Bantuan tetap terbuka untuk semua.
| Logout ditangani Fortify di luar grup ini.
*/
Route::middleware('auth')->group(function () {
    Route::get('account/status', [AccountStatusController::class, 'show'])
        ->name('account.status');

    Route::get('bantuan', [HelpController::class, 'index'])
        ->name('help.index');

    // Bukti laporan: hanya pengunggah dan admin (dicek Policy di controller).
    // Ditaruh di grup auth agar pelapor tetap bisa mengunduh buktinya sendiri.
    Route::get('reports/evidences/{evidence}', [ReportEvidenceController::class, 'show'])
        ->name('reports.evidences.show');

    /*
    |----------------------------------------------------------------------
    | Verifikasi Kode OTP
    |----------------------------------------------------------------------
    | Middleware 'auth' saja — TAPI 'verified', karena user yang belum
    | verifikasi email justru HARUS bisa membuka halaman ini.
    */
    Route::get('verify-otp', [OtpController::class, 'show'])
        ->middleware('throttle:10,1')
        ->name('otp.show');

    Route::post('verify-otp/send', [OtpController::class, 'send'])
        ->middleware('throttle:6,1')
        ->name('otp.send');

    Route::post('verify-otp/verify', [OtpController::class, 'verify'])
        ->middleware('throttle:10,1')
        ->name('otp.verify');
});

/*
|--------------------------------------------------------------------------
| Grup B1 — semua akun non-banned (suspended boleh)
|--------------------------------------------------------------------------
| Suspended hanya boleh: status, baca notifikasi, ganti password,
| appearance, bantuan, logout. Banned tidak boleh membuka grup ini.
*/
Route::middleware(['auth', 'verified:otp.show', 'account.not-banned'])->group(function () {
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'markAsRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead'])->name('notifications.read-all');
});

/*
|--------------------------------------------------------------------------
| Grup B2 — akun aktif non-banned (suspended TIDAK boleh)
|--------------------------------------------------------------------------
| Verifikasi, edit profil, edit profil perusahaan, dan billing.
| Suspended ditutup dari edit profil/perusahaan dan pembelian billing.
*/
Route::middleware(['auth', 'verified:otp.show', 'account.not-banned', 'account.active'])->group(function () {
    Route::get('verification', [VerificationController::class, 'show'])
        ->name('verification.pending');
    Route::post('verification', [VerificationController::class, 'submit'])
        ->name('verification.submit');
    Route::get('verification/submissions/{submission}/documents/{document}', [VerificationController::class, 'document'])
        ->name('verification.documents.show');

    /*
    |----------------------------------------------------------------------
    | Profil perusahaan (identitas)
    |----------------------------------------------------------------------
    | Harus bisa dibuka akun yang belum terverifikasi agar identitas bisa
    | dilengkapi/diperbaiki. Field identitas tetap dikunci di FormRequest
    | saat status `verified`/`pending`.
    */
    Route::get('company/profile', [CompanyProfileController::class, 'edit'])
        ->name('company.profile.edit');

    Route::patch('company/profile', [CompanyProfileController::class, 'update'])
        ->name('company.profile.update');

    /*
    |----------------------------------------------------------------------
    | Langganan & pembayaran (halaman tampilan)
    |----------------------------------------------------------------------
    | Riwayat/pembelian ditutup untuk suspended. Endpoint pembelian baru
    | (saat ada) wajib memeriksa `canUseMainFeatures()` di backend.
    */
    Route::get('billing', [BillingController::class, 'index'])
        ->name('billing.index');

    // Redirect dari Midtrans hanya menampilkan pesan "diproses".
    Route::get('billing/payment/callback', [BillingController::class, 'paymentCallback'])
        ->name('billing.payment.callback');

    Route::post('billing/subscribe', [BillingController::class, 'subscribe'])
        ->middleware('throttle:6,1')
        ->name('billing.subscribe');

    Route::post('billing/payments/{payment}/check', [BillingController::class, 'checkPayment'])
        ->middleware('throttle:10,1')
        ->name('billing.payments.check');
});

/*
|--------------------------------------------------------------------------
| Dashboard
|--------------------------------------------------------------------------
| Diletakkan di luar Grup C agar admin bisa dialihkan ke dashboard admin
| dan akun non-aktif/non-verified diarahkan ke halaman status/verifikasi
| oleh controller, tanpa ditolak 403.
*/
Route::middleware(['auth', 'verified:otp.show'])->group(function () {
    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');
});

/*
|--------------------------------------------------------------------------
| Grup C — fitur utama (Event Organizer & Perusahaan)
|--------------------------------------------------------------------------
| Wajib: email terverifikasi, bukan admin, akun active.
| Akun EO wajib verified. Akun perusahaan yang belum verified hanya boleh
| MEMBACA (GET/HEAD) sampai admin menyetujui verifikasi; aksi tulis diblokir
| oleh middleware `account.verified`.
| Admin TIDAK boleh memakai fitur milik EO/Perusahaan.
*/
Route::middleware([
    'auth',
    'verified:otp.show',
    'not-admin',
    'account.active',
    'account.verified',
])->group(function () {
    /*
    |----------------------------------------------------------------------
    | Negosiasi penawaran (EO & Perusahaan)
    |----------------------------------------------------------------------
    */
    Route::get('offers', [OfferController::class, 'index'])
        ->name('offers.index');

    Route::post('offers/{offer}/respond', [OfferController::class, 'respond'])
        ->name('offers.respond');

    Route::get('/search', [SearchController::class, 'index'])->name('search');

    /*
    |----------------------------------------------------------------------
    | Mitra Tersimpan / Bookmark (KF-3.5, Premium untuk menambah baru)
    |----------------------------------------------------------------------
    */
    Route::get('bookmarks', [PartnerBookmarkController::class, 'index'])
        ->name('bookmarks.index');
    Route::post('bookmarks', [PartnerBookmarkController::class, 'store'])
        ->name('bookmarks.store');
    Route::patch('bookmarks/{bookmark}', [PartnerBookmarkController::class, 'update'])
        ->name('bookmarks.update');
    Route::delete('bookmarks/{targetUserId}', [PartnerBookmarkController::class, 'destroy'])
        ->whereNumber('targetUserId')
        ->name('bookmarks.destroy');

    /*
    |----------------------------------------------------------------------
    | Filter Lanjutan Tersimpan (KF-3.4, Premium untuk simpan/pakai)
    |----------------------------------------------------------------------
    */
    Route::get('saved-filters', [SavedFilterController::class, 'index'])
        ->name('saved-filters.index');
    Route::post('saved-filters', [SavedFilterController::class, 'store'])
        ->name('saved-filters.store');
    Route::delete('saved-filters/{savedFilter}', [SavedFilterController::class, 'destroy'])
        ->name('saved-filters.destroy');

    /*
    |----------------------------------------------------------------------
    | Kontrol Bisu Follow-up Otomatis (KF-8.5, semua perusahaan)
    |----------------------------------------------------------------------
    */
    Route::post('followup-mutes/{eoUser}', [FollowUpMuteController::class, 'store'])
        ->name('followup-mutes.store');
    Route::delete('followup-mutes/{eoUser}', [FollowUpMuteController::class, 'destroy'])
        ->name('followup-mutes.destroy');

    /*
    |----------------------------------------------------------------------
    | Profil akun publik
    |----------------------------------------------------------------------
    */
    Route::get('accounts/{user}', [AccountController::class, 'show'])
        ->name('accounts.show');
    Route::post('accounts/{user}/reviews', [AccountController::class, 'review'])
        ->name('accounts.reviews.store');
    Route::post('accounts/{user}/report', [AccountController::class, 'report'])
        ->name('accounts.report');

    /*
    |----------------------------------------------------------------------
    | Riwayat kolaborasi (EO & Perusahaan)
    |----------------------------------------------------------------------
    */
    Route::get('collaborations', [CollaborationController::class, 'index'])
        ->name('collaborations.index');
    Route::get('reviews', [ReviewController::class, 'index'])
        ->name('reviews.index');
    Route::post('collaborations/{tracking}/report', [CollaborationController::class, 'report'])
        ->name('collaborations.report');
    Route::get('collaborations/{tracking}/report-file', [CollaborationController::class, 'downloadReport'])
        ->name('collaborations.report.download');
    Route::post('collaborations/{tracking}/feedback', [CollaborationController::class, 'feedback'])
        ->name('collaborations.feedback');
    Route::post('collaborations/{tracking}/review', [CollaborationController::class, 'review'])
        ->name('collaborations.review');

    /*
    |----------------------------------------------------------------------
    | Halaman "Proposal Saya" (Event Organizer)
    |----------------------------------------------------------------------
    */
    Route::get('proposals', [ProposalController::class, 'index'])
        ->name('proposals.index');

    Route::post('proposals', [ProposalController::class, 'store'])
        ->name('proposals.store');

    // Ekstraksi isi PDF → isi form otomatis (sebelum route dengan parameter).
    Route::post('proposals/ekstrak', [ProposalController::class, 'extract'])
        ->name('proposals.ekstrak');

    // Rangkaian acara: CRUD biasa, TANPA token. Dikunci setelah deal/accepted.
    Route::get('proposals/{proposal}/events', [ProposalEventController::class, 'index'])
        ->name('proposals.events.index');

    Route::post('proposals/{proposal}/events', [ProposalEventController::class, 'store'])
        ->name('proposals.events.store');

    Route::post('proposals/{proposal}/events/reorder', [ProposalEventController::class, 'reorder'])
        ->name('proposals.events.reorder');

    Route::patch('proposals/{proposal}/events/{event}', [ProposalEventController::class, 'update'])
        ->name('proposals.events.update');

    Route::delete('proposals/{proposal}/events/{event}', [ProposalEventController::class, 'destroy'])
        ->name('proposals.events.destroy');

    Route::post('proposals/{proposal}/publish', [ProposalController::class, 'publish'])
        ->name('proposals.publish');

    Route::get('proposals/{proposal}/send', [ProposalController::class, 'showSendForm'])
        ->name('proposals.send');

    Route::post('proposals/{proposal}/send', [ProposalController::class, 'send'])
        ->name('proposals.send.store');

    Route::get('proposals/{proposal}/dokumen', [ProposalController::class, 'download'])
        ->name('proposals.dokumen');

    Route::delete('proposals/{proposal}', [ProposalController::class, 'destroy'])
        ->name('proposals.destroy');

    Route::post('proposals/{tracking}/tindak-lanjut', [ProposalController::class, 'followUp'])
        ->name('proposals.tindak-lanjut');

    /*
    |----------------------------------------------------------------------
    | Rekomendasi Sponsor (Event Organizer)
    |----------------------------------------------------------------------
    */
    Route::get('recommendations', [SponsorRecommendationController::class, 'index'])
        ->name('recommendations.index');

    Route::post('recommendations/refresh', [SponsorRecommendationController::class, 'refresh'])
        ->name('recommendations.refresh');

    /*
    |----------------------------------------------------------------------
    | Profil & campaign perusahaan
    |----------------------------------------------------------------------
    */
    Route::get('companies/{company}', [CompanyProfileController::class, 'show'])
        ->name('companies.show');
    Route::post('companies/{company}/reviews', [CompanyProfileController::class, 'review'])
        ->name('companies.reviews.store');
    Route::post('companies/{company}/report', [CompanyProfileController::class, 'report'])
        ->name('companies.report');
    Route::post('campaigns/{campaign}/view', [CompanyProfileController::class, 'recordCampaignView'])
        ->name('campaigns.view');

    Route::prefix('company')->name('company.')->group(function () {
        Route::get('campaigns', [CompanyCampaignController::class, 'index'])
            ->name('campaigns.index');

        // Ekstraksi PDF campaign → isi form. Harus di atas route {campaign}.
        Route::post('campaigns/ekstrak', [CompanyCampaignController::class, 'extract'])
            ->name('campaigns.ekstrak');

        Route::post('campaigns', [CompanyCampaignController::class, 'store'])
            ->name('campaigns.store');

        Route::patch('campaigns/{campaign}', [CompanyCampaignController::class, 'update'])
            ->name('campaigns.update');

        Route::post('campaigns/{campaign}/status', [CompanyCampaignController::class, 'updateStatus'])
            ->name('campaigns.status');

        Route::delete('campaigns/{campaign}', [CompanyCampaignController::class, 'destroy'])
            ->name('campaigns.destroy');

        /*
        |------------------------------------------------------------------
        | Rekomendasi proposal EO untuk perusahaan
        |------------------------------------------------------------------
        */
        Route::get('recommendations', [CompanyRecommendationController::class, 'index'])
            ->name('recommendations.index');

        Route::post('recommendations/refresh', [CompanyRecommendationController::class, 'refresh'])
            ->name('recommendations.refresh');

        Route::post('recommendations/{proposal}/view', [CompanyRecommendationController::class, 'recordView'])
            ->name('recommendations.view');

        Route::post('recommendations/{proposal}/interest', [CompanyRecommendationController::class, 'interest'])
            ->name('recommendations.interest');
    });
});

/*
|--------------------------------------------------------------------------
| Halaman Sponsor (Perusahaan)
|--------------------------------------------------------------------------
*/
Route::middleware([
    'auth',
    'verified:otp.show',
    'not-admin',
    'account.active',
    'account.verified',
])->prefix('sponsor')->name('sponsor.')->group(function () {
    Route::get('proposals', [App\Http\Controllers\Sponsor\ProposalController::class, 'index'])->name('proposals.index');
    Route::get('proposals/{tracking}', [App\Http\Controllers\Sponsor\ProposalController::class, 'show'])->name('proposals.show');
    Route::post('proposals/{tracking}/offer', [App\Http\Controllers\Sponsor\ProposalController::class, 'offer'])->name('proposals.offer');
    Route::post('proposals/{tracking}/respond', [App\Http\Controllers\Sponsor\ProposalController::class, 'respond'])->name('proposals.respond');
    Route::post('proposals/{tracking}/bukti', [App\Http\Controllers\Sponsor\ProposalController::class, 'uploadProof'])->name('proposals.proof.store');
    Route::get('proposals/{tracking}/bukti', [App\Http\Controllers\Sponsor\ProposalController::class, 'downloadProof'])->name('proposals.proof.show');
    Route::get('proposals/{proposal}/dokumen', [App\Http\Controllers\Sponsor\ProposalController::class, 'download'])->name('proposals.dokumen');
});

/*
|--------------------------------------------------------------------------
| Admin
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'verified:otp.show', 'admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('dashboard', [AdminDashboardController::class, 'index'])->name('dashboard');
        Route::get('users', [AdminUserController::class, 'index'])->name('users.index');
        Route::get('verifications', [App\Http\Controllers\Admin\VerificationController::class, 'index'])->name('verifications.index');
        Route::get('verifications/{submission}', [App\Http\Controllers\Admin\VerificationController::class, 'show'])->name('verifications.show');
        Route::post('verifications/{submission}/review', [App\Http\Controllers\Admin\VerificationController::class, 'review'])->name('verifications.review');
        Route::get('verifications/{submission}/documents/{document}', [App\Http\Controllers\Admin\VerificationController::class, 'document'])->name('verifications.documents.show');
        Route::post('verifications/{submission}/reveal-number', [App\Http\Controllers\Admin\VerificationController::class, 'revealNumber'])->name('verifications.reveal-number');

        // Moderasi laporan akun (Tahap A).
        Route::get('reports', [AdminReportController::class, 'index'])->name('reports.index');
        Route::get('reports/{report}', [AdminReportController::class, 'show'])->name('reports.show');
        Route::post('reports/{report}/under-review', [AdminReportController::class, 'markUnderReview'])->name('reports.under-review');
        Route::post('reports/{report}/close', [AdminReportController::class, 'closeNoAction'])->name('reports.close');
        Route::post('reports/{report}/warn', [AdminReportController::class, 'warn'])->name('reports.warn');
        Route::post('reports/{report}/suspend', [AdminReportController::class, 'suspend'])->name('reports.suspend');
        Route::post('reports/{report}/ban', [AdminReportController::class, 'ban'])->name('reports.ban');
        Route::post('reports/{report}/lift', [AdminReportController::class, 'liftSanction'])->name('reports.lift');
        Route::post('reports/{report}/reopen', [AdminReportController::class, 'reopen'])->name('reports.reopen');
    });

require __DIR__.'/settings.php';
