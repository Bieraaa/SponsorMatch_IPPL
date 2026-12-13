<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignViewLog;
use App\Models\CompanyProfile;
use App\Models\EoProfile;
use App\Models\Kategori;
use App\Models\ProactiveMatchNotificationLog;
use App\Models\Proposal;
use App\Models\ProposalViewLog;
use App\Models\SavedFilter;
use App\Models\SponsorMatch;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Notifications\AutoFollowUpNotification;
use App\Notifications\ProactiveMatchNotification;
use App\Notifications\ProposalViewedNotification;
use App\Services\CompanyMatchingService;
use App\Services\SubscriptionService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Pengujian Fase P2b (fitur Premium tahap 2):
 * - P2b.0 Penyatuan ProposalService::recordCompanyView() di semua jalur detail proposal
 * - P2b.1 KF-5.4 Insight pembuka campaign & pengirim proposal (Perusahaan Premium)
 * - P2b.2 KF-8.2 Notifikasi proaktif match baru (Perusahaan Premium, anti-spam)
 * - P2b.3 KF-3.4 Filter lanjutan multi-kriteria & filter tersimpan (Premium, maks 10)
 * - P2b.4 KF-8.4/8.5 Follow-up otomatis 30 hari & kontrol bisu (semua perusahaan)
 */
class P2bPremiumFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private Kategori $kategoriTech;

    private Kategori $kategoriSeni;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->kategoriTech = Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Acara teknologi dan inovasi.',
        ]);

        $this->kategoriSeni = Kategori::create([
            'name' => 'Seni Budaya',
            'deskripsiKategori' => 'Festival seni dan pertunjukan budaya.',
        ]);
    }

    // ------------------------------------------------------------------
    // P2b.0 — Penyatuan semua jalur tampilan proposal perusahaan
    // ------------------------------------------------------------------

    public function test_p2b0_recommendation_view_and_document_download_both_record_view_and_notify_eo_premium(): void
    {
        Storage::fake('local');

        $eo = User::factory()->create();
        app(SubscriptionService::class)->grant($eo);

        $filePath = 'proposals/p2b-proposal.pdf';
        Storage::disk('local')->put($filePath, '%PDF-1.4 isi proposal');

        $proposal = $this->makeProposal($eo, 'Konferensi Digital Nusantara', [
            'file_path' => $filePath,
        ]);

        $companyA = $this->makeCompany('PT Rekomendasi Satu');
        $companyB = $this->makeCompany('PT Unduh Dokumen');

        // 1. Jalur detail rekomendasi (POST /company/recommendations/{proposal}/view).
        $this->actingAs($companyA)
            ->post(route('company.recommendations.view', $proposal))
            ->assertForbidden(); // Belum ada di matches

        SponsorMatch::create([
            'direction' => SponsorMatch::DIRECTION_COMPANY_TO_EO,
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $companyA->id,
            'score' => 85,
        ]);

        $this->actingAs($companyA)
            ->post(route('company.recommendations.view', $proposal))
            ->assertNoContent();

        $this->assertDatabaseHas('proposalviewlogs', [
            'idProposal' => $proposal->idProposal,
            'idViewer' => $companyA->id,
        ]);
        $this->assertSame(1, $eo->notifications()->where('type', ProposalViewedNotification::class)->count());

        // 2. Jalur unduh dokumen proposal (GET /sponsor/proposals/{proposal}/dokumen).
        TrackingPipeline::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $companyB->id,
            'stage' => 'sent',
            'initiatedBy' => 'Event_Organizer',
        ]);

        $this->actingAs($companyB)
            ->get(route('sponsor.proposals.dokumen', $proposal))
            ->assertOk();

        $this->assertSame(2, ProposalViewLog::where('idProposal', $proposal->idProposal)->count());
        $this->assertSame(2, $eo->notifications()->where('type', ProposalViewedNotification::class)->count());
    }

    // ------------------------------------------------------------------
    // P2b.1 (KF-5.4) — Insight pembuka campaign & pengirim proposal
    // ------------------------------------------------------------------

    public function test_kf54_campaign_views_and_insights_locked_for_regular_and_detailed_for_premium(): void
    {
        $company = $this->makeCompany('PT Mitra Insight');
        $campaign = $this->makeCampaign($company, 'Beasiswa Event Kampus 2026');

        $eoA = User::factory()->create();
        EoProfile::create(['idUser' => $eoA->id, 'eo_name' => 'Komunitas Kreatif A', 'eo_field' => 'Teknologi']);
        $eoB = User::factory()->create();
        EoProfile::create(['idUser' => $eoB->id, 'eo_name' => 'Himpunan Inovasi B', 'eo_field' => 'Edukasi']);

        // Pemilik campaign membuka profilnya sendiri -> TIDAK dicatat di campaign_view_logs.
        $this->actingAs($company)->get(route('companies.show', $company->id))->assertOk();
        $this->assertSame(0, CampaignViewLog::count());

        // EO A membuka profil perusahaan 2 kali -> 1 baris dengan view_count = 2.
        $this->actingAs($eoA)->get(route('companies.show', $company->id))->assertOk();
        $this->actingAs($eoA)->post(route('campaigns.view', $campaign))->assertNoContent();

        $logA = CampaignViewLog::where('campaign_id', $campaign->idCampaign)
            ->where('viewer_user_id', $eoA->id)
            ->firstOrFail();
        $this->assertSame(2, $logA->view_count);

        // EO B mengirim proposal ke campaign perusahaan.
        $propB = $this->makeProposal($eoB, 'Festival Karya Mahasiswa');
        TrackingPipeline::create([
            'idProposal' => $propB->idProposal,
            'company_user_id' => $company->id,
            'idCampaign' => $campaign->idCampaign,
            'stage' => 'sent',
            'initiatedBy' => 'Event_Organizer',
        ]);

        // Perusahaan Reguler: hanya angka total, tidak ada nama/ID EO di props.
        $regInsights = $this->actingAs($company)
            ->get(route('company.campaigns.index'))
            ->assertOk()
            ->viewData('page')['props']['insights'];

        $this->assertTrue($regInsights['locked']);
        $this->assertSame(1, $regInsights['summary']['unique_campaign_viewers']);
        $this->assertSame(2, $regInsights['summary']['total_campaign_views']);
        $this->assertSame(1, $regInsights['summary']['total_proposal_senders']);
        $this->assertSame([], $regInsights['by_campaign'][0]['viewers']);
        $this->assertSame([], $regInsights['by_campaign'][0]['senders']);
        $this->assertSame([], $regInsights['incoming_senders']['items']);
        $this->assertStringNotContainsString('Komunitas Kreatif A', (string) json_encode($regInsights));
        $this->assertStringNotContainsString('Himpunan Inovasi B', (string) json_encode($regInsights));

        // Perusahaan Premium: seluruh detail EO pembuka & pengirim tampil.
        app(SubscriptionService::class)->grant($company);

        $premInsights = $this->actingAs($company)
            ->get(route('company.campaigns.index'))
            ->assertOk()
            ->viewData('page')['props']['insights'];

        $this->assertFalse($premInsights['locked']);
        $this->assertCount(1, $premInsights['by_campaign'][0]['viewers']);
        $this->assertSame('Komunitas Kreatif A', $premInsights['by_campaign'][0]['viewers'][0]['name']);
        $this->assertSame(2, $premInsights['by_campaign'][0]['viewers'][0]['view_count']);
        $this->assertSame('Himpunan Inovasi B', $premInsights['incoming_senders']['items'][0]['name']);
    }

    // ------------------------------------------------------------------
    // P2b.2 (KF-8.2) — Notifikasi proaktif match baru (Perusahaan Premium)
    // ------------------------------------------------------------------

    public function test_kf82_proactive_match_notifies_premium_only_once_forever_and_respects_daily_cap(): void
    {
        Storage::fake('local');

        config([
            'subscription.proactive_match.min_score' => 70,
            'subscription.proactive_match.max_per_day' => 2,
            // Fokuskan bobot pada kategori & anggaran agar skor deterministik >= 70.
            'recommendation.weights' => [
                'category' => 0.5,
                'budget' => 0.5,
                'audience' => 0,
                'timing' => 0,
                'location' => 0,
                'benefits' => 0,
            ],
        ]);

        $regularCompany = $this->makeCompany('PT Reguler');
        $premiumCompany = $this->makeCompany('PT Premium Proaktif');
        app(SubscriptionService::class)->grant($premiumCompany);

        $eo = User::factory()->create();
        $pdf = 'proposals/draft-1.pdf';
        Storage::disk('local')->put($pdf, '%PDF-1.4 dokumen');

        // 1. Terbitkan proposal 1 -> Perusahaan Premium menerima notifikasi (database only), Reguler tidak.
        $p1 = $this->makeProposal($eo, 'Acara Proaktif 1', ['status' => 'draft', 'file_path' => $pdf]);
        $this->actingAs($eo)->post(route('proposals.publish', $p1))->assertRedirect();

        $this->assertSame(0, $regularCompany->notifications()->where('type', ProactiveMatchNotification::class)->count());
        $this->assertSame(1, $premiumCompany->notifications()->where('type', ProactiveMatchNotification::class)->count());

        $notifSample = new ProactiveMatchNotification($p1->idProposal, $p1->title, 90);
        $this->assertSame(['database'], $notifSample->via($premiumCompany));

        // 2. Hitung ulang paksa (force recompute) -> pasangan (p1, premiumCompany) TIDAK dinotifikasi dua kali selamanya.
        app(CompanyMatchingService::class)->ensure($premiumCompany, force: true);
        $this->assertSame(1, $premiumCompany->notifications()->where('type', ProactiveMatchNotification::class)->count());
        $this->assertSame(1, ProactiveMatchNotificationLog::where('company_user_id', $premiumCompany->id)->count());

        // 3. Terbitkan proposal 2 & proposal 3 pada hari yang sama -> batas max_per_day=2 menghentikan proposal 3.
        $p2 = $this->makeProposal($eo, 'Acara Proaktif 2', ['status' => 'draft', 'file_path' => $pdf]);
        $p3 = $this->makeProposal($eo, 'Acara Proaktif 3', ['status' => 'draft', 'file_path' => $pdf]);

        $this->actingAs($eo)->post(route('proposals.publish', $p2))->assertRedirect();
        $this->actingAs($eo)->post(route('proposals.publish', $p3))->assertRedirect();

        $this->assertSame(2, $premiumCompany->notifications()->where('type', ProactiveMatchNotification::class)->count());
        $this->assertSame(2, ProactiveMatchNotificationLog::where('company_user_id', $premiumCompany->id)->count());
    }

    // ------------------------------------------------------------------
    // P2b.3 (KF-3.4) — Filter lanjutan multi-kriteria & filter tersimpan
    // ------------------------------------------------------------------

    public function test_kf34_saved_filters_require_premium_enforce_whitelist_max_10_and_lock_after_expiry(): void
    {
        $company = $this->makeCompany('PT Filter Premium');
        $eo1 = User::factory()->create();
        $eo2 = User::factory()->create();

        $propJakarta = $this->makeProposal($eo1, 'Summit Jakarta', [
            'location' => 'Jakarta Selatan',
            'budgetMin' => 10_000_000,
            'budgetMax' => 20_000_000,
            'target_audience' => 'Mahasiswa IT',
        ]);
        $propBandung = $this->makeProposal($eo2, 'Festival Bandung', [
            'location' => 'Bandung',
            'budgetMin' => 40_000_000,
            'budgetMax' => 50_000_000,
            'target_audience' => 'Umum dan keluarga',
        ]);

        // 1. Reguler ditolak 403 saat menyimpan filter.
        $this->actingAs($company)
            ->post(route('saved-filters.store'), [
                'name' => 'Jakarta Murah',
                'context' => SavedFilter::CONTEXT_RECOMMENDATIONS_COMPANY,
                'filters' => ['location' => 'Jakarta'],
            ])
            ->assertForbidden();

        // Reguler yang mengirim parameter filter lanjutan tetap terkunci (filter tidak diterapkan).
        $regProps = $this->actingAs($company)
            ->get(route('company.recommendations.index', ['location' => 'Jakarta']))
            ->assertOk()
            ->viewData('page')['props'];
        $this->assertTrue($regProps['advanced_filters_locked']);
        $this->assertSame(2, $regProps['recommendations']['total']);

        // 2. Upgrade ke Premium -> tolak kunci di luar whitelist (422).
        $subscription = app(SubscriptionService::class)->grant($company);

        $this->actingAs($company)
            ->post(route('saved-filters.store'), [
                'name' => 'Kunci Asing',
                'context' => SavedFilter::CONTEXT_RECOMMENDATIONS_COMPANY,
                'filters' => ['evil_column' => 'drop'],
            ])
            ->assertSessionHasErrors('filters');

        // Simpan filter valid dan muat di halaman rekomendasi perusahaan.
        $this->actingAs($company)
            ->post(route('saved-filters.store'), [
                'name' => 'Event Jakarta Mahasiswa',
                'context' => SavedFilter::CONTEXT_RECOMMENDATIONS_COMPANY,
                'filters' => [
                    'location' => 'Jakarta',
                    'budget_max' => 25_000_000,
                    'audience' => 'Mahasiswa',
                ],
            ])
            ->assertRedirect();

        $saved = SavedFilter::where('user_id', $company->id)->firstOrFail();

        $filteredProps = $this->actingAs($company)
            ->get(route('company.recommendations.index', ['saved_filter' => $saved->id]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertFalse($filteredProps['advanced_filters_locked']);
        $this->assertSame(1, $filteredProps['recommendations']['total']);
        $this->assertSame($propJakarta->idProposal, $filteredProps['recommendations']['data'][0]['proposal_id']);

        // 3. Batas maksimal 10 filter tersimpan per pengguna.
        for ($i = 2; $i <= 10; $i++) {
            $this->actingAs($company)
                ->post(route('saved-filters.store'), [
                    'name' => 'Preset '.$i,
                    'context' => SavedFilter::CONTEXT_RECOMMENDATIONS_COMPANY,
                    'filters' => ['location' => 'Bandung'],
                ])
                ->assertRedirect();
        }
        $this->assertSame(10, SavedFilter::where('user_id', $company->id)->count());

        $this->actingAs($company)
            ->post(route('saved-filters.store'), [
                'name' => 'Preset 11',
                'context' => SavedFilter::CONTEXT_RECOMMENDATIONS_COMPANY,
                'filters' => ['location' => 'Surabaya'],
            ])
            ->assertSessionHasErrors('name');

        // 4. Setelah Premium berakhir: filter tersimpan tetap ada, tapi tidak bisa dipakai (403) maupun ditambah (403).
        $subscription->update(['ends_at' => now()->subMinute()]);
        app(SubscriptionService::class)->forget($company);

        $this->actingAs($company)
            ->get(route('company.recommendations.index', ['saved_filter' => $saved->id]))
            ->assertForbidden();

        $this->actingAs($company)
            ->post(route('saved-filters.store'), [
                'name' => 'Setelah Berakhir',
                'context' => SavedFilter::CONTEXT_RECOMMENDATIONS_COMPANY,
                'filters' => ['location' => 'Jakarta'],
            ])
            ->assertForbidden();

        // Filter lama tetap tercatat dan boleh dihapus.
        $expiredPage = $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->viewData('page')['props'];
        $this->assertTrue($expiredPage['advanced_filters_locked']);
        $this->assertCount(10, $expiredPage['saved_filters']);

        $this->actingAs($company)
            ->delete(route('saved-filters.destroy', $saved))
            ->assertRedirect();
        $this->assertSame(9, SavedFilter::where('user_id', $company->id)->count());
    }

    // ------------------------------------------------------------------
    // P2b.4 (KF-8.4 / KF-8.5) — Follow-up otomatis 30 hari & kontrol bisu
    // ------------------------------------------------------------------

    public function test_kf84_kf85_auto_followup_interval_idempotency_and_mute_control_for_all_companies(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 15, 9, 0, 0, 'Asia/Jakarta')->utc());

        try {
            // Pastikan command terjadwal terdaftar di Schedule dengan withoutOverlapping.
            $events = app(Schedule::class)->events();
            $scheduled = collect($events)->first(
                fn ($event) => str_contains((string) $event->command, 'followups:send-auto'),
            );
            $this->assertNotNull($scheduled);
            $this->assertTrue($scheduled->withoutOverlapping);

            $premiumEo = User::factory()->create();
            EoProfile::create(['idUser' => $premiumEo->id, 'eo_name' => 'EO Premium Aktif', 'eo_field' => 'Teknologi']);
            app(SubscriptionService::class)->grant($premiumEo, durationDays: 90);

            $regularEo = User::factory()->create();
            EoProfile::create(['idUser' => $regularEo->id, 'eo_name' => 'EO Reguler', 'eo_field' => 'Teknologi']);

            // Perusahaan Reguler (BUKAN Premium) tetap harus punya kontrol bisu.
            $company = $this->makeCompany('PT Mitra Kolaborasi');

            $donePropPremium = $this->makeProposal($premiumEo, 'Kolaborasi Selesai 2026');
            TrackingPipeline::create([
                'idProposal' => $donePropPremium->idProposal,
                'company_user_id' => $company->id,
                'stage' => 'done',
                'initiatedBy' => 'Event_Organizer',
            ]);

            $donePropRegular = $this->makeProposal($regularEo, 'Kolaborasi EO Reguler');
            TrackingPipeline::create([
                'idProposal' => $donePropRegular->idProposal,
                'company_user_id' => $company->id,
                'stage' => 'done',
                'initiatedBy' => 'Event_Organizer',
            ]);

            // 1. Jalankan command pertama kali -> hanya EO Premium yang mengirim notifikasi (database only).
            $this->artisan('followups:send-auto')->assertSuccessful();
            $this->assertSame(1, $company->notifications()->where('type', AutoFollowUpNotification::class)->count());

            $sampleNotif = new AutoFollowUpNotification($premiumEo->id, 'EO Premium Aktif', 'Kolaborasi Selesai 2026');
            $this->assertSame(['database'], $sampleNotif->via($company));

            // 2. Jalankan dua kali di hari yang sama -> idempoten (tetap 1).
            $this->artisan('followups:send-auto')->assertSuccessful();
            $this->assertSame(1, $company->notifications()->where('type', AutoFollowUpNotification::class)->count());

            // 3. 15 hari kemudian (< 30 hari) -> masih jeda (tetap 1).
            Carbon::setTestNow(Carbon::create(2026, 12, 30, 9, 0, 0, 'Asia/Jakarta')->utc());
            $this->artisan('followups:send-auto')->assertSuccessful();
            $this->assertSame(1, $company->notifications()->where('type', AutoFollowUpNotification::class)->count());

            // 4. Perusahaan Reguler membisukan EO Premium -> lewat 30 hari tetap TIDAK dikirim.
            $this->actingAs($company)
                ->post(route('followup-mutes.store', $premiumEo))
                ->assertRedirect();

            Carbon::setTestNow(Carbon::create(2027, 1, 15, 9, 1, 0, 'Asia/Jakarta')->utc());
            $this->artisan('followups:send-auto')->assertSuccessful();
            $this->assertSame(1, $company->notifications()->where('type', AutoFollowUpNotification::class)->count());

            // 5. Perusahaan membatalkan bisu -> command mengirim notifikasi ke-2.
            $this->actingAs($company)
                ->delete(route('followup-mutes.destroy', $premiumEo))
                ->assertRedirect();

            $this->artisan('followups:send-auto')->assertSuccessful();
            $this->assertSame(2, $company->notifications()->where('type', AutoFollowUpNotification::class)->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeProposal(User $eo, string $title, array $overrides = []): Proposal
    {
        return Proposal::create([
            'idUser' => $eo->id,
            'idKategori' => $this->kategoriTech->idKategori,
            'title' => $title,
            'desctiption' => 'Kegiatan seminar teknologi mahasiswa.',
            'target_audience' => 'Mahasiswa dan profesional muda.',
            'location' => 'Jakarta',
            'needType' => 'Dana',
            'budgetMin' => 10_000_000,
            'budgetMax' => 30_000_000,
            'benefits' => 'Logo di panggung utama dan media sosial.',
            'start_date' => now()->addDays(20)->toDateString(),
            'end_date' => now()->addDays(22)->toDateString(),
            'file_path' => 'proposals/dokumen-default.pdf',
            'status' => 'published',
            ...$overrides,
        ]);
    }

    private function makeCompany(string $companyName): User
    {
        $company = User::factory()->company()->create();

        $profile = CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => $companyName,
            'industry' => 'Teknologi',
            'description' => 'Perusahaan sponsor acara teknologi.',
            'campaign_Target' => 'Mahasiswa dan komunitas digital.',
            'sponsorship_min' => 5_000_000,
            'sponsorship_max' => 50_000_000,
        ]);

        $profile->categories()->sync([$this->kategoriTech->idKategori]);

        return $company;
    }

    private function makeCampaign(User $company, string $title): Campaign
    {
        return Campaign::create([
            'idUser' => $company->id,
            'idKategori' => $this->kategoriTech->idKategori,
            'title' => $title,
            'description' => 'Program sponsor acara kampus.',
            'target_audience' => 'Mahasiswa',
            'budgetMin' => 5_000_000,
            'budgetMax' => 30_000_000,
            'supportType' => 'Dana',
            'estimatedParticipant' => 500,
            'periodStart' => now()->subDay()->toDateString(),
            'periodEnd' => now()->addDays(60)->toDateString(),
            'file_path' => 'campaigns/banner.png',
            'status' => 'active',
        ]);
    }
}
