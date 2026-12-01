<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CompanyProfile;
use App\Models\Kategori;
use App\Models\Proposal;
use App\Models\ProposalEvent;
use App\Models\SponsorMatch;
use App\Models\User;
use App\Services\CompanyMatchingService;
use App\Services\RecommendationRankingService;
use App\Services\RecommendationScoringService;
use App\Services\SponsorMatchingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\ExpectationFailedException;
use Tests\TestCase;

/**
 * TAHAP 4 — skor dua tingkat, keadilan, dan transparansi.
 *
 * Semua pengujian memakai aturan di config/recommendation.php dan TIDAK
 * memakai jaringan. Faktor terlarang (premium, rating, usia akun, nama, dan
 * daerah tanpa preferensi) harus punya counterfactual delta 0.
 */
class RecommendationStage4Test extends TestCase
{
    use RefreshDatabase;

    /**
     * Kontrak skor sengaja ditulis di dalam test, bukan dibaca dari config.
     * Mengubah config/recommendation.php harus menggagalkan pengujian.
     */
    private const EXPECTED_WEIGHTS = [
        'category' => 0.28,
        'budget' => 0.24,
        'audience' => 0.16,
        'timing' => 0.12,
        'location' => 0.08,
        'benefits' => 0.12,
    ];

    /** Dua ambang level bukan nol yang dipakai secara lokal. */
    private const EXPECTED_LEVELS = [
        'Sangat cocok' => 78,
        'Cocok' => 58,
    ];

    /** Empat skor yang dihitung dari HAND_COMPONENT_FITS. */
    private const EXPECTED_SCORES = [
        'perfect' => 100,
        'partial' => 95,
        'gap' => 68,
        'sparse' => 88,
    ];

    /**
     * Nilai komponen 0..1 untuk empat skenario; null berarti data kurang.
     * Sumber angka ini adalah input yang sama dengan input pengujian layanan.
     *
     * @var array<string, array<string, float|null>>
     */
    private const HAND_COMPONENT_FITS = [
        'perfect' => [
            'category' => 1.0,
            'budget' => 1.0,
            'audience' => 1.0,
            'timing' => 1.0,
            'location' => 1.0,
            'benefits' => 1.0,
        ],
        'partial' => [
            'category' => 1.0,
            'budget' => 1.0,
            'audience' => 1.0,
            'timing' => 0.6,
            'location' => 1.0,
            'benefits' => null,
        ],
        'gap' => [
            'category' => 1.0,
            'budget' => 0.0,
            'audience' => 0.5,
            'timing' => 1.0,
            'location' => 1.0,
            'benefits' => 1.0,
        ],
        'sparse' => [
            'category' => 1.0,
            'budget' => 0.75,
            'audience' => null,
            'timing' => null,
            'location' => null,
            'benefits' => null,
        ],
    ];

    private Kategori $kategori;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Http::preventStrayRequests();

        $this->kategori = Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Kategori uji Tahap 4.',
        ]);
    }

    public function test_unverified_suspended_banned_and_admin_accounts_are_never_recommended(): void
    {
        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo);

        $valid = User::factory()->company()->create();
        $this->makeProfile($valid);

        foreach ([
            User::factory()->company()->unsubmitted()->create(),
            User::factory()->company()->suspended()->create(),
            User::factory()->company()->banned()->create(),
            User::factory()->admin()->create(),
        ] as $invalid) {
            $this->makeProfile($invalid);
        }

        app(SponsorMatchingService::class)->ensure($proposal);

        $rows = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
            ->where('idProposal', $proposal->idProposal)
            ->get();

        $this->assertCount(1, $rows);
        $this->assertSame($valid->id, (int) $rows->first()->company_user_id);
    }

    public function test_forbidden_factors_have_zero_counterfactual_delta(): void
    {
        /** @var RecommendationScoringService $scoring */
        $scoring = app(RecommendationScoringService::class);

        $base = $this->perfectInput();
        $variants = [
            'status_subscription' => ['status_subscription' => 'Premium'],
            'rating' => ['rating' => 5.0],
            'account_age_days' => ['account_age_days' => 3650],
            'organizer_name' => ['organizer_name' => 'Panitia Berbeda'],
            'lokasi tanpa preferensi wilayah' => [
                'location' => 'Papua',
                'candidate_regions' => null,
            ],
        ];

        foreach ($variants as $label => $changes) {
            $this->assertSame(
                $scoring->score($base)['score'],
                $scoring->score(array_merge($base, $changes))['score'],
                'Faktor terlarang berubah: '.$label,
            );
        }
    }

    public function test_empty_input_is_reported_as_missing_data_not_zero_fit(): void
    {
        /** @var RecommendationScoringService $scoring */
        $scoring = app(RecommendationScoringService::class);

        $result = $scoring->score([]);

        $this->assertSame(0, $result['score']);
        $this->assertCount(6, $result['data_less']);
        $this->assertStringContainsString('Data kurang:', $result['reason']);
        $this->assertStringNotContainsString('Kurang cocok:', $result['reason']);
        $this->assertSame(
            collect($result['data_less'])
                ->map(fn (string $label) => trim($label, ' .'))
                ->all(),
            $scoring->explanationFromFactors($result['factors'])['data_less'],
        );
    }

    public function test_event_bonus_only_counts_distinct_relevant_categories_and_respects_cap(): void
    {
        /** @var RecommendationScoringService $scoring */
        $scoring = app(RecommendationScoringService::class);

        config([
            'recommendation.event_scoring.per_distinct_category' => 2,
            'recommendation.event_scoring.max_distinct' => 2,
            'recommendation.event_scoring.max_bonus' => 3,
        ]);

        $events = collect([
            ['title' => 'Lomba', 'type' => 'kompetisi'],
            ['title' => 'Seminar', 'type' => 'seminar/talkshow'],
            ['title' => 'Bazar', 'type' => 'pameran/bazar'],
            ['title' => 'Konser', 'type' => 'hiburan'],
        ])->map(fn (array $event, int $index): array => $event + [
            'budget_needed' => 100_000_000,
            'starts_at' => now()->addMonth()->toDateString(),
        ])->values()->all();

        $input = $this->perfectInput($events);
        $result = $scoring->score($input);

        $this->assertSame(3, $result['event_bonus']);
        $this->assertSame($input['budget']['min'], 100_000_000);

        $duplicates = collect(range(1, 5))->map(fn (int $index): array => [
            'title' => 'Lomba '.$index,
            'type' => 'kompetisi',
            'budget_needed' => 100_000_000,
            'starts_at' => now()->addMonth()->toDateString(),
        ])->all();
        $duplicateResult = $scoring->score($this->perfectInput($duplicates));

        $this->assertSame(2, $duplicateResult['event_bonus']);
    }

    public function test_partial_sponsorship_uses_only_events_with_fund_data(): void
    {
        /** @var RecommendationScoringService $scoring */
        $scoring = app(RecommendationScoringService::class);

        $input = $this->perfectInput([
            [
                'id' => 42,
                'title' => 'Workshop',
                'type' => 'workshop',
                'budget_needed' => 120_000_000,
                'starts_at' => now()->addMonth()->toDateString(),
            ],
            [
                'title' => 'Tanpa Dana',
                'type' => 'lainnya',
                'budget_needed' => null,
                'starts_at' => now()->addMonth()->toDateString(),
            ],
        ]);
        $input['budget'] = ['min' => 300_000_000, 'max' => 400_000_000];
        $input['candidate_budget'] = ['min' => 50_000_000, 'max' => 150_000_000];

        $result = $scoring->score($input);

        $this->assertSame(
            'Cocok untuk disponsori sebagian: Workshop (Rp 120.000.000) [event_id=42]',
            $result['partial_sponsorship'],
        );
        $this->assertStringContainsString($result['partial_sponsorship'], $result['reason']);
        $this->assertNull($scoring->score(array_merge($input, ['events' => [
            ['title' => 'Tanpa Dana', 'type' => 'lainnya'],
        ]]))['partial_sponsorship']);
    }

    public function test_partial_sponsorship_is_persisted_for_recommendation(): void
    {
        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo, [
            'budgetMin' => 300_000_000,
            'budgetMax' => 400_000_000,
        ]);
        $workshop = ProposalEvent::create([
            'proposal_id' => $proposal->idProposal,
            'title' => 'Workshop',
            'type' => 'workshop',
            'description' => 'Rangkaian dengan dana sendiri.',
            'starts_at' => now()->addMonth()->toDateString(),
            'sort_order' => 1,
            'budget_needed' => 120_000_000,
        ]);

        $company = User::factory()->company()->create();
        $this->makeProfile($company);

        app(SponsorMatchingService::class)->ensure($proposal);

        $match = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
            ->where('idProposal', $proposal->idProposal)
            ->where('company_user_id', $company->id)
            ->firstOrFail();

        $this->assertSame(
            'Cocok untuk disponsori sebagian: Workshop (Rp 120.000.000) [event_id='.$workshop->id.']',
            $match->partial_sponsorship,
        );
        $this->assertSame('Workshop', $match->event_scores[0]['title']);
    }

    public function test_ranking_seed_is_stable_within_series_band(): void
    {
        /** @var RecommendationRankingService $ranking */
        $ranking = app(RecommendationRankingService::class);
        $date = '2026-11-28';

        $items = [
            ['company_id' => 11, 'name' => 'A', 'score' => 80],
            ['company_id' => 12, 'name' => 'B', 'score' => 79],
            ['company_id' => 13, 'name' => 'C', 'score' => 78],
        ];

        $first = $ranking->rank($items, 'company_id', $date);
        $second = $ranking->rank(array_reverse($items), 'company_id', $date);
        $renamed = $ranking->rank(array_map(fn (array $item): array => [
            'company_id' => $item['company_id'],
            'name' => 'Nama berbeda',
            'score' => $item['score'],
        ], $items), 'company_id', $date);

        $this->assertSame($first, $second);
        $this->assertSame(
            collect($first)->pluck('company_id')->all(),
            collect($renamed)->pluck('company_id')->all(),
        );
        $this->assertSame(
            $ranking->stableSeed(13, $date),
            substr(hash('sha256', '13|'.$date.'|sponsormatch-series'), 0, 16),
        );

        $seeds = collect($items)->mapWithKeys(fn (array $item): array => [
            $item['company_id'] => $ranking->stableSeed($item['company_id'], $date),
        ])->sort()->keys()->map(fn ($id) => (int) $id)->values()->all();
        $this->assertSame(
            $seeds,
            collect($first)->pluck('company_id')->map(fn ($id) => (int) $id)->all(),
        );
    }

    public function test_cold_start_slot_keeps_absolute_eligibility_rules(): void
    {
        /** @var RecommendationRankingService $ranking */
        $ranking = app(RecommendationRankingService::class);

        $valid = User::factory()->company()->create();
        $highExposure = User::factory()->company()->create();
        $suspended = User::factory()->company()->suspended()->create();
        $admin = User::factory()->admin()->create();

        foreach ([$valid, $highExposure, $suspended, $admin] as $user) {
            $this->makeProfile($user);
        }

        $eo = User::factory()->create();
        for ($i = 0; $i < 3; $i++) {
            $proposal = $this->makeProposal($eo, ['title' => 'Paparan '.$i]);
            SponsorMatch::create([
                'idProposal' => $proposal->idProposal,
                'company_user_id' => $highExposure->id,
                'score' => 50,
                'source' => 'profile',
                'direction' => SponsorMatch::DIRECTION_EO_TO_COMPANY,
            ]);
        }

        $items = $ranking->rank([
            ['company_id' => $valid->id, 'score' => 80],
            ['company_id' => $highExposure->id, 'score' => 80],
            ['company_id' => $suspended->id, 'score' => 80],
            ['company_id' => $admin->id, 'score' => 80],
        ]);
        $marked = $ranking->markColdStart($items, SponsorMatch::DIRECTION_EO_TO_COMPANY);
        $labelled = collect($marked)
            ->filter(fn (array $item) => isset($item['slot_label']))
            ->pluck('company_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $this->assertCount(1, $labelled);
        $this->assertContains($valid->id, $labelled);
        $this->assertNotContains($highExposure->id, $labelled);
        $this->assertNotContains($suspended->id, $labelled);
        $this->assertNotContains($admin->id, $labelled);
        $labelledItem = collect($marked)->first(fn (array $item): bool => (int) $item['company_id'] === $valid->id);
        $this->assertSame('Slot eksposur akun jarang tampil', $labelledItem['slot_label'] ?? null);
    }

    public function test_explanation_uses_only_factors_recorded_by_scoring(): void
    {
        /** @var RecommendationScoringService $scoring */
        $scoring = app(RecommendationScoringService::class);

        $input = $this->perfectInput([
            [
                'title' => 'Lomba',
                'type' => 'kompetisi',
                'budget_needed' => 100_000_000,
                'starts_at' => '2020-01-01',
                'sponsor_benefits' => null,
            ],
        ]);
        $input['candidate_benefits'] = null;
        $input['candidate_regions'] = ['Bandung'];
        $input['location'] = 'Papua';

        $result = $scoring->score($input);
        $explanation = $scoring->explanationFromFactors($result['factors']);

        $this->assertGreaterThanOrEqual(2, count($explanation['pros']));
        $this->assertLessThanOrEqual(3, count($explanation['pros']));
        $this->assertContains('Benefit yang ditawarkan sesuai yang diinginkan', $explanation['data_less']);
        $this->assertNotEmpty($explanation['cons']);
        $this->assertStringContainsString('Kurang cocok:', implode(' ', $explanation['cons']));
        $this->assertStringContainsString('Lokasi di luar wilayah', implode(' ', $explanation['cons']));
        $this->assertNotContains('Lokasi di luar wilayah', $explanation['pros']);
        $this->assertNotEmpty($explanation['events']);
        $this->assertStringContainsString('Lomba', $explanation['events'][0]);
        $this->assertNull($explanation['partial']);
    }

    public function test_campaign_exclusion_notice_is_visible_and_proposal_is_hidden(): void
    {
        config(['recommendation.limits.max_candidates' => 24]);

        $politics = Kategori::create([
            'name' => 'Politik',
            'deskripsiKategori' => 'Kategori sensitif yang dikecualikan.',
        ]);
        $eo = User::factory()->create();
        $excluded = $this->makeProposal($eo, ['idKategori' => $politics->idKategori, 'title' => 'Kampanye Politik']);
        $kept = $this->makeProposal($eo, ['title' => 'Festival Teknologi']);

        $company = User::factory()->company()->create();
        $profile = $this->makeProfile($company);
        $profile->categories()->sync([$politics->idKategori, $this->kategori->idKategori]);
        Campaign::create([
            'idUser' => $company->id,
            'idKategori' => $politics->idKategori,
            'title' => 'Campaign Tanpa Politik',
            'description' => 'Campaign dengan pengecualian eksplisit.',
            'target_audience' => 'Mahasiswa',
            'budgetMin' => 40_000_000,
            'budgetMax' => 200_000_000,
            'supportType' => 'Dana',
            'estimatedParticipant' => 1000,
            'periodStart' => now()->subDay()->toDateString(),
            'periodEnd' => now()->addMonth()->toDateString(),
            'file_path' => 'campaigns/exclusion.pdf',
            'status' => 'active',
            'exclusions' => 'Politik',
        ]);

        $props = $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame(1, $props['recommendations']['total']);
        $this->assertSame(
            $kept->idProposal,
            $props['recommendations']['data'][0]['proposal_id'],
        );
        $this->assertCount(1, $props['excluded_notices']);
        $this->assertSame($excluded->idProposal, $props['excluded_notices'][0]['proposal_id']);
        $this->assertStringContainsString('pengecualian', $props['excluded_notices'][0]['reason']);
        $this->assertDatabaseMissing('matches', [
            'direction' => SponsorMatch::DIRECTION_COMPANY_TO_EO,
            'idProposal' => $excluded->idProposal,
            'company_user_id' => $company->id,
        ]);
        $this->assertTrue(app(CompanyMatchingService::class)->excludedNotices($company) !== []);
    }

    public function test_taxonomy_synonyms_english_abbreviations_and_unmapped_text(): void
    {
        /** @var RecommendationScoringService $scoring */
        $scoring = app(RecommendationScoringService::class);

        $mapped = [
            'Konser musik' => 'musik',
            'Live Music' => 'musik',
            'Tech startup' => 'teknologi',
            'AI' => 'teknologi',
            'IT' => 'teknologi',
            'Marathon' => 'olahraga',
            'Football' => 'olahraga',
            'Kampus' => 'pendidikan',
            'Sustainability' => 'lingkungan',
            'Fashion show' => 'fashion',
        ];

        foreach ($mapped as $text => $expectedKey) {
            $this->assertSame($expectedKey, $scoring->normalizeCategory($text), 'Taksonomi tidak dikenali: '.$text);
        }

        $unmapped = ['tekhnologi', 'teknolgi', 'musiik', 'olympiade', 'lomba', 'ngopi'];
        foreach ($unmapped as $text) {
            $this->assertNull($scoring->normalizeCategory($text), 'Teks seharusnya belum dipetakan: '.$text);
        }

        $this->assertNull($scoring->normalizeCategory('Politik'));
        $this->assertSame('politik', $scoring->normalizeCategory('Politik', true));

        $result = $scoring->score([
            'category' => 'tekhnologi',
            'candidate_categories' => ['Teknologi'],
        ]);

        $this->assertSame([], $scoring->calculatedFactors($result['factors']));
        $this->assertContains('Kategori sesuai dengan minat/campaign perusahaan.', $result['data_less']);
        $this->assertStringContainsString('Data kurang:', $result['reason']);
        $this->assertStringNotContainsString('Kurang cocok:', $result['reason']);
    }

    public function test_location_hierarchy_national_and_missing_preference_are_distinguished(): void
    {
        /** @var RecommendationScoringService $scoring */
        $scoring = app(RecommendationScoringService::class);

        $locationLabel = 'Lokasi termasuk wilayah yang dicari (sinyal lunak).';

        foreach ([
            ['Kota Bandung', ['Jabar']],
            ['Bandung', ['Jawa Barat']],
            ['Bandung', ['Jawa']],
            ['Samarinda', ['Nasional']],
        ] as [$location, $regions]) {
            $result = $scoring->score(['location' => $location, 'candidate_regions' => $regions]);

            $this->assertSame(100, $result['score'], 'Wilayah tidak cocok: '.$location);
            $this->assertContains($locationLabel, $result['factors']);
            $this->assertSame([], $result['explanation']['cons']);
        }

        $mismatch = $scoring->score(['location' => 'Samarinda', 'candidate_regions' => ['Jawa']]);
        $this->assertSame(0, $mismatch['score']);
        $this->assertStringContainsString('Lokasi di luar wilayah', implode(' ', $mismatch['explanation']['cons']));
        $this->assertStringContainsString('Lokasi di luar wilayah', $mismatch['reason']);

        foreach ([
            ['location' => null, 'candidate_regions' => ['Jabar']],
            ['location' => 'Bandung', 'candidate_regions' => []],
        ] as $missing) {
            $result = $scoring->score($missing);

            $this->assertSame(0, $result['score']);
            $this->assertContains($locationLabel, $result['data_less']);
            $this->assertSame([], $result['explanation']['cons']);
            $this->assertStringContainsString('Data kurang:', $result['reason']);
            $this->assertStringNotContainsString('Kurang cocok:', $result['reason']);
        }
    }

    public function test_manual_component_scores_match_configured_weights(): void
    {
        /** @var RecommendationScoringService $scoring */
        $scoring = app(RecommendationScoringService::class);

        // Diperiksa lebih dulu supaya kegagalan config langsung menampilkan
        // nilai lama, nilai baru, dan selisihnya.
        $this->assertConfigContract();

        $perfect = $this->perfectInput();
        unset($perfect['events']);
        $perfectExpected = $this->handScore(self::HAND_COMPONENT_FITS['perfect']);
        $this->assertSame(
            self::EXPECTED_SCORES['perfect'],
            $perfectExpected,
            'Hitungan manual skor sempurna tidak lagi menghasilkan 100.',
        );
        $this->assertSame(
            $perfectExpected,
            $scoring->score($perfect)['score'],
            'Skor layanan berbeda dari hitungan manual: semua komponen cocok.',
        );

        // (0.28 + 0.24 + 0.16 + 0.12*0.6 + 0.08) / 0.88 = 0.9455 -> 95
        $partial = $perfect;
        $partial['event_start'] = now()->subMonths(2)->toDateString();
        $partial['event_end'] = now()->toDateString();
        $partial['candidate_benefits'] = null;
        $partialExpected = $this->handScore(self::HAND_COMPONENT_FITS['partial']);
        $partialResult = $scoring->score($partial);
        $this->assertSame(
            self::EXPECTED_SCORES['partial'],
            $partialExpected,
            'Hitungan manual skor jadwal sebagian tidak lagi menghasilkan 95.',
        );
        $this->assertSame(
            $partialExpected,
            $partialResult['score'],
            'Skor layanan berbeda dari hitungan manual: jadwal sebagian, benefit kosong.',
        );
        $this->assertSame([], $partialResult['event_scores']);
        $this->assertSame(['Benefit yang ditawarkan sesuai yang diinginkan.'], $partialResult['data_less']);

        // 0.28 + 0 + 0.16*0.5 + 0.12 + 0.08 + 0.12 = 0.68 -> 68
        $gap = $perfect;
        $gap['budget'] = ['min' => 500_000_000, 'max' => 600_000_000];
        $gap['candidate_budget'] = ['min' => 100_000_000, 'max' => 200_000_000];
        $gap['audience'] = 'Mahasiswa Umum';
        $gap['candidate_audience'] = 'Mahasiswa Profesional';
        $gapExpected = $this->handScore(self::HAND_COMPONENT_FITS['gap']);
        $gapResult = $scoring->score($gap);
        $this->assertSame(
            self::EXPECTED_SCORES['gap'],
            $gapExpected,
            'Hitungan manual skor anggaran/audiens tidak lagi menghasilkan 68.',
        );
        $this->assertSame(
            $gapExpected,
            $gapResult['score'],
            'Skor layanan berbeda dari hitungan manual: anggaran tak overlap, audiens setengah.',
        );
        $this->assertSame([], $gapResult['data_less']);

        // (0.28*1 + 0.24*0.75) / 0.52 = 0.8846 -> 88
        $sparse = [
            'category' => 'Teknologi',
            'candidate_categories' => ['Teknologi'],
            'budget' => ['min' => 100_000_000, 'max' => 200_000_000],
            'candidate_budget' => ['min' => 225_000_000, 'max' => 325_000_000],
        ];
        $sparseExpected = $this->handScore(self::HAND_COMPONENT_FITS['sparse']);
        $sparseResult = $scoring->score($sparse);
        $this->assertSame(
            self::EXPECTED_SCORES['sparse'],
            $sparseExpected,
            'Hitungan manual skor data jarang tidak lagi menghasilkan 88.',
        );
        $this->assertSame(
            $sparseExpected,
            $sparseResult['score'],
            'Skor layanan berbeda dari hitungan manual: hanya kategori dan anggaran.',
        );
        $this->assertCount(4, $sparseResult['data_less']);
    }

    /**
     * Meta-test: pengawas kontrak harus menolak perubahan bobot konfigurasi.
     * Konfigurasi dikembalikan sebelum test selesai, sehingga suite tetap hijau.
     */
    public function test_config_guard_detects_a_changed_weight(): void
    {
        $original = config('recommendation.weights.category');

        try {
            config(['recommendation.weights.category' => 0.99]);
            $failure = null;

            try {
                $this->assertConfigContract();
            } catch (ExpectationFailedException $exception) {
                $failure = $exception;
            }

            $this->assertNotNull($failure, 'Pengawas kontrak harus menolak bobot yang diubah.');
            $message = $failure === null ? '' : $failure->getMessage();
            $this->assertStringContainsString('category config=0.99, kontrak=0.28, selisih=+0.7100', $message);
            $this->assertStringContainsString('0.99', $message);
            $this->assertStringContainsString('0.28', $message);
            $this->assertStringContainsString('+0.7100', $message);
        } finally {
            config(['recommendation.weights.category' => $original]);
        }

        $this->assertConfigContract();
    }

    public function test_cold_start_label_is_exposed_in_eo_recommendations(): void
    {
        config([
            'recommendation.cold_start.slots' => 1,
            'recommendation.cold_start.top_n' => 5,
            'recommendation.cold_start.max_impressions' => 2,
        ]);

        $eo = User::factory()->create();
        $proposal = $this->makeProposal($eo);

        $rare = User::factory()->company()->create();
        $this->makeProfile($rare);
        $frequent = User::factory()->company()->create();
        $this->makeProfile($frequent);

        for ($i = 1; $i <= 3; $i++) {
            $exposed = $this->makeProposal($eo, ['title' => 'Paparan sponsor '.$i]);
            SponsorMatch::create([
                'idProposal' => $exposed->idProposal,
                'company_user_id' => $frequent->id,
                'score' => 50,
                'source' => 'profile',
                'direction' => SponsorMatch::DIRECTION_EO_TO_COMPANY,
            ]);
        }

        app(SponsorMatchingService::class)->ensure($proposal);

        $items = $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk()
            ->viewData('page')['props']['recommendations']['data'];

        $this->assertCount(2, $items);
        $labelled = collect($items)->filter(fn (array $item): bool => $item['slot_label'] !== null)->values();
        $this->assertCount(1, $labelled);
        $this->assertSame($rare->id, $labelled[0]['company_id']);
        $this->assertSame(
            'Slot eksposur akun jarang tampil',
            $labelled[0]['slot_label'],
        );
        $this->assertNull(collect($items)->first(fn (array $item): bool => $item['company_id'] === $frequent->id)['slot_label']);
        $this->assertNoGeminiRequest();
    }

    public function test_cold_start_label_is_exposed_in_company_recommendations(): void
    {
        config([
            'recommendation.cold_start.slots' => 1,
            'recommendation.cold_start.top_n' => 5,
            'recommendation.cold_start.max_impressions' => 2,
        ]);

        $company = User::factory()->company()->create();
        $this->makeProfile($company);

        $rareEo = User::factory()->create();
        $rareProposal = $this->makeProposal($rareEo, ['title' => 'Proposal EO jarang tampil']);
        $frequentEo = User::factory()->create();
        $frequentProposal = $this->makeProposal($frequentEo, ['title' => 'Proposal EO sering tampil']);

        // Paparan dihitung per proposal, bukan per perusahaan: tiga perusahaan
        // lain yang pernah melihat proposal ini membuatnya tidak lagi "jarang".
        for ($i = 1; $i <= 3; $i++) {
            $viewer = User::factory()->company()->create();
            SponsorMatch::create([
                'idProposal' => $frequentProposal->idProposal,
                'company_user_id' => $viewer->id,
                'score' => 50,
                'source' => 'profile',
                'direction' => SponsorMatch::DIRECTION_COMPANY_TO_EO,
            ]);
        }

        app(CompanyMatchingService::class)->ensure($company);

        $items = $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->viewData('page')['props']['recommendations']['data'];

        $this->assertCount(2, $items);
        $labelled = collect($items)->filter(fn (array $item): bool => $item['slot_label'] !== null)->values();
        $this->assertCount(1, $labelled);
        $this->assertSame($rareProposal->idProposal, $labelled[0]['proposal_id']);
        $this->assertSame('Slot eksposur akun jarang tampil', $labelled[0]['slot_label']);
        $this->assertNoGeminiRequest();
    }

    /**
     * Hitung skor manual HANYA dari EXPECTED_WEIGHTS. Komponen tanpa data
     * dibuang, bobot sisanya dinormalisasi ulang, lalu dibulatkan ke int.
     * Fungsi ini tidak membaca config sama sekali.
     *
     * @param  array<string, float|null>  $fit
     */
    private function handScore(array $fit): int
    {
        $weighted = 0.0;
        $available = 0.0;

        foreach ($fit as $component => $value) {
            if ($value === null) {
                continue;
            }

            $weight = self::EXPECTED_WEIGHTS[$component];
            $weighted += $value * $weight;
            $available += $weight;
        }

        return (int) round($weighted / max(0.0001, $available) * 100);
    }

    /**
     * Bandingkan config aktual dengan konstanta lokal. Pesan kegagalan
     * memuat nilai config, nilai kontrak, dan selisihnya secara eksplisit.
     */
    private function assertConfigContract(): void
    {
        /** @var array<string, mixed> $liveWeights */
        $liveWeights = config('recommendation.weights', []);

        foreach (self::EXPECTED_WEIGHTS as $component => $expected) {
            $actual = $liveWeights[$component] ?? null;
            $delta = is_numeric($actual)
                ? sprintf('%+.4f', (float) $actual - $expected)
                : 'n/a';

            $this->assertSame(
                $expected,
                $actual,
                sprintf(
                    'bobot config berubah: %s config=%s, kontrak=%s, selisih=%s',
                    $component,
                    var_export($actual, true),
                    var_export($expected, true),
                    $delta,
                ),
            );
        }

        /** @var array<string, mixed> $liveLevels */
        $liveLevels = config('recommendation.levels', []);

        foreach (self::EXPECTED_LEVELS as $label => $expected) {
            $actual = $liveLevels[$label] ?? null;
            $delta = is_numeric($actual)
                ? sprintf('%+d', (int) $actual - $expected)
                : 'n/a';

            $this->assertSame(
                $expected,
                $actual,
                sprintf(
                    'ambang level config berubah: %s config=%s, kontrak=%s, selisih=%s',
                    $label,
                    var_export($actual, true),
                    var_export($expected, true),
                    $delta,
                ),
            );
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $events
     * @return array<string, mixed>
     */
    private function perfectInput(array $events = []): array
    {
        return [
            'category' => 'Teknologi',
            'candidate_categories' => [
                'Teknologi', 'Olahraga', 'Pendidikan', 'Kuliner', 'Musik',
            ],
            'budget' => ['min' => 100_000_000, 'max' => 200_000_000],
            'candidate_budget' => ['min' => 50_000_000, 'max' => 300_000_000],
            'audience' => 'Mahasiswa',
            'candidate_audience' => 'Mahasiswa',
            'event_start' => now()->addMonth()->toDateString(),
            'event_end' => now()->addMonth()->addDay()->toDateString(),
            'period_start' => now()->subMonth()->toDateString(),
            'period_end' => now()->addMonths(2)->toDateString(),
            'location' => 'Bandung',
            'candidate_regions' => ['Jabar'],
            'benefits' => 'Logo, booth',
            'candidate_benefits' => 'Logo, booth',
            'events' => $events,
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
            'desctiption' => 'Konser musik tahunan.',
            'target_audience' => 'Mahasiswa',
            'location' => 'Bandung',
            'needType' => 'Dana',
            'budgetMin' => 50_000_000,
            'budgetMax' => 100_000_000,
            'benefits' => 'Logo pada banner.',
            'file_path' => 'proposals/stage4.pdf',
            'status' => 'published',
            'start_date' => now()->addMonth()->toDateString(),
            'end_date' => now()->addMonth()->addDay()->toDateString(),
        ], $overrides));
    }

    private function makeProfile(User $company): CompanyProfile
    {
        $profile = CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => 'PT Tahap Empat',
            'industry' => 'Teknologi',
            'description' => 'Perusahaan teknologi yang mendukung acara.',
            'sponsorship_min' => 40_000_000,
            'sponsorship_max' => 120_000_000,
            'event_types' => 'Seminar, festival',
            'target_audience' => 'Mahasiswa',
        ]);
        $profile->categories()->sync([$this->kategori->idKategori]);

        return $profile;
    }
}
