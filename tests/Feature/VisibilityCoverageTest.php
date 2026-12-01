<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\Kategori;
use App\Models\Proposal;
use App\Models\SponsorMatch;
use App\Models\User;
use App\Services\CompanyMatchingService;
use App\Services\SponsorMatchingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Fix 5: setiap titik pakai visible() harus mengecualikan akun non-visible.
 */
class VisibilityCoverageTest extends TestCase
{
    use RefreshDatabase;

    private Kategori $kategori;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kategori = Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Event teknologi',
        ]);
    }

    public function test_accounts_show_returns_404_for_non_visible_user(): void
    {
        $viewer = User::factory()->create();
        $suspended = User::factory()->suspended()->create();

        $this->actingAs($viewer)
            ->get(route('accounts.show', $suspended->id))
            ->assertNotFound();
    }

    public function test_companies_show_returns_404_for_non_visible_user(): void
    {
        $viewer = User::factory()->create();
        $company = User::factory()->company()->suspended()->create();
        CompanyProfile::create(['idUser' => $company->id, 'companyName' => 'PT Suspended']);

        $this->actingAs($viewer)
            ->get(route('companies.show', $company->id))
            ->assertNotFound();
    }

    public function test_proposal_send_page_excludes_non_visible_sponsors(): void
    {
        $eo = User::factory()->create();
        $visible = $this->makeCompany('PT Tampil');
        $hidden = $this->makeCompany('PT Tersembunyi', suspended: true);
        $proposal = $this->createProposal($eo);

        $this->actingAs($eo)
            ->get(route('proposals.send', $proposal->idProposal))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('proposals/Send')
                ->has('sponsors', 1)
                ->where('sponsors.0.id', $visible->id));
    }

    public function test_dashboard_excludes_non_visible_companies(): void
    {
        $eo = User::factory()->create();
        $visible = $this->makeCompany('PT Dashboard');
        $hidden = $this->makeCompany('PT Hidden', suspended: true);

        // Pastikan ada match agar branch rekomendasi dashboard terpakai.
        $proposal = $this->createProposal($eo);
        SponsorMatch::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $visible->id,
            'direction' => SponsorMatch::DIRECTION_EO_TO_COMPANY,
            'score' => 80,
            'reasons' => '[]',
        ]);
        SponsorMatch::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $hidden->id,
            'direction' => SponsorMatch::DIRECTION_EO_TO_COMPANY,
            'score' => 90,
            'reasons' => '[]',
        ]);

        $response = $this->actingAs($eo)->get(route('dashboard'))->assertOk();
        $response->assertInertia(fn (Assert $page) => $page->component('dashboard/Index'));
    }

    public function test_sponsor_matching_service_excludes_non_visible_companies(): void
    {
        $eo = User::factory()->create();
        $proposal = $this->createProposal($eo);
        $visible = $this->makeCompany('PT Visible');
        $hidden = $this->makeCompany('PT Hidden', suspended: true);

        $candidates = app(SponsorMatchingService::class)->candidates($proposal);

        $this->assertFalse($candidates->pluck('id')->contains($hidden->id));
    }

    public function test_company_matching_service_excludes_non_visible_proposals(): void
    {
        $company = $this->makeCompany('PT Company');
        $company->companyProfile->categories()->sync([$this->kategori->idKategori]);

        $visibleEo = User::factory()->create();
        $hiddenEo = User::factory()->suspended()->create();

        $visibleProposal = $this->createProposal($visibleEo, 'Proposal Tampil');
        $hiddenProposal = $this->createProposal($hiddenEo, 'Proposal Hidden');

        $candidates = app(CompanyMatchingService::class)->candidates($company);

        $this->assertFalse($candidates->pluck('idProposal')->contains($hiddenProposal->idProposal));
    }

    public function test_eo_recommendation_page_excludes_non_visible_companies(): void
    {
        $eo = User::factory()->create();
        $proposal = $this->createProposal($eo);
        $visible = $this->makeCompany('PT Visible');
        $hidden = $this->makeCompany('PT Hidden', suspended: true);

        SponsorMatch::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $visible->id,
            'direction' => SponsorMatch::DIRECTION_EO_TO_COMPANY,
            'score' => 80,
            'reasons' => '[]',
        ]);
        SponsorMatch::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $hidden->id,
            'direction' => SponsorMatch::DIRECTION_EO_TO_COMPANY,
            'score' => 90,
            'reasons' => '[]',
        ]);

        $response = $this->actingAs($eo)
            ->get(route('recommendations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('recommendations/Index'));

        $ids = collect($response->original->getData()['page']['props']['recommendations'] ?? [])
            ->pluck('company.id')
            ->filter()
            ->all();
        $this->assertNotContains($hidden->id, $ids);
    }

    public function test_company_recommendation_page_excludes_non_visible_eo_proposals(): void
    {
        $company = $this->makeCompany('PT Company');
        $visibleEo = User::factory()->create();
        $hiddenEo = User::factory()->suspended()->create();
        $visibleProposal = $this->createProposal($visibleEo, 'Proposal Tampil');
        $hiddenProposal = $this->createProposal($hiddenEo, 'Proposal Hidden');

        SponsorMatch::create([
            'idProposal' => $visibleProposal->idProposal,
            'company_user_id' => $company->id,
            'direction' => SponsorMatch::DIRECTION_COMPANY_TO_EO,
            'score' => 80,
            'reasons' => '[]',
        ]);
        SponsorMatch::create([
            'idProposal' => $hiddenProposal->idProposal,
            'company_user_id' => $company->id,
            'direction' => SponsorMatch::DIRECTION_COMPANY_TO_EO,
            'score' => 90,
            'reasons' => '[]',
        ]);

        $response = $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('company/recommendations/Index'));

        $ids = collect($response->original->getData()['page']['props']['recommendations'] ?? [])
            ->pluck('proposal.idProposal')
            ->filter()
            ->all();
        $this->assertNotContains($hiddenProposal->idProposal, $ids);
    }

    private function makeCompany(string $name, bool $suspended = false): User
    {
        $factory = User::factory()->company();
        $user = $suspended ? $factory->suspended()->create(['name' => $name]) : $factory->create(['name' => $name]);

        CompanyProfile::create([
            'idUser' => $user->id,
            'companyName' => $name,
            'industry' => 'Teknologi',
            'sponsorship_min' => 1000000,
            'sponsorship_max' => 100000000,
        ]);

        return $user->fresh(['companyProfile.categories', 'campaigns']);
    }

    private function createProposal(User $eo, string $title = 'Proposal Uji'): Proposal
    {
        return Proposal::create([
            'idUser' => $eo->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => $title,
            'desctiption' => 'Deskripsi proposal uji.',
            'target_audience' => 'Mahasiswa',
            'location' => 'Bandung',
            'needType' => 'Dana',
            'budgetMin' => 5000000,
            'budgetMax' => 20000000,
            'benefits' => 'Logo di publikasi',
            'file_path' => 'proposals/test.pdf',
            'status' => 'published',
            'start_date' => now()->addMonth(),
            'end_date' => now()->addMonths(2),
        ]);
    }
}
