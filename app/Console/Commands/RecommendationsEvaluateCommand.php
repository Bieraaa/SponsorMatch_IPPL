<?php

namespace App\Console\Commands;

use App\Models\Campaign;
use App\Models\CompanyProfile;
use App\Models\Kategori;
use App\Models\Proposal;
use App\Models\SponsorMatch;
use App\Models\User;
use App\Services\CompanyMatchingService;
use App\Services\RecommendationRankingService;
use App\Services\RecommendationScoringService;
use App\Services\SponsorMatchingService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Evaluator OFFLINE untuk rekomendasi Tahap 4/4b.
 *
 * Tidak ada request jaringan. Mode `synthetic` membuat data uji di dalam
 * transaksi yang selalu di-rollback. Mode `database` hanya MEMBACA `matches`
 * yang sudah ada (tanpa transaksi penulisan). Semua perbandingan "Sebelum"
 * memakai berkas *.original.json.
 */
class RecommendationsEvaluateCommand extends Command
{
    protected $signature = 'recommendations:evaluate
        {--fixture=synthetic : Fixture sintetis: synthetic (12/6) atau large (36/36)}
        {--source=synthetic : Sumber data: synthetic atau database (read-only)}
        {--labels= : Path CSV label; default direktori tests/Fixtures/labels}
        {--pooling= : Path CSV pooling penilaian; default storage/app/evaluation/pooling-<waktu>.csv}';

    protected $description = 'Ukur cakupan, paparan, stabilitas, dan keadilan rekomendasi tanpa jaringan';

    public function handle(): int
    {
        Http::preventStrayRequests();

        $sourceOption = $this->option('source');
        $fixtureOption = $this->option('fixture');
        $source = is_string($sourceOption) && $sourceOption !== '' ? $sourceOption : 'synthetic';
        $fixture = is_string($fixtureOption) && $fixtureOption !== '' ? $fixtureOption : 'synthetic';
        $labelPath = $this->option('labels');
        $labelsPath = is_string($labelPath) && $labelPath !== '' ? $labelPath : null;

        $poolingOption = $this->option('pooling');
        $poolingPath = is_string($poolingOption) && $poolingOption !== ''
            ? $poolingOption
            : storage_path('app/evaluation/pooling-'.now()->format('Ymd-His').'.csv');

        if (! in_array($source, ['synthetic', 'database'], true)) {
            $this->error('Nilai --source tidak dikenal. Gunakan synthetic atau database.');

            return self::FAILURE;
        }

        if ($labelsPath !== null && ! is_file($labelsPath)) {
            $this->error('Berkas label tidak ditemukan: '.$labelsPath);

            return self::FAILURE;
        }

        $baseline = $this->readOriginal('baseline.original.json');

        if ($source === 'database') {
            $metrics = $this->measureDatabase($labelsPath);
        } else {
            if (! in_array($fixture, ['synthetic', 'large'], true)) {
                $this->error('Nilai --fixture tidak dikenal. Gunakan synthetic atau large.');

                return self::FAILURE;
            }

            $fixtureFile = $fixture === 'large'
                ? 'tests/Fixtures/baseline/fixtures_large.php'
                : 'tests/Fixtures/baseline/fixtures.php';
            /** @var array<string, mixed> $fixtures */
            $fixtures = require base_path($fixtureFile);

            DB::beginTransaction();

            try {
                $metrics = $this->measure($fixtures, $labelsPath);
            } finally {
                DB::rollBack();
            }
        }

        $this->info($source === 'database'
            ? 'Rekomendasi dievaluasi dari DATABASE secara READ-ONLY — tanpa jaringan, tanpa penulisan.'
            : 'Rekomendasi dievaluasi pada fixture SINTETIS ('.$fixture.') — tanpa jaringan, tanpa data tersimpan.');
        $this->newLine();

        $this->table(
            ['Metrik', 'Sebelum (baseline.original)', 'Sesudah'],
            $this->comparisonRows($baseline, $metrics),
        );

        $this->newLine();
        $this->line('Uji counterfactual keadilan (selisih skor, 0 = adil):');
        /** @var array<string, int|float|string> $deltas */
        $deltas = $metrics['counterfactual_deltas'];
        $this->table(
            ['Perlakuan', 'Delta'],
            collect($deltas)
                ->map(fn (int|float|string $delta, string $key): array => [$key, (string) $delta])
                ->values()
                ->all(),
        );

        $labelRows = $metrics['label_rows'] ?? [];
        if (is_array($labelRows) && $labelRows !== []) {
            $this->newLine();
            $this->line('Baris label yang tidak ditemukan pada pasangan yang dievaluasi:');
            $this->table(
                ['Judul proposal', 'Nama akun', 'Label', 'Status'],
                $labelRows,
            );
        }

        $precisionRows = $metrics['precision_rows'] ?? [];
        if (is_array($precisionRows) && $precisionRows !== []) {
            $this->newLine();
            $this->line('Detail precision@5 (dicetak memakai judul proposal dan nama akun):');
            $this->table(
                ['Judul proposal', 'Nama akun', 'Peringkat', 'Label', 'Hit'],
                $precisionRows,
            );
        }

        $this->reportPooling($metrics, $poolingPath);

        $this->line('Berkas *.original.json tidak pernah ditimpa — dipakai sebagai patokan sebelum/sesudah.');

        return self::SUCCESS;
    }

    /**
     * Tulis CSV pooling dan laporkan kandidat top-5 yang belum berlabel.
     *
     * CSV hanya memuat kolom `proposal,perusahaan` tanpa penanda varian
     * asal, supaya penilai tidak bias terhadap salah satu urutan.
     *
     * @param  array<string, mixed>  $metrics
     */
    private function reportPooling(array $metrics, string $path): void
    {
        $precision = $metrics['precision_at'] ?? null;
        $ndcg = is_array($precision) ? ($precision['ndcg'] ?? null) : null;

        if (! is_array($ndcg)) {
            return;
        }

        /** @var array<int, array{proposal: string, company: string}> $pooled */
        $pooled = [];

        foreach ((array) ($ndcg['pooled_candidates'] ?? []) as $row) {
            if (is_array($row) && isset($row['proposal'], $row['company'])) {
                $pooled[] = [
                    'proposal' => (string) $row['proposal'],
                    'company' => (string) $row['company'],
                ];
            }
        }

        $this->newLine();

        if ($pooled === []) {
            $this->line('Tidak ada kandidat top-5 untuk dijadikan CSV pooling.');

            return;
        }

        if ($this->writePoolingCsv($pooled, $path)) {
            $this->line('CSV pooling penilaian (semua kandidat top-5, tanpa penanda varian): '.$path);
            $this->line('Isi kolom ketiga (cocok/ragu/tidak) lalu jalankan ulang dengan --labels=<berkas>.');
        }

        /** @var array<string, int> $unlabeled */
        $unlabeled = (array) ($ndcg['unlabeled_top5'] ?? []);
        $variantLabels = [
            'rule' => 'rule-based',
            'hybrid' => 'hybrid (AI)',
            'hybrid_exploration' => 'hybrid + eksplorasi',
        ];

        $this->line('Kandidat top-5 belum berlabel per varian:');
        $rows = [];
        $missing = false;

        foreach ($variantLabels as $variant => $label) {
            $count = (int) ($unlabeled[$variant] ?? 0);
            $missing = $missing || $count > 0;
            $rows[] = [$label, (string) $count];
        }

        $this->table(['Varian', 'Kandidat top-5 tanpa label'], $rows);

        if ($missing) {
            $this->warn(
                'Peringatan: NDCG@5 belum lengkap karena ada kandidat top-5 tanpa label. '
                .'Isi kolom label pada CSV pooling lalu jalankan ulang dengan --labels=<berkas>.'
            );
        }
    }

    /**
     * @param  array<int, array{proposal: string, company: string}>  $rows
     */
    private function writePoolingCsv(array $rows, string $path): bool
    {
        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            $this->warn('Tidak dapat membuat direktori CSV pooling: '.$directory);

            return false;
        }

        $handle = @fopen($path, 'wb');

        if ($handle === false) {
            $this->warn('Tidak dapat menulis CSV pooling: '.$path);

            return false;
        }

        fputcsv($handle, ['proposal', 'perusahaan']);

        foreach ($rows as $row) {
            fputcsv($handle, [$row['proposal'], $row['company']]);
        }

        fclose($handle);

        return true;
    }

    /**
     * @param  array<string, mixed>  $fixtures
     * @return array<string, mixed>
     */
    private function measure(array $fixtures, ?string $labelsPath): array
    {
        $categoryIds = [];

        foreach ($fixtures['categories'] as $name) {
            // Perintah evaluasi boleh dijalankan pada database yang sudah berisi kategori.
            $categoryIds[$name] = Kategori::firstOrCreate(
                ['name' => $name],
                ['deskripsiKategori' => 'Kategori fixture sintetis.'],
            )->idKategori;
        }

        $proposals = [];
        foreach ($fixtures['proposals'] as $index => $row) {
            $eo = User::factory()->create(['name' => 'EO Evaluasi '.($index + 1)]);

            $proposals[] = Proposal::create([
                'idUser' => $eo->id,
                'idKategori' => $categoryIds[$row['category']],
                'title' => $row['title'],
                'desctiption' => $row['description'],
                'target_audience' => $row['target_audience'],
                'location' => $row['location'],
                'needType' => 'Dana',
                'budgetMin' => $row['budgetMin'],
                'budgetMax' => $row['budgetMax'],
                'benefits' => $row['benefits'],
                'file_path' => 'fixtures/evaluate.pdf',
                'status' => 'published',
                'start_date' => $row['start_date'],
                'end_date' => $row['end_date'],
            ]);
        }

        $companies = [];
        foreach ($fixtures['companies'] as $row) {
            $user = User::factory()->company()->create(['name' => $row['companyName']]);

            $profile = CompanyProfile::create([
                'idUser' => $user->id,
                'companyName' => $row['companyName'],
                'industry' => $row['industry'],
                'description' => 'Profil fixture sintetis.',
                'campaign_Target' => $row['industry'].' Indonesia',
                'sponsorship_min' => $row['sponsorship_min'],
                'sponsorship_max' => $row['sponsorship_max'],
                'event_types' => implode(', ', $row['categories']),
                'target_audience' => 'Mahasiswa dan masyarakat umum',
            ]);
            /** @var array<int, string> $categories */
            $categories = $row['categories'];
            $profile->categories()->sync(
                collect($categories)->map(fn (string $name) => $categoryIds[$name])->all()
            );

            if ($row['campaign'] !== null) {
                Campaign::create([
                    'idUser' => $user->id,
                    'idKategori' => $categoryIds[$row['campaign']['category']],
                    'title' => $row['campaign']['title'],
                    'description' => 'Campaign fixture sintetis.',
                    'target_audience' => 'Mahasiswa dan komunitas',
                    'budgetMin' => $row['campaign']['budgetMin'],
                    'budgetMax' => $row['campaign']['budgetMax'],
                    'supportType' => 'Dana',
                    'estimatedParticipant' => 1000,
                    'periodStart' => $row['campaign']['periodStart'],
                    'periodEnd' => $row['campaign']['periodEnd'],
                    'file_path' => 'fixtures/evaluate-campaign.pdf',
                    'status' => $row['campaign']['status'],
                ]);
            }

            $companies[] = $user;
        }

        $sponsor = app(SponsorMatchingService::class);
        $company = app(CompanyMatchingService::class);
        $ranking = app(RecommendationRankingService::class);

        foreach ($proposals as $proposal) {
            $sponsor->ensure($proposal);
        }
        foreach ($companies as $user) {
            $company->ensure($user);
        }

        // Batasi ke data fixture: database evaluator bisa saja sudah berisi
        // baris produksi. Tanpa filter ini metrik akan tercampur.
        $fixtureProposalIds = collect($proposals)->pluck('idProposal')->all();
        $fixtureCompanyIds = collect($companies)->pluck('id')->all();

        $eoRows = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
            ->whereIn('idProposal', $fixtureProposalIds)
            ->whereIn('company_user_id', $fixtureCompanyIds)
            ->get();
        $companyRows = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->whereIn('idProposal', $fixtureProposalIds)
            ->whereIn('company_user_id', $fixtureCompanyIds)
            ->get();

        $frequency = $eoRows->countBy('company_user_id')->sortDesc();
        $topThree = (int) $frequency->take(3)->sum();
        $totalRows = max(1, $eoRows->count());

        // Stabilitas: dua kali hitung ulang dan perubahan judul (bidang yang
        // tidak dipakai skor) tidak boleh mengubah urutan.
        $sample = $proposals[0];
        $originalTitle = (string) $sample->title;
        $orderA = $this->orderFor($sample, $ranking);
        $sponsor->ensure($sample, true);
        $orderB = $this->orderFor($sample, $ranking);
        $sample->update(['title' => $originalTitle.' (_evaluasi)']);
        $sponsor->ensure($sample, true);
        $orderC = $this->orderFor($sample, $ranking);
        // Judul dikembalikan supaya label memakai judul asli, bukan judul uji stabilitas.
        $sample->update(['title' => $originalTitle]);
        $proposals[0] = $sample->refresh();

        $labelData = $this->loadLabels($labelsPath);
        $precision = $this->precision($proposals, $companies, $ranking, $labelData);

        return [
            'fixture' => count($proposals) > 20 ? 'large' : 'synthetic',
            'network' => false,
            'proposals' => count($proposals),
            'companies' => count($companies),
            'eo_to_company_rows' => $eoRows->count(),
            'eo_to_company_coverage' => round($eoRows->pluck('company_user_id')->unique()->count() / max(1, count($companies)), 4),
            'top3_exposure_concentration' => round($topThree / $totalRows, 4),
            'stable_rerun_order' => $orderA === $orderB,
            'stable_to_title_change' => $orderB === $orderC,
            'company_to_eo_rows' => $companyRows->count(),
            'company_to_eo_coverage' => round($companyRows->pluck('idProposal')->unique()->count() / max(1, count($proposals)), 4),
            'precision_at' => $precision,
            'label_rows' => $this->labelRows($labelData, $precision),
            'precision_rows' => $precision['detail_rows'] ?? [],
            'counterfactual_deltas' => $this->counterfactualDeltas(),
        ];
    }

    /**
     * Mode database: BACA SAJA. Tidak ada `create`, `update`, `delete`,
     * `firstOrCreate`, atau request keluar.
     *
     * @return array<string, mixed>
     */
    private function measureDatabase(?string $labelsPath): array
    {
        $ranking = app(RecommendationRankingService::class);

        $eoRows = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
            ->with(['proposal:idProposal,title', 'company.companyProfile'])
            ->get();
        $companyRows = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->with('proposal:idProposal,title')
            ->get();

        $proposalCount = Proposal::count();
        $companyCount = User::query()->whereHas('companyProfile')->count();

        $frequency = $eoRows->countBy('company_user_id')->sortDesc();
        $topThree = (int) $frequency->take(3)->sum();
        $totalRows = max(1, $eoRows->count());

        $labelData = $this->loadLabels($labelsPath);
        $precision = $this->precisionFromRows($eoRows, $ranking, $labelData, $proposalCount, $companyCount);

        return [
            'fixture' => 'database',
            'network' => false,
            'read_only' => true,
            'proposals' => $proposalCount,
            'companies' => $companyCount,
            'eo_to_company_rows' => $eoRows->count(),
            'eo_to_company_coverage' => round($eoRows->pluck('company_user_id')->unique()->count() / max(1, $companyCount), 4),
            'top3_exposure_concentration' => round($topThree / $totalRows, 4),
            'stable_rerun_order' => 'tidak diukur (read-only)',
            'stable_to_title_change' => 'tidak diukur (read-only)',
            'company_to_eo_rows' => $companyRows->count(),
            'company_to_eo_coverage' => round($companyRows->pluck('idProposal')->unique()->count() / max(1, $proposalCount), 4),
            'precision_at' => $precision,
            'label_rows' => $this->labelRows($labelData, $precision),
            'precision_rows' => $precision['detail_rows'] ?? [],
            'counterfactual_deltas' => $this->counterfactualDeltas(),
        ];
    }

    /**
     * @return array<int, int>
     */
    private function orderFor(Proposal $proposal, RecommendationRankingService $ranking): array
    {
        $matches = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
            ->where('idProposal', $proposal->idProposal)
            ->get()
            ->map(fn (SponsorMatch $match): array => [
                'company_id' => (int) $match->company_user_id,
                'score' => (int) $match->score,
            ])
            ->all();

        return [
            ...collect($ranking->rank($matches))
                ->map(fn (array $row) => (int) $row['company_id'])
                ->all(),
        ];
    }

    /**
     * @param  array<int, Proposal>  $proposals
     * @param  array<int, User>  $companies
     * @param  array<string, mixed>  $labelData
     * @return array<string, mixed>
     */
    private function precision(array $proposals, array $companies, RecommendationRankingService $ranking, array $labelData): array
    {
        $companyNames = collect($companies)
            ->map(fn (User $company): string => $this->accountName($company))
            ->filter(fn (string $name) => $name !== '')
            ->all();
        $titles = collect($proposals)->map(fn (Proposal $proposal): string => (string) $proposal->title)->all();

        $rowsByProposal = [];
        foreach ($proposals as $proposal) {
            $rows = SponsorMatch::query()
                ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
                ->where('idProposal', $proposal->idProposal)
                ->with('company.companyProfile')
                ->get()
                ->map(fn (SponsorMatch $match): array => [
                    'company_id' => (int) $match->company_user_id,
                    'company_name' => $match->company instanceof User ? $this->accountName($match->company) : '',
                    'title' => (string) $proposal->title,
                    'score' => (int) $match->score,
                    'ai_final_score' => $match->ai_final_score !== null ? (int) $match->ai_final_score : null,
                    'ai_list_position' => $match->ai_list_position !== null ? (int) $match->ai_list_position : null,
                    'ai_exploration' => (bool) $match->ai_exploration,
                    'ai_status' => (string) ($match->ai_status ?? ''),
                    'ai_model' => $match->ai_model !== null ? (string) $match->ai_model : null,
                ])
                ->all();

            $rowsByProposal[(string) $proposal->title] = $rows;
        }

        return $this->calculatePrecision($rowsByProposal, $ranking, $labelData, $titles, $companyNames);
    }

    /**
     * @param  Collection<int, SponsorMatch>  $eoRows
     * @param  array<string, mixed>  $labelData
     * @return array<string, mixed>
     */
    private function precisionFromRows($eoRows, RecommendationRankingService $ranking, array $labelData, int $proposalCount, int $companyCount): array
    {
        $rowsByProposal = [];
        $titles = [];
        $companyNames = [];

        foreach ($eoRows as $match) {
            $title = $match->proposal instanceof Proposal ? (string) $match->proposal->title : '';
            $companyName = $match->company instanceof User ? $this->accountName($match->company) : '';

            if ($title === '' || $companyName === '') {
                continue;
            }

            $titles[$title] = $title;
            $companyNames[$companyName] = $companyName;
            $rowsByProposal[$title][] = [
                'company_id' => (int) $match->company_user_id,
                'company_name' => $companyName,
                'title' => $title,
                'score' => (int) $match->score,
                'ai_final_score' => $match->ai_final_score !== null ? (int) $match->ai_final_score : null,
                'ai_list_position' => $match->ai_list_position !== null ? (int) $match->ai_list_position : null,
                'ai_exploration' => (bool) $match->ai_exploration,
                'ai_status' => (string) ($match->ai_status ?? ''),
                'ai_model' => $match->ai_model !== null ? (string) $match->ai_model : null,
            ];
        }

        // Nama/judul yang tidak muncul di matches tetap dianggap valid agar
        // baris label tidak dilaporkan "tidak ditemukan" hanya karena tidak
        // masuk rekomendasi.
        if ($proposalCount > 0 && count($titles) < $proposalCount) {
            foreach (Proposal::query()->pluck('title') as $title) {
                $titles[(string) $title] = (string) $title;
            }
        }

        if ($companyCount > 0 && count($companyNames) < $companyCount) {
            foreach (User::query()->whereHas('companyProfile')->with('companyProfile')->get() as $company) {
                $name = $this->accountName($company);
                if ($name !== '') {
                    $companyNames[$name] = $name;
                }
            }
        }

        return $this->calculatePrecision(
            $rowsByProposal,
            $ranking,
            $labelData,
            array_values($titles),
            array_values($companyNames),
        );
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $rowsByProposal
     * @param  array<string, mixed>  $labelData
     * @param  array<int, string>  $titles
     * @param  array<int, string>  $companyNames
     * @return array<string, mixed>
     */
    private function calculatePrecision(array $rowsByProposal, RecommendationRankingService $ranking, array $labelData, array $titles, array $companyNames): array
    {
        /** @var array<string, array<string, string>> $labels */
        $labels = $labelData['labels'] ?? [];

        if ($labels === []) {
            return [
                'status' => 'label belum tersedia',
                'missing_label_rows' => 0,
                'predictions_without_label' => 0,
                'detail_rows' => [],
                // Urutan tiga varian tetap dihitung agar kandidat top-5 bisa
                // dipooling meski belum ada label sama sekali.
                'ndcg' => $this->ndcgVariants($rowsByProposal, $ranking, []),
            ];
        }

        $result = [];
        $detailRows = [];
        $withoutLabel = 0;

        foreach ((array) config('recommendation.evaluation.precision_at', [3, 5]) as $k) {
            $k = max(1, (int) $k);
            $hits = 0;
            $evaluated = 0;

            foreach ($rowsByProposal as $title => $rows) {
                $expected = $labels[(string) $title] ?? [];

                foreach (array_slice($ranking->rank($rows), 0, $k) as $position => $row) {
                    $evaluated++;
                    $companyName = (string) ($row['company_name'] ?? '');
                    $label = $expected[$companyName] ?? null;

                    if (! is_string($label)) {
                        $withoutLabel++;
                    }

                    $hit = is_string($label) && str_starts_with($label, 'cocok');
                    if ($hit) {
                        $hits++;
                    }

                    if ($k === 5) {
                        $detailRows[] = [
                            (string) $title,
                            $companyName,
                            (string) ($position + 1),
                            $label ?? 'tanpa label',
                            $hit ? 'ya' : 'tidak',
                        ];
                    }
                }
            }

            $result['precision_at_'.$k] = $evaluated === 0
                ? 'label belum tersedia'
                : (string) round($hits / $evaluated, 4);
        }

        $available = [];
        foreach ($titles as $title) {
            foreach ($companyNames as $companyName) {
                $available[$title.'|'.$companyName] = true;
            }
        }

        $missing = 0;
        /** @var array<int, array{0: string, 1: string, 2: string}> $labelRows */
        $labelRows = [];

        /** @var array<int, array<string, string>> $allLabels */
        $allLabels = $labelData['all'] ?? [];
        foreach ($allLabels as $row) {
            $key = $row['title'].'|'.$row['company'];
            if (! isset($available[$key])) {
                $missing++;
                $labelRows[] = [$row['title'], $row['company'], $row['label'], 'pasangan tidak ditemukan'];
            }
        }

        $result['missing_label_rows'] = $missing;
        $result['predictions_without_label'] = $withoutLabel;
        $result['detail_rows'] = $detailRows;
        $result['label_rows'] = $labelRows;
        $result['label_source'] = (string) ($labelData['source'] ?? 'none');
        $result['ndcg'] = $this->ndcgVariants($rowsByProposal, $ranking, $labels);

        return $result;
    }

    /**
     * NDCG@5 untuk tiga varian urutan:
     *
     *   rule               : skor rule-based saja (`score`)
     *   hybrid             : `ai_final_score` bila status AI `ok`, fallback `score`
     *   hybrid_exploration : hybrid + penempatan slot eksplorasi lintas kategori
     *
     * Relevansi berjenjang: cocok=2, ragu=1, tidak/tanpa label=0. NDCG
     * dinormalisasi dengan urutan ideal dari label yang tersedia. Metrik
     * perubahan top-5 mengukur seberapa sering urutan komponen teratas
     * berubah dibanding urutan rule-based (bukan sekadar skor berubah).
     *
     * @param  array<string, array<int, array<string, mixed>>>  $rowsByProposal
     * @param  array<string, array<string, string>>  $labels
     * @return array<string, mixed>
     */
    private function ndcgVariants(array $rowsByProposal, RecommendationRankingService $ranking, array $labels): array
    {
        $variants = ['rule', 'hybrid', 'hybrid_exploration'];
        /** @var array<string, float> $totals */
        $totals = array_fill_keys($variants, 0.0);
        /** @var array<string, int> $counts */
        $counts = array_fill_keys($variants, 0);
        /** @var array<string, array<string, true>> $unlabeled */
        $unlabeled = array_fill_keys($variants, []);
        /** @var array<string, array{proposal: string, company: string}> $pooled */
        $pooled = [];

        $evaluated = 0;
        $comparedProposals = 0;
        $changedHybrid = 0;
        $changedExploration = 0;

        foreach ($rowsByProposal as $title => $rows) {
            if ($rows === []) {
                continue;
            }

            $expected = $labels[(string) $title] ?? [];
            $orders = [];

            foreach ($variants as $variant) {
                $scored = array_map(
                    fn (array $row): array => array_merge($row, [
                        'score' => $this->variantScore($row, $variant),
                    ]),
                    $rows,
                );
                $ordered = $ranking->rank($scored, 'company_id');

                if ($variant === 'hybrid_exploration') {
                    $ordered = $this->explorationOrder($ordered);
                }

                $orders[$variant] = $ordered;

                // Pooling penilaian: semua kandidat yang muncul di top-5
                // varian mana pun, TANPA menandai varian asalnya.
                foreach (array_slice($ordered, 0, 5) as $row) {
                    $companyName = (string) ($row['company_name'] ?? '');

                    if ($companyName === '') {
                        continue;
                    }

                    $key = (string) $title.'|'.$companyName;
                    $pooled[$key] = [
                        'proposal' => (string) $title,
                        'company' => $companyName,
                    ];

                    if (! array_key_exists($companyName, $expected)) {
                        $unlabeled[$variant][$key] = true;
                    }
                }

                if ($expected === []) {
                    continue;
                }

                $gains = array_map(
                    fn (array $row): int => $this->relevance(
                        (string) ($expected[(string) ($row['company_name'] ?? '')] ?? ''),
                    ),
                    array_slice($ordered, 0, 5),
                );

                $ideal = array_map(
                    fn (string $label): int => $this->relevance($label),
                    array_values($expected),
                );
                rsort($ideal);
                $ideal = array_slice($ideal, 0, 5);

                $dcg = $this->dcg($gains);
                $idcg = $this->dcg($ideal);
                $totals[$variant] += $idcg > 0 ? $dcg / $idcg : 0.0;
                $counts[$variant]++;
            }

            // Perubahan komposisi top-5 hanya membandingkan urutan rule vs hybrid
            // sehingga tetap dihitung meski berkas --labels= belum diberikan.
            $comparedProposals++;

            if ($this->topFiveIds($orders['rule']) !== $this->topFiveIds($orders['hybrid'])) {
                $changedHybrid++;
            }

            if ($this->topFiveIds($orders['rule']) !== $this->topFiveIds($orders['hybrid_exploration'])) {
                $changedExploration++;
            }

            if ($expected === []) {
                continue;
            }

            $evaluated++;
        }

        ksort($pooled);

        $result = [
            'pooled_candidates' => array_values($pooled),
            'unlabeled_top5' => array_map(
                static fn (array $set): int => count($set),
                $unlabeled,
            ),
            'compared_proposals' => $comparedProposals,
            'top5_changed_hybrid_rate' => $comparedProposals > 0
                ? (string) round($changedHybrid / $comparedProposals, 4)
                : '0',
            'top5_changed_exploration_rate' => $comparedProposals > 0
                ? (string) round($changedExploration / $comparedProposals, 4)
                : '0',
        ];

        if ($evaluated === 0) {
            $result['status'] = 'label belum tersedia';

            foreach ($variants as $variant) {
                $result['ndcg_at_5_'.$variant] = 'label belum tersedia';
            }

            return $result;
        }

        $result['evaluated_proposals'] = $evaluated;

        foreach ($variants as $variant) {
            $result['ndcg_at_5_'.$variant] = $counts[$variant] === 0
                ? 'label belum tersedia'
                : (string) round($totals[$variant] / $counts[$variant], 4);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function variantScore(array $row, string $variant): int
    {
        $rule = (int) ($row['score'] ?? 0);

        if ($variant === 'rule') {
            return $rule;
        }

        if (! $this->isUsableAiRow($row)) {
            return $rule;
        }

        return (int) $row['ai_final_score'];
    }

    /**
     * Baris hasil AI hanya boleh dipakai pada varian hybrid/eksplorasi jika
     * statusnya valid (`ok`/`stale`), punya `ai_final_score`, dan bukan baris
     * `--stub` di luar `APP_ENV=testing`.
     *
     * @param  array<string, mixed>  $row
     */
    private function isUsableAiRow(array $row): bool
    {
        if (! in_array((string) ($row['ai_status'] ?? ''), ['ok', 'stale'], true)) {
            return false;
        }

        if (($row['ai_final_score'] ?? null) === null) {
            return false;
        }

        $isStub = strtolower((string) ($row['ai_model'] ?? '')) === SponsorMatch::STUB_MODEL;

        return ! ($isStub && ! app()->environment('testing'));
    }

    private function relevance(string $label): int
    {
        return match (strtolower(trim($label))) {
            'cocok' => 2,
            'ragu' => 1,
            default => 0,
        };
    }

    /**
     * @param  array<int, int>  $gains
     */
    private function dcg(array $gains): float
    {
        $total = 0.0;

        foreach (array_values($gains) as $index => $gain) {
            $total += $gain / log($index + 2, 2);
        }

        return $total;
    }

    /**
     * @param  array<int, array<string, mixed>>  $ordered
     * @return array<int, int>
     */
    private function topFiveIds(array $ordered): array
    {
        return array_map(
            fn (array $row): int => (int) ($row['company_id'] ?? 0),
            array_slice($ordered, 0, 5),
        );
    }

    /**
     * Tiru penempatan slot eksplorasi pada controller tanpa menyentuh UI.
     *
     * @param  array<int, array<string, mixed>>  $ordered
     * @return array<int, array<string, mixed>>
     */
    private function explorationOrder(array $ordered): array
    {
        $positions = array_values(array_filter(
            array_map(
                static fn (mixed $position): int => (int) $position,
                (array) config('recommendation_ai.exploration.positions', [4, 5]),
            ),
            static fn (int $position): bool => $position > 0,
        ));

        $exploration = array_values(array_filter(
            $ordered,
            fn (array $row): bool => (bool) ($row['ai_exploration'] ?? false) && $this->isUsableAiRow($row),
        ));

        if ($exploration === []) {
            return $ordered;
        }

        usort(
            $exploration,
            fn (array $left, array $right): int => ((int) ($left['ai_list_position'] ?? 0)) <=> ((int) ($right['ai_list_position'] ?? 0)),
        );

        $explorationIds = array_map(
            fn (array $row): int => (int) ($row['company_id'] ?? 0),
            $exploration,
        );

        $rest = array_values(array_filter(
            $ordered,
            fn (array $row): bool => ! in_array((int) ($row['company_id'] ?? 0), $explorationIds, true),
        ));

        $result = [];
        $cursor = 0;

        foreach ($exploration as $index => $row) {
            $position = $positions[$index] ?? (int) ($row['ai_list_position'] ?? 0);

            while ($position > 1 && count($result) < $position - 1 && $cursor < count($rest)) {
                $result[] = $rest[$cursor];
                $cursor++;
            }

            $result[] = $row;
        }

        while ($cursor < count($rest)) {
            $result[] = $rest[$cursor];
            $cursor++;
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadLabels(?string $path): array
    {
        $paths = [];

        if ($path !== null) {
            $paths[] = $path;
        } else {
            $directory = base_path((string) config('recommendation.evaluation.label_directory', 'tests/Fixtures/labels'));
            if (is_dir($directory)) {
                foreach (glob($directory.'/*.csv') ?: [] as $file) {
                    $paths[] = $file;
                }
            }
        }

        $labels = [];
        $all = [];
        $invalid = 0;

        foreach ($paths as $file) {
            $handle = fopen($file, 'rb');

            if ($handle === false) {
                continue;
            }

            while (($line = fgetcsv($handle)) !== false) {
                if (count($line) < 3) {
                    $invalid++;

                    continue;
                }

                $title = trim((string) $line[0]);
                $company = trim((string) $line[1]);
                $label = strtolower(trim((string) $line[2]));

                if ($title === '' || $company === '' || ! in_array($label, ['cocok', 'tidak', 'ragu'], true)) {
                    $invalid++;

                    continue;
                }

                $labels[$title][$company] = $label;
                $all[] = ['title' => $title, 'company' => $company, 'label' => $label];
            }

            fclose($handle);
        }

        return [
            'labels' => $labels,
            'all' => $all,
            'invalid' => $invalid,
            'source' => $path !== null ? 'explicit' : ($paths !== [] ? 'directory' : 'none'),
            'path' => $path,
        ];
    }

    /**
     * @param  array<string, mixed>  $labelData
     * @param  array<string, mixed>  $precision
     * @return array<int, array{0: string, 1: string, 2: string, 3: string}>
     */
    private function labelRows(array $labelData, array $precision): array
    {
        if (isset($precision['label_rows']) && is_array($precision['label_rows'])) {
            /** @var array<int, array{0: string, 1: string, 2: string, 3: string}> $rows */
            $rows = $precision['label_rows'];

            return $rows;
        }

        return [];
    }

    private function accountName(User $user): string
    {
        // Ambil langsung dari profil agar evaluator tidak bergantung pada
        // accessor tampilan `User::$companyName`.
        $companyName = $user->companyProfile()->value('companyName');

        return is_string($companyName) && $companyName !== '' ? $companyName : (string) $user->name;
    }

    /**
     * Pasangan yang hanya berbeda pada faktor terlarang HARUS memiliki delta 0.
     *
     * @return array<string, int>
     */
    private function counterfactualDeltas(): array
    {
        $scoring = app(RecommendationScoringService::class);
        $base = [
            'category' => 'Musik',
            'candidate_categories' => ['Musik'],
            'budget' => ['min' => 100_000_000, 'max' => 200_000_000],
            'candidate_budget' => ['min' => 100_000_000, 'max' => 300_000_000],
            'audience' => 'Mahasiswa',
            'candidate_audience' => 'Mahasiswa',
            'event_start' => '2027-03-01',
            'event_end' => '2027-03-02',
            'period_start' => '2027-01-01',
            'period_end' => '2027-12-31',
            'location' => 'Bandung',
            'benefits' => 'Logo, booth',
            'candidate_benefits' => 'Logo, booth',
        ];

        $variants = [
            'Premium' => ['status_subscription' => 'Premium'],
            'rating' => ['rating' => 5.0],
            'usia akun' => ['account_age_days' => 3650],
            'nama penyelenggara' => ['organizer_name' => 'Panitia Berbeda'],
            'daerah tanpa preferensi' => ['location' => 'Papua', 'candidate_regions' => null],
            'skala dana sama' => [
                'budget' => ['min' => 200_000_000, 'max' => 400_000_000],
                'candidate_budget' => ['min' => 300_000_000, 'max' => 500_000_000],
            ],
        ];

        $deltas = [];
        foreach ($variants as $label => $changes) {
            $deltas[$label] = abs(
                $scoring->score($base)['score'] - $scoring->score(array_merge($base, $changes))['score'],
            );
        }

        return $deltas;
    }

    /**
     * @return array<string, mixed>
     */
    private function readOriginal(string $name): array
    {
        $path = base_path('tests/Fixtures/baseline/'.$name);

        if (! is_file($path)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $baseline
     * @param  array<string, mixed>  $metrics
     * @return array<int, array{0: string, 1: string, 2: string}>
     */
    private function comparisonRows(array $baseline, array $metrics): array
    {
        $precision = $metrics['precision_at'];
        $source = (string) ($metrics['fixture'] ?? 'synthetic');
        $comparable = $source === 'synthetic';
        $before = static fn (string $key) => $comparable ? (string) ($baseline[$key] ?? '-') : '-';
        $beforeRatio = static fn (string $key) => $comparable
            ? (is_numeric($baseline[$key] ?? null) ? round((float) $baseline[$key], 4).'' : '-')
            : '-';

        return [
            ['Jumlah pasangan EO → perusahaan', $before('eo_to_company_rows'), (string) $metrics['eo_to_company_rows']],
            ['Cakupan perusahaan', $beforeRatio('eo_to_company_coverage'), $this->ratio($metrics['eo_to_company_coverage'])],
            ['Konsentrasi paparan 3 akun teratas', $beforeRatio('top3_exposure_concentration'), $this->ratio($metrics['top3_exposure_concentration'])],
            ['Stabilitas hitung ulang', $before('stable_rerun_order'), $this->boolean($metrics['stable_rerun_order'])],
            ['Stabilitas terhadap judul', '-', $this->boolean($metrics['stable_to_title_change'])],
            ['Jumlah pasangan perusahaan → EO', $before('company_to_eo_rows'), (string) $metrics['company_to_eo_rows']],
            ['Cakupan proposal', $beforeRatio('company_to_eo_coverage'), $this->ratio($metrics['company_to_eo_coverage'])],
            ['Precision@3', (string) ($baseline['not_measured']['precision_at_3_and_5'] ?? 'label belum tersedia'), (string) ($precision['precision_at_3'] ?? 'label belum tersedia')],
            ['Precision@5', '-', (string) ($precision['precision_at_5'] ?? 'label belum tersedia')],
            ['NDCG@5 rule-based', '-', $this->ndcgValue($precision, 'ndcg_at_5_rule')],
            ['NDCG@5 hybrid (AI)', '-', $this->ndcgValue($precision, 'ndcg_at_5_hybrid')],
            ['NDCG@5 hybrid + eksplorasi', '-', $this->ndcgValue($precision, 'ndcg_at_5_hybrid_exploration')],
            ['Top-5 berubah karena AI', '-', $this->ndcgValue($precision, 'top5_changed_hybrid_rate')],
            ['Top-5 berubah karena AI + eksplorasi', '-', $this->ndcgValue($precision, 'top5_changed_exploration_rate')],
            ['Baris label tidak ditemukan', '-', (string) ($precision['missing_label_rows'] ?? 0)],
            ['Counterfactual faktor terlarang', (string) ($baseline['counterfactual_forbidden_delta'] ?? '-'), '0'],
        ];
    }

    /**
     * @param  array<string, mixed>  $precision
     */
    private function ndcgValue(array $precision, string $key): string
    {
        $ndcg = $precision['ndcg'] ?? null;

        if (! is_array($ndcg)) {
            return 'label belum tersedia';
        }

        $value = $ndcg[$key] ?? null;

        if (is_numeric($value)) {
            return round((float) $value, 4).'';
        }

        return is_string($value) ? $value : 'label belum tersedia';
    }

    private function ratio(mixed $value): string
    {
        return is_numeric($value) ? round((float) $value, 4).'' : (is_string($value) ? $value : '-');
    }

    private function boolean(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        return $value ? 'ya' : 'tidak';
    }
}
