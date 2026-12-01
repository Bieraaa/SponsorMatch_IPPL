<?php

namespace Tests\Feature;

use App\Models\Kategori;
use App\Models\Offer;
use App\Models\Proposal;
use App\Models\ProposalEvent;
use App\Models\TrackingPipeline;
use App\Models\UsageToken;
use App\Models\User;
use App\Services\ProposalEventService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Rangkaian acara proposal (Bagian 4.1).
 *
 * Opsional, tanpa token, owner-only, maksimal 20 (config), total dana tidak
 * boleh melebihi proposal induk, dikunci setelah deal/offer accepted, dan
 * ikut soft delete bersama proposal.
 */
class ProposalEventsTest extends TestCase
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

    public function test_owner_can_manage_events_without_consuming_extra_tokens(): void
    {
        $owner = User::factory()->create();
        $proposal = $this->proposal($owner);
        $tokensBefore = $this->tokenCount($owner);

        $created = $this->actingAs($owner)
            ->postJson(route('proposals.events.store', $proposal), [
                'title' => 'Opening ceremony',
                'type' => 'opening',
                'starts_at' => now()->addMonth()->toDateString(),
                'ends_at' => now()->addMonth()->toDateString(),
                'expected_participants' => 500,
                'budget_needed' => 25_000_000,
                'sponsor_benefits' => 'Logo di panggung',
            ])
            ->assertCreated()
            ->assertJsonPath('budget_total', 2_000_000_000)
            ->assertJsonPath('budget_used', 25_000_000)
            ->assertJsonPath('budget_remaining', 1_975_000_000);

        $eventId = (int) $created->json('event.id');

        $this->actingAs($owner)
            ->patchJson(route('proposals.events.update', [$proposal, $eventId]), [
                'title' => 'Opening ceremony (revisi)',
                'budget_needed' => 30_000_000,
            ])
            ->assertOk()
            ->assertJsonPath('event.title', 'Opening ceremony (revisi)')
            ->assertJsonPath('budget_used', 30_000_000);

        $this->actingAs($owner)
            ->deleteJson(route('proposals.events.destroy', [$proposal, $eventId]))
            ->assertOk()
            ->assertJsonPath('budget_used', 0);

        $this->assertNotNull(
            DB::table('proposal_events')->where('id', $eventId)->value('deleteAt'),
        );
        $this->assertSame($tokensBefore, $this->tokenCount($owner));
    }

    public function test_other_user_cannot_manage_events(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $proposal = $this->proposal($owner);

        $this->actingAs($other)
            ->getJson(route('proposals.events.index', $proposal))
            ->assertForbidden();

        $this->actingAs($other)
            ->postJson(route('proposals.events.store', $proposal), [
                'title' => 'Acara orang lain',
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('proposal_events', 0);
    }

    public function test_event_budget_cannot_exceed_total_proposal_budget(): void
    {
        $owner = User::factory()->create();
        $proposal = $this->proposal($owner, ['budgetMax' => 2_000_000]);

        $this->actingAs($owner)
            ->postJson(route('proposals.events.store', $proposal), [
                'title' => 'Konser',
                'budget_needed' => 2_500_000,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('budget_needed');

        $this->assertDatabaseCount('proposal_events', 0);
    }

    public function test_event_count_follows_configured_cap(): void
    {
        config(['sponsormatch.proposal_events.max' => 1]);

        $owner = User::factory()->create();
        $proposal = $this->proposal($owner);
        $payload = ['title' => 'Satu-satunya acara'];

        $this->actingAs($owner)
            ->postJson(route('proposals.events.store', $proposal), $payload)
            ->assertCreated();

        $this->actingAs($owner)
            ->postJson(route('proposals.events.store', $proposal), $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('events');

        $this->assertDatabaseCount('proposal_events', 1);
    }

    public function test_events_are_locked_after_deal_or_accepted_offer(): void
    {
        Storage::fake('local');

        $owner = User::factory()->create();
        $company = User::factory()->company()->create();
        $dealProposal = $this->proposal($owner);
        $acceptedProposal = $this->proposal($owner);

        $this->tracking($dealProposal, $company, 'deal');

        $acceptedTracking = $this->tracking($acceptedProposal, $company, 'negotiating');
        Offer::create([
            'idTracking' => $acceptedTracking->idTracking,
            'from_user_id' => $company->id,
            'amount' => 1_000_000,
            'status' => 'accepted',
            'support_type' => 'Dana',
            'description' => 'Disetujui',
        ]);

        foreach ([$dealProposal, $acceptedProposal] as $proposal) {
            $this->actingAs($owner)
                ->postJson(route('proposals.events.store', $proposal), [
                    'title' => 'Acara terkunci',
                ])
                ->assertStatus(423);
        }

        $this->assertDatabaseCount('proposal_events', 0);
    }

    public function test_soft_deleting_proposal_soft_deletes_its_events(): void
    {
        Storage::fake('local');

        $owner = User::factory()->create();
        $proposal = $this->proposal($owner);
        $event = app(ProposalEventService::class)->make($proposal, ['title' => 'Opening']);

        $this->actingAs($owner)
            ->delete(route('proposals.destroy', $proposal))
            ->assertRedirect(route('proposals.index'));

        $this->assertNotNull($proposal->fresh()->deleteAt);
        $this->assertNotNull(
            DB::table('proposal_events')->where('id', $event->id)->value('deleteAt'),
        );
        $this->assertSame(0, ProposalEvent::query()->where('proposal_id', $proposal->idProposal)->count());
    }

    public function test_proposal_without_events_remains_valid(): void
    {
        Storage::fake('local');

        $owner = User::factory()->create();
        $proposal = $this->proposal($owner);

        $this->actingAs($owner)
            ->getJson(route('proposals.events.index', $proposal))
            ->assertOk()
            ->assertJsonPath('events', [])
            ->assertJsonPath('budget_total', 2_000_000_000)
            ->assertJsonPath('budget_used', 0)
            ->assertJsonPath('budget_remaining', 2_000_000_000);
    }

    public function test_proposal_created_with_events_keeps_single_token_charge(): void
    {
        Storage::fake('local');

        $owner = User::factory()->create();
        $tokensBefore = $this->tokenCount($owner);

        $this->actingAs($owner)
            ->post(route('proposals.store'), [
                'title' => 'Festival dua rangkaian',
                'idKategori' => $this->kategori->idKategori,
                'location' => 'Samarinda',
                'needType' => 'Dana',
                'desctiption' => 'Proposal dengan dua acara.',
                'target_audience' => 'Mahasiswa',
                'budgetMin' => 100_000_000,
                'budgetMax' => 200_000_000,
                'start_date' => now()->addMonth()->toDateString(),
                'end_date' => now()->addMonth()->addDays(2)->toDateString(),
                'file' => UploadedFile::fake()->create('proposal.pdf', 10, 'application/pdf'),
                'events' => [
                    [
                        'title' => 'Opening',
                        'type' => 'opening',
                        'budget_needed' => 50_000_000,
                    ],
                    [
                        'title' => 'Talkshow',
                        'type' => 'seminar/talkshow',
                        'budget_needed' => 40_000_000,
                    ],
                ],
            ])
            ->assertRedirect();

        $proposal = Proposal::query()->where('title', 'Festival dua rangkaian')->firstOrFail();

        $this->assertSame(2, $proposal->events()->count());
        $this->assertSame(90_000_000, (int) $proposal->events()->sum('budget_needed'));
        $this->assertSame($tokensBefore + 1, $this->tokenCount($owner));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function proposal(User $owner, array $attributes = []): Proposal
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
            'budgetMax' => 2_000_000_000,
            'benefits' => 'Logo',
            'file_path' => 'proposals/test.pdf',
            'status' => 'published',
            'start_date' => now()->addMonth()->toDateString(),
            'end_date' => now()->addMonth()->addDay()->toDateString(),
            ...$attributes,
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

    private function tokenCount(User $user): int
    {
        return UsageToken::query()
            ->where('user_id', $user->id)
            ->where('feature', 'proposal_upload')
            ->count();
    }
}
