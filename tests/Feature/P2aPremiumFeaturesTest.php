<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Models\CompanyProfile;
use App\Models\EoProfile;
use App\Models\Kategori;
use App\Models\PartnerBookmark;
use App\Models\Payment;
use App\Models\Proposal;
use App\Models\SponsorMatch;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Notifications\ProposalViewedNotification;
use App\Services\ExtractionRateLimiter;
use App\Services\ProposalService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * Pengujian Fase P2a:
 * - P2a.0 Status "Menunggu verifikasi pembayaran" saat Status API Midtrans gagal
 * - P2a.1 KF-5.3 Daftar perusahaan pembuka proposal (EO Premium)
 * - P2a.2 KF-8.3 Notifikasi in-app proposal dibuka (EO Premium, deduplikasi 24 jam)
 * - P2a.3 KF-3.3 Cakupan rekomendasi (Reguler 5 vs Premium 24, slot eksplorasi 4-5 tetap jalan)
 * - P2a.4 KF-2.1 Batas ekstraksi PDF lebih longgar untuk Premium (batas global tetap berlaku)
 * - P2a.5 KF-3.5 Bookmark mitra potensial (Premium, tetap tersimpan & terbaca pasca berakhir)
 */
class P2aPremiumFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private Kategori $kategori;

    private Kategori $kategoriLain;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->kategori = Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Acara teknologi dan inovasi.',
        ]);

        $this->kategoriLain = Kategori::create([
            'name' => 'Seni Budaya',
            'deskripsiKategori' => 'Festival seni dan pertunjukan budaya.',
        ]);
    }

    // ------------------------------------------------------------------
    // P2a.0 — Status "Menunggu verifikasi pembayaran"
    // ------------------------------------------------------------------

    public function test_status_api_403_marks_payment_awaiting_verification_and_clears_when_verified(): void
    {
        config([
            'subscription.midtrans.mode' => 'sandbox',
            'subscription.midtrans.server_key' => 'SB-Mid-server-TESTKEY0000000001',
            'subscription.midtrans.signature_secret_key' => 'SB-Mid-sig-SECRET0000000001',
            'subscription.midtrans.verify_with_status_api' => true,
        ]);

        $eo = User::factory()->create();
        $orderId = 'SM-P2A-403-'.$eo->id;

        $payment = Payment::create([
            'user_id' => $eo->id,
            'provider' => 'midtrans',
            'external_id' => $orderId,
            'plan_key' => 'premium_eo',
            'role' => 'eo',
            'amount' => 99_000,
            'currency' => 'IDR',
            'status' => 'pending',
            'expires_at' => now()->addHours(24),
        ]);

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*' => Http::sequence()
                ->push([
                    'status_code' => '403',
                    'status_message' => 'Access denied raw secret body detail',
                ], 403)
                ->push([
                    'order_id' => $orderId,
                    'status_code' => '200',
                    'gross_amount' => '99000.00',
                    'currency' => 'IDR',
                    'transaction_status' => 'settlement',
                    'transaction_id' => 'txn-p2a-403',
                ], 200),
        ]);

        $gross = '99000.00';
        $statusCode = '200';
        $signature = hash('sha512', $orderId.$statusCode.$gross.'SB-Mid-sig-SECRET0000000001');

        // Webhook gagal cek Status API → 503, penanda dicatat, Premium TETAP tidak aktif.
        $this->postJson(route('webhooks.midtrans.notification'), [
            'order_id' => $orderId,
            'status_code' => $statusCode,
            'gross_amount' => $gross,
            'currency' => 'IDR',
            'transaction_status' => 'settlement',
            'transaction_id' => 'txn-p2a-403',
            'signature_key' => $signature,
        ])->assertStatus(503);

        $payment->refresh();
        $this->assertSame('pending', $payment->status);
        $this->assertNotNull($payment->verification_error_at);
        $this->assertSame('HTTP_403', $payment->verification_error_code);
        // Pastikan tidak menyimpan isi respons mentah Midtrans di kolom baru.
        $this->assertStringNotContainsString('raw secret', (string) $payment->verification_error_code);
        $this->assertFalse(app(SubscriptionService::class)->isPremium($eo));

        // Halaman /billing menampilkan "Menunggu verifikasi pembayaran", penjelasan singkat, dan tombol cek status.
        $props = $this->actingAs($eo)
            ->get(route('billing.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $invoice = collect($props['invoices'])->firstWhere('id', $payment->id);
        $this->assertSame('Menunggu verifikasi pembayaran', $invoice['status']);
        $this->assertSame('awaiting_verification', $invoice['status_key']);
        $this->assertTrue($invoice['can_check']);
        $this->assertNotEmpty($invoice['verification_notice']);

        // Klik tombol "Cek status" ketika Status API sudah 200 settlement → penanda dibersihkan & Premium aktif.
        $this->actingAs($eo)
            ->post(route('billing.payments.check', $payment))
            ->assertRedirect();

        $payment->refresh();
        app(SubscriptionService::class)->forget($eo);

        $this->assertSame('paid', $payment->status);
        $this->assertNull($payment->verification_error_at);
        $this->assertNull($payment->verification_error_code);
        $this->assertTrue(app(SubscriptionService::class)->isPremium($eo));

        $afterProps = $this->actingAs($eo)
            ->get(route('billing.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $afterInvoice = collect($afterProps['invoices'])->firstWhere('id', $payment->id);
        $this->assertSame('Lunas', $afterInvoice['status']);
        $this->assertNull($afterInvoice['verification_notice']);
    }

    // ------------------------------------------------------------------
    // P2a.1 (KF-5.3) & P2a.2 (KF-8.3) — Pembuka proposal & notifikasi
    // ------------------------------------------------------------------

    public function test_kf53_regular_eo_sees_only_viewer_count_without_names_while_premium_sees_list(): void
    {
        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo, 'Konferensi Inovasi 2026');

        $companyA = $this->makeCompany('PT Cahaya Nusantara');
        $companyB = $this->makeCompany('PT Sinar Mandiri');

        $trackingA = TrackingPipeline::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $companyA->id,
            'stage' => 'sent',
            'initiatedBy' => 'Event_Organizer',
        ]);

        $trackingB = TrackingPipeline::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $companyB->id,
            'stage' => 'sent',
            'initiatedBy' => 'Event_Organizer',
        ]);

        // Kedua perusahaan membuka proposal.
        $this->actingAs($companyA)->get(route('sponsor.proposals.show', $trackingA))->assertOk();
        $this->actingAs($companyB)->get(route('sponsor.proposals.show', $trackingB))->assertOk();

        // EO Reguler: hanya melihat jumlah pembuka, daftar kosong, dan nama perusahaan tidak bocor di viewers maupun timeline.
        $regProps = $this->actingAs($eo)
            ->get(route('proposals.index', ['selected' => $proposal->idProposal]))
            ->assertOk()
            ->viewData('page')['props']['selectedProposal'];

        $this->assertSame(2, $regProps['viewers']['count']);
        $this->assertTrue($regProps['viewers']['locked']);
        $this->assertSame([], $regProps['viewers']['items']);

        $viewTimeline = collect($regProps['timeline'])->where('label', 'Proposal dibuka');
        $this->assertCount(2, $viewTimeline);
        foreach ($viewTimeline as $entry) {
            $this->assertStringNotContainsString('PT Cahaya Nusantara', $entry['description']);
            $this->assertStringNotContainsString('PT Sinar Mandiri', $entry['description']);
        }

        // Upgrade EO ke Premium: daftar nama perusahaan + tautan profil publik + waktu terakhir tampil.
        app(SubscriptionService::class)->grant($eo);

        $premProps = $this->actingAs($eo)
            ->get(route('proposals.index', ['selected' => $proposal->idProposal]))
            ->assertOk()
            ->viewData('page')['props']['selectedProposal'];

        $this->assertSame(2, $premProps['viewers']['count']);
        $this->assertFalse($premProps['viewers']['locked']);
        $this->assertCount(2, $premProps['viewers']['items']);

        $names = collect($premProps['viewers']['items'])->pluck('name')->all();
        $this->assertContains('PT Cahaya Nusantara', $names);
        $this->assertContains('PT Sinar Mandiri', $names);

        $itemA = collect($premProps['viewers']['items'])->firstWhere('company_id', $companyA->id);
        $this->assertSame(route('companies.show', $companyA->id), $itemA['profile_url']);
        $this->assertNotEmpty($itemA['viewed_at']);
    }

    public function test_kf83_proposal_viewed_notification_is_database_only_deduplicated_24h_and_premium_only(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 15, 9, 0, 0, 'Asia/Jakarta')->utc());

        try {
            // 1. EO Reguler TIDAK menerima notifikasi.
            $regularEo = User::factory()->create();
            $regularProposal = $this->makeProposal($regularEo, 'Festival Reguler');
            $company = $this->makeCompany('PT Mitra Utama');

            $trackingRegular = TrackingPipeline::create([
                'idProposal' => $regularProposal->idProposal,
                'company_user_id' => $company->id,
                'stage' => 'sent',
                'initiatedBy' => 'Event_Organizer',
            ]);

            $this->actingAs($company)->get(route('sponsor.proposals.show', $trackingRegular))->assertOk();
            $this->assertSame(0, $regularEo->notifications()->count());

            // 2. EO Premium (termasuk akun data_origin=dummy) menerima notifikasi in-app (database only).
            $premiumEo = User::factory()->create(['data_origin' => 'dummy']);
            app(SubscriptionService::class)->grant($premiumEo);
            $premiumProposal = $this->makeProposal($premiumEo, 'Summit Teknologi');
            $dummyCompany = $this->makeCompany('PT Dummy Mitra', ['data_origin' => 'dummy']);

            $trackingPremium = TrackingPipeline::create([
                'idProposal' => $premiumProposal->idProposal,
                'company_user_id' => $dummyCompany->id,
                'stage' => 'sent',
                'initiatedBy' => 'Event_Organizer',
            ]);

            $this->actingAs($dummyCompany)->get(route('sponsor.proposals.show', $trackingPremium))->assertOk();

            $this->assertSame(1, $premiumEo->notifications()->where('type', ProposalViewedNotification::class)->count());

            // Verifikasi channel notifikasi hanya database (bukan mail).
            $notifInstance = new ProposalViewedNotification($premiumProposal->idProposal, $dummyCompany->id, 'PT Dummy Mitra', 'Summit Teknologi');
            $this->assertSame(['database'], $notifInstance->via($premiumEo));

            // 3. Pemilik membuka sendiri tidak memicu notifikasi tambahan.
            app(ProposalService::class)->recordCompanyView($premiumProposal, $premiumEo);
            $this->assertSame(1, $premiumEo->notifications()->where('type', ProposalViewedNotification::class)->count());

            // 4. Deduplikasi: perusahaan sama membuka lagi 10 jam kemudian → tetap 1 notifikasi.
            Carbon::setTestNow(Carbon::create(2026, 12, 15, 19, 0, 0, 'Asia/Jakarta')->utc());
            $this->actingAs($dummyCompany)->get(route('sponsor.proposals.show', $trackingPremium))->assertOk();
            $this->assertSame(1, $premiumEo->notifications()->where('type', ProposalViewedNotification::class)->count());

            // 5. Perusahaan berbeda dalam 24 jam → memicu notifikasi baru (total 2).
            $otherCompany = $this->makeCompany('PT Mitra Kedua');
            $trackingOther = TrackingPipeline::create([
                'idProposal' => $premiumProposal->idProposal,
                'company_user_id' => $otherCompany->id,
                'stage' => 'sent',
                'initiatedBy' => 'Event_Organizer',
            ]);
            $this->actingAs($otherCompany)->get(route('sponsor.proposals.show', $trackingOther))->assertOk();
            $this->assertSame(2, $premiumEo->notifications()->where('type', ProposalViewedNotification::class)->count());

            // 6. Setelah lewat 24 jam sejak notifikasi pertama, perusahaan pertama membuka lagi → kirim notifikasi baru (total 3).
            Carbon::setTestNow(Carbon::create(2026, 12, 16, 9, 1, 0, 'Asia/Jakarta')->utc());
            $this->actingAs($dummyCompany)->get(route('sponsor.proposals.show', $trackingPremium))->assertOk();
            $this->assertSame(3, $premiumEo->notifications()->where('type', ProposalViewedNotification::class)->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    // ------------------------------------------------------------------
    // P2a.3 (KF-3.3) — Cakupan rekomendasi & slot eksplorasi posisi 4-5
    // ------------------------------------------------------------------

    public function test_kf33_recommendation_scope_limits_regular_to_5_preserves_exploration_slots_and_unlocks_for_premium(): void
    {
        config([
            'subscription.recommendation_limits.regular' => 5,
            'subscription.recommendation_limits.premium' => 24,
            'recommendation_ai.ranking.enabled' => true,
            'recommendation_ai.exploration.positions' => [4, 5],
        ]);

        // --- Arah EO -> Perusahaan ---
        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo, 'Pekan Sains Nasional');

        $companies = [];
        for ($i = 1; $i <= 8; $i++) {
            $companies[$i] = $this->makeCompany(sprintf('PT Sponsor %02d', $i));
        }

        // Bangun baris rule-based dengan input_hash valid dulu, lalu isi skor AI & slot eksplorasi.
        $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk();

        foreach ($companies as $i => $company) {
            SponsorMatch::query()
                ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
                ->where('idProposal', $proposal->idProposal)
                ->where('company_user_id', $company->id)
                ->update([
                    'score' => 90 - ($i * 5),
                    'ai_status' => 'ok',
                    'ai_model' => 'gemini-3.8-flash',
                    'ai_relevance' => 80,
                    'ai_confidence' => 0.9,
                    'ai_bonus' => 0,
                    'ai_final_score' => 90 - ($i * 5),
                    // Kandidat ke-7 & ke-8 menjadi slot eksplorasi (posisi 4 dan 5).
                    'ai_exploration' => in_array($i, [7, 8], true),
                    'ai_list_position' => $i === 7 ? 4 : ($i === 8 ? 5 : null),
                ]);
        }

        // EO Reguler: hanya 5 hasil, total_available=8, has_more_for_premium=true, page=2 kosong.
        $regPage1 = $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame(5, $regPage1['recommendations']['total']);
        $this->assertCount(5, $regPage1['recommendations']['data']);
        $this->assertTrue($regPage1['recommendation_scope']['is_limited']);
        $this->assertTrue($regPage1['recommendation_scope']['has_more_for_premium']);
        $this->assertSame(8, $regPage1['recommendation_scope']['total_available']);
        // Slot eksplorasi (posisi 4 dan 5, indeks 3 dan 4) tetap tampil untuk EO Reguler!
        $this->assertSame($companies[7]->id, $regPage1['recommendations']['data'][3]['company_id']);
        $this->assertSame($companies[8]->id, $regPage1['recommendations']['data'][4]['company_id']);

        $regPage2 = $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal, 'page' => 2]))
            ->assertOk()
            ->viewData('page')['props'];
        $this->assertCount(0, $regPage2['recommendations']['data']);

        // EO Premium: seluruh 8 hasil tersedia.
        app(SubscriptionService::class)->grant($eo);
        $premPage = $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame(8, $premPage['recommendations']['total']);
        $this->assertFalse($premPage['recommendation_scope']['has_more_for_premium']);
    }

    public function test_kf33_company_recommendation_scope_limits_regular_to_5_preserves_exploration_slots_and_unlocks_for_premium(): void
    {
        config([
            'subscription.recommendation_limits.regular' => 5,
            'subscription.recommendation_limits.premium' => 24,
            'recommendation_ai.ranking.enabled' => true,
            'recommendation_ai.exploration.positions' => [4, 5],
        ]);

        // --- Arah Perusahaan -> EO ---
        $company = $this->makeCompany('PT Pencari Event');
        $proposals = [];
        for ($i = 1; $i <= 8; $i++) {
            $owner = User::factory()->create();
            $proposals[$i] = $this->makeProposal($owner, sprintf('Event Inovasi %02d', $i));
        }

        // Bangun baris rule-based dengan input_hash valid dulu, lalu isi skor AI & slot eksplorasi.
        $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk();

        foreach ($proposals as $i => $prop) {
            SponsorMatch::query()
                ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
                ->where('idProposal', $prop->idProposal)
                ->where('company_user_id', $company->id)
                ->update([
                    'score' => 90 - ($i * 5),
                    'ai_status' => 'ok',
                    'ai_model' => 'gemini-3.8-flash',
                    'ai_relevance' => 82,
                    'ai_confidence' => 0.9,
                    'ai_bonus' => 0,
                    'ai_final_score' => 90 - ($i * 5),
                    'ai_exploration' => in_array($i, [7, 8], true),
                    'ai_list_position' => $i === 7 ? 4 : ($i === 8 ? 5 : null),
                ]);
        }

        // Perusahaan Reguler: hanya 5 hasil, slot eksplorasi posisi 4 & 5 tetap tampil.
        $compReg = $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame(5, $compReg['recommendations']['total']);
        $this->assertCount(5, $compReg['recommendations']['data']);
        $this->assertTrue($compReg['recommendation_scope']['has_more_for_premium']);
        $this->assertSame(8, $compReg['recommendation_scope']['total_available']);
        $this->assertSame($proposals[7]->idProposal, $compReg['recommendations']['data'][3]['proposal_id']);
        $this->assertSame($proposals[8]->idProposal, $compReg['recommendations']['data'][4]['proposal_id']);

        // Perusahaan Premium: seluruh 8 hasil tampil.
        app(SubscriptionService::class)->grant($company);
        $compPrem = $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame(8, $compPrem['recommendations']['total']);
        $this->assertFalse($compPrem['recommendation_scope']['has_more_for_premium']);
    }

    // ------------------------------------------------------------------
    // P2a.4 (KF-2.1) — Batas ekstraksi PDF lebih longgar untuk Premium
    // ------------------------------------------------------------------

    public function test_kf21_extraction_rate_limiter_gives_premium_3x_per_user_limit_while_enforcing_global_limit(): void
    {
        Cache::flush();

        config([
            'extraction.rate_limit.per_user' => 2,
            'extraction.rate_limit.premium_per_user_multiplier' => 3,
            'extraction.rate_limit.premium_per_user' => null,
            'extraction.rate_limit.global_daily' => 50,
        ]);

        $limiter = app(ExtractionRateLimiter::class);

        $regular = User::factory()->create();
        $premium = User::factory()->create();
        app(SubscriptionService::class)->grant($premium);

        $this->assertSame(2, $limiter->perUserLimit($regular));
        $this->assertSame(6, $limiter->perUserLimit($premium));

        // Reguler: 2 kali berhasil, ke-3 ditolak RATE_LIMIT_USER.
        $limiter->assertAllowed($regular);
        $limiter->assertAllowed($regular);

        try {
            $limiter->assertAllowed($regular);
            $this->fail('Akun Reguler seharusnya terkena RATE_LIMIT_USER pada panggilan ke-3.');
        } catch (RuntimeException $e) {
            $this->assertSame('RATE_LIMIT_USER', $e->getMessage());
        }

        // Premium: 6 kali berhasil (3x), ke-7 ditolak RATE_LIMIT_USER (bukan tanpa batas).
        for ($i = 0; $i < 6; $i++) {
            $limiter->assertAllowed($premium);
        }

        try {
            $limiter->assertAllowed($premium);
            $this->fail('Akun Premium seharusnya terkena RATE_LIMIT_USER pada panggilan ke-7.');
        } catch (RuntimeException $e) {
            $this->assertSame('RATE_LIMIT_USER', $e->getMessage());
        }

        // Batas global harian tetap berlaku untuk akun Premium.
        Cache::flush();
        config(['extraction.rate_limit.global_daily' => 4]);

        for ($i = 0; $i < 4; $i++) {
            $limiter->assertAllowed($premium);
        }

        try {
            $limiter->assertAllowed($premium);
            $this->fail('Akun Premium harus tetap dibatasi oleh RATE_LIMIT_GLOBAL.');
        } catch (RuntimeException $e) {
            $this->assertSame('RATE_LIMIT_GLOBAL', $e->getMessage());
        }
    }

    // ------------------------------------------------------------------
    // P2a.5 (KF-3.5) — Bookmark mitra potensial (Premium)
    // ------------------------------------------------------------------

    public function test_kf35_partner_bookmarks_require_premium_reject_invalid_targets_and_remain_viewable_after_expiry(): void
    {
        $eo = User::factory()->create();
        $companyA = $this->makeCompany('PT Favorit Satu');
        $companyB = $this->makeCompany('PT Favorit Dua');
        $admin = User::factory()->admin()->create();
        $suspendedCompany = $this->makeCompany('PT Tersuspensi', [
            'account_status' => AccountStatus::Suspended,
        ]);

        // 1. EO Reguler ditolak 403 di backend saat mencoba bookmark.
        $this->actingAs($eo)
            ->post(route('bookmarks.store'), ['target_user_id' => $companyA->id])
            ->assertForbidden();
        $this->assertDatabaseCount('partner_bookmarks', 0);

        // 2. EO Premium dapat menyimpan mitra + catatan.
        $subscription = app(SubscriptionService::class)->grant($eo);

        $this->actingAs($eo)
            ->post(route('bookmarks.store'), [
                'target_user_id' => $companyA->id,
                'note' => 'Prioritas hubungi bulan depan.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('partner_bookmarks', [
            'user_id' => $eo->id,
            'target_user_id' => $companyA->id,
            'note' => 'Prioritas hubungi bulan depan.',
        ]);

        // Profil publik perusahaan menampilkan is_bookmarked=true.
        $profileProps = $this->actingAs($eo)
            ->get(route('companies.show', $companyA->id))
            ->assertOk()
            ->viewData('page')['props'];
        $this->assertTrue($profileProps['company']['is_bookmarked']);

        // 3. Validasi target terlarang: diri sendiri, admin, akun tersuspensi ditolak 422.
        $this->actingAs($eo)
            ->post(route('bookmarks.store'), ['target_user_id' => $eo->id])
            ->assertSessionHasErrors('target_user_id');

        $this->actingAs($eo)
            ->post(route('bookmarks.store'), ['target_user_id' => $admin->id])
            ->assertSessionHasErrors('target_user_id');

        $this->actingAs($eo)
            ->post(route('bookmarks.store'), ['target_user_id' => $suspendedCompany->id])
            ->assertSessionHasErrors('target_user_id');

        // 4. Setelah Premium berakhir: data tetap tersimpan & daftar tetap bisa dilihat, tapi tidak bisa menambah baru.
        $subscription->update(['ends_at' => now()->subMinute()]);
        app(SubscriptionService::class)->forget($eo);

        $this->assertFalse(app(SubscriptionService::class)->isPremium($eo));

        $listProps = $this->actingAs($eo)
            ->get(route('bookmarks.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertFalse($listProps['can_add_bookmark']);
        $this->assertCount(1, $listProps['bookmarks']);
        $this->assertSame($companyA->id, $listProps['bookmarks'][0]['target_user_id']);

        // Menambah mitra baru ditolak 403.
        $this->actingAs($eo)
            ->post(route('bookmarks.store'), ['target_user_id' => $companyB->id])
            ->assertForbidden();

        $this->assertSame(1, PartnerBookmark::where('user_id', $eo->id)->count());

        // Menghapus bookmark lama tetap diperbolehkan.
        $this->actingAs($eo)
            ->delete(route('bookmarks.destroy', $companyA->id))
            ->assertRedirect();

        $this->assertDatabaseCount('partner_bookmarks', 0);

        // 5. Perusahaan Premium juga bisa bookmark EO.
        app(SubscriptionService::class)->grant($companyA);
        EoProfile::firstOrCreate(
            ['idUser' => $eo->id],
            ['eo_name' => 'Komunitas Kreatif EO', 'eo_field' => 'Teknologi'],
        );

        $this->actingAs($companyA)
            ->post(route('bookmarks.store'), ['target_user_id' => $eo->id])
            ->assertRedirect();

        $eoProfileProps = $this->actingAs($companyA)
            ->get(route('accounts.show', $eo->id))
            ->assertOk()
            ->viewData('page')['props'];
        $this->assertTrue($eoProfileProps['account']['is_bookmarked']);
    }

    private function makeProposal(User $eo, string $title): Proposal
    {
        return Proposal::create([
            'idUser' => $eo->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => $title,
            'desctiption' => 'Deskripsi singkat kegiatan edukatif dan kolaboratif.',
            'target_audience' => 'Mahasiswa dan profesional muda.',
            'location' => 'Jakarta',
            'needType' => 'Dana',
            'budgetMin' => 10_000_000,
            'budgetMax' => 30_000_000,
            'benefits' => 'Logo di panggung utama dan media publikasi.',
            'start_date' => now()->addDays(30)->toDateString(),
            'end_date' => now()->addDays(32)->toDateString(),
            'file_path' => 'proposals/dokumen-acara.pdf',
            'status' => 'published',
        ]);
    }

    /**
     * @param  array<string, mixed>  $userOverrides
     */
    private function makeCompany(string $companyName, array $userOverrides = []): User
    {
        $company = User::factory()->company()->create($userOverrides);

        $profile = CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => $companyName,
            'industry' => 'Teknologi',
            'description' => 'Perusahaan sponsor kegiatan teknologi.',
            'campaign_Target' => 'Mahasiswa dan komunitas digital.',
            'sponsorship_min' => 5_000_000,
            'sponsorship_max' => 50_000_000,
        ]);

        $profile->categories()->sync([$this->kategori->idKategori]);

        return $company;
    }
}
