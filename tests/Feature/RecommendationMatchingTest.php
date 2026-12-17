<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CompanyProfile;
use App\Models\Kategori;
use App\Models\Proposal;
use App\Models\SponsorMatch;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Services\CompanyMatchingService;
use App\Services\RecommendationScoringService;
use App\Services\SponsorMatchingService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Rekomendasi dua arah:
 *   - EO  → perusahaan (`eo_to_company`)
 *   - perusahaan → proposal EO (`company_to_eo`)
 *
 * Skor sepenuhnya deterministik dari `config/recommendation.php`. Gemini
 * tidak dipakai untuk rekomendasi, jadi test ini TIDAK BOLEH memanggil
 * jaringan. Yang dipastikan:
 *   - pre-filter kategori/anggaran berjalan
 *   - perusahaan tanpa campaign tetap masuk rekomendasi
 *   - campaign aktif dipakai, campaign kedaluwarsa tidak
 *   - hasil diurutkan berdasarkan skor aturan dan dipaginasi
 *   - API key tidak bocor ke respons
 *   - hasil basi/skor di luar rentang dibuang saat dihitung ulang
 *   - aksi "Ajukan Penawaran" memakai trackingpipeline yang sudah ada
 */
class RecommendationMatchingTest extends TestCase
{
    use RefreshDatabase;

    private Kategori $kategori;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Http::preventStrayRequests();

        $this->kategori = Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Seminar dan festival teknologi.',
        ]);
    }

    public function test_eo_recommendation_includes_company_without_campaign(): void
    {
        // Tanpa API key → skor lokal, tidak ada request keluar.
        config(['services.gemini.key' => null]);

        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo);

        $company = User::factory()->company()->create();
        $this->makeProfile($company);

        $props = $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame(1, $props['recommendations']['total']);
        $this->assertSame('profile', $props['recommendations']['data'][0]['source']);
        $this->assertNull($props['recommendations']['data'][0]['campaign']);

        $this->assertDatabaseHas('matches', [
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $company->id,
            'direction' => SponsorMatch::DIRECTION_EO_TO_COMPANY,
            'source' => 'profile',
        ]);
    }

    public function test_eo_recommendation_uses_active_campaign_and_ignores_expired_campaign(): void
    {
        config(['services.gemini.key' => null]);

        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo);

        $activeCompany = User::factory()->company()->create();
        $this->makeProfile($activeCompany, [
            'sponsorship_min' => null,
            'sponsorship_max' => null,
            'categories' => [],
        ]);
        $campaign = $this->makeCampaign($activeCompany);

        // Campaign sudah lewat periodEnd → bukan peluang aktif. Profil juga
        // tidak punya kategori/anggaran yang cocok, jadi harus disaring.
        $expiredCompany = User::factory()->company()->create();
        $this->makeProfile($expiredCompany, [
            'sponsorship_min' => 1_000,
            'sponsorship_max' => 2_000,
            'categories' => [],
        ]);
        $this->makeCampaign($expiredCompany, [
            'periodEnd' => now()->subDay()->toDateString(),
            'budgetMin' => 1_000,
            'budgetMax' => 2_000,
        ]);

        $props = $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame(1, $props['recommendations']['total']);

        $item = $props['recommendations']['data'][0];
        $this->assertSame($activeCompany->id, $item['company_id']);
        $this->assertSame('campaign', $item['source']);
        $this->assertSame($campaign->idCampaign, $item['campaign']['id']);

        $this->assertDatabaseMissing('matches', [
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $expiredCompany->id,
        ]);
    }

    public function test_eo_recommendation_is_sorted_by_deterministic_score_and_paginated(): void
    {
        config([
            'services.gemini.key' => null,
            // Hanya anggaran yang berbobot agar urutan skor mudah diverifikasi.
            'recommendation.weights' => [
                'category' => 0,
                'budget' => 1,
                'audience' => 0,
                'timing' => 0,
                'location' => 0,
                'benefits' => 0,
            ],
        ]);

        $eo = User::factory()->create();
        app(SubscriptionService::class)->grant($eo);
        $proposal = $this->makeProposal($eo);

        for ($i = 0; $i < 8; $i++) {
            $company = User::factory()->company()->create();
            $distance = $i * 10_000_000;

            $this->makeProfile($company, [
                'companyName' => sprintf('PT Sponsor %02d', $i),
                'sponsorship_min' => 110_000_000 + $distance,
                'sponsorship_max' => 210_000_000 + $distance,
            ]);
        }

        $first = $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk()
            ->viewData('page')['props']['recommendations'];

        $this->assertSame(8, $first['total']);
        $this->assertSame(2, $first['last_page']);
        $this->assertCount(6, $first['data']);
        $this->assertSame(90, $first['data'][0]['score']);
        $this->assertSame('Sangat cocok', $first['data'][0]['level']);
        $this->assertSame(40, $first['data'][5]['score']);

        $second = $this->actingAs($eo)
            ->get(route('recommendations.index', [
                'proposal' => $proposal->idProposal,
                'page' => 2,
            ]))
            ->assertOk()
            ->viewData('page')['props']['recommendations'];

        $this->assertCount(2, $second['data']);
        $this->assertSame(30, $second['data'][0]['score']);
        $this->assertSame(20, $second['data'][1]['score']);
        $this->assertNoGeminiRequest();
    }

    public function test_api_key_is_never_exposed_and_no_gemini_request_is_made(): void
    {
        config(['services.gemini.key' => 'super-secret-test-key']);

        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo);
        $company = User::factory()->company()->create();
        $this->makeProfile($company);

        $response = $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk();

        $response->assertDontSee('super-secret-test-key');
        $this->assertNoGeminiRequest();

        $item = $response->viewData('page')['props']['recommendations']['data'][0];
        $this->assertLessThanOrEqual(100, $item['score']);
        $this->assertArrayHasKey('level', $item);
    }

    public function test_stale_or_out_of_range_results_are_discarded(): void
    {
        config(['services.gemini.key' => null]);

        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo);
        $company = User::factory()->company()->create();
        $this->makeProfile($company);

        // Baris basi: id perusahaan tidak dikenal dan skor di luar rentang.
        SponsorMatch::create([
            'idProposal' => $proposal->idProposal,
            'idCampaign' => null,
            'company_user_id' => 999_999,
            'score' => 250,
            'reason' => 'Hasil lama dari layanan eksternal.',
            'factors' => ['Faktor mengarang.'],
            'source' => 'profile',
            'direction' => SponsorMatch::DIRECTION_EO_TO_COMPANY,
            'generateAt' => now(),
        ]);

        $props = $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame(1, $props['recommendations']['total']);
        $item = $props['recommendations']['data'][0];
        $this->assertSame($company->id, $item['company_id']);
        $this->assertGreaterThanOrEqual(0, $item['score']);
        $this->assertLessThanOrEqual(100, $item['score']);
        $this->assertIsArray($item['factors']);

        $this->assertDatabaseMissing('matches', ['company_user_id' => 999_999]);
        $this->assertDatabaseCount('matches', 1);
        $this->assertNoGeminiRequest();
    }

    public function test_company_recommendation_excludes_tracked_and_draft_proposals(): void
    {
        config(['services.gemini.key' => null]);

        $company = User::factory()->company()->create();
        $this->makeProfile($company);

        $eo = User::factory()->create();
        $recommended = $this->makeProposal($eo, ['title' => 'Proposal Direkomendasikan']);
        $tracked = $this->makeProposal($eo, ['title' => 'Proposal Sudah Dikirim']);
        $this->makeProposal($eo, ['title' => 'Proposal Draft', 'status' => 'draft']);

        TrackingPipeline::create([
            'idProposal' => $tracked->idProposal,
            'company_user_id' => $company->id,
            'idCampaign' => null,
            'stage' => 'sent',
            'initiatedBy' => 'Event_Organizer',
        ]);

        $props = $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame(1, $props['recommendations']['total']);
        $this->assertSame($recommended->idProposal, $props['recommendations']['data'][0]['proposal_id']);

        $this->assertDatabaseHas('matches', [
            'idProposal' => $recommended->idProposal,
            'company_user_id' => $company->id,
            'direction' => SponsorMatch::DIRECTION_COMPANY_TO_EO,
        ]);
        $this->assertDatabaseMissing('matches', [
            'idProposal' => $tracked->idProposal,
            'company_user_id' => $company->id,
        ]);
    }

    public function test_company_recommendation_returns_empty_when_no_filter_is_available(): void
    {
        config(['services.gemini.key' => null]);

        $company = User::factory()->company()->create();
        CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => 'PT Tanpa Preferensi',
            'industry' => 'Teknologi',
        ]);

        $eo = User::factory()->create();
        $this->makeProposal($eo);

        $props = $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        // Tidak ada kategori/anggaran/campaign → jangan kirim seluruh
        // proposal ke AI. Halaman menampilkan kondisi kosong.
        $this->assertSame(0, $props['recommendations']['total']);
        $this->assertDatabaseCount('matches', 0);
    }

    public function test_company_interest_creates_tracking_without_duplicating_offer_logic(): void
    {
        config(['services.gemini.key' => null]);

        $company = User::factory()->company()->create();
        $this->makeProfile($company);

        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo);

        $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk();

        $response = $this->actingAs($company)
            ->post(route('company.recommendations.interest', $proposal), [
                'support_type' => 'Dana',
                'amount' => 25_000_000,
            ]);

        $tracking = TrackingPipeline::query()
            ->where('idProposal', $proposal->idProposal)
            ->where('company_user_id', $company->id)
            ->first();

        $this->assertNotNull($tracking);
        $this->assertSame('Perusahaan', $tracking->initiatedBy);
        // Konfirmasi bantuan langsung menandai kerja sama sebagai deal.
        $this->assertSame('deal', $tracking->stage);
        $response->assertRedirect(route('sponsor.proposals.show', $tracking));

        // Menekan tombol dua kali tidak membuat baris tracking ganda.
        $this->actingAs($company)
            ->post(route('company.recommendations.interest', $proposal), [
                'support_type' => 'Dana',
                'amount' => 25_000_000,
            ])
            ->assertRedirect();

        $this->assertSame(1, TrackingPipeline::query()
            ->where('idProposal', $proposal->idProposal)
            ->where('company_user_id', $company->id)
            ->count());
    }

    public function test_company_interest_rejects_proposals_outside_recommendations(): void
    {
        config(['services.gemini.key' => null]);

        $company = User::factory()->company()->create();
        $this->makeProfile($company);

        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo);

        // Belum pernah dihitung sebagai rekomendasi.
        $this->actingAs($company)
            ->post(route('company.recommendations.interest', $proposal))
            ->assertForbidden();

        $this->assertDatabaseCount('trackingpipeline', 0);
    }

    public function test_eo_dashboard_uses_stored_recommendations_and_shows_target_campaign(): void
    {
        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo);
        $company = User::factory()->company()->create();
        $this->makeProfile($company, ['companyName' => 'PT Dashboard Sponsor']);
        $campaign = $this->makeCampaign($company, ['title' => 'Campaign Dashboard 2026']);

        SponsorMatch::create([
            'idProposal' => $proposal->idProposal,
            'idCampaign' => $campaign->idCampaign,
            'company_user_id' => $company->id,
            'score' => 91,
            'reason' => 'Campaign teknologi sangat relevan dengan event.',
            'factors' => ['Kategori sama.'],
            'source' => 'campaign',
            'direction' => SponsorMatch::DIRECTION_EO_TO_COMPANY,
            'generateAt' => now(),
        ]);

        $props = $this->actingAs($eo)
            ->get(route('dashboard'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertCount(1, $props['dashboardEo']['recommendations']);

        $item = $props['dashboardEo']['recommendations'][0];

        $this->assertSame('PT Dashboard Sponsor', $item['company_name']);
        $this->assertSame('Festival Musik Nusantara', $item['proposal_title']);
        $this->assertSame('Campaign Dashboard 2026', $item['campaign']['title']);
        $this->assertSame('campaign', $item['source']);
        $this->assertStringContainsString(
            'proposal='.$proposal->idProposal,
            $item['href'],
        );
    }

    public function test_eo_dashboard_recommendations_are_empty_without_stored_matches(): void
    {
        $eo = User::factory()->create();
        $this->makeProposal($eo);

        $props = $this->actingAs($eo)
            ->get(route('dashboard'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame([], $props['dashboardEo']['recommendations']);
    }

    public function test_eo_refresh_route_recomputes_owned_proposal_and_flashes_success(): void
    {
        config(['services.gemini.key' => null]);

        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo);
        $company = User::factory()->company()->create();
        $this->makeProfile($company);

        $this->actingAs($eo)
            ->post(route('recommendations.refresh', ['proposal' => $proposal->idProposal]))
            ->assertRedirect();

        $this->assertSame(
            'Rekomendasi berhasil dihitung ulang berdasarkan aturan pencocokan.',
            session('inertia.flash_data.toast.message'),
        );

        $match = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
            ->where('idProposal', $proposal->idProposal)
            ->where('company_user_id', $company->id)
            ->firstOrFail();

        $this->assertNotNull($match->input_hash);
        $this->assertNotNull($match->recomputed_at);
        $this->assertSame('profile', $match->source);
        $this->assertNoGeminiRequest();
    }

    public function test_eo_refresh_is_idempotent_for_unchanged_input(): void
    {
        config(['services.gemini.key' => null]);

        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo);
        $company = User::factory()->company()->create();
        $this->makeProfile($company);

        $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk();

        $before = $this->eoMatchMap($proposal);

        $this->actingAs($eo)
            ->post(route('recommendations.refresh', ['proposal' => $proposal->idProposal]))
            ->assertRedirect();
        $this->assertSame($before, $this->eoMatchMap($proposal));

        $this->actingAs($eo)
            ->post(route('recommendations.refresh', ['proposal' => $proposal->idProposal]))
            ->assertRedirect();
        $this->assertSame($before, $this->eoMatchMap($proposal));

        // Kunjungan biasa memakai hash yang sama: baris lama TIDAK ditulis ulang.
        $rowsBefore = $this->eoMatchRows($proposal);
        $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk();
        $this->assertSame($rowsBefore, $this->eoMatchRows($proposal));
        $this->assertNoGeminiRequest();
    }

    public function test_eo_refresh_rejects_another_users_proposal_and_wrong_roles(): void
    {
        config(['services.gemini.key' => null]);

        $owner = User::factory()->create();
        $proposal = $this->makeProposal($owner);
        $company = User::factory()->company()->create();
        $this->makeProfile($company);

        $this->actingAs($owner)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk();

        $before = $this->eoMatchMap($proposal);
        $this->assertSame([$company->id], array_keys($before));

        $otherEo = User::factory()->create();
        $this->makeProposal($otherEo, ['title' => 'Proposal EO Lain']);

        $this->actingAs($otherEo)
            ->post(route('recommendations.refresh', ['proposal' => $proposal->idProposal]))
            ->assertNotFound();
        $this->assertSame($before, $this->eoMatchMap($proposal));

        $this->actingAs($company)
            ->post(route('recommendations.refresh', ['proposal' => $proposal->idProposal]))
            ->assertForbidden();

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('recommendations.refresh', ['proposal' => $proposal->idProposal]))
            ->assertRedirect(route('admin.dashboard'));

        $this->assertSame($before, $this->eoMatchMap($proposal));
        $this->assertNoGeminiRequest();
    }

    public function test_company_refresh_route_recomputes_only_own_matches_and_flashes_success(): void
    {
        config(['services.gemini.key' => null]);

        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo);

        $owner = User::factory()->company()->create();
        $this->makeProfile($owner, ['companyName' => 'PT Pemilik']);
        $this->actingAs($owner)->get(route('company.recommendations.index'))->assertOk();

        $ownerBefore = $this->companyMatchMap($owner);
        $this->assertSame([$proposal->idProposal], array_keys($ownerBefore));

        $other = User::factory()->company()->create();
        $this->makeProfile($other, ['companyName' => 'PT Perusahaan Lain']);

        $this->actingAs($other)
            ->post(route('company.recommendations.refresh'))
            ->assertRedirect();

        $this->assertSame(
            'Rekomendasi proposal berhasil dihitung ulang berdasarkan aturan pencocokan.',
            session('inertia.flash_data.toast.message'),
        );
        $this->assertSame($ownerBefore, $this->companyMatchMap($owner));
        $this->assertSame([$proposal->idProposal], array_keys($this->companyMatchMap($other)));
        $this->assertSame(2, SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->count());
        $this->assertNoGeminiRequest();
    }

    public function test_company_refresh_is_idempotent_for_unchanged_input(): void
    {
        config(['services.gemini.key' => null]);

        $company = User::factory()->company()->create();
        $this->makeProfile($company);
        $eo = User::factory()->create();
        $this->makeProposal($eo);

        $this->actingAs($company)->get(route('company.recommendations.index'))->assertOk();
        $before = $this->companyMatchMap($company);

        $this->actingAs($company)->post(route('company.recommendations.refresh'))->assertRedirect();
        $this->assertSame($before, $this->companyMatchMap($company));

        $this->actingAs($company)->post(route('company.recommendations.refresh'))->assertRedirect();
        $this->assertSame($before, $this->companyMatchMap($company));

        $rowsBefore = $this->companyMatchRows($company);
        $this->actingAs($company)->get(route('company.recommendations.index'))->assertOk();
        $this->assertSame($rowsBefore, $this->companyMatchRows($company));
        $this->assertNoGeminiRequest();
    }

    public function test_company_refresh_rejects_wrong_roles(): void
    {
        config(['services.gemini.key' => null]);

        $eo = User::factory()->create();
        $this->actingAs($eo)
            ->post(route('company.recommendations.refresh'))
            ->assertForbidden();

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('company.recommendations.refresh'))
            ->assertRedirect(route('admin.dashboard'));

        $this->assertDatabaseCount('matches', 0);
        $this->assertNoGeminiRequest();
    }

    public function test_both_directions_agree_for_the_same_company_and_proposal(): void
    {
        config(['services.gemini.key' => null]);

        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo);
        $company = User::factory()->company()->create();
        $this->makeProfile($company);
        $campaign = $this->makeCampaign($company);

        app(SponsorMatchingService::class)->ensure($proposal);
        app(CompanyMatchingService::class)->ensure($company);

        $eoMatch = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
            ->where('idProposal', $proposal->idProposal)
            ->where('company_user_id', $company->id)
            ->firstOrFail();
        $companyMatch = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->where('idProposal', $proposal->idProposal)
            ->where('company_user_id', $company->id)
            ->firstOrFail();

        foreach (['score', 'reason', 'factors', 'event_scores', 'partial_sponsorship', 'source'] as $field) {
            $this->assertSame($eoMatch->{$field}, $companyMatch->{$field}, 'Arah rekomendasi tidak konsisten: '.$field);
        }
        $this->assertSame($campaign->idCampaign, (int) $eoMatch->idCampaign);
        $this->assertSame($campaign->idCampaign, (int) $companyMatch->idCampaign);
        $this->assertSame(1, SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
            ->where('idProposal', $proposal->idProposal)
            ->count());
        $this->assertSame(1, SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->where('company_user_id', $company->id)
            ->count());

        $eoItem = $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk()
            ->viewData('page')['props']['recommendations']['data'][0];
        $companyItem = $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->viewData('page')['props']['recommendations']['data'][0];

        $this->assertSame($eoItem['score'], $companyItem['score']);
        $this->assertSame($eoItem['level'], $companyItem['level']);
        $this->assertSame('Berdasarkan Campaign', $eoItem['source_label']);
        $this->assertSame('Berdasarkan Campaign', $companyItem['source_label']);
        $this->assertNoGeminiRequest();
    }

    public function test_company_recommendation_recomputes_when_active_campaign_adds_event_categories(): void
    {
        config(['services.gemini.key' => null]);

        $musik = Kategori::create([
            'name' => 'Musik',
            'deskripsiKategori' => 'Konser dan festival musik.',
        ]);

        $company = User::factory()->company()->create();
        $this->makeProfile($company, [
            'categories' => [$this->kategori->idKategori],
            'sponsorship_min' => null,
            'sponsorship_max' => null,
        ]);

        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo, [
            'idKategori' => $musik->idKategori,
            'title' => 'Konser Kampus Harmoni',
        ]);

        // Awal: profil perusahaan hanya minat Teknologi dan tanpa anggaran/campaign -> musik tidak cocok.
        $initialProps = $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->viewData('page')['props'];
        $this->assertSame(0, $initialProps['recommendations']['total']);

        // Perusahaan mengaktifkan campaign dengan `event_categories` berisi `musik` -> hash berubah otomatis.
        $campaign = $this->makeCampaign($company, [
            'idKategori' => $this->kategori->idKategori,
            'event_categories' => ['musik'],
            'objectives' => ['brand_awareness'],
        ]);

        $updatedProps = $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame(1, $updatedProps['recommendations']['total']);
        $item = $updatedProps['recommendations']['data'][0];
        $this->assertSame($proposal->idProposal, $item['proposal_id']);
        $this->assertSame($campaign->idCampaign, $item['campaign']['id']);
        $this->assertNotContains('Kategori', $item['data_less']);

        // Arah EO -> perusahaan juga mengenali campaign tersebut lewat `event_categories`.
        $eoProps = $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame(1, $eoProps['recommendations']['total']);
        $this->assertSame($company->id, $eoProps['recommendations']['data'][0]['company_id']);
        $this->assertSame($campaign->idCampaign, $eoProps['recommendations']['data'][0]['campaign']['id']);
    }

    public function test_refresh_preserves_existing_ai_analysis_for_both_directions(): void
    {
        config([
            'services.gemini.key' => null,
            'recommendation_ai.ranking.enabled' => true,
        ]);

        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo);
        $company = User::factory()->company()->create();
        $this->makeProfile($company);

        $this->actingAs($eo)->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))->assertOk();
        $this->actingAs($company)->get(route('company.recommendations.index'))->assertOk();

        $eoMatch = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
            ->where('idProposal', $proposal->idProposal)
            ->firstOrFail();
        $companyMatch = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->where('company_user_id', $company->id)
            ->firstOrFail();

        foreach ([$eoMatch, $companyMatch] as $match) {
            $match->update([
                'ai_status' => 'ok',
                'ai_model' => 'gemini-flash-latest',
                'ai_relevance' => 88,
                'ai_confidence' => 0.85,
                'ai_bonus' => 9,
                'ai_final_score' => min(100, $match->score + 9),
                'ai_reason' => 'Selaras dengan audiens mahasiswa.',
            ]);
        }

        $this->actingAs($eo)->post(route('recommendations.refresh', ['proposal' => $proposal->idProposal]))->assertRedirect();
        $this->actingAs($company)->post(route('company.recommendations.refresh'))->assertRedirect();

        $this->assertSame('Selaras dengan audiens mahasiswa.', $eoMatch->fresh()->ai_reason);
        $this->assertSame(9, $eoMatch->fresh()->ai_bonus);
        $this->assertSame('ok', $eoMatch->fresh()->ai_status);

        $this->assertSame('Selaras dengan audiens mahasiswa.', $companyMatch->fresh()->ai_reason);
        $this->assertSame(9, $companyMatch->fresh()->ai_bonus);
        $this->assertSame('ok', $companyMatch->fresh()->ai_status);
        $this->assertNoGeminiRequest();
    }

    public function test_profile_fallback_label_is_used_when_no_campaign_is_active(): void
    {
        config(['services.gemini.key' => null]);

        $company = User::factory()->company()->create();
        $this->makeProfile($company);
        $this->makeCampaign($company, ['status' => 'paused']);

        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo);

        $eoItem = $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk()
            ->viewData('page')['props']['recommendations']['data'][0];
        $this->assertSame('Berdasarkan profil (lebih kasar)', $eoItem['source_label']);
        $this->assertTrue($eoItem['profile_fallback']);
        $this->assertNull($eoItem['campaign']);
        $this->assertSame(0, $eoItem['active_campaign_count']);

        $companyItem = $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->viewData('page')['props']['recommendations']['data'][0];
        $this->assertSame('Berdasarkan profil (lebih kasar)', $companyItem['source_label']);
        $this->assertTrue($companyItem['profile_fallback']);
        $this->assertNull($companyItem['campaign']);
        $this->assertNoGeminiRequest();
    }

    public function test_active_campaign_for_another_category_does_not_get_coarser_label(): void
    {
        config(['services.gemini.key' => null]);

        $other = Kategori::create([
            'name' => 'Olahraga',
            'deskripsiKategori' => 'Kategori lain untuk campaign tidak relevan.',
        ]);

        $company = User::factory()->company()->create();
        $this->makeProfile($company);
        $this->makeCampaign($company, ['idKategori' => $other->idKategori]);

        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo);

        $item = $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk()
            ->viewData('page')['props']['recommendations']['data'][0];

        $this->assertSame('profile', $item['source']);
        $this->assertSame('Berdasarkan Profil', $item['source_label']);
        $this->assertFalse($item['profile_fallback']);
        $this->assertSame(1, $item['active_campaign_count']);
        $this->assertNoGeminiRequest();
    }

    public function test_empty_states_report_missing_inputs_instead_of_fabricated_matches(): void
    {
        config(['services.gemini.key' => null]);

        $eo = User::factory()->create();
        $props = $this->actingAs($eo)
            ->get(route('recommendations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame(0, $props['recommendations']['total']);
        $this->assertSame([], $props['proposals']);
        $this->assertFalse($props['recommendation_status']['generated']);
        $this->assertNull($props['selectedProposalId']);

        $company = User::factory()->company()->create();
        $companyProps = $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame(0, $companyProps['recommendations']['total']);
        $this->assertFalse($companyProps['profile']['has_profile']);
        $this->assertStringContainsString('Lengkapi profil perusahaan', $companyProps['recommendation_status']['message']);
        $this->assertDatabaseCount('matches', 0);
        $this->assertNoGeminiRequest();
    }

    public function test_explanations_use_only_factors_calculated_by_the_scorer(): void
    {
        config(['services.gemini.key' => null]);

        /** @var RecommendationScoringService $scoring */
        $scoring = app(RecommendationScoringService::class);

        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo);
        $company = User::factory()->company()->create();
        $this->makeProfile($company);
        app(SponsorMatchingService::class)->ensure($proposal);

        $calculated = $scoring->score([
            'category' => 'Teknologi',
            'candidate_categories' => ['Teknologi'],
            'budget' => ['min' => 50_000_000, 'max' => 100_000_000],
            'candidate_budget' => ['min' => 40_000_000, 'max' => 120_000_000],
            'audience' => 'Mahasiswa',
            'candidate_audience' => null,
            'event_start' => now()->addMonth()->toDateString(),
            'event_end' => now()->addMonth()->addDay()->toDateString(),
            'period_start' => now()->subMonth()->toDateString(),
            'period_end' => now()->addMonths(2)->toDateString(),
            'location' => 'Bandung',
            'candidate_regions' => ['Jabar'],
            'benefits' => 'Logo pada banner',
            'candidate_benefits' => null,
        ]);

        // Simpan faktor hasil perhitungan pada baris yang input_hash-nya sudah
        // valid, supaya index() tidak menimpa data uji ini.
        SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
            ->where('idProposal', $proposal->idProposal)
            ->update([
                'score' => $calculated['score'],
                'reason' => $calculated['reason'],
                'factors' => $calculated['factors'],
                'event_scores' => $calculated['event_scores'],
                'partial_sponsorship' => $calculated['partial_sponsorship'],
            ]);

        $item = $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk()
            ->viewData('page')['props']['recommendations']['data'][0];

        $expected = $scoring->explanationFromFactors($calculated['factors']);
        $this->assertSame($calculated['reason'], $item['reason']);
        $this->assertSame($scoring->calculatedFactors($calculated['factors']), $item['factors']);
        $this->assertSame($scoring->dataLessFromFactors($calculated['factors']), $item['data_less']);
        $this->assertSame($expected, $item['explanation']);
        $this->assertSame($scoring->level($calculated['score']), $item['level']);

        foreach ($item['explanation']['pros'] as $pro) {
            $this->assertContains($pro, $item['factors']);
        }
        foreach ($item['explanation']['cons'] as $con) {
            $this->assertContains($con, $item['factors']);
            $this->assertTrue(
                str_starts_with($con, 'Kurang cocok: ') || str_starts_with($con, 'Lokasi di luar wilayah'),
                $con,
            );
        }
        $this->assertNotEmpty($item['data_less']);
        foreach ($item['data_less'] as $missing) {
            $this->assertStringContainsString($missing, $item['reason']);
            $this->assertNotContains('Data kurang: '.$missing, $item['factors']);
        }
        $this->assertStringNotContainsString('Faktor mengarang', json_encode($item));
        $this->assertNoGeminiRequest();
    }

    public function test_company_recommendation_excludes_proposals_whose_event_has_ended(): void
    {
        config(['services.gemini.key' => null]);

        $company = User::factory()->company()->create();
        $this->makeProfile($company);

        $eo = User::factory()->create();
        $upcoming = $this->makeProposal($eo, ['title' => 'Event Mendatang']);
        $ended = $this->makeProposal($eo, [
            'title' => 'Event Sudah Selesai',
            'start_date' => now()->subDays(3)->toDateString(),
            'end_date' => now()->subDay()->toDateString(),
        ]);

        $props = $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame(1, $props['recommendations']['total']);
        $this->assertSame($upcoming->idProposal, $props['recommendations']['data'][0]['proposal_id']);

        $this->assertDatabaseMissing('matches', [
            'idProposal' => $ended->idProposal,
            'company_user_id' => $company->id,
            'direction' => SponsorMatch::DIRECTION_COMPANY_TO_EO,
        ]);
    }

    public function test_company_recommendation_keeps_proposal_that_ends_today(): void
    {
        config(['services.gemini.key' => null]);

        $company = User::factory()->company()->create();
        $this->makeProfile($company);

        $eo = User::factory()->create();
        $endsToday = $this->makeProposal($eo, [
            'title' => 'Event Hari Terakhir',
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->toDateString(),
        ]);

        $props = $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame(1, $props['recommendations']['total']);
        $this->assertSame($endsToday->idProposal, $props['recommendations']['data'][0]['proposal_id']);
    }

    public function test_proposal_not_ended_scope_excludes_only_past_events(): void
    {
        $eo = User::factory()->create();
        $today = $this->makeProposal($eo, ['end_date' => now()->toDateString()]);
        $future = $this->makeProposal($eo, ['end_date' => now()->addDay()->toDateString()]);
        $past = $this->makeProposal($eo, ['end_date' => now()->subDay()->toDateString()]);

        $ids = Proposal::query()->notEnded()->pluck('idProposal')->all();

        $this->assertContains($today->idProposal, $ids);
        $this->assertContains($future->idProposal, $ids);
        $this->assertNotContains($past->idProposal, $ids);
    }

    public function test_company_interest_rejects_proposal_whose_event_has_ended(): void
    {
        config(['services.gemini.key' => null]);

        $company = User::factory()->company()->create();
        $this->makeProfile($company);

        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo, [
            'start_date' => now()->subDays(3)->toDateString(),
            'end_date' => now()->subDay()->toDateString(),
        ]);

        // Simulasikan baris rekomendasi basi yang dihitung sebelum event berakhir.
        SponsorMatch::create([
            'idProposal' => $proposal->idProposal,
            'idCampaign' => null,
            'company_user_id' => $company->id,
            'score' => 80,
            'reason' => 'Rekomendasi lama.',
            'factors' => ['Kategori sama.'],
            'source' => 'profile',
            'direction' => SponsorMatch::DIRECTION_COMPANY_TO_EO,
            'generateAt' => now(),
        ]);

        $this->actingAs($company)
            ->post(route('company.recommendations.interest', $proposal), [
                'support_type' => 'Dana',
                'amount' => 25_000_000,
            ])
            ->assertNotFound();

        $this->assertDatabaseCount('trackingpipeline', 0);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function eoMatchRows(Proposal $proposal): array
    {
        return SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
            ->where('idProposal', $proposal->idProposal)
            ->orderBy('company_user_id')
            ->get()
            ->map(fn (SponsorMatch $match) => $this->matchRow($match))
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function companyMatchRows(User $company): array
    {
        return SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->where('company_user_id', $company->id)
            ->orderBy('idProposal')
            ->get()
            ->map(fn (SponsorMatch $match) => $this->matchRow($match))
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function eoMatchMap(Proposal $proposal): array
    {
        return SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
            ->where('idProposal', $proposal->idProposal)
            ->orderBy('company_user_id')
            ->get()
            ->mapWithKeys(fn (SponsorMatch $match) => [
                $match->company_user_id => $this->matchSnapshot($match),
            ])
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function companyMatchMap(User $company): array
    {
        return SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->where('company_user_id', $company->id)
            ->orderBy('idProposal')
            ->get()
            ->mapWithKeys(fn (SponsorMatch $match) => [
                $match->idProposal => $this->matchSnapshot($match),
            ])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function matchSnapshot(SponsorMatch $match): array
    {
        return [
            'idCampaign' => $match->idCampaign,
            'score' => $match->score,
            'reason' => $match->reason,
            'factors' => $match->factors,
            'event_scores' => $match->event_scores,
            'partial_sponsorship' => $match->partial_sponsorship,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function matchRow(SponsorMatch $match): array
    {
        return [
            'id' => $match->id,
            'direction' => $match->direction,
            'idProposal' => $match->idProposal,
            'company_user_id' => $match->company_user_id,
            'idCampaign' => $match->idCampaign,
            'score' => $match->score,
            'reason' => $match->reason,
            'factors' => $match->factors,
            'event_scores' => $match->event_scores,
            'partial_sponsorship' => $match->partial_sponsorship,
            'source' => $match->source,
            'input_hash' => $match->input_hash,
            'recomputed_at' => $match->recomputed_at?->toIso8601String(),
            'created_at' => $match->created_at?->toIso8601String(),
            'updated_at' => $match->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Inertia SSR memanggil Http client lokal; yang dilarang hanyalah
     * permintaan ke layanan eksternal.
     */
    private function assertNoGeminiRequest(): void
    {
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'generativelanguage.googleapis.com')
            || $request->hasHeader('x-goog-api-key'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeProposal(User $eo, array $overrides = []): Proposal
    {
        return Proposal::create(array_merge([
            'idUser' => $eo->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => 'Festival Musik Nusantara',
            'desctiption' => 'Konser musik tahunan dengan pembicara nasional.',
            'target_audience' => 'Mahasiswa dan masyarakat umum.',
            'location' => 'Samarinda',
            'needType' => 'Dana',
            'budgetMin' => 50_000_000,
            'budgetMax' => 100_000_000,
            'benefits' => 'Logo pada banner dan panggung.',
            'file_path' => 'proposals/test.pdf',
            'status' => 'published',
            'start_date' => now()->addMonth()->toDateString(),
            'end_date' => now()->addMonth()->addDay()->toDateString(),
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeProfile(User $company, array $overrides = []): CompanyProfile
    {
        $categories = $overrides['categories'] ?? [$this->kategori->idKategori];
        unset($overrides['categories']);

        $profile = CompanyProfile::create(array_merge([
            'idUser' => $company->id,
            'companyName' => 'PT Maju Jaya',
            'industry' => 'Teknologi',
            'description' => 'Perusahaan teknologi yang mendukung acara edukatif.',
            'campaign_Target' => 'Mahasiswa dan profesional muda.',
            'sponsorship_min' => 40_000_000,
            'sponsorship_max' => 120_000_000,
            'event_types' => 'Seminar, festival',
            'target_audience' => 'Mahasiswa',
        ], $overrides));

        $profile->categories()->sync($categories);

        return $profile;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeCampaign(User $company, array $overrides = []): Campaign
    {
        return Campaign::create(array_merge([
            'idUser' => $company->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => 'Campaign Teknologi 2026',
            'description' => 'Campaign untuk mendukung event teknologi.',
            'target_audience' => 'Mahasiswa',
            'budgetMin' => 40_000_000,
            'budgetMax' => 120_000_000,
            'supportType' => 'Dana',
            'estimatedParticipant' => 1000,
            'periodStart' => now()->subDay()->toDateString(),
            'periodEnd' => now()->addMonth()->toDateString(),
            'file_path' => 'campaigns/test.pdf',
            'status' => 'active',
        ], $overrides));
    }
}
