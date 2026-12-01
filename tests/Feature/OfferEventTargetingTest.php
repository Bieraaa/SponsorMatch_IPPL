<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\Kategori;
use App\Models\Offer;
use App\Models\Proposal;
use App\Models\ProposalEvent;
use App\Models\SponsorMatch;
use App\Models\SupportConfirmation;
use App\Models\TrackingPipeline;
use App\Models\UsageToken;
use App\Models\User;
use App\Services\CompanyMatchingService;
use App\Services\OfferEventService;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * TAHAP 5 — penawaran/konfirmasi bisa menyasar satu atau lebih rangkaian.
 *
 * Fokus pengujian: kepemilikan + rangkaian aktif divalidasi server, satu token
 * per penawaran, counter mewarisi/mengganti/mengosongkan target, EO melihat
 * target saat merespons, dan rangkaian ikut tercatat di data kesepakatan.
 */
class OfferEventTargetingTest extends TestCase
{
    use RefreshDatabase;

    private Kategori $kategori;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Http::preventStrayRequests();

        $this->kategori = Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Kategori uji Tahap 5.',
        ]);
    }

    public function test_sponsor_offer_can_target_multiple_events_with_one_token(): void
    {
        $eo = User::factory()->create();
        $company = User::factory()->company()->create();
        $proposal = $this->proposal($eo, ['title' => 'Festival dua rangkaian']);
        $opening = $this->event($proposal, 'Opening', 1);
        $concert = $this->event($proposal, 'Konser Utama', 2);
        $tracking = $this->tracking($proposal, $company);

        $before = $this->tokenCount($company);

        $this->actingAs($company)
            ->post(route('sponsor.proposals.offer', $tracking), [
                'support_type' => 'Dana',
                'amount' => '25.000.000',
                'message' => 'Mendukung dua rangkaian.',
                'event_ids' => [$opening->id, $concert->id],
            ])
            ->assertRedirect();

        $offer = Offer::query()->where('idTracking', $tracking->idTracking)->firstOrFail();

        $this->assertSame(
            [(int) $opening->id, (int) $concert->id],
            $this->idsFor($offer),
        );
        $this->assertDatabaseCount('offer_events', 2);
        $this->assertSame($before + 1, $this->tokenCount($company));
    }

    public function test_foreign_and_deleted_events_are_rejected_for_offers_and_confirmations(): void
    {
        $eo = User::factory()->create();
        $company = User::factory()->company()->create();
        $proposal = $this->proposal($eo);
        $active = $this->event($proposal, 'Opening', 1);
        $deleted = $this->event($proposal, 'Rangkaian lama', 2);
        $deleted->update(['deleteAt' => now()]);

        $otherProposal = $this->proposal($eo, ['title' => 'Proposal lain']);
        $foreign = $this->event($otherProposal, 'Acara orang lain', 1);

        $tracking = $this->tracking($proposal, $company);

        foreach ([$foreign->id, $deleted->id] as $invalidId) {
            $this->actingAs($company)
                ->postJson(route('sponsor.proposals.offer', $tracking), [
                    'support_type' => 'Dana',
                    'amount' => 10_000_000,
                    'event_ids' => [$active->id, $invalidId],
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('event_ids.1');
        }

        $this->matchFor($company, $proposal);

        $this->actingAs($company)
            ->postJson(route('company.recommendations.interest', $proposal), [
                'support_type' => 'Dana',
                'amount' => 10_000_000,
                'event_ids' => [$foreign->id],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('event_ids.0');

        $this->assertDatabaseCount('offer_events', 0);
        $this->assertDatabaseCount('offer', 0);
        $this->assertDatabaseCount('support_confirmations', 0);
    }

    public function test_eo_sees_targets_when_responding_and_acceptance_records_them(): void
    {
        $eo = User::factory()->create();
        $company = User::factory()->company()->create();

        $acceptedProposal = $this->proposal($eo, ['title' => 'Proposal yang diterima']);
        $first = $this->event($acceptedProposal, 'Opening', 1);
        $second = $this->event($acceptedProposal, 'Konser Utama', 2);
        $acceptedTracking = $this->tracking($acceptedProposal, $company);
        $accepted = $this->offer($acceptedTracking, $company, [$first->id, $second->id]);

        $rejectedProposal = $this->proposal($eo, ['title' => 'Proposal yang ditolak']);
        $third = $this->event($rejectedProposal, 'Talkshow', 1);
        $rejectedTracking = $this->tracking($rejectedProposal, $company);
        $rejected = $this->offer($rejectedTracking, $company, [$third->id]);

        $props = $this->actingAs($eo)
            ->get(route('offers.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $acceptedItem = collect($props['items'])->firstWhere('id', $accepted->idOffer);
        $rejectedItem = collect($props['items'])->firstWhere('id', $rejected->idOffer);

        $this->assertIsArray($acceptedItem);
        $this->assertIsArray($rejectedItem);
        $this->assertSame([(int) $first->id, (int) $second->id], $acceptedItem['event_ids']);
        $this->assertSame(
            ['Opening', 'Konser Utama'],
            collect($acceptedItem['events'])->pluck('title')->all(),
        );
        $this->assertSame([(int) $third->id], $rejectedItem['event_ids']);
        $this->assertSame(['Talkshow'], collect($rejectedItem['events'])->pluck('title')->all());

        $this->actingAs($eo)
            ->post(route('offers.respond', $accepted), ['action' => 'accept'])
            ->assertRedirect();

        $confirmation = SupportConfirmation::query()
            ->where('idTracking', $acceptedTracking->idTracking)
            ->firstOrFail();
        $this->assertSame([(int) $first->id, (int) $second->id], $confirmation->event_ids);
        $this->assertSame('deal', $acceptedTracking->fresh()->stage);

        $this->actingAs($eo)
            ->post(route('offers.respond', $rejected), [
                'action' => 'reject',
                'reject_reason' => 'Rangkaian belum sesuai.',
            ])
            ->assertRedirect();

        $this->assertSame('rejected', $rejected->fresh()->status);
    }

    public function test_counter_inherits_changes_and_clears_event_targets(): void
    {
        $eo = User::factory()->create();
        app(SubscriptionService::class)->grant($eo);
        $company = User::factory()->company()->create();

        // Tanpa `event_ids`: mewarisi kedua target induk.
        $proposal = $this->proposal($eo, ['title' => 'Counter mewarisi']);
        $first = $this->event($proposal, 'Opening', 1);
        $second = $this->event($proposal, 'Konser', 2);
        $original = $this->offer($this->tracking($proposal, $company), $company, [$first->id, $second->id]);

        $this->actingAs($eo)
            ->post(route('offers.respond', $original), [
                'action' => 'counter',
                'support_type' => 'Dana',
                'amount' => '30.000.000',
            ])
            ->assertRedirect();

        $this->assertSame(
            [(int) $first->id, (int) $second->id],
            $this->idsFor($this->childOf($original)),
        );

        // `event_ids` hadir: mengganti target induk.
        $changedProposal = $this->proposal($eo, ['title' => 'Counter diganti']);
        $changedFirst = $this->event($changedProposal, 'Opening', 1);
        $changedSecond = $this->event($changedProposal, 'Konser', 2);
        $changedOriginal = $this->offer(
            $this->tracking($changedProposal, $company),
            $company,
            [$changedFirst->id, $changedSecond->id],
        );

        $this->actingAs($eo)
            ->post(route('offers.respond', $changedOriginal), [
                'action' => 'counter',
                'support_type' => 'Dana',
                'amount' => 30_000_000,
                'event_ids' => [$changedSecond->id],
            ])
            ->assertRedirect();

        $this->assertSame(
            [(int) $changedSecond->id],
            $this->idsFor($this->childOf($changedOriginal)),
        );

        // `event_ids: []`: sengaja mengosongkan target.
        $clearedProposal = $this->proposal($eo, ['title' => 'Counter dikosongkan']);
        $clearedFirst = $this->event($clearedProposal, 'Opening', 1);
        $clearedOriginal = $this->offer(
            $this->tracking($clearedProposal, $company),
            $company,
            [$clearedFirst->id],
        );

        $this->actingAs($eo)
            ->post(route('offers.respond', $clearedOriginal), [
                'action' => 'counter',
                'support_type' => 'Dana',
                'amount' => 30_000_000,
                'event_ids' => [],
            ])
            ->assertRedirect();

        $this->assertSame([], $this->idsFor($this->childOf($clearedOriginal)));
    }

    public function test_event_used_by_pending_offer_cannot_be_deleted_and_deal_stays_locked(): void
    {
        $eo = User::factory()->create();
        $company = User::factory()->company()->create();
        $proposal = $this->proposal($eo);
        $event = $this->event($proposal, 'Opening', 1);
        $tracking = $this->tracking($proposal, $company);
        $this->offer($tracking, $company, [$event->id]);

        $this->actingAs($eo)
            ->deleteJson(route('proposals.events.destroy', [$proposal, $event]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('event');

        $this->assertNull($event->fresh()->deleteAt);

        $tracking->update(['stage' => 'deal']);

        $this->actingAs($eo)
            ->deleteJson(route('proposals.events.destroy', [$proposal, $event]))
            ->assertStatus(423);

        $this->assertNull($event->fresh()->deleteAt);
    }

    public function test_event_used_by_accepted_offer_is_locked(): void
    {
        $eo = User::factory()->create();
        $company = User::factory()->company()->create();
        $proposal = $this->proposal($eo);
        $event = $this->event($proposal, 'Opening', 1);
        $tracking = $this->tracking($proposal, $company);
        $this->offer($tracking, $company, [$event->id], 'accepted');

        $this->actingAs($eo)
            ->deleteJson(route('proposals.events.destroy', [$proposal, $event]))
            ->assertStatus(423);

        $this->assertNull($event->fresh()->deleteAt);
    }

    public function test_interest_confirmation_records_selected_events(): void
    {
        $eo = User::factory()->create();
        $company = User::factory()->company()->create();
        $proposal = $this->proposal($eo);
        $first = $this->event($proposal, 'Opening', 1);
        $second = $this->event($proposal, 'Konser', 2);
        $this->matchFor($company, $proposal);

        $this->actingAs($company)
            ->post(route('company.recommendations.interest', $proposal), [
                'support_type' => 'Dana',
                'amount' => '15.000.000',
                'event_ids' => [$second->id, $first->id],
            ])
            ->assertRedirect();

        $tracking = TrackingPipeline::query()
            ->where('idProposal', $proposal->idProposal)
            ->where('company_user_id', $company->id)
            ->firstOrFail();

        $offer = Offer::query()->where('idTracking', $tracking->idTracking)->firstOrFail();
        $this->assertSame('interest_confirmation', $offer->origin);
        $this->assertSame([(int) $first->id, (int) $second->id], $this->idsFor($offer));

        $confirmation = SupportConfirmation::query()
            ->where('idTracking', $tracking->idTracking)
            ->firstOrFail();
        $this->assertSame([(int) $first->id, (int) $second->id], $confirmation->event_ids);
    }

    public function test_legacy_offer_without_events_keeps_empty_targets(): void
    {
        $eo = User::factory()->create();
        $company = User::factory()->company()->create();
        $proposal = $this->proposal($eo);
        $tracking = $this->tracking($proposal, $company);
        $offer = $this->offer($tracking, $company);

        $props = $this->actingAs($company)
            ->get(route('offers.index'))
            ->assertOk()
            ->viewData('page')['props'];
        $item = collect($props['items'])->firstWhere('id', $offer->idOffer);

        $this->assertIsArray($item);
        $this->assertSame([], $item['event_ids']);
        $this->assertSame([], $item['events']);

        $this->actingAs($eo)
            ->post(route('offers.respond', $offer), ['action' => 'accept'])
            ->assertRedirect();

        $confirmation = SupportConfirmation::query()
            ->where('idTracking', $tracking->idTracking)
            ->firstOrFail();
        $this->assertNull($confirmation->event_ids);
    }

    public function test_partial_sponsorship_card_exposes_suggested_events_for_preselect(): void
    {
        $eo = User::factory()->create();
        $company = User::factory()->company()->create(['name' => 'PT Preselect']);
        $profile = CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => 'PT Preselect',
            'industry' => 'Teknologi',
            'description' => 'Perusahaan uji preselect.',
            'sponsorship_min' => 40_000_000,
            'sponsorship_max' => 120_000_000,
            'target_audience' => 'Mahasiswa',
        ]);
        $profile->categories()->sync([$this->kategori->idKategori]);

        // Minimal dana proposal di atas rentang perusahaan, tetapi salah satu
        // rangkaiannya masuk rentang: memicu saran "disponsori sebagian".
        $proposal = $this->proposal($eo, [
            'title' => 'Proposal preselect sebagian',
            'budgetMin' => 300_000_000,
            'budgetMax' => 400_000_000,
        ]);
        $workshop = $this->event($proposal, 'Workshop', 1, 100_000_000);

        app(CompanyMatchingService::class)->ensure($company);

        $match = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->where('company_user_id', $company->id)
            ->where('idProposal', $proposal->idProposal)
            ->firstOrFail();
        $this->assertStringContainsString('Workshop', (string) $match->partial_sponsorship);

        // Halaman memanggil ensure() lagi; hash input identik sehingga baris
        // yang sudah berisi saran tidak ditimpa.
        $props = $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $item = collect($props['recommendations']['data'])
            ->firstWhere('proposal_id', $proposal->idProposal);
        $this->assertIsArray($item);
        $this->assertSame([(int) $workshop->id], $item['suggested_event_ids']);
        $this->assertContains(
            (int) $workshop->id,
            collect($item['event_options'])->pluck('id')->all(),
        );
    }

    public function test_partial_preselect_uses_stored_event_id_for_overlapping_titles(): void
    {
        $eo = User::factory()->create();
        $company = User::factory()->company()->create(['name' => 'PT Preselect Tumpang Tindih']);
        $profile = CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => 'PT Preselect Tumpang Tindih',
            'industry' => 'Teknologi',
            'description' => 'Perusahaan uji preselect rangkaian yang mirip.',
            'sponsorship_min' => 40_000_000,
            'sponsorship_max' => 120_000_000,
            'target_audience' => 'Mahasiswa',
        ]);
        $profile->categories()->sync([$this->kategori->idKategori]);

        $proposal = $this->proposal($eo, [
            'title' => 'Proposal preselect judul mirip',
            'budgetMin' => 300_000_000,
            'budgetMax' => 400_000_000,
        ]);

        // Judul panjang dipilih lebih dulu; judul pendek adalah substring-nya.
        $ceremony = $this->event($proposal, 'Opening Ceremony', 1, 100_000_000);
        $opening = $this->event($proposal, 'Opening', 2, 100_000_000);

        app(CompanyMatchingService::class)->ensure($company);

        $match = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->where('company_user_id', $company->id)
            ->where('idProposal', $proposal->idProposal)
            ->firstOrFail();
        $this->assertStringContainsString('Opening Ceremony', (string) $match->partial_sponsorship);

        $props = $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->viewData('page')['props'];
        $item = collect($props['recommendations']['data'])
            ->firstWhere('proposal_id', $proposal->idProposal);

        $this->assertIsArray($item);
        $this->assertSame([(int) $ceremony->id], $item['suggested_event_ids']);
        $this->assertNotContains((int) $opening->id, $item['suggested_event_ids']);
    }

    public function test_accept_records_target_even_when_confirmation_already_exists(): void
    {
        $eo = User::factory()->create();
        $company = User::factory()->company()->create();
        $proposal = $this->proposal($eo);
        $first = $this->event($proposal, 'Opening', 1);
        $second = $this->event($proposal, 'Konser', 2);
        $tracking = $this->tracking($proposal, $company);

        $confirmation = SupportConfirmation::create([
            'idTracking' => $tracking->idTracking,
            'support_type' => 'Dana',
            'amount' => 20_000_000,
            'event_ids' => [$first->id],
            'confirmed_by' => $company->id,
        ]);
        $offer = $this->offer($tracking, $company, [$second->id]);

        $this->actingAs($eo)
            ->post(route('offers.respond', $offer), ['action' => 'accept'])
            ->assertRedirect();

        $this->assertSame('deal', $tracking->fresh()->stage);
        $this->assertSame([(int) $second->id], $confirmation->fresh()->event_ids);
    }

    public function test_counter_without_event_ids_payload_inherits_parent_target(): void
    {
        $eo = User::factory()->create();
        app(SubscriptionService::class)->grant($eo);
        $company = User::factory()->company()->create();
        $proposal = $this->proposal($eo);
        $first = $this->event($proposal, 'Opening', 1);
        $second = $this->event($proposal, 'Konser', 2);
        $parent = $this->offer($this->tracking($proposal, $company), $company, [$first->id, $second->id]);

        // Payload frontend tanpa kunci `event_ids` (checkbox tidak disentuh).
        $this->actingAs($eo)
            ->post(route('offers.respond', $parent), [
                'action' => 'counter',
                'support_type' => 'Dana',
                'amount' => 30_000_000,
            ])
            ->assertRedirect();

        $this->assertSame(
            [(int) $first->id, (int) $second->id],
            $this->idsFor($this->childOf($parent)),
        );
    }

    public function test_counter_with_explicit_empty_event_ids_clears_target(): void
    {
        $eo = User::factory()->create();
        app(SubscriptionService::class)->grant($eo);
        $company = User::factory()->company()->create();
        $proposal = $this->proposal($eo);
        $first = $this->event($proposal, 'Opening', 1);
        $parent = $this->offer($this->tracking($proposal, $company), $company, [$first->id]);

        // Payload frontend dengan `event_ids: []` (semua centang sengaja dikosongkan).
        $this->actingAs($eo)
            ->post(route('offers.respond', $parent), [
                'action' => 'counter',
                'support_type' => 'Dana',
                'amount' => 30_000_000,
                'event_ids' => [],
            ])
            ->assertRedirect();

        $this->assertSame([], $this->idsFor($this->childOf($parent)));
    }

    public function test_changed_counter_target_is_recorded_when_accepted(): void
    {
        $eo = User::factory()->create();
        app(SubscriptionService::class)->grant($eo);
        $company = User::factory()->company()->create();
        $proposal = $this->proposal($eo);
        $first = $this->event($proposal, 'Opening', 1);
        $second = $this->event($proposal, 'Konser', 2);
        $tracking = $this->tracking($proposal, $company);
        $parent = $this->offer($tracking, $company, [$first->id]);

        $this->actingAs($eo)
            ->post(route('offers.respond', $parent), [
                'action' => 'counter',
                'support_type' => 'Dana',
                'amount' => 30_000_000,
                'event_ids' => [$second->id],
            ])
            ->assertRedirect();
        $counter = $this->childOf($parent);

        $this->actingAs($company)
            ->post(route('offers.respond', $counter), ['action' => 'accept'])
            ->assertRedirect();

        $confirmation = SupportConfirmation::query()
            ->where('idTracking', $tracking->idTracking)
            ->firstOrFail();
        $this->assertSame([(int) $second->id], $confirmation->event_ids);
    }

    public function test_sponsor_respond_updates_existing_confirmation_target(): void
    {
        $eo = User::factory()->create();
        $company = User::factory()->company()->create();
        $proposal = $this->proposal($eo);
        $first = $this->event($proposal, 'Opening', 1);
        $second = $this->event($proposal, 'Konser', 2);
        $tracking = $this->tracking($proposal, $company);

        $confirmation = SupportConfirmation::create([
            'idTracking' => $tracking->idTracking,
            'support_type' => 'Dana',
            'amount' => 20_000_000,
            'event_ids' => [$first->id],
            'confirmed_by' => $company->id,
        ]);
        $this->offer($tracking, $eo, [$second->id]);

        $this->actingAs($company)
            ->post(route('sponsor.proposals.respond', $tracking), ['action' => 'accept'])
            ->assertRedirect();

        $this->assertSame('deal', $tracking->fresh()->stage);
        $this->assertSame([(int) $second->id], $confirmation->fresh()->event_ids);
    }

    public function test_sponsor_respond_without_event_target_clears_existing_confirmation_target(): void
    {
        $eo = User::factory()->create();
        $company = User::factory()->company()->create();
        $proposal = $this->proposal($eo);
        $first = $this->event($proposal, 'Opening', 1);
        $tracking = $this->tracking($proposal, $company);

        $confirmation = SupportConfirmation::create([
            'idTracking' => $tracking->idTracking,
            'support_type' => 'Dana',
            'amount' => 20_000_000,
            'event_ids' => [$first->id],
            'confirmed_by' => $company->id,
        ]);
        $this->offer($tracking, $eo, []);

        $this->actingAs($company)
            ->post(route('sponsor.proposals.respond', $tracking), ['action' => 'accept'])
            ->assertRedirect();

        $this->assertNull($confirmation->fresh()->event_ids);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function proposal(User $owner, array $attributes = []): Proposal
    {
        return Proposal::create([
            'idUser' => $owner->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => 'Event Uji Tahap 5',
            'desctiption' => 'Proposal uji target rangkaian.',
            'target_audience' => 'Mahasiswa',
            'location' => 'Bandung',
            'needType' => 'Dana',
            'budgetMin' => 100_000_000,
            'budgetMax' => 500_000_000,
            'benefits' => 'Logo pada banner.',
            'file_path' => 'proposals/stage5.pdf',
            'status' => 'published',
            'start_date' => now()->addMonth()->toDateString(),
            'end_date' => now()->addMonth()->addDay()->toDateString(),
            ...$attributes,
        ]);
    }

    private function event(Proposal $proposal, string $title, int $order, int $budget = 80_000_000): ProposalEvent
    {
        return ProposalEvent::create([
            'proposal_id' => $proposal->idProposal,
            'title' => $title,
            'type' => 'opening',
            'description' => 'Rangkaian uji.',
            'starts_at' => now()->addMonth()->toDateString(),
            'ends_at' => now()->addMonth()->toDateString(),
            'sort_order' => $order,
            'budget_needed' => $budget,
        ]);
    }

    private function tracking(Proposal $proposal, User $company, string $stage = 'negotiating'): TrackingPipeline
    {
        return TrackingPipeline::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $company->id,
            'stage' => $stage,
            'initiatedBy' => 'Perusahaan',
        ]);
    }

    /**
     * @param  array<int, int>  $eventIds
     */
    private function offer(
        TrackingPipeline $tracking,
        User $sender,
        array $eventIds = [],
        string $status = 'pending',
    ): Offer {
        $proposal = $tracking->proposal;
        abort_if($proposal === null, 404);

        $offer = Offer::create([
            'idTracking' => $tracking->idTracking,
            'from_user_id' => $sender->id,
            'origin' => 'direct_offer',
            'support_type' => 'Dana',
            'amount' => 20_000_000,
            'description' => 'Penawaran uji.',
            'status' => $status,
        ]);

        app(OfferEventService::class)->sync($proposal, $offer, $eventIds);

        return $offer;
    }

    private function matchFor(User $company, Proposal $proposal): SponsorMatch
    {
        return SponsorMatch::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $company->id,
            'score' => 80,
            'reason' => 'Rekomendasi uji.',
            'factors' => [],
            'source' => 'profile',
            'direction' => SponsorMatch::DIRECTION_COMPANY_TO_EO,
            'input_hash' => hash('sha256', 'stage5-test'),
            'recomputed_at' => now(),
            'generateAt' => now(),
        ]);
    }

    private function childOf(Offer $parent): Offer
    {
        $child = Offer::query()->where('parent_offer_id', $parent->idOffer)->first();
        $this->assertNotNull($child);

        return $child;
    }

    /**
     * @return array<int, int>
     */
    private function idsFor(Offer $offer): array
    {
        return app(OfferEventService::class)->idsFor($offer->fresh());
    }

    private function tokenCount(User $user): int
    {
        return UsageToken::query()
            ->where('user_id', $user->id)
            ->where('feature', 'offer_send')
            ->count();
    }
}
