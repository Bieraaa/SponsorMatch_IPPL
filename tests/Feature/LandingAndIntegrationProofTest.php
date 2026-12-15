<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\Kategori;
use App\Models\Proposal;
use App\Models\SponsorMatch;
use App\Models\User;
use App\Services\GeminiClient;
use App\Services\PhpExecutionBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakePdf;
use Tests\TestCase;

/**
 * Kelompok 5 (Landing Page) & Kelompok 6 (Pembuktian pipeline HTTP Gemini
 * dengan Http::fake() + Http::preventStrayRequests(), tanpa jaringan nyata).
 */
class LandingAndIntegrationProofTest extends TestCase
{
    use RefreshDatabase;

    private Kategori $kategori;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->kategori = Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Event dan konferensi teknologi.',
        ]);
    }

    public function test_landing_page_passes_pricing_config_and_matches_copy_and_border_decisions(): void
    {
        config()->set('extraction.rate_limit.premium_per_user_multiplier', 4);
        config()->set('subscription.recommendation_limits.premium', 30);

        $this->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('landing/Index')
                ->where('pricingConfig.extraction_multiplier', 4)
                ->where('pricingConfig.premium_recommendations', 30),
            );

        $whyUs = file_get_contents(resource_path('js/components/landing/WhyUs.vue')) ?: '';
        $faq = file_get_contents(resource_path('js/components/landing/Faq.vue')) ?: '';
        $pricing = file_get_contents(resource_path('js/components/landing/Pricing.vue')) ?: '';

        // A1: kotak terluar WhyUs tanpa border-sm-amber, tetapi kartu kecil di dalamnya tetap punya.
        $this->assertStringNotContainsString(
            'rounded-xl border-[0.5px] border-sm-amber bg-[linear-gradient',
            $whyUs,
        );
        $this->assertStringContainsString(
            'rounded-xl border-[0.5px] border-sm-amber bg-sm-card',
            $whyUs,
        );

        // Keputusan 6: teks netral di WhyUs dan Faq tanpa "deterministik".
        $this->assertStringNotContainsString('deterministik', strtolower($whyUs));
        $this->assertStringNotContainsString('deterministik', strtolower($faq));
        $this->assertStringContainsString('pencocokan terstruktur', strtolower($whyUs));
        $this->assertStringContainsString('pencocokan terstruktur', strtolower($faq));

        // A2: kedua kartu Premium punya tinggi sejajar & narasi follow-up jujur.
        $this->assertStringContainsString('lg:items-stretch', $pricing);
        $this->assertStringContainsString('flex h-full', $pricing);
        $this->assertStringContainsString('aktif saat penjadwalan server berjalan', $pricing);
    }

    public function test_pdf_extraction_real_gemini_http_pipeline_handles_success_empty_key_429_and_broken_json(): void
    {
        // Pastikan PhpExecutionBudget menyuntikkan batas 0 (tidak terbatas) agar tidak menyentuh php.ini.
        $this->app->instance(PhpExecutionBudget::class, new PhpExecutionBudget(static fn (): int => 0));
        $this->app->forgetInstance(GeminiClient::class);

        $eo = User::factory()->create();
        $pdfText = "Tech Innovation Expo 2026\nLokasi: Bandung\nTanggal: 15 Desember 2026\n"
            ."Anggaran: Rp 50.000.000 - Rp 100.000.000\nTarget Audiens: Mahasiswa dan developer\n"
            ."Kebutuhan: Dana\nBenefit: Logo panggung utama dan booth pameran.";

        // 1. Sukses melalui pipeline HTTP Gemini nyata (Http::fake).
        config([
            'services.gemini.enabled' => true,
            'services.gemini.key' => 'fake-gemini-key-for-http-test',
            'services.gemini.model' => 'gemini-3.8-flash',
            'extraction.enabled' => true,
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'modelVersion' => 'gemini-3.8-flash-001',
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'title' => 'Tech Innovation Expo 2026',
                                'category' => 'Teknologi',
                                'description' => 'Pameran inovasi teknologi nasional di Bandung.',
                                'target_audience' => 'Mahasiswa dan developer',
                                'location' => 'Bandung',
                                'start_date' => '2026-12-15',
                                'end_date' => '2026-12-15',
                                'budget_min' => 50_000_000,
                                'budget_max' => 100_000_000,
                                'need_type' => 'Dana',
                                'benefits' => 'Logo panggung utama dan booth pameran.',
                            ]),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $this->actingAs($eo)
            ->post(route('proposals.ekstrak'), [
                'file' => FakePdf::withText('expo.pdf', $pdfText),
                'ai_extraction_consent' => '1',
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('source', 'gemini')
            ->assertJsonPath('fields.title', 'Tech Innovation Expo 2026')
            ->assertJsonPath('fields.location', 'Bandung');

        $this->assertDatabaseCount('proposal', 0);

        // 2. Kunci API kosong -> 0 panggilan HTTP, fallback ke parser regex lokal.
        $this->resetHttp();
        config(['services.gemini.key' => '']);

        $emptyKeyResponse = $this->actingAs($eo)
            ->post(route('proposals.ekstrak'), [
                'file' => FakePdf::withText('expo-nokey.pdf', $pdfText),
                'ai_extraction_consent' => '1',
            ], ['Accept' => 'application/json']);

        $emptyKeyResponse->assertOk()->assertJsonPath('source', 'regex');
        Http::assertNothingSent();

        // 3. HTTP 429 (kuota habis) -> tidak 500, tidak bocor kunci, fallback parser regex.
        $this->resetHttp();
        config(['services.gemini.key' => 'fake-gemini-key-for-http-test']);
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['status' => 'RESOURCE_EXHAUSTED', 'message' => 'Quota exceeded.'],
            ], 429),
        ]);

        $quotaResponse = $this->actingAs($eo)
            ->post(route('proposals.ekstrak'), [
                'file' => FakePdf::withText('expo-429.pdf', $pdfText),
                'ai_extraction_consent' => '1',
            ], ['Accept' => 'application/json']);

        $quotaResponse->assertOk()->assertJsonPath('source', 'regex');
        $this->assertStringNotContainsString('fake-gemini-key-for-http-test', $quotaResponse->getContent() ?: '');

        // 4. JSON rusak dari Gemini -> tidak 500, fallback parser regex.
        $this->resetHttp();
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [['text' => '{json rusak tidak tertutup']],
                    ],
                ]],
            ], 200),
        ]);

        $this->actingAs($eo)
            ->post(route('proposals.ekstrak'), [
                'file' => FakePdf::withText('expo-broken.pdf', $pdfText),
                'ai_extraction_consent' => '1',
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('source', 'regex');
    }

    public function test_recommendation_ai_precompute_http_pipeline_respects_policies_persists_model_and_falls_back(): void
    {
        $this->app->instance(PhpExecutionBudget::class, new PhpExecutionBudget(static fn (): int => 0));
        $this->app->forgetInstance(GeminiClient::class);

        config([
            'services.gemini.enabled' => true,
            'services.gemini.key' => 'fake-gemini-rec-key',
            'recommendation_ai.enabled' => true,
            'recommendation_ai.model' => 'gemini-3.8-flash',
            'recommendation_ai.thinking_level' => 'low',
            'recommendation_ai.max_bonus_points' => 15,
            'recommendation_ai.min_confidence' => 0.4,
        ]);

        $dummyMatch = $this->createMatchPair('dummy', 'Expo Teknologi Kampus', 'PT Inovasi Digital');
        $realMatch = $this->createMatchPair('real', 'Konferensi Bisnis Nasional', 'PT Mitra Nyata');

        // 1. Policy = off -> 0 HTTP call.
        config(['recommendation_ai.data_policy' => 'off']);
        $this->resetHttp();

        Artisan::call('recommendations:precompute-ai', ['--limit' => 5]);
        Http::assertNothingSent();

        // 2. Policy = dummy_only -> hanya pasangan dummy yang dikirim; pasangan real dilewati.
        config(['recommendation_ai.data_policy' => 'dummy_only']);
        $this->resetHttp();
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'modelVersion' => 'gemini-3.8-flash-preview',
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'relevance' => 84,
                                'confidence' => 0.85,
                                'reasons' => ['Audiens teknologi selaras dengan fokus industri sponsor.'],
                                'opportunities' => ['Sesi talkshow produk'],
                            ]),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        Artisan::call('recommendations:precompute-ai', ['--limit' => 5]);

        Http::assertSentCount(1);
        $dummyMatch->refresh();
        $realMatch->refresh();

        $this->assertSame('ok', $dummyMatch->ai_status);
        $this->assertSame('gemini-3.8-flash-preview', $dummyMatch->ai_model);
        $this->assertSame(84, $dummyMatch->ai_relevance);
        $this->assertSame('pending', $realMatch->ai_status);
        $this->assertNull($realMatch->ai_relevance);

        // 3. Policy = all_minimal -> pasangan real diproses dengan payload bebas PII.
        config(['recommendation_ai.data_policy' => 'all_minimal']);
        $this->resetHttp();
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'modelVersion' => 'gemini-3.8-flash-preview',
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'relevance' => 78,
                                'confidence' => 0.8,
                                'reasons' => ['Kesesuaian tema bisnis dan target peserta.'],
                                'opportunities' => ['Booth konsultasi'],
                            ]),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        Artisan::call('recommendations:precompute-ai', ['--limit' => 5]);

        Http::assertSentCount(1);
        $realMatch->refresh();
        $this->assertSame('ok', $realMatch->ai_status);
        $this->assertSame('gemini-3.8-flash-preview', $realMatch->ai_model);
        $this->assertSame(78, $realMatch->ai_relevance);

        // 4. Saat panggilan berikutnya gagal (HTTP 500), hasil AI valid terakhir tetap dipertahankan (fallback aman).
        $this->resetHttp();
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['status' => 'INTERNAL', 'message' => 'Temporary outage'],
            ], 500),
        ]);

        Artisan::call('recommendations:precompute-ai', ['--limit' => 1, '--force' => true]);

        $dummyMatch->refresh();
        $this->assertSame(84, $dummyMatch->ai_relevance);
        $this->assertSame('gemini-3.8-flash-preview', $dummyMatch->ai_model);
    }

    private function createMatchPair(string $origin, string $proposalTitle, string $companyName): SponsorMatch
    {
        $eo = User::factory()->create();
        $eo->forceFill(['data_origin' => $origin])->save();

        $company = User::factory()->company()->create();
        $company->forceFill(['data_origin' => $origin])->save();

        CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => $companyName,
            'industry' => 'Teknologi',
            'sponsorship_min' => 10_000_000,
            'sponsorship_max' => 100_000_000,
        ]);

        $proposal = Proposal::create([
            'idUser' => $eo->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => $proposalTitle,
            'desctiption' => 'Acara kolaborasi tahunan.',
            'target_audience' => 'Mahasiswa dan profesional muda',
            'location' => 'Jakarta',
            'needType' => 'Dana',
            'budgetMin' => 15_000_000,
            'budgetMax' => 50_000_000,
            'benefits' => 'Logo dan booth pameran',
            'file_path' => 'proposals/sample.pdf',
            'status' => 'published',
            'start_date' => now()->addDays(20)->toDateString(),
            'end_date' => now()->addDays(22)->toDateString(),
        ]);
        $proposal->forceFill(['data_origin' => $origin])->save();

        return SponsorMatch::create([
            'direction' => SponsorMatch::DIRECTION_EO_TO_COMPANY,
            'company_user_id' => $company->id,
            'idProposal' => $proposal->idProposal,
            'score' => 72,
            'factors' => ['category' => 100],
            'generateAt' => now(),
        ]);
    }

    private function resetHttp(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
    }
}
