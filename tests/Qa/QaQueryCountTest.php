<?php

namespace Tests\Qa;

use App\Models\Campaign;
use App\Models\CompanyProfile;
use App\Models\Kategori;
use App\Models\Offer;
use App\Models\Proposal;
use App\Models\TrackingPipeline;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Harness QA (TIDAK dijalankan suite default).
 *
 * Mengukur jumlah query database per halaman utama dan membandingkan skala
 * data kecil vs besar untuk menemukan N+1. Tanpa jaringan sama sekali.
 *
 * Jalankan:
 *   php artisan test tests/Qa/QaQueryCountTest.php
 *
 * Keluaran: docs/qa/query-counts.md
 */
class QaQueryCountTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $queries = [];

    private Kategori $kategori;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Http::preventStrayRequests();
        config(['services.gemini.key' => null]);

        DB::listen(function ($query): void {
            $this->queries[] = $query->sql;
        });

        $this->kategori = Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Seminar dan festival teknologi.',
        ]);
    }

    public function test_query_counts(): void
    {
        [$eo, $company, $admin] = $this->seedWorld(companies: 4, extraProposals: 2);

        $rows = [];

        $rows[] = $this->capture('Dashboard EO', $eo, route('dashboard'));
        $rows[] = $this->capture('Dashboard Perusahaan', $company, route('dashboard'));
        $rows[] = $this->capture('Rekomendasi EO', $eo, route('recommendations.index'));
        $rows[] = $this->capture('Rekomendasi Perusahaan', $company, route('company.recommendations.index'));
        $rows[] = $this->capture('Daftar proposal EO', $eo, route('proposals.index'));
        $rows[] = $this->capture('Daftar proposal sponsor', $company, route('sponsor.proposals.index'));
        $rows[] = $this->capture('Penawaran (offers)', $eo, route('offers.index'));
        $rows[] = $this->capture('Kolaborasi', $company, route('collaborations.index'));
        $rows[] = $this->capture('Pencarian global (JSON)', $eo, route('search', ['q' => 'PT']));
        $rows[] = $this->capture('Profil perusahaan publik', $eo, route('companies.show', $company->id));
        $rows[] = $this->capture('Profil akun publik', $eo, route('accounts.show', $company->id));
        $rows[] = $this->capture('Dashboard admin', $admin, route('admin.dashboard'));
        $rows[] = $this->capture('Notifikasi', $company, route('notifications.index'));

        // Skala: tambah 16 perusahaan + 18 proposal, ukur ulang dua halaman.
        $this->seedWorld(companies: 16, extraProposals: 18, eo: $eo, company: $company);

        $rows[] = $this->capture('Dashboard EO (data besar)', $eo, route('dashboard'));
        $rows[] = $this->capture('Rekomendasi EO (data besar)', $eo, route('recommendations.index'));
        $rows[] = $this->capture('Daftar proposal EO (data besar)', $eo, route('proposals.index'));
        $rows[] = $this->capture('Daftar proposal sponsor (data besar)', $company, route('sponsor.proposals.index'));

        $dir = base_path('docs/qa');

        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $lines = [
            '# Jumlah Query per Halaman (Harness QA)',
            '',
            'Dibuat oleh `php artisan test tests/Qa/QaQueryCountTest.php`.',
            'Angka = jumlah query SQL selama satu request GET (termasuk query',
            'middleware Inertia). Data dibuat sintetis di SQLite `:memory:`, tanpa jaringan.',
            '',
            '| Halaman | Status | Query | Baca | Tulis | Query berulang terbanyak |',
            '| --- | ---: | ---: | ---: | ---: | --- |',
        ];

        foreach ($rows as $row) {
            $top = '';

            if ($row['repeated'] !== []) {
                $sql = (string) array_key_first($row['repeated']);
                $sql = str_replace('|', '\|', (string) preg_replace('/\s+/', ' ', $sql));
                $top = $row['repeated'][array_key_first($row['repeated'])].'× `'.mb_strimwidth($sql, 0, 130, '…').'`';
            }

            $lines[] = sprintf(
                '| %s | %d | %d | %d | %d | %s |',
                $row['label'],
                $row['status'],
                $row['count'],
                $row['reads'],
                $row['writes'],
                $top === '' ? '—' : $top,
            );
        }

        $lines[] = '';
        $lines[] = '## Catatan';
        $lines[] = '';
        $lines[] = '- Status 403/302 berarti halaman tidak ditujukan untuk peran tsb;';
        $lines[] = '  jumlah query-nya tidak relevan.';
        $lines[] = '- Query berulang dengan SQL identik dan jumlahnya tumbuh seiring';
        $lines[] = '  jumlah baris adalah indikasi N+1.';

        file_put_contents($dir.'/query-counts.md', implode(PHP_EOL, $lines).PHP_EOL);

        $this->assertNotEmpty($rows);
    }

    /**
     * @return array{label: string, status: int, count: int, reads: int, writes: int, repeated: array<string, int>}
     */
    private function capture(string $label, User $user, string $url): array
    {
        $this->queries = [];

        $response = $this->actingAs($user)->get($url);
        $status = $response->getStatusCode();

        $counts = array_count_values($this->queries);
        arsort($counts);
        $repeated = array_filter($counts, fn (int $n): bool => $n > 1);

        $writes = count(array_filter(
            $this->queries,
            fn (string $sql): bool => preg_match('/^\s*(insert|update|delete)\b/i', $sql) === 1,
        ));

        return [
            'label' => $label,
            'status' => $status,
            'count' => count($this->queries),
            'reads' => count($this->queries) - $writes,
            'writes' => $writes,
            'repeated' => $repeated,
        ];
    }

    /**
     * @return array{0: User, 1: User, 2: User}
     */
    private function seedWorld(
        int $companies,
        int $extraProposals,
        ?User $eo = null,
        ?User $company = null,
    ): array {
        $eo ??= User::factory()->create();
        $company ??= User::factory()->company()->create();
        $admin = User::query()->where('role', 'admin')->first() ?? User::factory()->admin()->create();

        if (! $company->companyProfile()->exists()) {
            $this->makeProfile($company, 'PT Maju Jaya');
        }

        $proposals = [];

        for ($i = 0; $i < $extraProposals; $i++) {
            $proposals[] = $this->makeProposal($eo, 'Festival Nusantara '.$i);
        }

        for ($i = 0; $i < $companies; $i++) {
            $other = User::factory()->company()->create();
            $this->makeProfile($other, 'PT Mitra '.$i);
            $this->makeCampaign($other, 'Campaign Mitra '.$i);
        }

        $main = $proposals[0] ?? $this->makeProposal($eo, 'Festival Utama');

        if (TrackingPipeline::query()->where('company_user_id', $company->id)->exists()) {
            return [$eo, $company, $admin];
        }

        // Proposal dari EO lain yang belum pernah dikirim ke perusahaan utama,
        // supaya jalur rekomendasi perusahaan punya kandidat.
        $otherEo = User::factory()->create();
        $this->makeProposal($otherEo, 'Seminar Kesehatan Masyarakat');

        $tracking = TrackingPipeline::create([
            'idProposal' => $main->idProposal,
            'company_user_id' => $company->id,
            'stage' => 'negotiating',
            'initiatedBy' => 'Event_Organizer',
        ]);

        Offer::create([
            'idTracking' => $tracking->idTracking,
            'from_user_id' => $company->id,
            'support_type' => 'Dana',
            'amount' => 35_000_000,
            'status' => 'pending',
        ]);

        foreach (array_slice($proposals, 1, 4) as $proposal) {
            $extra = TrackingPipeline::create([
                'idProposal' => $proposal->idProposal,
                'company_user_id' => $company->id,
                'stage' => 'sent',
                'initiatedBy' => 'Event_Organizer',
            ]);

            Offer::create([
                'idTracking' => $extra->idTracking,
                'from_user_id' => $company->id,
                'support_type' => 'Dana',
                'amount' => 10_000_000,
                'status' => 'pending',
            ]);
        }

        return [$eo, $company, $admin];
    }

    private function makeProposal(User $eo, string $title): Proposal
    {
        return Proposal::create([
            'idUser' => $eo->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => $title,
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
    }

    private function makeProfile(User $company, string $name): CompanyProfile
    {
        $profile = CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => $name,
            'industry' => 'Teknologi',
            'description' => 'Perusahaan teknologi yang mendukung acara edukatif.',
            'campaign_Target' => 'Mahasiswa dan profesional muda.',
            'sponsorship_min' => 40_000_000,
            'sponsorship_max' => 120_000_000,
            'event_types' => 'Seminar, festival',
            'target_audience' => 'Mahasiswa',
        ]);

        $profile->categories()->sync([$this->kategori->idKategori]);

        return $profile;
    }

    private function makeCampaign(User $company, string $title): Campaign
    {
        return Campaign::create([
            'idUser' => $company->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => $title,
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
        ]);
    }
}
