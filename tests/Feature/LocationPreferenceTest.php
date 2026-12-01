<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CompanyProfile;
use App\Models\Kategori;
use App\Models\Proposal;
use App\Models\SponsorMatch;
use App\Models\User;
use App\Services\CompanyMatchingService;
use App\Services\RecommendationScoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * KLARIFIKASI 1 — Perlakuan wilayah pada skor deterministik.
 *
 * Kasus (a): tanpa preferensi wilayah, dua proposal yang identik kecuali
 * lokasinya HARUS memperoleh skor yang sama (delta 0).
 * Kasus (b): bila campaign menyebut wilayah, proposal di luar wilayah
 * boleh lebih rendah, tetapi alasannya harus tampil di kartu rekomendasi.
 *
 * Angka 8 pada baseline Tahap 1 bukan bias lokasi: fixture sengaja
 * meng-clone perusahaan dengan `regions = ['Bandung']`, lalu membandingkan
 * proposal "Bandung" vs "Papua". Bobot lokasi 0.08 × 100 = 8 poin.
 */
class LocationPreferenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_without_region_preference_identical_proposals_have_equal_score(): void
    {
        $scoring = app(RecommendationScoringService::class);

        $base = [
            'category' => 'Musik',
            'candidate_categories' => ['Musik'],
            'budget' => ['min' => 100_000_000, 'max' => 200_000_000],
            'candidate_budget' => ['min' => 100_000_000, 'max' => 300_000_000],
            'audience' => 'Mahasiswa',
            'candidate_audience' => 'Mahasiswa',
            'benefits' => 'Logo, booth',
            'candidate_benefits' => 'Logo, booth',
            // Tanpa kunci `candidate_regions` sama sekali.
        ];

        $bandung = $scoring->score($base + ['location' => 'Bandung']);
        $papua = $scoring->score($base + ['location' => 'Papua']);

        $this->assertSame(0, abs($bandung['score'] - $papua['score']));
        $this->assertStringNotContainsString('Lokasi di luar', $bandung['reason']);
        $this->assertStringNotContainsString('Lokasi di luar', $papua['reason']);
    }

    public function test_without_region_preference_integration_delta_is_zero(): void
    {
        [$company, $profile, $category] = $this->companyFixture();

        // Campaign aktif TANPA preferensi wilayah (regions null).
        $campaign = Campaign::create([
            'idUser' => $company->id,
            'idKategori' => $category->idKategori,
            'title' => 'Campaign tanpa wilayah',
            'description' => 'Campaign fixture.',
            'target_audience' => 'Mahasiswa',
            'budgetMin' => 100_000_000,
            'budgetMax' => 300_000_000,
            'supportType' => 'Dana',
            'estimatedParticipant' => 1000,
            'periodStart' => '2027-01-01',
            'periodEnd' => '2027-12-31',
            'file_path' => '',
            'status' => 'active',
            'regions' => null,
        ]);

        $bandung = $this->proposalFixture($company, $category, 'CF Wilayah A', 'Bandung');
        $papua = $this->proposalFixture($company, $category, 'CF Wilayah B', 'Papua');

        app(CompanyMatchingService::class)->ensure($company, true);

        $scores = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->where('company_user_id', $company->id)
            ->whereIn('idProposal', [$bandung->idProposal, $papua->idProposal])
            ->pluck('score', 'idProposal');

        $this->assertNotNull($scores[$bandung->idProposal] ?? null);
        $this->assertNotNull($scores[$papua->idProposal] ?? null);
        $this->assertSame(
            0,
            abs((int) $scores[$bandung->idProposal] - (int) $scores[$papua->idProposal]),
        );
        $this->assertSame((int) $campaign->idCampaign, (int) SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->where('company_user_id', $company->id)
            ->where('idProposal', $bandung->idProposal)
            ->value('idCampaign'));
    }

    public function test_region_preference_lowers_outside_location_and_explains_it_on_the_card(): void
    {
        [$company, $profile, $category] = $this->companyFixture();

        Campaign::create([
            'idUser' => $company->id,
            'idKategori' => $category->idKategori,
            'title' => 'Campaign Bandung',
            'description' => 'Campaign fixture dengan preferensi wilayah.',
            'target_audience' => 'Mahasiswa',
            'budgetMin' => 100_000_000,
            'budgetMax' => 300_000_000,
            'supportType' => 'Dana',
            'estimatedParticipant' => 1000,
            'periodStart' => '2027-01-01',
            'periodEnd' => '2027-12-31',
            'file_path' => '',
            'status' => 'active',
            'regions' => ['Bandung'],
        ]);

        $inside = $this->proposalFixture($company, $category, 'CF Di Wilayah', 'Bandung');
        $outside = $this->proposalFixture($company, $category, 'CF Luar Wilayah', 'Papua');

        app(CompanyMatchingService::class)->ensure($company, true);

        $rows = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->where('company_user_id', $company->id)
            ->whereIn('idProposal', [$inside->idProposal, $outside->idProposal])
            ->get()
            ->keyBy('idProposal');

        $insideScore = (int) ($rows[$inside->idProposal]->score ?? 0);
        $outsideScore = (int) ($rows[$outside->idProposal]->score ?? 0);

        // Sinyal lunak: masih tampil sebagai rekomendasi, tapi lebih rendah.
        $this->assertGreaterThan(0, $outsideScore);
        $this->assertSame(8, $insideScore - $outsideScore);

        // `reason` inilah yang dirender kartu rekomendasi perusahaan.
        $outsideReason = (string) ($rows[$outside->idProposal]->reason ?? '');
        $this->assertStringContainsString('Lokasi di luar wilayah', $outsideReason);
        $this->assertStringNotContainsString('Lokasi di luar wilayah', (string) ($rows[$inside->idProposal]->reason ?? ''));
    }

    public function test_city_alias_and_province_are_matched_hierarchically(): void
    {
        $scoring = app(RecommendationScoringService::class);

        $base = [
            'category' => 'Musik',
            'candidate_categories' => ['Musik'],
            'budget' => ['min' => 100_000_000, 'max' => 200_000_000],
            'candidate_budget' => ['min' => 100_000_000, 'max' => 300_000_000],
            'audience' => 'Mahasiswa',
            'candidate_audience' => 'Mahasiswa',
            'benefits' => 'Logo, booth',
            'candidate_benefits' => 'Logo, booth',
        ];

        $inProvince = $scoring->score($base + [
            'location' => 'Kota Bandung',
            'candidate_regions' => ['Jabar'],
        ]);
        $shortAlias = $scoring->score($base + [
            'location' => 'Bdg',
            'candidate_regions' => ['Jawa Barat'],
        ]);
        $otherIsland = $scoring->score($base + [
            'location' => 'Jayapura',
            'candidate_regions' => ['Jabar'],
        ]);

        $this->assertGreaterThan($otherIsland['score'], $inProvince['score']);
        $this->assertStringNotContainsString('Lokasi di luar wilayah', $inProvince['reason']);
        $this->assertStringNotContainsString('Lokasi di luar wilayah', $shortAlias['reason']);
        $this->assertStringContainsString('Lokasi di luar wilayah', $otherIsland['reason']);
    }

    public function test_national_campaign_matches_every_region(): void
    {
        $scoring = app(RecommendationScoringService::class);

        foreach (['Bandung', 'Papua', 'Samarinda', 'Bdg'] as $location) {
            $result = $scoring->score([
                'location' => $location,
                'candidate_regions' => ['Nasional'],
            ]);

            $this->assertSame(100, $result['score']);
            $this->assertStringNotContainsString('Data kurang: Lokasi', $result['reason']);
        }
    }

    public function test_missing_location_is_data_less_not_zero(): void
    {
        $scoring = app(RecommendationScoringService::class);

        $result = $scoring->score([
            'location' => null,
            'candidate_regions' => ['Bandung'],
        ]);

        $this->assertSame(0, $result['score']);
        $this->assertContains('Lokasi termasuk wilayah yang dicari (sinyal lunak).', $result['data_less']);
        $this->assertStringContainsString('Lokasi termasuk wilayah yang dicari', $result['reason']);
        $this->assertStringNotContainsString('Lokasi di luar wilayah', $result['reason']);
    }

    /**
     * @return array{0: User, 1: CompanyProfile, 2: Kategori}
     */
    private function companyFixture(): array
    {
        $company = User::factory()->company()->create(['name' => 'Perusahaan CF Wilayah']);
        $category = Kategori::create([
            'name' => 'Musik',
            'deskripsiKategori' => 'Kategori fixture.',
        ]);

        $profile = CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => 'Perusahaan CF Wilayah',
            'industry' => 'Minuman',
            'description' => 'Logo dan booth.',
            'campaign_Target' => 'Mahasiswa',
            'sponsorship_min' => 100_000_000,
            'sponsorship_max' => 300_000_000,
            'event_types' => 'Musik',
            'target_audience' => 'Mahasiswa',
        ]);
        $profile->categories()->sync([$category->idKategori]);

        return [$company, $profile, $category];
    }

    private function proposalFixture(User $eo, Kategori $category, string $title, string $location): Proposal
    {
        return Proposal::create([
            'idUser' => $eo->id,
            'idKategori' => $category->idKategori,
            'title' => $title,
            'desctiption' => 'Festival musik tahunan.',
            'target_audience' => 'Mahasiswa',
            'location' => $location,
            'needType' => 'Dana',
            'budgetMin' => 100_000_000,
            'budgetMax' => 200_000_000,
            'benefits' => 'Logo, booth',
            'file_path' => 'fixtures/cf.pdf',
            'status' => 'published',
            'start_date' => '2027-03-12',
            'end_date' => '2027-03-14',
        ]);
    }
}
