<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\Kategori;
use App\Models\Proposal;
use App\Models\Review;
use App\Models\TrackingPipeline;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Ulasan harus terlihat oleh pemilik akun maupun pengguna lain, dan angka
 * rating harus berasal dari ulasan yang benar-benar tersimpan.
 */
class ReviewVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private Kategori $kategori;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->kategori = Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Event teknologi',
        ]);
    }

    public function test_public_eo_profile_shows_every_review_and_uses_review_average(): void
    {
        $eo = User::factory()->create(['name' => 'EO Uji', 'rating' => 1.0]);
        $tracking = $this->tracking($this->proposal($eo), $this->company());

        foreach (range(1, 12) as $index) {
            Review::create([
                'idTracking' => $tracking->idTracking,
                'from_user_id' => $this->company()->id,
                'to_user_id' => $eo->id,
                'rating' => $index <= 6 ? 5 : 4,
                'comment' => 'Ulasan ke-'.$index,
            ]);
        }

        // Simulasikan data lama: cache users.rating tertinggal dari ulasan.
        $eo->forceFill(['rating' => 1.0])->save();

        $this->actingAs(User::factory()->create())
            ->get(route('accounts.show', $eo))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('accounts/Show')
                ->where('account.review_count', 12)
                ->where('account.rating', 4.5)
                ->where('account.rating_breakdown.5', 6)
                ->where('account.rating_breakdown.4', 6)
                ->has('reviews', 12));
    }

    public function test_company_profile_shows_all_reviews_with_breakdown(): void
    {
        $company = $this->company();
        CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => 'PT Ulasan',
        ]);

        $eo = User::factory()->create();
        $tracking = $this->tracking($this->proposal($eo), $company);

        Review::create([
            'idTracking' => $tracking->idTracking,
            'from_user_id' => $eo->id,
            'to_user_id' => $company->id,
            'rating' => 5,
            'comment' => 'Responsif.',
        ]);

        Review::create([
            'idTracking' => $tracking->idTracking,
            'from_user_id' => User::factory()->create()->id,
            'to_user_id' => $company->id,
            'rating' => 3,
            'comment' => 'Cukup baik.',
        ]);

        $this->actingAs(User::factory()->create())
            ->get(route('companies.show', $company))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('companies/Show')
                ->where('company.review_count', 2)
                ->where('company.rating', 4)
                ->where('company.rating_breakdown.5', 1)
                ->where('company.rating_breakdown.3', 1)
                ->has('reviews', 2));
    }

    public function test_reviews_page_lists_received_and_written_reviews(): void
    {
        $eo = User::factory()->create();
        $company = $this->company();
        $tracking = $this->tracking($this->proposal($eo), $company);

        Review::create([
            'idTracking' => $tracking->idTracking,
            'from_user_id' => $company->id,
            'to_user_id' => $eo->id,
            'rating' => 4,
            'comment' => 'Mantap.',
        ]);

        Review::create([
            'idTracking' => $tracking->idTracking,
            'from_user_id' => $eo->id,
            'to_user_id' => $company->id,
            'rating' => 5,
            'comment' => 'Profesional.',
        ]);

        $this->actingAs($eo)
            ->get(route('reviews.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('reviews/Index')
                ->where('summary.review_count', 1)
                ->where('summary.rating', 4)
                ->has('received', 1)
                ->has('written', 1)
                ->where('publicProfileUrl', route('accounts.show', $eo)));
    }

    public function test_search_uses_review_average_instead_of_stale_cached_rating(): void
    {
        $company = User::factory()->company()->create(['rating' => 1.0]);
        CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => 'PT Rating Nyata',
        ]);

        $eo = User::factory()->create();
        $tracking = $this->tracking($this->proposal($eo), $company);

        Review::create([
            'idTracking' => $tracking->idTracking,
            'from_user_id' => $eo->id,
            'to_user_id' => $company->id,
            'rating' => 5,
        ]);

        Review::create([
            'idTracking' => $tracking->idTracking,
            'from_user_id' => User::factory()->create()->id,
            'to_user_id' => $company->id,
            'rating' => 4,
        ]);

        $this->actingAs(User::factory()->create())
            ->getJson(route('search', ['q' => 'Rating Nyata']))
            ->assertOk()
            ->assertJsonPath('results.0.rating', 4.5)
            ->assertJsonPath('results.0.review_count', 2);
    }

    public function test_deleting_review_recalculates_cached_rating(): void
    {
        $eo = User::factory()->create();
        $company = $this->company();
        $tracking = $this->tracking($this->proposal($eo), $company);

        $review = Review::create([
            'idTracking' => $tracking->idTracking,
            'from_user_id' => $company->id,
            'to_user_id' => $eo->id,
            'rating' => 5,
        ]);

        $this->assertSame('5.0', $eo->fresh()->rating);

        $review->delete();

        $this->assertNull($eo->fresh()->rating);
    }

    private function company(): User
    {
        return User::factory()->company()->create();
    }

    private function proposal(User $owner): Proposal
    {
        return Proposal::create([
            'idUser' => $owner->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => 'Event Uji',
            'desctiption' => 'Deskripsi',
            'target_audience' => 'Umum',
            'location' => 'Samarinda',
            'needType' => 'Dana',
            'budgetMin' => 1_000_000,
            'budgetMax' => 2_000_000,
            'benefits' => 'Logo',
            'file_path' => 'proposals/test.pdf',
            'status' => 'published',
            'start_date' => now()->addMonth()->toDateString(),
            'end_date' => now()->addMonth()->addDay()->toDateString(),
        ]);
    }

    private function tracking(Proposal $proposal, User $company): TrackingPipeline
    {
        return TrackingPipeline::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $company->id,
            'stage' => 'done',
            'initiatedBy' => 'Event_Organizer',
        ]);
    }
}
