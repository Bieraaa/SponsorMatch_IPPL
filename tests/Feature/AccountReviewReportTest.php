<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\Kategori;
use App\Models\Proposal;
use App\Models\Report;
use App\Models\TrackingPipeline;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountReviewReportTest extends TestCase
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

    public function test_company_can_review_eo_after_completed_collaboration(): void
    {
        $eo = User::factory()->create();
        $company = $this->company();
        $proposal = $this->proposal($eo);
        $tracking = $this->tracking($proposal, $company, 'done');

        $this->actingAs($company)
            ->post(route('accounts.reviews.store', $eo), [
                'rating' => 5,
                'comment' => 'Kolaborasi sangat baik.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('riviews', [
            'idTracking' => $tracking->idTracking,
            'from_user_id' => $company->id,
            'to_user_id' => $eo->id,
            'rating' => 5,
        ]);
    }

    public function test_user_can_report_another_account(): void
    {
        $reporter = User::factory()->create();
        $target = User::factory()->create();

        $this->actingAs($reporter)
            ->post(route('accounts.report', $target), [
                'category' => 'Penyalahgunaan platform',
                'chronology' => 'Akun mengirim pesan spam berulang kepada saya.',
                'confirmed' => true,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('reports', [
            'reporter_user_id' => $reporter->id,
            'reported_user_id' => $target->id,
            'category' => 'Penyalahgunaan platform',
            'status' => 'submitted',
        ]);
    }

    public function test_user_cannot_report_self(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('accounts.report', $user), [
                'category' => 'Penyalahgunaan platform',
                'chronology' => 'Mencoba melaporkan diri sendiri untuk uji.',
                'confirmed' => true,
            ])
            ->assertForbidden();

        $this->assertSame(0, Report::count());
    }

    public function test_eo_can_review_company_profile_after_completed_collaboration(): void
    {
        $eo = User::factory()->create();
        $company = $this->company();
        $proposal = $this->proposal($eo);
        $tracking = $this->tracking($proposal, $company, 'done');

        $this->actingAs($eo)
            ->post(route('companies.reviews.store', $company->id), [
                'rating' => 4,
                'comment' => 'Responsif dan profesional.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('riviews', [
            'idTracking' => $tracking->idTracking,
            'from_user_id' => $eo->id,
            'to_user_id' => $company->id,
            'rating' => 4,
        ]);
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
