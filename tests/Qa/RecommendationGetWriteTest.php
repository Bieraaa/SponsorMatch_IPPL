<?php

namespace Tests\Qa;

use App\Models\CompanyProfile;
use App\Models\Kategori;
use App\Models\Proposal;
use App\Models\SponsorMatch;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Pengukuran efek samping GET rekomendasi (Tahap 2b A).
 *
 * `matching->ensure()` sengaja menulis `matches` saat data berubah. Test ini
 * BUKAN menuntut nol write pada GET pertama; yang dibuktikan adalah tulisan
 * itu idempoten: GET kedua/ketiga tidak menulis lagi, tidak menambah baris,
 * dan snapshot baris identik.
 */
class RecommendationGetWriteTest extends TestCase
{
    use RefreshDatabase;

    private Kategori $kategori;

    /** @var array<int, array<string, string|int|float>> */
    private static array $measurements = [];

    private int $writeCount = 0;

    private int $matchesWriteCount = 0;

    /** @var array<int, string> */
    private array $writeSql = [];

    private ?\Closure $queryListener = null;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Http::preventStrayRequests();
        config(['services.gemini.key' => null]);

        if ($this->queryListener !== null) {
            DB::getEventDispatcher()?->forget(QueryExecuted::class, $this->queryListener);
        }

        $this->queryListener = function (QueryExecuted $query): void {
            if (! $this->isWrite($query->sql)) {
                return;
            }

            $this->writeCount++;

            if (str_contains(strtolower($query->sql), 'matches')) {
                $this->matchesWriteCount++;
            }

            $this->writeSql[] = $query->sql;
        };
        DB::listen($this->queryListener);

        $this->kategori = Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Seminar dan festival teknologi.',
        ]);
    }

    public static function tearDownAfterClass(): void
    {
        $lines = [
            '| Skenario | Baris matches | GET #1 (ms) | GET #2 (ms) | GET #3 (ms) | Write DB #1 | Write DB #2+#3 | Write matches #1 | Write matches #2+#3 |',
            '| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |',
        ];

        foreach (self::$measurements as $row) {
            $lines[] = sprintf(
                '| %s | %d | %.1f | %.1f | %.1f | %d | %d | %d | %d |',
                $row['scenario'],
                $row['rows'],
                $row['first_ms'],
                $row['second_ms'],
                $row['third_ms'],
                $row['first_db_writes'],
                $row['repeat_db_writes'],
                $row['first_match_writes'],
                $row['repeat_match_writes'],
            );
        }

        fwrite(STDOUT, PHP_EOL.'Pengukuran GET rekomendasi (SQLite :memory:)'.PHP_EOL);
        fwrite(STDOUT, implode(PHP_EOL, $lines).PHP_EOL);

        self::$measurements = [];
    }

    public function test_eo_recommendation_get_is_idempotent_on_small_dataset(): void
    {
        $eo = User::factory()->create();
        $proposal = $this->proposal($eo, 1);
        $this->companies(6);

        $first = $this->measure(fn () => $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk());

        $firstSnapshot = $this->eoSnapshot($proposal);

        $second = $this->measure(fn () => $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk());

        $third = $this->measure(fn () => $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk());

        $this->assertGreaterThan(0, count($firstSnapshot));
        $this->assertGreaterThan(0, $first[2]['matches']);
        $this->assertSame(0, $second[2]['matches'], implode("\n", $second[2]['sql']));
        $this->assertSame(0, $third[2]['matches'], implode("\n", $third[2]['sql']));
        $this->assertSame($firstSnapshot, $this->eoSnapshot($proposal));
        $this->assertSame($firstSnapshot, $this->eoSnapshot($proposal));
        $this->assertNoDuplicatePairs($firstSnapshot);

        self::$measurements[] = $this->row(
            'EO / kecil (6 perusahaan)',
            $firstSnapshot,
            $first,
            $second,
            $third,
        );
    }

    public function test_eo_recommendation_get_is_idempotent_on_large_dataset(): void
    {
        $eo = User::factory()->create();
        $proposal = $this->proposal($eo, 1);
        $this->companies(24);

        $first = $this->measure(fn () => $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk());

        $firstSnapshot = $this->eoSnapshot($proposal);

        $second = $this->measure(fn () => $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk());

        $third = $this->measure(fn () => $this->actingAs($eo)
            ->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->assertOk());

        $this->assertGreaterThanOrEqual(10, count($firstSnapshot));
        $this->assertGreaterThan(0, $first[2]['matches']);
        $this->assertSame(0, $second[2]['matches'], implode("\n", $second[2]['sql']));
        $this->assertSame(0, $third[2]['matches'], implode("\n", $third[2]['sql']));
        $this->assertSame($firstSnapshot, $this->eoSnapshot($proposal));
        $this->assertSame($firstSnapshot, $this->eoSnapshot($proposal));
        $this->assertNoDuplicatePairs($firstSnapshot);

        self::$measurements[] = $this->row(
            'EO / besar (24 perusahaan)',
            $firstSnapshot,
            $first,
            $second,
            $third,
        );
    }

    public function test_company_recommendation_get_is_idempotent_on_large_dataset(): void
    {
        $company = User::factory()->company()->create();
        $this->profile($company, 1);
        $this->proposals(User::factory()->create(), 24);

        $first = $this->measure(fn () => $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk());

        $firstSnapshot = $this->companySnapshot($company);

        $second = $this->measure(fn () => $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk());

        $third = $this->measure(fn () => $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk());

        $this->assertGreaterThanOrEqual(10, count($firstSnapshot));
        $this->assertGreaterThan(0, $first[2]['matches']);
        $this->assertSame(0, $second[2]['matches'], implode("\n", $second[2]['sql']));
        $this->assertSame(0, $third[2]['matches'], implode("\n", $third[2]['sql']));
        $this->assertSame($firstSnapshot, $this->companySnapshot($company));
        $this->assertSame($firstSnapshot, $this->companySnapshot($company));
        $this->assertNoDuplicatePairs($firstSnapshot);

        self::$measurements[] = $this->row(
            'Perusahaan / besar (24 proposal)',
            $firstSnapshot,
            $first,
            $second,
            $third,
        );
    }

    /**
     * @param  callable(): mixed  $callback
     * @return array{0: mixed, 1: float, 2: array{total: int, matches: int, sql: array<int, string>}}
     */
    private function measure(callable $callback): array
    {
        $writesBefore = $this->writeCount;
        $matchesWritesBefore = $this->matchesWriteCount;
        $sqlBefore = count($this->writeSql);

        $startedAt = microtime(true);
        $response = $callback();
        $elapsed = (microtime(true) - $startedAt) * 1000;

        return [
            $response,
            $elapsed,
            [
                'total' => $this->writeCount - $writesBefore,
                'matches' => $this->matchesWriteCount - $matchesWritesBefore,
                'sql' => array_slice($this->writeSql, $sqlBefore),
            ],
        ];
    }

    private function isWrite(string $sql): bool
    {
        return preg_match(
            '/^\s*(insert|update|delete|replace|create|drop|alter|truncate)\b/i',
            ltrim($sql),
        ) === 1;
    }

    /**
     * @param  array<int, array<string, mixed>>  $snapshot
     */
    private function assertNoDuplicatePairs(array $snapshot): void
    {
        $pairs = array_map(
            fn (array $row): string => $row['idProposal'].':'.$row['company_user_id'],
            $snapshot,
        );

        $this->assertCount(count($pairs), array_unique($pairs));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function eoSnapshot(Proposal $proposal): array
    {
        return SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
            ->where('idProposal', $proposal->idProposal)
            ->orderBy('company_user_id')
            ->get()
            ->map(fn (SponsorMatch $match): array => $this->snapshotRow($match))
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function companySnapshot(User $company): array
    {
        return SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->where('company_user_id', $company->id)
            ->orderBy('idProposal')
            ->get()
            ->map(fn (SponsorMatch $match): array => $this->snapshotRow($match))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotRow(SponsorMatch $match): array
    {
        return [
            'idMatches' => (int) $match->idMatches,
            'idProposal' => (int) $match->idProposal,
            'company_user_id' => (int) $match->company_user_id,
            'idCampaign' => $match->idCampaign === null ? null : (int) $match->idCampaign,
            'score' => (int) $match->score,
            'source' => $match->source,
            'input_hash' => $match->input_hash,
            'direction' => $match->direction,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $snapshot
     * @param  array{0: mixed, 1: float, 2: array{total: int, matches: int, sql: array<int, string>}}  $first
     * @param  array{0: mixed, 1: float, 2: array{total: int, matches: int, sql: array<int, string>}}  $second
     * @param  array{0: mixed, 1: float, 2: array{total: int, matches: int, sql: array<int, string>}}  $third
     * @return array<string, string|int|float>
     */
    private function row(string $scenario, array $snapshot, array $first, array $second, array $third): array
    {
        return [
            'scenario' => $scenario,
            'rows' => count($snapshot),
            'first_ms' => $first[1],
            'second_ms' => $second[1],
            'third_ms' => $third[1],
            'first_db_writes' => $first[2]['total'],
            'repeat_db_writes' => $second[2]['total'] + $third[2]['total'],
            'first_match_writes' => $first[2]['matches'],
            'repeat_match_writes' => $second[2]['matches'] + $third[2]['matches'],
        ];
    }

    /**
     * @return array<int, User>
     */
    private function companies(int $count): array
    {
        $companies = [];

        for ($i = 1; $i <= $count; $i++) {
            $company = User::factory()->company()->create();
            $this->profile($company, $i);
            $companies[] = $company;
        }

        return $companies;
    }

    private function profile(User $company, int $index): CompanyProfile
    {
        $profile = CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => 'PT Maju '.$index,
            'industry' => 'Teknologi',
            'description' => 'Perusahaan teknologi untuk event edukatif.',
            'campaign_Target' => 'Mahasiswa dan profesional muda.',
            'sponsorship_min' => 40_000_000,
            'sponsorship_max' => 120_000_000,
            'event_types' => 'Seminar, festival',
            'target_audience' => 'Mahasiswa',
        ]);

        $profile->categories()->sync([$this->kategori->idKategori]);

        return $profile;
    }

    /**
     * @return array<int, Proposal>
     */
    private function proposals(User $eo, int $count): array
    {
        $proposals = [];

        for ($i = 1; $i <= $count; $i++) {
            $proposals[] = $this->proposal($eo, $i);
        }

        return $proposals;
    }

    private function proposal(User $eo, int $index): Proposal
    {
        return Proposal::create([
            'idUser' => $eo->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => 'Festival Teknologi '.$index,
            'desctiption' => 'Konser dan seminar teknologi tahunan.',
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
}
