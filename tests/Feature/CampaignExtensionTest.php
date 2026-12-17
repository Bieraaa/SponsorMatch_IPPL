<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Kategori;
use App\Models\Proposal;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Services\CompanyMatchingService;
use App\Services\CompanyPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Perluasan campaign Bagian 4.2.
 *
 * Field baru bersifat aditif, status `paused` tersedia, `close`/kedaluwarsa
 * dibaca sebagai `ended`, campaign aktif wajib punya tujuan & kategori, dan
 * pengecualian disertai alasan yang terlihat.
 */
class CampaignExtensionTest extends TestCase
{
    use RefreshDatabase;

    private Kategori $kategori;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kategori = Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Event teknologi.',
        ]);
    }

    public function test_active_campaign_requires_objectives_and_event_categories(): void
    {
        $company = User::factory()->company()->create();

        $this->actingAs($company)
            ->postJson(route('company.campaigns.store'), $this->payload([
                'status' => 'active',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['objectives', 'event_categories']);

        $this->assertDatabaseCount('campaign', 0);
    }

    public function test_new_campaign_fields_are_saved_and_paused_is_readable(): void
    {
        $company = User::factory()->company()->create();

        $this->actingAs($company)
            ->post(route('company.campaigns.store'), $this->payload([
                'status' => 'paused',
                'objectives' => ['brand_awareness', 'csr'],
                'event_categories' => ['teknologi', 'musik'],
                'total_budget' => 500_000_000,
                'regions' => ['Jakarta', 'Bandung'],
                'desired_benefits' => 'Booth dan data leads',
                'exclusions' => 'Politik',
            ]))
            ->assertRedirect(route('company.campaigns.index'));

        $campaign = Campaign::query()->where('title', 'Campaign Uji')->firstOrFail();

        $this->assertSame('paused', $campaign->status);
        $this->assertSame('Dijeda', $campaign->statusLabel());
        $this->assertSame(['brand_awareness', 'csr'], $campaign->objectives);
        $this->assertSame(['teknologi', 'musik'], $campaign->event_categories);
        $this->assertSame(500_000_000, (int) $campaign->total_budget);
        $this->assertSame(['Jakarta', 'Bandung'], $campaign->regions);
        $this->assertSame('Booth dan data leads', $campaign->desired_benefits);
        $this->assertSame('Politik', $campaign->exclusions);

        $presented = CompanyPresenter::campaign($campaign, true);
        $this->assertSame('paused', $presented['effective_status']);
        $this->assertSame('Dijeda', $presented['status_label']);
        $this->assertSame(['brand_awareness', 'csr'], $presented['objectives']);
    }

    public function test_paused_campaign_can_be_activated_and_ended_is_a_read_status(): void
    {
        $company = User::factory()->company()->create();
        $campaign = $this->campaign($company, [
            'status' => 'paused',
            'objectives' => ['brand_awareness'],
            'event_categories' => ['teknologi'],
        ]);

        $this->actingAs($company)
            ->post(route('company.campaigns.status', $campaign), ['status' => 'active'])
            ->assertRedirect();

        $campaign->refresh();
        $this->assertSame('active', $campaign->status);
        $this->assertTrue($campaign->isActive());

        // Kedaluwarsa dibaca sebagai ended tanpa scheduler.
        $campaign->periodEnd = now()->subDay()->toDateString();
        $campaign->save();

        $this->assertSame('active', $campaign->fresh()->status);
        $this->assertSame('ended', $campaign->fresh()->effectiveStatus());
        $this->assertSame('Selesai', $campaign->fresh()->statusLabel());
        $this->assertFalse($campaign->fresh()->isActive());

        // Nilai `close` lama dipertahankan, tetapi dilaporkan Selesai.
        $campaign->status = 'close';
        $campaign->save();

        $this->assertSame('close', $campaign->fresh()->status);
        $this->assertSame('ended', $campaign->fresh()->effectiveStatus());
        $this->assertSame('Selesai', $campaign->fresh()->statusLabel());
    }

    public function test_cannot_activate_campaign_without_objectives_or_categories(): void
    {
        $company = User::factory()->company()->create();
        $campaign = $this->campaign($company, ['status' => 'draft']);

        $this->actingAs($company)
            ->post(route('company.campaigns.status', $campaign), ['status' => 'active'])
            ->assertRedirect()
            ->assertSessionHasErrors('status');

        $this->assertSame('draft', $campaign->fresh()->status);
    }

    public function test_exclusions_hide_proposals_with_a_visible_reason(): void
    {
        $politik = Kategori::create([
            'name' => 'Politik',
            'deskripsiKategori' => 'Kategori sensitif yang dikecualikan.',
        ]);

        $company = User::factory()->company()->create();
        $this->campaign($company, [
            'status' => 'active',
            'objectives' => ['brand_awareness'],
            'event_categories' => ['politik'],
            'exclusions' => 'Politik',
        ]);

        $proposal = Proposal::create([
            'idUser' => User::factory()->create()->id,
            'idKategori' => $politik->idKategori,
            'title' => 'Kampanye politik',
            'desctiption' => 'Deskripsi',
            'target_audience' => 'Umum',
            'location' => 'Jakarta',
            'needType' => 'Dana',
            'budgetMin' => 1_000_000,
            'budgetMax' => 5_000_000,
            'benefits' => 'Logo',
            'file_path' => 'proposals/politik.pdf',
            'status' => 'published',
            'start_date' => now()->addMonth()->toDateString(),
            'end_date' => now()->addMonth()->addDay()->toDateString(),
        ]);

        $notices = app(CompanyMatchingService::class)->excludedNotices($company);

        $this->assertCount(1, $notices);
        $this->assertSame($proposal->idProposal, $notices[0]['proposal_id']);
        $this->assertStringContainsString('pengecualian', $notices[0]['reason']);
        $this->assertStringContainsString('Politik', $notices[0]['reason']);
    }

    public function test_brief_document_upload_uses_existing_file_path_column(): void
    {
        Storage::fake('local');

        $company = User::factory()->company()->create();
        $campaign = $this->campaign($company, ['status' => 'draft']);

        $this->actingAs($company)
            ->patch(route('company.campaigns.update', $campaign), [
                'brief_document' => UploadedFile::fake()->create('brief.pdf', 10, 'application/pdf'),
            ])
            ->assertRedirect(route('company.campaigns.index'));

        $campaign->refresh();

        $this->assertNotSame('', (string) $campaign->file_path);
        $this->assertTrue(Storage::disk('local')->exists((string) $campaign->file_path));
        $this->assertNotNull($campaign->briefDocumentName());
        $this->assertStringEndsWith('.pdf', (string) $campaign->briefDocumentName());
    }

    public function test_creating_campaign_without_status_defaults_to_draft_and_edit_preserves_existing_status(): void
    {
        $company = User::factory()->company()->create();

        // Buat campaign tanpa mengirim `status` (sesuai form UI baru) -> tersimpan sebagai draft.
        $this->actingAs($company)
            ->post(route('company.campaigns.store'), $this->payload([
                'title' => 'Campaign Tanpa Status',
                'objectives' => ['brand_awareness'],
                'event_categories' => ['teknologi'],
            ]))
            ->assertRedirect(route('company.campaigns.index'));

        $campaign = Campaign::query()->where('title', 'Campaign Tanpa Status')->firstOrFail();
        $this->assertSame(Campaign::STATUS_DRAFT, $campaign->status);

        // Aktifkan dari kartu campaign, lalu edit isian tanpa mengirim `status` -> status tetap active.
        $campaign->status = Campaign::STATUS_ACTIVE;
        $campaign->save();

        $this->actingAs($company)
            ->patch(route('company.campaigns.update', $campaign), [
                'title' => 'Campaign Aktif Diperbarui',
                'description' => 'Deskripsi baru yang lebih lengkap.',
            ])
            ->assertRedirect(route('company.campaigns.index'));

        $campaign->refresh();
        $this->assertSame('Campaign Aktif Diperbarui', $campaign->title);
        $this->assertSame(Campaign::STATUS_ACTIVE, $campaign->status);

        // Sama untuk campaign dijeda: edit tanpa `status` tidak menimpa status paused.
        $campaign->status = Campaign::STATUS_PAUSED;
        $campaign->save();

        $this->actingAs($company)
            ->patch(route('company.campaigns.update', $campaign), [
                'description' => 'Deskripsi saat dijeda.',
            ])
            ->assertRedirect(route('company.campaigns.index'));

        $this->assertSame(Campaign::STATUS_PAUSED, $campaign->fresh()->status);
    }

    public function test_editing_draft_campaign_allows_clearing_optional_arrays_via_present_flags(): void
    {
        $company = User::factory()->company()->create();

        $campaign = $this->campaign($company, [
            'status' => Campaign::STATUS_DRAFT,
            'objectives' => ['brand_awareness', 'lead_generation'],
            'event_categories' => ['teknologi'],
            'regions' => ['Jakarta'],
        ]);

        $this->actingAs($company)
            ->patch(route('company.campaigns.update', $campaign), [
                'title' => 'Campaign Draft Bersih',
                'objectives_present' => '1',
                'event_categories_present' => '1',
                'regions_present' => '1',
            ])
            ->assertRedirect(route('company.campaigns.index'));

        $campaign->refresh();
        $this->assertSame('Campaign Draft Bersih', $campaign->title);
        $this->assertSame([], $campaign->objectives);
        $this->assertSame([], $campaign->event_categories);
        $this->assertSame([], $campaign->regions);
    }

    public function test_campaign_with_collaboration_cannot_be_deleted_and_shows_warning(): void
    {
        $company = User::factory()->company()->create();
        $eo = User::factory()->create();
        $campaign = $this->campaign($company, [
            'status' => Campaign::STATUS_ACTIVE,
        ]);
        $proposal = Proposal::create([
            'idUser' => $eo->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => 'Proposal Kolaborasi',
            'desctiption' => 'Deskripsi',
            'target_audience' => 'Umum',
            'location' => 'Jakarta',
            'needType' => 'Dana',
            'budgetMin' => 1_000_000,
            'budgetMax' => 5_000_000,
            'benefits' => 'Logo',
            'file_path' => 'proposals/kolab.pdf',
            'status' => 'published',
            'start_date' => now()->addWeek()->toDateString(),
            'end_date' => now()->addWeeks(2)->toDateString(),
        ]);
        TrackingPipeline::create([
            'idProposal' => $proposal->idProposal,
            'idCampaign' => $campaign->idCampaign,
            'company_user_id' => $company->id,
            'stage' => 'deal',
            'initiatedBy' => 'Event_Organizer',
        ]);

        $this->actingAs($company)
            ->from(route('company.campaigns.index'))
            ->delete(route('company.campaigns.destroy', $campaign))
            ->assertSessionHasErrors('campaign')
            ->assertRedirect(route('company.campaigns.index'));

        $this->assertNull($campaign->fresh()->deleteAt);

        $props = $this->actingAs($company)
            ->get(route('company.campaigns.index'))
            ->assertOk()
            ->viewData('page')['props'];
        $presented = collect($props['campaigns'])->firstWhere('id', $campaign->idCampaign);
        $this->assertFalse($presented['can_delete']);
        $this->assertStringContainsString('masih ada kolaborasi yang berjalan', (string) $presented['delete_blocked_reason']);

        // Campaign tanpa kerja sama tetap bisa diakhiri/dihapus.
        $cleanCampaign = $this->campaign($company, ['status' => Campaign::STATUS_DRAFT]);
        $this->actingAs($company)
            ->delete(route('company.campaigns.destroy', $cleanCampaign))
            ->assertSessionHasNoErrors()
            ->assertRedirect();
        $this->assertNotNull($cleanCampaign->fresh()->deleteAt);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'title' => 'Campaign Uji',
            'description' => 'Deskripsi campaign.',
            'idKategori' => $this->kategori->idKategori,
            'budgetMin' => 1_000_000,
            'budgetMax' => 5_000_000,
            'periodStart' => now()->toDateString(),
            'periodEnd' => now()->addMonth()->toDateString(),
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function campaign(User $company, array $attributes = []): Campaign
    {
        return Campaign::create([
            'idUser' => $company->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => 'Campaign Uji',
            'description' => 'Deskripsi campaign.',
            'target_audience' => 'Umum',
            'budgetMin' => 1_000_000,
            'budgetMax' => 5_000_000,
            'supportType' => 'Dana',
            'estimatedParticipant' => 500,
            'file_path' => 'campaigns/test.pdf',
            'periodStart' => now()->toDateString(),
            'periodEnd' => now()->addMonth()->toDateString(),
            'status' => 'draft',
            ...$attributes,
        ]);
    }
}
