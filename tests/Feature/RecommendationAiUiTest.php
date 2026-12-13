<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\Kategori;
use App\Models\Payment;
use App\Models\Proposal;
use App\Models\SponsorMatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Privasi UI: penanda data contoh dan detail pembayaran internal tidak boleh
 * bocor ke props/HTML, dan label AI hanya tampil saat AI benar-benar dipakai.
 */
class RecommendationAiUiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Http::preventStrayRequests();
    }

    public function test_ai_label_only_appears_when_ranking_flag_is_on_and_ai_row_exists(): void
    {
        config([
            'services.gemini.key' => null,
            'recommendation_ai.ranking.enabled' => false,
        ]);

        [$company, $proposal] = $this->recommendationPair();

        // Kunjungan pertama membuat baris `matches` rule-based.
        $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk();

        $match = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->where('company_user_id', $company->id)
            ->where('idProposal', $proposal->idProposal)
            ->firstOrFail();

        $match->update([
            'ai_status' => 'ok',
            'ai_relevance' => 90,
            'ai_confidence' => 0.9,
            'ai_bonus' => 10,
            'ai_final_score' => 95,
            'ai_reason' => 'Relevansi semantik tinggi.',
        ]);

        // Flag mati: meski baris AI ada, label tidak boleh dikirim.
        $offProps = $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertFalse($offProps['recommendations']['data'][0]['ai_used']);
        $this->assertNull($offProps['recommendations']['data'][0]['ai_label']);
        $this->assertStringNotContainsString('analisis AI, belum diverifikasi', json_encode($offProps));

        // Flag hidup + baris AI valid: label jujur ditampilkan.
        config(['recommendation_ai.ranking.enabled' => true]);

        $onProps = $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertTrue($onProps['recommendations']['data'][0]['ai_used']);
        $this->assertSame('analisis AI, belum diverifikasi', $onProps['recommendations']['data'][0]['ai_label']);
    }

    public function test_recommendation_props_do_not_leak_demo_or_internal_markers(): void
    {
        config([
            'services.gemini.key' => null,
            'recommendation_ai.ranking.enabled' => true,
        ]);

        [$company] = $this->recommendationPair();

        $props = $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $json = (string) json_encode($props);

        foreach (['dummy', 'demo', 'data uji', 'data_origin', 'payment_channel', 'payment_method', 'ai_is_dummy'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $json);
        }
    }

    public function test_billing_props_hide_seed_payment_details(): void
    {
        $company = User::factory()->company()->create();

        Payment::create([
            'user_id' => $company->id,
            'provider' => 'xendit',
            'external_id' => 'INV-SUB-SPONSOR-'.$company->id,
            'plan_key' => 'premium',
            'role' => 'sponsor',
            'amount' => 99_000,
            'currency' => 'IDR',
            'status' => 'paid',
            'payment_method' => 'demo',
            'payment_channel' => 'seed',
            'paid_at' => now(),
        ]);

        $props = $this->actingAs($company)
            ->get(route('billing.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $json = (string) json_encode($props);

        foreach (['dummy', 'demo', 'data uji', 'payment_channel', 'payment_method', 'seed', 'SEED'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $json);
        }
    }

    public function test_stub_rows_are_ignored_for_ranking_exploration_and_ai_label_outside_testing_env(): void
    {
        config([
            'services.gemini.key' => null,
            'recommendation_ai.ranking.enabled' => true,
        ]);

        [$company, $proposal] = $this->recommendationPair();

        $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk();

        $match = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->where('company_user_id', $company->id)
            ->where('idProposal', $proposal->idProposal)
            ->firstOrFail();

        $match->update([
            'ai_status' => 'ok',
            'ai_model' => SponsorMatch::STUB_MODEL,
            'ai_relevance' => 98,
            'ai_confidence' => 0.95,
            'ai_bonus' => 15,
            'ai_final_score' => 99,
            'ai_exploration' => true,
            'ai_list_position' => 1,
            'ai_reason' => 'Balasan sintetis stub.',
        ]);

        $this->app->detectEnvironment(static fn (): string => 'local');

        try {
            $props = $this->actingAs($company)
                ->get(route('company.recommendations.index'))
                ->assertOk()
                ->viewData('page')['props'];

            $this->assertFalse($props['recommendations']['data'][0]['ai_used']);
            $this->assertNull($props['recommendations']['data'][0]['ai_label']);
            $this->assertStringNotContainsString(
                'analisis AI, belum diverifikasi',
                (string) json_encode($props),
            );
        } finally {
            $this->app->detectEnvironment(static fn (): string => 'testing');
        }
    }

    /**
     * @return array{0: User, 1: Proposal}
     */
    private function recommendationPair(): array
    {
        $kategori = Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Seminar dan festival teknologi.',
        ]);

        $company = User::factory()->company()->create();

        $profile = CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => 'PT Maju Jaya',
            'industry' => 'Teknologi',
            'description' => 'Perusahaan teknologi yang mendukung acara edukatif.',
            'campaign_Target' => 'Mahasiswa dan profesional muda.',
            'sponsorship_min' => 40_000_000,
            'sponsorship_max' => 120_000_000,
            'event_types' => 'Seminar, festival',
            'target_audience' => 'Mahasiswa',
        ]);
        $profile->categories()->sync([$kategori->idKategori]);

        $eo = User::factory()->create();
        $proposal = Proposal::create([
            'idUser' => $eo->id,
            'idKategori' => $kategori->idKategori,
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
        ]);

        return [$company, $proposal];
    }
}
