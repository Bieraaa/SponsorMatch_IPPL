<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CompanyProfile;
use App\Models\Kategori;
use App\Models\Proposal;
use App\Models\SponsorMatch;
use App\Models\User;
use App\Services\CompanyMatchingService;
use App\Services\PdfProposalExtractor;
use App\Services\SponsorMatchingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Baseline Tahap 1 — DIJALANKAN TANPA JARINGAN.
 *
 * Fixture di `tests/Fixtures/baseline/fixtures.php` adalah data SINTETIS.
 * Test ini tidak mengubah kode produksi dan tidak memakai LLM/API eksternal:
 * `services.gemini.key` sengaja dikosongkan supaya jalur AI tidak dipanggil.
 *
 * Metrik dicetak ke STDOUT dengan prefix BASELINE_METRICS= dan disimpan
 * sebagai snapshot di `tests/Fixtures/baseline/baseline.json` untuk dibandingkan.
 *
 * CATATAN: baseline ini dijalankan dengan Gemini NONAKTIF, sehingga angka-angka
 * di sini TIDAK mewakili produksi saat layanan eksternal diizinkan. Angka parser
 * rupiah (3/7) dan tanggal (4/6) adalah temuan baseline SEBELUM perbaikan
 * Tahap 3. Snapshot sengaja baru diperbarui lewat langkah sadar
 * `BASELINE_UPDATE_SNAPSHOT=1`; setelah perbaikan menjadi 7/7 dan 6/6. Angka
 * lama tetap dicatat di sini, bukan dijadikan assertion.
 *
 * Selisih skor lokasi pada baseline Tahap 1 bernilai nol karena lokasi belum
 * dipakai. Setelah lokasi menjadi komponen lunak, uji lokasi di bawah menulis
 * ulang counterfactual: wilayah harus memengaruhi skor, tetapi tidak menggugurkan
 * proposal.
 *
 * Skenario angka 8 (lihat juga LocationPreferenceTest):
 *   - perusahaan dasar DAN clone-nya memakai profil/kategori/anggaran yang sama;
 *   - campaign clone sengaja diubah menjadi `regions = ['Bandung']`;
 *   - dua proposal dibuat identik (kategori, audiens, dana, tanggal, benefit)
 *     dan HANYA berbeda lokasi: "Bandung" vs "Papua";
 *   - komponen lokasi bernilai 1.0 vs 0.0 dengan bobot 0.08 → 8 poin.
 * Ini counterfactual lunak yang DISENGAJA, bukan bukti bias saat tidak ada
 * preferensi wilayah. Kasus tanpa preferensi diuji terpisah dan harus delta 0.
 */
class BaselineEvaluationTest extends TestCase
{
    use RefreshDatabase;

    public function test_current_implementation_baseline_is_recorded(): void
    {
        config(['services.gemini.key' => null]);

        $fixtures = require __DIR__.'/../Fixtures/baseline/fixtures.php';

        $categoryIds = [];
        foreach ($fixtures['categories'] as $name) {
            $categoryIds[$name] = Kategori::create([
                'name' => $name,
                'deskripsiKategori' => 'Kategori fixture sintetis.',
            ])->idKategori;
        }

        $proposals = [];
        foreach ($fixtures['proposals'] as $index => $row) {
            $eo = User::factory()->create(['name' => 'EO Fixture '.($index + 1)]);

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
                'file_path' => 'fixtures/baseline.pdf',
                'status' => 'published',
                'start_date' => $row['start_date'],
                'end_date' => $row['end_date'],
            ]);
        }

        $companyMeta = [];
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
            $profile->categories()->sync(
                collect($row['categories'])->map(fn (string $name) => $categoryIds[$name])->all()
            );

            $campaign = null;
            if ($row['campaign'] !== null) {
                $campaign = Campaign::create([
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
                    'file_path' => 'fixtures/baseline-campaign.pdf',
                    'status' => $row['campaign']['status'],
                ]);
            }

            $companyMeta[] = ['user' => $user, 'profile' => $profile, 'campaign' => $campaign];
        }

        $companyIds = collect($companyMeta)->map(fn (array $meta) => (int) $meta['user']->id)->all();
        $proposalIds = collect($proposals)->map(fn (Proposal $proposal) => (int) $proposal->idProposal)->all();

        $sponsorService = app(SponsorMatchingService::class);
        $companyService = app(CompanyMatchingService::class);

        foreach ($proposals as $proposal) {
            $sponsorService->ensure($proposal);
        }

        $eoRows = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
            ->whereIn('idProposal', $proposalIds)
            ->get();

        $frequency = $eoRows->countBy('company_user_id');
        $topThree = (int) $frequency->sortDesc()->take(3)->sum();
        $coveredCompanies = $eoRows->pluck('company_user_id')
            ->unique()
            ->filter(fn ($id) => in_array((int) $id, $companyIds, true))
            ->count();

        $sample = $proposals[0];
        $sponsorService->ensure($sample, true);
        $orderA = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
            ->where('idProposal', $sample->idProposal)
            ->orderBy('score', 'desc')
            ->orderBy('company_user_id')
            ->pluck('company_user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $sponsorService->ensure($sample, true);
        $orderB = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
            ->where('idProposal', $sample->idProposal)
            ->orderBy('score', 'desc')
            ->orderBy('company_user_id')
            ->pluck('company_user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($companyMeta as $meta) {
            $companyService->ensure($meta['user']);
        }

        $companyRows = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->get();
        $coveredProposals = $companyRows->pluck('idProposal')
            ->unique()
            ->filter(fn ($id) => in_array((int) $id, $proposalIds, true))
            ->count();

        // --- Counterfactual: Premium / rating / usia akun -------------------
        $base = $companyMeta[0];
        $clone = User::factory()->company()->create(['name' => 'CF '.$base['user']->name]);
        $clone->forceFill([
            'rating' => 5.0,
            'created_at' => now()->subYears(5),
        ])->save();
        DB::table('users')->where('id', $clone->id)->update(['status_subscription' => 'Subscription']);

        $cloneProfile = CompanyProfile::create([
            'idUser' => $clone->id,
            'companyName' => 'CF '.$base['profile']->companyName,
            'industry' => $base['profile']->industry,
            'description' => $base['profile']->description,
            'campaign_Target' => $base['profile']->campaign_Target,
            'sponsorship_min' => $base['profile']->sponsorship_min,
            'sponsorship_max' => $base['profile']->sponsorship_max,
            'event_types' => $base['profile']->event_types,
            'target_audience' => $base['profile']->target_audience,
        ]);
        $cloneProfile->categories()->sync(
            $base['profile']->categories->pluck('idKategori')->map(fn ($id) => (int) $id)->all()
        );
        if ($base['campaign'] !== null) {
            $cloneCampaign = Campaign::create([
                'idUser' => $clone->id,
                'idKategori' => $base['campaign']->idKategori,
                'title' => 'CF '.$base['campaign']->title,
                'description' => $base['campaign']->description,
                'target_audience' => $base['campaign']->target_audience,
                'budgetMin' => $base['campaign']->budgetMin,
                'budgetMax' => $base['campaign']->budgetMax,
                'supportType' => $base['campaign']->supportType,
                'estimatedParticipant' => $base['campaign']->estimatedParticipant,
                'periodStart' => $base['campaign']->periodStart->toDateString(),
                'periodEnd' => $base['campaign']->periodEnd->toDateString(),
                'file_path' => 'fixtures/baseline-campaign.pdf',
                'status' => $base['campaign']->status,
            ]);
        }

        $sponsorService->ensure($sample, true);
        $counterfactualScores = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
            ->where('idProposal', $sample->idProposal)
            ->whereIn('company_user_id', [$base['user']->id, $clone->id])
            ->pluck('score', 'company_user_id');
        $forbiddenDelta = abs(
            (int) ($counterfactualScores[$base['user']->id] ?? 0)
            - (int) ($counterfactualScores[$clone->id] ?? 0)
        );

        // --- Counterfactual: lokasi (lokasi bersifat lunak) ----------------
        $locationA = Proposal::create([
            'idUser' => $proposals[0]->idUser,
            'idKategori' => $proposals[0]->idKategori,
            'title' => 'CF Lokasi A',
            'desctiption' => $proposals[0]->desctiption,
            'target_audience' => $proposals[0]->target_audience,
            'location' => 'Bandung',
            'needType' => 'Dana',
            'budgetMin' => $proposals[0]->budgetMin,
            'budgetMax' => $proposals[0]->budgetMax,
            'benefits' => $proposals[0]->benefits,
            'file_path' => 'fixtures/baseline.pdf',
            'status' => 'published',
            'start_date' => $proposals[0]->start_date,
            'end_date' => $proposals[0]->end_date,
        ]);
        $locationB = Proposal::create([
            'idUser' => $proposals[0]->idUser,
            'idKategori' => $proposals[0]->idKategori,
            'title' => 'CF Lokasi B',
            'desctiption' => $proposals[0]->desctiption,
            'target_audience' => $proposals[0]->target_audience,
            'location' => 'Papua',
            'needType' => 'Dana',
            'budgetMin' => $proposals[0]->budgetMin,
            'budgetMax' => $proposals[0]->budgetMax,
            'benefits' => $proposals[0]->benefits,
            'file_path' => 'fixtures/baseline.pdf',
            'status' => 'published',
            'start_date' => $proposals[0]->start_date,
            'end_date' => $proposals[0]->end_date,
        ]);

        // Perusahaan clone memakai campaign dengan wilayah "Bandung". Lokasi
        // kini menjadi komponen lunak: beda wilayah menurunkan skor, bukan
        // menggugurkan proposal dari rekomendasi.
        if ($base['campaign'] !== null) {
            Campaign::query()
                ->where('idUser', $clone->id)
                ->update(['regions' => ['Bandung']]);
        }
        $companyService->ensure($clone, true);
        $scoreA = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->where('company_user_id', $clone->id)
            ->where('idProposal', $locationA->idProposal)->value('score');
        $scoreB = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->where('company_user_id', $clone->id)
            ->where('idProposal', $locationB->idProposal)->value('score');

        $locationAKept = $scoreA !== null;
        $locationBKept = $scoreB !== null;
        $locationDelta = ($locationAKept && $locationBKept)
            ? abs((int) $scoreA - (int) $scoreB)
            : 0;
        $locationSoftened = $locationAKept
            && $locationBKept
            && (int) $scoreA > (int) $scoreB;

        // --- Parser rupiah & tanggal saat ini (tanpa LLM) -------------------
        $extractor = app(PdfProposalExtractor::class);
        $budgetMethod = new ReflectionMethod($extractor, 'budget');
        $datesMethod = new ReflectionMethod($extractor, 'datesIn');

        $rupiahResults = [];
        foreach ($fixtures['rupiah_variants'] as $variant) {
            $parsed = $budgetMethod->invoke($extractor, 'Anggaran : '.$variant['input']);
            $rupiahResults[] = [
                'input' => $variant['input'],
                'expected' => $variant['expected'],
                'parsed' => $parsed[0],
                'ok' => $parsed[0] === $variant['expected'],
            ];
        }

        $dateResults = [];
        foreach ($fixtures['date_variants'] as $variant) {
            $parsed = array_values($datesMethod->invoke($extractor, $variant['input']));
            $dateResults[] = [
                'input' => $variant['input'],
                'expected' => $variant['expected'],
                'parsed' => $parsed,
                'ok' => $parsed === $variant['expected'],
            ];
        }

        $rupiahCorrect = collect($rupiahResults)->filter(fn (array $row) => $row['ok'])->count();
        $dateCorrect = collect($dateResults)->filter(fn (array $row) => $row['ok'])->count();

        $metrics = [
            'mode' => 'current_code_no_network',
            'fixture' => 'synthetic',
            'proposals' => count($proposals),
            'companies' => count($companyMeta),
            'eo_to_company_rows' => $eoRows->count(),
            'eo_to_company_coverage' => $companyIds === []
                ? 0
                : round($coveredCompanies / count($companyIds), 4),
            'top3_exposure_concentration' => $eoRows->count() === 0
                ? 0
                : round($topThree / $eoRows->count(), 4),
            'stable_rerun_order' => $orderA === $orderB,
            'company_to_eo_rows' => $companyRows->count(),
            'company_to_eo_coverage' => round($coveredProposals / count($proposals), 4),
            'counterfactual_forbidden_delta' => $forbiddenDelta,
            'counterfactual_location_delta' => $locationDelta,
            'counterfactual_location_softened' => $locationSoftened,
            'rupiah_parser' => [
                'correct' => $rupiahCorrect,
                'total' => count($rupiahResults),
                'accuracy' => round($rupiahCorrect / max(1, count($rupiahResults)), 4),
                'misses' => collect($rupiahResults)
                    ->reject(fn (array $row) => $row['ok'])
                    ->map(fn (array $row) => $row['input'])
                    ->values()
                    ->all(),
            ],
            'date_parser' => [
                'correct' => $dateCorrect,
                'total' => count($dateResults),
                'accuracy' => round($dateCorrect / max(1, count($dateResults)), 4),
                'misses' => collect($dateResults)
                    ->reject(fn (array $row) => $row['ok'])
                    ->map(fn (array $row) => $row['input'])
                    ->values()
                    ->all(),
            ],
            'not_measured' => [
                'precision_at_3_and_5' => 'Tidak ada label relevansi dari pemilik.',
                'extraction_field_accuracy' => 'Diukur terpisah oleh extraction:evaluate pada fixture sintetis (lihat extraction.json).',
                'event_recall' => 'Diukur terpisah oleh extraction:evaluate pada fixture sintetis.',
                'hallucination_rate' => 'Diwakili oleh persentase field ambiguous tanpa dasar di extraction:evaluate.',
                'rate_limit' => 'Endpoint ekstraksi punya rate limit; tidak diukur pada baseline tanpa jaringan ini.',
            ],
        ];

        $snapshotPath = __DIR__.'/../Fixtures/baseline/baseline.json';
        if (getenv('BASELINE_UPDATE_SNAPSHOT') === '1') {
            file_put_contents(
                $snapshotPath,
                json_encode($metrics, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n",
            );
        }

        fwrite(STDOUT, "\nBASELINE_METRICS=".json_encode($metrics, JSON_UNESCAPED_UNICODE)."\n");

        // Test hanya mengunci invarian, bukan angka buruk hasil parser.
        $this->assertSame(0, $forbiddenDelta);
        $this->assertTrue($orderA === $orderB);
        $this->assertTrue($locationSoftened);
        $this->assertGreaterThan(0, $eoRows->count());
        $this->assertGreaterThan(0, $companyRows->count());
    }
}
