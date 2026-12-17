<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\Kategori;
use App\Models\Offer;
use App\Models\Proposal;
use App\Models\TrackingPipeline;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProposalDeletionTest extends TestCase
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

    public function test_eo_can_delete_proposal_and_unaccepted_trackings_are_removed(): void
    {
        Storage::fake('local');

        $eo = User::factory()->create();
        $company = $this->company();
        $proposal = $this->proposal($eo);
        $tracking = $this->tracking($proposal, $company, 'sent');

        $this->actingAs($eo)
            ->delete(route('proposals.destroy', $proposal))
            ->assertRedirect(route('proposals.index'));

        $this->assertDatabaseMissing('trackingpipeline', ['idTracking' => $tracking->idTracking]);
        $this->assertNotNull($proposal->fresh()->deleteAt);
    }

    public function test_eo_cannot_delete_proposal_with_accepted_collaboration(): void
    {
        $eo = User::factory()->create();
        $company = $this->company();
        $proposal = $this->proposal($eo);
        $this->tracking($proposal, $company, 'deal');

        $this->actingAs($eo)
            ->from(route('proposals.index'))
            ->delete(route('proposals.destroy', $proposal))
            ->assertSessionHasErrors('proposal')
            ->assertRedirect(route('proposals.index'));

        $this->assertNull($proposal->fresh()->deleteAt);

        $pageProps = $this->actingAs($eo)
            ->get(route('proposals.index'))
            ->assertOk()
            ->viewData('page')['props'];
        $row = collect($pageProps['proposals']['data'])->firstWhere('id', $proposal->idProposal);
        $this->assertFalse($row['canDelete']);
        $this->assertStringContainsString('masih ada kolaborasi yang berjalan', (string) $row['deleteBlockedReason']);
    }

    public function test_eo_cannot_delete_proposal_with_accepted_offer(): void
    {
        $eo = User::factory()->create();
        $company = $this->company();
        $proposal = $this->proposal($eo);
        $tracking = $this->tracking($proposal, $company, 'negotiating');

        Offer::create([
            'idTracking' => $tracking->idTracking,
            'from_user_id' => $company->id,
            'amount' => 1000000,
            'status' => 'accepted',
            'support_type' => 'Dana',
            'description' => 'OK',
        ]);

        $this->actingAs($eo)
            ->from(route('proposals.index'))
            ->delete(route('proposals.destroy', $proposal))
            ->assertRedirect(route('proposals.index'));

        $this->assertNull($proposal->fresh()->deleteAt);
    }

    private function company(): User
    {
        $user = User::factory()->company()->create();
        CompanyProfile::create(['idUser' => $user->id, 'companyName' => 'PT Sponsor']);

        return $user;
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
            'budgetMin' => 1000000,
            'budgetMax' => 2000000,
            'benefits' => 'Logo',
            'file_path' => 'proposals/test.pdf',
            'status' => 'published',
            'start_date' => now()->addMonth()->toDateString(),
            'end_date' => now()->addMonth()->addDay()->toDateString(),
        ]);
    }

    private function tracking(Proposal $proposal, User $company, string $stage): TrackingPipeline
    {
        return TrackingPipeline::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $company->id,
            'stage' => $stage,
            'initiatedBy' => 'Event_Organizer',
        ]);
    }
}
