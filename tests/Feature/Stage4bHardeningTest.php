<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CompanyProfile;
use App\Models\Kategori;
use App\Models\Proposal;
use App\Models\SponsorMatch;
use App\Models\User;
use App\Services\CompanyMatchingService;
use App\Services\SponsorMatchingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakePdf;
use Tests\TestCase;

/**
 * TAHAP 4b — hardening setelah Tahap 4.
 *
 * Menguji penanda baris lama, recompute yang hanya menulis `matches`,
 * evaluator database read-only, dan evaluator PDF lokal tanpa Gemini/jaringan.
 */
class Stage4bHardeningTest extends TestCase
{
    use RefreshDatabase;

    private Kategori $kategori;

    private User $eo;

    private User $company;

    private Proposal $proposal;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Http::preventStrayRequests();

        $this->kategori = Kategori::create([
            'name' => 'Musik',
            'deskripsiKategori' => 'Kategori uji Tahap 4b.',
        ]);

        $this->company = User::factory()->company()->create(['name' => 'PT Tahap Empat']);
        $profile = CompanyProfile::create([
            'idUser' => $this->company->id,
            'companyName' => 'PT Tahap Empat',
            'industry' => 'Musik',
            'description' => 'Perusahaan uji Tahap 4b.',
            'sponsorship_min' => 40_000_000,
            'sponsorship_max' => 120_000_000,
            'event_types' => 'Musik',
            'target_audience' => 'Mahasiswa',
        ]);
        $profile->categories()->sync([$this->kategori->idKategori]);

        Campaign::create([
            'idUser' => $this->company->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => 'Campaign Tahap Empat',
            'description' => 'Campaign aktif uji.',
            'target_audience' => 'Mahasiswa',
            'budgetMin' => 40_000_000,
            'budgetMax' => 120_000_000,
            'supportType' => 'Dana',
            'estimatedParticipant' => 1000,
            'periodStart' => now()->subMonth()->toDateString(),
            'periodEnd' => now()->addMonth()->toDateString(),
            'file_path' => 'campaigns/stage4b.pdf',
            'status' => 'active',
        ]);

        $this->eo = User::factory()->create(['name' => 'EO Tahap Empat']);
        $this->proposal = Proposal::create([
            'idUser' => $this->eo->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => 'Festival Musik Tahap 4b',
            'desctiption' => 'Konser musik uji.',
            'target_audience' => 'Mahasiswa',
            'location' => 'Bandung',
            'needType' => 'Dana',
            'budgetMin' => 50_000_000,
            'budgetMax' => 100_000_000,
            'benefits' => 'Logo pada banner.',
            'file_path' => 'proposals/stage4b.pdf',
            'status' => 'published',
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDays(2)->toDateString(),
        ]);

        // Hash input sengaja dibuat dari data nyata agar `ensure()` tidak
        // menimpa baris yang nanti ditandai sebagai "lama".
        app(SponsorMatchingService::class)->ensure($this->proposal);
        app(CompanyMatchingService::class)->ensure($this->company);
    }

    public function test_baris_lama_menyembunyikan_alasan_di_halaman_eo_dan_perusahaan(): void
    {
        $this->markMatchesAsLegacy('RAHASIA LAMA');

        $eoProps = $this->actingAs($this->eo)
            ->get(route('recommendations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $eoItem = collect($eoProps['recommendations']['data'])
            ->firstWhere('company_id', $this->company->id);
        $this->assertIsArray($eoItem);
        $this->assertTrue($eoItem['legacy_explanation']);
        $this->assertNull($eoItem['reason']);
        $this->assertSame([], $eoItem['event_scores']);
        $this->assertSame([], $eoItem['factors']);
        $this->assertStringNotContainsString('RAHASIA LAMA', json_encode($eoProps));

        $companyProps = $this->actingAs($this->company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $companyItem = collect($companyProps['recommendations']['data'])
            ->firstWhere('proposal_id', $this->proposal->idProposal);
        $this->assertIsArray($companyItem);
        $this->assertTrue($companyItem['legacy_explanation']);
        $this->assertNull($companyItem['reason']);
        $this->assertSame([], $companyItem['event_scores']);
        $this->assertSame([], $companyItem['suggested_event_ids']);
        $this->assertStringNotContainsString('RAHASIA LAMA', json_encode($companyProps));
    }

    public function test_recompute_dry_run_melaporkan_jumlah_baris_tanpa_menulis(): void
    {
        $this->markMatchesAsLegacy('RAHASIA RECOMPUTE');

        $exit = Artisan::call('recommendations:recompute', ['--dry-run' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('DRY-RUN', $output);
        $this->assertStringContainsString('2', $output);
        $this->assertSame(2, SponsorMatch::whereNull('recomputed_at')->count());
        $this->assertDatabaseHas('matches', ['reason' => 'RAHASIA RECOMPUTE']);
    }

    public function test_recompute_hanya_menulis_tabel_matches(): void
    {
        $this->markMatchesAsLegacy('RAHASIA RECOMPUTE');

        $proposals = Proposal::count();
        $profiles = CompanyProfile::count();
        $campaigns = Campaign::count();

        $exit = Artisan::call('recommendations:recompute');

        $this->assertSame(0, $exit);
        $this->assertSame(0, SponsorMatch::whereNull('recomputed_at')->count());
        $this->assertSame(2, SponsorMatch::count());
        $this->assertSame($proposals, Proposal::count());
        $this->assertSame($profiles, CompanyProfile::count());
        $this->assertSame($campaigns, Campaign::count());
        $this->assertDatabaseMissing('matches', ['reason' => 'RAHASIA RECOMPUTE']);
    }

    public function test_evaluator_database_read_only_memakai_judul_dan_nama_akun(): void
    {
        $this->markMatchesAsLegacy('RAHASIA EVALUATOR');

        $labelPath = (string) tempnam(sys_get_temp_dir(), 'labels-');
        file_put_contents($labelPath, implode(PHP_EOL, [
            'judul proposal, perusahaan, label',
            'Festival Musik Tahap 4b,PT Tahap Empat,cocok',
            'Proposal Tidak Ada,PT Tidak Ada,cocok',
        ]).PHP_EOL);

        $before = [
            Proposal::count(),
            CompanyProfile::count(),
            Campaign::count(),
            SponsorMatch::count(),
        ];

        try {
            $exit = Artisan::call('recommendations:evaluate', [
                '--source' => 'database',
                '--labels' => $labelPath,
            ]);
            $output = Artisan::output();
        } finally {
            @unlink($labelPath);
        }

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('READ-ONLY', $output);
        $this->assertStringContainsString('Festival Musik Tahap 4b', $output);
        $this->assertStringContainsString('PT Tahap Empat', $output);
        $this->assertStringContainsString('pasangan tidak ditemukan', $output);
        $this->assertSame($before, [
            Proposal::count(),
            CompanyProfile::count(),
            Campaign::count(),
            SponsorMatch::count(),
        ]);
    }

    public function test_evaluator_pdf_lokal_tanpa_gemini_tanpa_menyalin_berkas(): void
    {
        $pdfPath = (string) tempnam(sys_get_temp_dir(), 'user-pdf-');
        $expectedPath = (string) tempnam(sys_get_temp_dir(), 'user-expected-');
        rename($pdfPath, $pdfPath.'.pdf');
        $pdfPath .= '.pdf';

        $upload = FakePdf::withLines('user-proposal.pdf', [
            'PROPOSAL SPONSORSHIP',
            'Judul: Proposal PDF Pengguna 2027',
            'Kategori: Musik',
            'Lokasi: Bandung',
            'Target audiens: Mahasiswa 18-24',
            'Anggaran: Rp 400.000.000 - Rp 500.000.000',
            'Rangkaian Acara:',
            '1. Opening | Jenis: opening | Dana: Rp 80.000.000',
            '2. Konser Utama | Jenis: hiburan | Dana: Rp 120.000.000',
            'Rencana Anggaran Biaya:',
            '1. Venue | Dana: Rp 50.000.000',
        ]);
        file_put_contents($pdfPath, $upload->getContent());
        file_put_contents($expectedPath, json_encode([
            'fields' => [
                'title' => 'Proposal PDF Pengguna 2027',
                'location' => 'Bandung',
                'target_audience' => 'Mahasiswa 18-24',
                'budgetMin' => 400_000_000,
                'budgetMax' => 500_000_000,
            ],
            'total_budget' => 500_000_000,
            'events' => [
                ['title' => 'Opening', 'budget_needed' => 80_000_000],
                ['title' => 'Konser Utama', 'budget_needed' => 120_000_000],
            ],
            'forbidden_titles' => ['Venue'],
        ], JSON_UNESCAPED_UNICODE));

        try {
            $exit = Artisan::call('extraction:evaluate', [
                '--pdf' => $pdfPath,
                '--expected' => $expectedPath,
            ]);
            $output = Artisan::output();
        } finally {
            @unlink($pdfPath);
            @unlink($expectedPath);
        }

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('parser lokal saja', $output);
        $this->assertStringContainsString('tanpa Gemini', $output);
        $this->assertStringContainsString('berkas tidak disalin ke repo', $output);
        $this->assertStringContainsString('Field benar', $output);
        $this->assertStringContainsString('5/5', $output);
    }

    public function test_evaluator_synthetic_menuliskan_data_uji_dalam_transaksi_yang_di_rollback(): void
    {
        $labelPath = (string) tempnam(sys_get_temp_dir(), 'labels-synthetic-');
        file_put_contents($labelPath, 'judul proposal, perusahaan, label'.PHP_EOL);

        $before = [
            'proposals' => Proposal::count(),
            'companies' => User::query()->whereHas('companyProfile')->count(),
            'matches' => SponsorMatch::count(),
            'categories' => Kategori::count(),
        ];

        try {
            $exit = Artisan::call('recommendations:evaluate', [
                '--fixture' => 'synthetic',
                '--source' => 'synthetic',
                '--labels' => $labelPath,
            ]);
            $output = Artisan::output();
        } finally {
            @unlink($labelPath);
        }

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('fixture SINTETIS (synthetic)', $output);
        $this->assertStringContainsString('tanpa data tersimpan', $output);
        $this->assertSame($before, [
            'proposals' => Proposal::count(),
            'companies' => User::query()->whereHas('companyProfile')->count(),
            'matches' => SponsorMatch::count(),
            'categories' => Kategori::count(),
        ]);
        $this->assertNoGeminiRequest();
    }

    public function test_evaluator_mencetak_precision_dengan_label_yang_diberikan(): void
    {
        $labelPath = (string) tempnam(sys_get_temp_dir(), 'labels-precision-');
        file_put_contents($labelPath, implode(PHP_EOL, [
            'judul proposal, perusahaan, label',
            'Festival Musik Kampus 2027,PT Minuman Segar,cocok',
        ]).PHP_EOL);

        try {
            $exit = Artisan::call('recommendations:evaluate', [
                '--fixture' => 'synthetic',
                '--source' => 'synthetic',
                '--labels' => $labelPath,
            ]);
            $output = Artisan::output();
        } finally {
            @unlink($labelPath);
        }

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Precision@5', $output);
        $this->assertStringContainsString('Detail precision@5', $output);
        $this->assertStringContainsString('Festival Musik Kampus 2027', $output);
        $this->assertStringContainsString('PT Minuman Segar', $output);
        $this->assertStringContainsString('cocok', $output);
        $this->assertStringNotContainsString('pasangan tidak ditemukan', $output);
        $this->assertNoGeminiRequest();
    }

    private function assertNoGeminiRequest(): void
    {
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'generativelanguage.googleapis.com')
            || $request->hasHeader('x-goog-api-key'));
    }

    private function markMatchesAsLegacy(string $secret): void
    {
        SponsorMatch::query()->update([
            'recomputed_at' => null,
            'reason' => $secret,
            'factors' => ['RAHASIA'],
            'event_scores' => [['title' => 'Rahasia', 'score' => 99]],
            'partial_sponsorship' => 'Rahasia',
        ]);
    }
}
