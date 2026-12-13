<?php

namespace Tests\Feature;

use App\Console\Commands\RecommendationsEvaluateCommand;
use App\Models\CompanyProfile;
use App\Models\Kategori;
use App\Models\Proposal;
use App\Models\SponsorMatch;
use App\Models\User;
use App\Services\RecommendationRankingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Metrik evaluasi hybrid AI: NDCG@5 untuk tiga varian urutan, seberapa
 * sering AI mengubah komposisi top-5, dan CSV pooling kandidat top-5.
 * Tidak ada request jaringan.
 */
class RecommendationsEvaluateAiMetricsTest extends TestCase
{
    use RefreshDatabase;

    public function test_ndcg_prefers_hybrid_then_exploration_over_rule_only(): void
    {
        $rows = [
            $this->row(1, 'Perusahaan A', 90, 40),
            $this->row(2, 'Perusahaan B', 80, 95),
            $this->row(3, 'Perusahaan C', 70, 35),
            $this->row(4, 'Perusahaan D', 60, 30),
            $this->row(5, 'Perusahaan E', 50, 85),
            $this->row(6, 'Perusahaan F', 40, 25, true, 5),
        ];

        $labels = [
            'Festival Uji' => [
                'Perusahaan A' => 'tidak',
                'Perusahaan B' => 'cocok',
                'Perusahaan C' => 'ragu',
                'Perusahaan D' => 'tidak',
                'Perusahaan E' => 'cocok',
                'Perusahaan F' => 'cocok',
            ],
        ];

        $method = new ReflectionMethod(RecommendationsEvaluateCommand::class, 'ndcgVariants');
        $method->setAccessible(true);

        /** @var array<string, mixed> $result */
        $result = $method->invoke(
            new RecommendationsEvaluateCommand,
            ['Festival Uji' => $rows],
            app(RecommendationRankingService::class),
            $labels,
        );

        $this->assertSame(1, $result['evaluated_proposals']);

        $rule = (float) $result['ndcg_at_5_rule'];
        $hybrid = (float) $result['ndcg_at_5_hybrid'];
        $exploration = (float) $result['ndcg_at_5_hybrid_exploration'];

        // Urutan rule-based memburuk; AI menaikkan relevansi, lalu slot
        // eksplorasi menempatkan kandidat lintas kategori yang juga relevan.
        $this->assertLessThan($hybrid, $rule);
        $this->assertLessThan($exploration, $hybrid);

        // AI mengubah komposisi top-5 pada 100% proposal yang dievaluasi.
        $this->assertSame('1', $result['top5_changed_hybrid_rate']);
        $this->assertSame('1', $result['top5_changed_exploration_rate']);

        // CSV pooling tetap terbentuk dan tidak menandai varian asal.
        $pooled = $result['pooled_candidates'];
        $this->assertCount(6, $pooled);
        $this->assertSame(['proposal', 'company'], array_keys($pooled[0]));

        // Semua kandidat sudah berlabel pada fixture ini.
        $this->assertSame(0, $result['unlabeled_top5']['rule']);
        $this->assertSame(0, $result['unlabeled_top5']['hybrid_exploration']);
    }

    public function test_ndcg_variants_still_pool_top5_without_any_labels(): void
    {
        $rows = [
            $this->row(1, 'Perusahaan A', 90, 40),
            $this->row(2, 'Perusahaan B', 80, 95),
            $this->row(3, 'Perusahaan C', 70, 35),
            $this->row(4, 'Perusahaan D', 60, 30),
            $this->row(5, 'Perusahaan E', 50, 85),
            $this->row(6, 'Perusahaan F', 40, 25, true, 5),
        ];

        $method = new ReflectionMethod(RecommendationsEvaluateCommand::class, 'ndcgVariants');
        $method->setAccessible(true);

        /** @var array<string, mixed> $result */
        $result = $method->invoke(
            new RecommendationsEvaluateCommand,
            ['Festival Uji' => $rows],
            app(RecommendationRankingService::class),
            [],
        );

        $this->assertSame('label belum tersedia', $result['status']);
        $this->assertSame('label belum tersedia', $result['ndcg_at_5_rule']);
        $this->assertSame('label belum tersedia', $result['ndcg_at_5_hybrid']);
        $this->assertSame('label belum tersedia', $result['ndcg_at_5_hybrid_exploration']);
        $this->assertSame('1', $result['top5_changed_hybrid_rate']);
        $this->assertSame('1', $result['top5_changed_exploration_rate']);
        $this->assertCount(6, $result['pooled_candidates']);
        $this->assertSame(5, $result['unlabeled_top5']['rule']);
        $this->assertSame(5, $result['unlabeled_top5']['hybrid']);
        $this->assertSame(5, $result['unlabeled_top5']['hybrid_exploration']);
    }

    public function test_command_reports_top5_change_rates_without_labels_while_keeping_ndcg_unlabeled(): void
    {
        $this->createEvaluateFixture();

        $poolingPath = tempnam(sys_get_temp_dir(), 'evaluate-pooling-nolabel-');
        $this->assertIsString($poolingPath);

        try {
            $exitCode = Artisan::call('recommendations:evaluate', [
                '--source' => 'database',
                '--pooling' => $poolingPath,
            ]);
            $this->assertSame(0, $exitCode);

            $output = Artisan::output();

            $this->assertMatchesRegularExpression('/NDCG@5 rule-based\s*\|\s*-\s*\|\s*label belum tersedia/', $output);
            $this->assertMatchesRegularExpression('/Top-5 berubah karena AI\s*\|\s*-\s*\|\s*1\b/', $output);
            $this->assertMatchesRegularExpression('/Top-5 berubah karena AI \+ eksplorasi\s*\|\s*-\s*\|\s*1\b/', $output);
        } finally {
            @unlink($poolingPath);
        }
    }

    public function test_command_reports_ndcg_rows_in_database_mode(): void
    {
        $this->createEvaluateFixture();

        $labelsPath = tempnam(sys_get_temp_dir(), 'evaluate-labels-');
        $this->assertIsString($labelsPath);
        file_put_contents($labelsPath, implode("\n", [
            'Festival Uji,Perusahaan A,tidak',
            'Festival Uji,Perusahaan B,cocok',
            'Festival Uji,Perusahaan C,ragu',
            'Festival Uji,Perusahaan D,tidak',
            'Festival Uji,Perusahaan E,cocok',
            'Festival Uji,Perusahaan F,cocok',
        ]));

        $poolingPath = tempnam(sys_get_temp_dir(), 'evaluate-pooling-');
        $this->assertIsString($poolingPath);

        try {
            $exitCode = Artisan::call('recommendations:evaluate', [
                '--source' => 'database',
                '--labels' => $labelsPath,
                '--pooling' => $poolingPath,
            ]);
            $this->assertSame(0, $exitCode);

            $output = Artisan::output();

            $this->assertStringContainsString('NDCG@5 rule-based', $output);
            $this->assertStringContainsString('NDCG@5 hybrid (AI)', $output);
            $this->assertStringContainsString('NDCG@5 hybrid + eksplorasi', $output);
            $this->assertStringContainsString('Top-5 berubah karena AI', $output);
            $this->assertStringContainsString('Top-5 berubah karena AI + eksplorasi', $output);
            $this->assertStringNotContainsString('Peringatan: NDCG@5 belum lengkap', $output);
        } finally {
            @unlink($labelsPath);
            @unlink($poolingPath);
        }
    }

    public function test_command_writes_variant_agnostic_pooling_csv_and_warns_about_unlabeled_top5(): void
    {
        $this->createEvaluateFixture();

        $labelsPath = tempnam(sys_get_temp_dir(), 'evaluate-labels-');
        $this->assertIsString($labelsPath);
        // Hanya tiga dari enam kandidat yang diberi label.
        file_put_contents($labelsPath, implode("\n", [
            'Festival Uji,Perusahaan A,tidak',
            'Festival Uji,Perusahaan B,cocok',
            'Festival Uji,Perusahaan C,ragu',
        ]));

        $poolingPath = tempnam(sys_get_temp_dir(), 'evaluate-pooling-');
        $this->assertIsString($poolingPath);

        try {
            $exitCode = Artisan::call('recommendations:evaluate', [
                '--source' => 'database',
                '--labels' => $labelsPath,
                '--pooling' => $poolingPath,
            ]);
            $this->assertSame(0, $exitCode);

            $output = Artisan::output();

            $this->assertStringContainsString('Kandidat top-5 belum berlabel per varian:', $output);
            $this->assertStringContainsString('Peringatan: NDCG@5 belum lengkap', $output);
            $this->assertStringContainsString('CSV pooling penilaian', $output);

            $csv = (string) file_get_contents($poolingPath);
            $lines = array_values(array_filter(
                explode("\n", str_replace("\r\n", "\n", trim($csv))),
                static fn (string $line): bool => trim($line) !== '',
            ));

            $this->assertSame('proposal,perusahaan', $lines[0]);

            // Tanpa penanda varian asal agar penilai tidak bias.
            $lower = strtolower($csv);
            $this->assertStringNotContainsString('rule', $lower);
            $this->assertStringNotContainsString('hybrid', $lower);
            $this->assertStringNotContainsString('exploration', $lower);

            // Gabungan kandidat dari top-5 rule dan hybrid/eksplorasi.
            $pairs = [];
            foreach (array_slice($lines, 1) as $line) {
                $cells = str_getcsv($line);
                $this->assertCount(2, $cells);
                $pairs[] = $cells[0].'|'.$cells[1];
            }

            $this->assertContains('Festival Uji|Perusahaan A', $pairs);
            $this->assertContains('Festival Uji|Perusahaan F', $pairs);
        } finally {
            @unlink($labelsPath);
            @unlink($poolingPath);
        }
    }

    public function test_evaluate_hybrid_and_exploration_ignore_stub_rows_outside_testing_env(): void
    {
        $rows = [
            [...$this->row(1, 'Perusahaan A', 90, 40), 'ai_model' => SponsorMatch::STUB_MODEL],
            [...$this->row(2, 'Perusahaan B', 80, 95), 'ai_model' => SponsorMatch::STUB_MODEL],
            [...$this->row(3, 'Perusahaan C', 70, 35), 'ai_model' => SponsorMatch::STUB_MODEL],
            [...$this->row(4, 'Perusahaan D', 60, 30), 'ai_model' => SponsorMatch::STUB_MODEL],
            [...$this->row(5, 'Perusahaan E', 50, 85), 'ai_model' => SponsorMatch::STUB_MODEL],
            [...$this->row(6, 'Perusahaan F', 40, 25, true, 5), 'ai_model' => SponsorMatch::STUB_MODEL],
        ];

        $labels = [
            'Festival Uji' => [
                'Perusahaan A' => 'tidak',
                'Perusahaan B' => 'cocok',
                'Perusahaan C' => 'ragu',
                'Perusahaan D' => 'tidak',
                'Perusahaan E' => 'cocok',
                'Perusahaan F' => 'cocok',
            ],
        ];

        $method = new ReflectionMethod(RecommendationsEvaluateCommand::class, 'ndcgVariants');
        $method->setAccessible(true);

        $this->app->detectEnvironment(static fn (): string => 'local');

        try {
            /** @var array<string, mixed> $result */
            $result = $method->invoke(
                new RecommendationsEvaluateCommand,
                ['Festival Uji' => $rows],
                app(RecommendationRankingService::class),
                $labels,
            );

            $this->assertSame($result['ndcg_at_5_rule'], $result['ndcg_at_5_hybrid']);
            $this->assertSame($result['ndcg_at_5_rule'], $result['ndcg_at_5_hybrid_exploration']);
            $this->assertSame('0', $result['top5_changed_hybrid_rate']);
            $this->assertSame('0', $result['top5_changed_exploration_rate']);
        } finally {
            $this->app->detectEnvironment(static fn (): string => 'testing');
        }
    }

    /**
     * Fixture 1 proposal + 6 perusahaan dengan skor rule dan AI yang
     * berlawanan, supaya urutan tiap varian berbeda.
     */
    private function createEvaluateFixture(): void
    {
        $kategori = Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Kategori uji evaluasi.',
        ]);

        $eo = User::factory()->create(['name' => 'EO Evaluasi']);
        $proposal = Proposal::create([
            'idUser' => $eo->id,
            'idKategori' => $kategori->idKategori,
            'title' => 'Festival Uji',
            'desctiption' => 'Proposal uji evaluasi metrik AI.',
            'target_audience' => 'Mahasiswa',
            'location' => 'Bandung',
            'needType' => 'Dana',
            'budgetMin' => 50_000_000,
            'budgetMax' => 100_000_000,
            'benefits' => 'Logo, booth',
            'file_path' => 'fixtures/evaluate.pdf',
            'status' => 'published',
            'start_date' => now()->addMonth()->toDateString(),
            'end_date' => now()->addMonth()->addDay()->toDateString(),
        ]);

        $names = ['Perusahaan A', 'Perusahaan B', 'Perusahaan C', 'Perusahaan D', 'Perusahaan E', 'Perusahaan F'];
        $scores = [90, 80, 70, 60, 50, 40];
        $aiScores = [40, 95, 35, 30, 85, 25];

        foreach ($names as $index => $name) {
            $company = User::factory()->company()->create(['name' => $name]);
            CompanyProfile::create([
                'idUser' => $company->id,
                'companyName' => $name,
                'industry' => 'Teknologi',
                'description' => 'Profil uji evaluasi.',
                'campaign_Target' => 'Mahasiswa',
                'sponsorship_min' => 50_000_000,
                'sponsorship_max' => 100_000_000,
                'event_types' => 'Teknologi',
                'target_audience' => 'Mahasiswa',
            ]);

            SponsorMatch::create([
                'idProposal' => $proposal->idProposal,
                'company_user_id' => $company->id,
                'score' => $scores[$index],
                'direction' => SponsorMatch::DIRECTION_EO_TO_COMPANY,
                'source' => 'profile',
                'ai_final_score' => $aiScores[$index],
                'ai_status' => 'ok',
                'ai_exploration' => $index === 5,
                'ai_list_position' => $index === 5 ? 5 : null,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function row(
        int $companyId,
        string $name,
        int $score,
        int $aiFinalScore,
        bool $exploration = false,
        ?int $listPosition = null,
    ): array {
        return [
            'company_id' => $companyId,
            'company_name' => $name,
            'score' => $score,
            'ai_final_score' => $aiFinalScore,
            'ai_status' => 'ok',
            'ai_exploration' => $exploration,
            'ai_list_position' => $listPosition,
        ];
    }
}
