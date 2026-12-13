<?php

namespace Tests\Feature;

use App\Exceptions\FeatureGateException;
use App\Models\Campaign;
use App\Models\Kategori;
use App\Models\Offer;
use App\Models\Proposal;
use App\Models\SponsorMatch;
use App\Models\Subscription;
use App\Models\TrackingPipeline;
use App\Models\UsageToken;
use App\Models\User;
use App\Services\FeatureGate;
use App\Services\SubscriptionService;
use App\Services\UsageTokenBackfillService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * Kuota token, langganan Premium, origin offer, dan backfill data lama.
 */
class SubscriptionGateTest extends TestCase
{
    use RefreshDatabase;

    private Kategori $kategori;

    protected function setUp(): void
    {
        parent::setUp();

        // Setiap test yang menyimpan proposal/campaign memakai disk palsu.
        Storage::fake('local');
        Storage::fake('public');

        $this->kategori = Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Acara teknologi.',
        ]);
    }

    public function test_free_eo_can_create_five_proposals_and_the_sixth_is_blocked(): void
    {
        $eo = User::factory()->create();

        for ($i = 1; $i <= 5; $i++) {
            $this->actingAs($eo)
                ->post(route('proposals.store'), $this->proposalPayload("Proposal {$i}"))
                ->assertRedirect();
        }

        $this->assertSame(5, Proposal::query()->where('idUser', $eo->id)->count());
        $this->assertSame(5, $this->tokenCount($eo, 'proposal_upload'));

        $this->actingAs($eo)
            ->post(route('proposals.store'), $this->proposalPayload('Proposal 6'))
            ->assertRedirect(route('billing.index'));

        $this->assertSame(5, Proposal::query()->where('idUser', $eo->id)->count());
        $this->assertSame(5, $this->tokenCount($eo, 'proposal_upload'));
    }

    public function test_premium_eo_can_create_proposals_without_tokens(): void
    {
        $eo = User::factory()->create();
        app(SubscriptionService::class)->grant($eo);

        for ($i = 1; $i <= 6; $i++) {
            $this->actingAs($eo)
                ->post(route('proposals.store'), $this->proposalPayload("Premium {$i}"))
                ->assertRedirect();
        }

        $this->assertSame(6, Proposal::query()->where('idUser', $eo->id)->count());
        $this->assertSame(0, $this->tokenCount($eo, 'proposal_upload'));
    }

    public function test_failed_validation_does_not_consume_a_token(): void
    {
        $eo = User::factory()->create();

        $this->actingAs($eo)
            ->post(route('proposals.store'), [
                'title' => '',
                'idKategori' => 999,
            ])
            ->assertSessionHasErrors(['title', 'idKategori']);

        $this->assertSame(0, Proposal::query()->count());
        $this->assertSame(0, $this->tokenCount($eo, 'proposal_upload'));
    }

    public function test_deleting_a_proposal_does_not_refund_the_token(): void
    {
        $eo = User::factory()->create();

        $this->actingAs($eo)
            ->post(route('proposals.store'), $this->proposalPayload('Akan dihapus'))
            ->assertRedirect();

        $proposal = Proposal::query()->firstOrFail();

        $this->actingAs($eo)
            ->delete(route('proposals.destroy', $proposal))
            ->assertRedirect();

        $this->assertSame(1, $this->tokenCount($eo, 'proposal_upload'));
    }

    public function test_company_offer_quota_is_three_and_accept_still_works_when_exhausted(): void
    {
        $eo = User::factory()->create();
        $company = User::factory()->company()->create();
        $tracking = $this->tracking($this->proposal($eo), $company, 'viewed');

        for ($i = 1; $i <= 3; $i++) {
            $this->actingAs($company)
                ->post(route('sponsor.proposals.offer', $tracking), [
                    'support_type' => 'Dana',
                    'amount' => 1_000_000 * $i,
                ])
                ->assertRedirect();
        }

        $this->assertSame(3, Offer::query()->count());
        $this->assertSame(3, $this->tokenCount($company, 'offer_send'));

        $this->actingAs($company)
            ->post(route('sponsor.proposals.offer', $tracking), [
                'support_type' => 'Dana',
                'amount' => 9_000_000,
            ])
            ->assertRedirect(route('billing.index'));

        $this->assertSame(3, Offer::query()->count());

        // Accept/reject tetap gratis walau kuota pengirim sudah habis.
        $offer = Offer::query()->where('status', 'pending')->firstOrFail();

        $this->actingAs($eo)
            ->post(route('offers.respond', $offer), ['action' => 'accept'])
            ->assertRedirect();

        $this->assertSame('deal', $tracking->fresh()->stage);
    }

    public function test_company_counter_uses_one_offer_token(): void
    {
        $eo = User::factory()->create();
        $company = User::factory()->company()->create();
        $tracking = $this->tracking($this->proposal($eo), $company, 'negotiating');

        $eoOffer = $this->offer($tracking, $eo);

        $this->actingAs($company)
            ->post(route('offers.respond', $eoOffer), [
                'action' => 'counter',
                'support_type' => 'Dana',
                'amount' => 7_500_000,
            ])
            ->assertRedirect();

        $counter = Offer::query()->where('parent_offer_id', $eoOffer->idOffer)->firstOrFail();

        $this->assertSame('counter_offer', $counter->origin);
        $this->assertSame($company->id, $counter->from_user_id);
        $this->assertSame(1, $this->tokenCount($company, 'offer_send'));
    }

    public function test_free_eo_cannot_counter_but_premium_eo_can(): void
    {
        $eo = User::factory()->create();
        $company = User::factory()->company()->create();
        $tracking = $this->tracking($this->proposal($eo), $company, 'negotiating');
        $offer = $this->offer($tracking, $company);

        $this->actingAs($eo)
            ->post(route('offers.respond', $offer), [
                'action' => 'counter',
                'support_type' => 'Dana',
                'amount' => 5_000_000,
            ])
            ->assertRedirect(route('billing.index'));

        $this->assertSame('pending', $offer->fresh()->status);
        $this->assertSame(0, Offer::query()->whereNotNull('parent_offer_id')->count());

        app(SubscriptionService::class)->grant($eo);

        $this->actingAs($eo)
            ->post(route('offers.respond', $offer), [
                'action' => 'counter',
                'support_type' => 'Dana',
                'amount' => 5_000_000,
            ])
            ->assertRedirect();

        $counter = Offer::query()->where('parent_offer_id', $offer->idOffer)->firstOrFail();
        $this->assertSame('counter_offer', $counter->origin);
        $this->assertSame(0, $this->tokenCount($eo, 'offer_send'));
    }

    public function test_company_campaign_quota_is_three(): void
    {
        $company = User::factory()->company()->create();

        for ($i = 1; $i <= 3; $i++) {
            $this->actingAs($company)
                ->post(route('company.campaigns.store'), $this->campaignPayload("Campaign {$i}"))
                ->assertRedirect();
        }

        $this->assertSame(3, Campaign::query()->where('idUser', $company->id)->count());
        $this->assertSame(3, $this->tokenCount($company, 'campaign_create'));

        $this->actingAs($company)
            ->post(route('company.campaigns.store'), $this->campaignPayload('Campaign 4'))
            ->assertRedirect(route('billing.index'));

        $this->assertSame(3, Campaign::query()->where('idUser', $company->id)->count());
    }

    public function test_interest_offer_has_origin_and_does_not_consume_a_token(): void
    {
        $eo = User::factory()->create();
        $company = User::factory()->company()->create();
        $proposal = $this->proposal($eo, ['status' => 'published']);

        SponsorMatch::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $company->id,
            'score' => 90,
            'source' => 'ai',
            'direction' => SponsorMatch::DIRECTION_COMPANY_TO_EO,
            'generateAt' => now(),
        ]);

        $this->actingAs($company)
            ->post(route('company.recommendations.interest', $proposal), [
                'support_type' => 'Dana',
                'amount' => 3_000_000,
            ])
            ->assertRedirect();

        $offer = Offer::query()->where('from_user_id', $company->id)->firstOrFail();

        $this->assertSame('interest_confirmation', $offer->origin);
        $this->assertSame('accepted', $offer->status);
        $this->assertSame(0, $this->tokenCount($company, 'offer_send'));
    }

    public function test_backfill_counts_soft_deleted_rows_and_is_idempotent(): void
    {
        $eo = User::factory()->create();
        $company = User::factory()->company()->create();

        $activeProposal = $this->proposal($eo);
        $deletedProposal = $this->proposal($eo);
        DB::table('proposal')
            ->where('idProposal', $deletedProposal->idProposal)
            ->update(['deleteAt' => now()]);

        $campaign = Campaign::create([
            'idUser' => $company->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => 'Campaign lama',
            'description' => 'Campaign yang sudah dihapus.',
            'target_audience' => 'Umum',
            'budgetMin' => 1_000_000,
            'budgetMax' => 5_000_000,
            'supportType' => 'Dana',
            'estimatedParticipant' => 500,
            'file_path' => 'campaigns/test.pdf',
            'periodStart' => now()->toDateString(),
            'periodEnd' => now()->addMonth()->toDateString(),
            'status' => 'draft',
        ]);
        DB::table('campaign')
            ->where('idCampaign', $campaign->idCampaign)
            ->update(['deleteAt' => now()]);

        $tracking = $this->tracking($activeProposal, $company, 'negotiating');
        $this->offer($tracking, $company, ['origin' => 'direct_offer']);
        $this->offer($tracking, $company, ['origin' => 'interest_confirmation']);

        $service = app(UsageTokenBackfillService::class);
        $service->backfill();
        $service->backfill();

        $this->assertSame(2, $this->tokenCount($eo, 'proposal_upload'));
        $this->assertSame(1, $this->tokenCount($company, 'campaign_create'));
        $this->assertSame(1, $this->tokenCount($company, 'offer_send'));
    }

    public function test_quota_and_premium_gate_return_json_403_with_codes(): void
    {
        $eo = User::factory()->create();

        for ($i = 1; $i <= 5; $i++) {
            UsageToken::create([
                'user_id' => $eo->id,
                'feature' => 'proposal_upload',
                'subject_type' => 'proposal',
                'subject_id' => $i,
                'consumed_at' => now(),
            ]);
        }

        $this->actingAs($eo)
            ->postJson(route('proposals.store'), $this->proposalPayload('Kuota habis'))
            ->assertForbidden()
            ->assertJsonPath('code', 'quota_exhausted');

        $company = User::factory()->company()->create();
        $tracking = $this->tracking($this->proposal($eo), $company, 'negotiating');
        $offer = $this->offer($tracking, $company);

        $this->actingAs($eo)
            ->postJson(route('offers.respond', $offer), [
                'action' => 'counter',
                'support_type' => 'Dana',
                'amount' => 2_000_000,
            ])
            ->assertForbidden()
            ->assertJsonPath('code', 'premium_required');
    }

    public function test_expired_subscription_is_not_premium_and_status_is_synced(): void
    {
        $service = app(SubscriptionService::class);
        $user = User::factory()->create();

        $subscription = Subscription::create([
            'user_id' => $user->id,
            'plan_key' => 'premium_eo',
            'role' => 'eo',
            'status' => 'active',
            'starts_at' => now()->subMonths(2),
            'ends_at' => now()->subDay(),
        ]);

        $this->assertFalse($service->isPremium($user));
        $this->assertSame('Reguler', $user->fresh()->status_subscription);
        $this->assertSame('expired', $subscription->fresh()->status);

        $active = Subscription::create([
            'user_id' => $user->id,
            'plan_key' => 'premium_eo',
            'role' => 'eo',
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addDays(30),
        ]);

        // Baris dibuat langsung di test (bukan lewat service), jadi cache
        // request-scope dibatalkan dulu seperti pada request baru.
        $service->forget($user);

        $this->assertTrue($service->isPremium($user));
        $this->assertSame('Subscription', $user->fresh()->status_subscription);
        $this->assertSame('active', $active->fresh()->status);
    }

    public function test_legacy_subscription_status_is_treated_as_free_until_purchase(): void
    {
        $user = User::factory()->create(['status_subscription' => 'Subscription']);

        $this->assertFalse(app(SubscriptionService::class)->isPremium($user));
        $this->assertSame('Reguler', $user->fresh()->status_subscription);
    }

    public function test_premium_does_not_consume_tokens_and_remaining_is_unchanged_after_expiry(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 15, 10, 0, 0, 'Asia/Jakarta')->utc());

        try {
            $eo = User::factory()->create();
            $service = app(SubscriptionService::class);

            for ($i = 1; $i <= 2; $i++) {
                $this->actingAs($eo)
                    ->post(route('proposals.store'), $this->proposalPayload("Gratis {$i}"))
                    ->assertRedirect();
            }

            $this->assertSame(2, $this->tokenCount($eo, 'proposal_upload'));
            $this->assertSame(3, $service->remainingTokens($eo, 'proposal_upload'));

            $subscription = $service->grant($eo);

            for ($i = 1; $i <= 3; $i++) {
                $this->actingAs($eo)
                    ->post(route('proposals.store'), $this->proposalPayload("Premium {$i}"))
                    ->assertRedirect();
            }

            $this->assertSame(2, $this->tokenCount($eo, 'proposal_upload'));
            $this->assertNull($service->remainingTokens($eo, 'proposal_upload'));

            // Berakhir di minggu kalender yang sama: sisa kuota minggu berjalan tetap 3 (tidak bertambah/terpotong unggahan Premium).
            $subscription->update(['ends_at' => now()->subMinute()]);
            $service->forget($eo);

            $this->assertFalse($service->isPremium($eo));
            $this->assertSame(3, $service->remainingTokens($eo, 'proposal_upload'));
            $this->assertSame(2, $this->tokenCount($eo, 'proposal_upload'));

            // Memasuki minggu kalender baru (31 hari kemudian): kuota terisi ulang menjadi 5, ledger historis tetap 2.
            $this->travel(31)->days();
            $service->forget($eo);

            $this->assertFalse($service->isPremium($eo));
            $this->assertSame(5, $service->remainingTokens($eo, 'proposal_upload'));
            $this->assertSame(2, $this->tokenCount($eo, 'proposal_upload'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_free_company_with_exhausted_tokens_can_accept_and_reject(): void
    {
        $eo = User::factory()->create();
        $company = User::factory()->company()->create();

        for ($i = 1; $i <= 3; $i++) {
            UsageToken::create([
                'user_id' => $company->id,
                'feature' => 'offer_send',
                'subject_type' => 'offer',
                'subject_id' => 100 + $i,
                'consumed_at' => now(),
            ]);
        }

        $accepted = $this->offer($this->tracking($this->proposal($eo), $company, 'negotiating'), $eo);

        $this->actingAs($company)
            ->post(route('offers.respond', $accepted), ['action' => 'accept'])
            ->assertRedirect();

        $this->assertSame('accepted', $accepted->fresh()->status);
        $this->assertSame('deal', $accepted->tracking->fresh()->stage);
        $this->assertSame(3, $this->tokenCount($company, 'offer_send'));

        $rejected = $this->offer($this->tracking($this->proposal($eo), $company, 'negotiating'), $eo);

        $this->actingAs($company)
            ->post(route('offers.respond', $rejected), ['action' => 'reject'])
            ->assertRedirect();

        $this->assertSame('rejected', $rejected->fresh()->status);
        $this->assertSame(3, $this->tokenCount($company, 'offer_send'));
    }

    public function test_free_eo_can_accept_and_reject_offers(): void
    {
        $eo = User::factory()->create();
        $company = User::factory()->company()->create();

        $accepted = $this->offer($this->tracking($this->proposal($eo), $company, 'negotiating'), $company);

        $this->actingAs($eo)
            ->post(route('offers.respond', $accepted), ['action' => 'accept'])
            ->assertRedirect();

        $this->assertSame('accepted', $accepted->fresh()->status);
        $this->assertSame('deal', $accepted->tracking->fresh()->stage);

        $rejected = $this->offer($this->tracking($this->proposal($eo), $company, 'negotiating'), $company);

        $this->actingAs($eo)
            ->post(route('offers.respond', $rejected), ['action' => 'reject'])
            ->assertRedirect();

        $this->assertSame('rejected', $rejected->fresh()->status);
        $this->assertSame(0, $this->tokenCount($eo, 'offer_send'));
    }

    public function test_uploaded_file_is_removed_when_final_quota_check_fails(): void
    {
        $eo = User::factory()->create();

        $gate = Mockery::mock(FeatureGate::class)->makePartial();
        $gate->shouldReceive('ensureQuotaAvailable')->andReturnNull();
        $gate->shouldReceive('consume')
            ->andThrow(FeatureGateException::quotaExhausted('proposal_upload', 5));
        $this->app->instance(FeatureGate::class, $gate);

        $this->actingAs($eo)
            ->post(route('proposals.store'), $this->proposalPayload('Kuota habis saat transaksi'))
            ->assertRedirect(route('billing.index'));

        $this->assertSame([], Storage::disk('local')->allFiles('proposals'));
        $this->assertSame(0, Proposal::count());
        $this->assertSame(0, $this->tokenCount($eo, 'proposal_upload'));
    }

    public function test_uploaded_file_is_removed_when_transaction_rolls_back(): void
    {
        $eo = User::factory()->create();

        $gate = Mockery::mock(FeatureGate::class)->makePartial();
        $gate->shouldReceive('ensureQuotaAvailable')->andReturnNull();
        $gate->shouldReceive('consume')->andThrow(new RuntimeException('rollback uji'));
        $this->app->instance(FeatureGate::class, $gate);

        $this->actingAs($eo)
            ->post(route('proposals.store'), $this->proposalPayload('Rollback'));

        $this->assertSame([], Storage::disk('local')->allFiles('proposals'));
        $this->assertSame(0, Proposal::count());
        $this->assertSame(0, $this->tokenCount($eo, 'proposal_upload'));
    }

    public function test_admin_is_not_subject_to_feature_gates(): void
    {
        $admin = User::factory()->admin()->create();
        $gate = app(FeatureGate::class);

        $gate->ensureQuotaAvailable($admin, 'proposal_upload');
        $gate->consume($admin, 'proposal_upload', 'proposal', 999);

        $this->assertSame(0, $this->tokenCount($admin, 'proposal_upload'));
        $this->assertFalse(app(SubscriptionService::class)->isPremium($admin));
    }

    public function test_user_is_locked_before_tokens_are_counted_inside_one_transaction(): void
    {
        foreach ([
            'app/Http/Controllers/ProposalController.php',
            'app/Http/Controllers/CompanyCampaignController.php',
        ] as $path) {
            $source = (string) file_get_contents(base_path($path));

            $transaction = strpos($source, 'DB::transaction(');
            $lock = strpos($source, '->lockForUpdate()');
            $consume = strpos($source, '$this->gate->consume(');

            $this->assertNotFalse($transaction, $path.' harus membuka transaksi.');
            $this->assertNotFalse($lock, $path.' harus mengunci baris user.');
            $this->assertNotFalse($consume, $path.' harus mencatat token.');
            $this->assertGreaterThan($transaction, $lock, $path.': kunci harus di dalam transaksi.');
            $this->assertGreaterThan($lock, $consume, $path.': kunci harus diambil sebelum token dihitung.');
        }
    }

    public function test_billing_page_uses_role_price_and_midtrans_readiness(): void
    {
        config()->set('subscription.midtrans.mode', 'sandbox');
        config()->set('subscription.midtrans.server_key', 'SB-Mid-server-test');
        config()->set('subscription.midtrans.signature_secret_key', 'signature-secret');

        $company = User::factory()->company()->create();

        $this->actingAs($company)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('billing/Index')
                ->where('payment_ready', true)
                ->where('payment_message', null)
                ->where('plans.1.price', 99000)
                ->where('plans.1.duration_days', 30)
            );

        config()->set('subscription.midtrans.mode', 'production');

        $this->actingAs($company)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('payment_ready', false)
                ->where('payment_message', 'Pembayaran belum dikonfigurasi')
            );

        // Mode sandbox tetapi kunci produksi juga harus ditolak.
        config()->set('subscription.midtrans.mode', 'sandbox');
        config()->set('subscription.midtrans.server_key', 'Mid-server-production');

        $this->actingAs($company)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('payment_ready', false)
                ->where('payment_message', 'Pembayaran belum dikonfigurasi')
            );

        // Signature secret wajib terisi agar webhook tidak pernah gagal terbuka.
        config()->set('subscription.midtrans.server_key', 'SB-Mid-server-test');
        config()->set('subscription.midtrans.signature_secret_key', '');

        $this->actingAs($company)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('payment_ready', false)
                ->where('payment_message', 'Pembayaran belum dikonfigurasi')
            );
    }

    /**
     * @return array<string, mixed>
     */
    private function proposalPayload(string $title): array
    {
        return [
            'title' => $title,
            'idKategori' => $this->kategori->idKategori,
            'location' => 'Jakarta',
            'needType' => 'Dana',
            'desctiption' => 'Deskripsi proposal.',
            'target_audience' => 'Mahasiswa.',
            'budgetMin' => 1_000_000,
            'budgetMax' => 5_000_000,
            'start_date' => now()->addMonth()->toDateString(),
            'end_date' => now()->addMonth()->addDay()->toDateString(),
            'file' => UploadedFile::fake()->create('proposal.pdf', 120, 'application/pdf'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function campaignPayload(string $title): array
    {
        return [
            'title' => $title,
            'description' => 'Deskripsi campaign.',
            'idKategori' => $this->kategori->idKategori,
            'budgetMin' => 1_000_000,
            'budgetMax' => 5_000_000,
            'periodStart' => now()->toDateString(),
            'periodEnd' => now()->addMonth()->toDateString(),
            'status' => 'draft',
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function proposal(User $owner, array $attributes = []): Proposal
    {
        return Proposal::create([
            'idUser' => $owner->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => 'Proposal Uji',
            'desctiption' => 'Deskripsi proposal.',
            'target_audience' => 'Mahasiswa.',
            'location' => 'Jakarta',
            'needType' => 'Dana',
            'budgetMin' => 1_000_000,
            'budgetMax' => 5_000_000,
            'benefits' => 'Logo pada banner.',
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

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function offer(TrackingPipeline $tracking, User $sender, array $attributes = []): Offer
    {
        return Offer::create([
            'idTracking' => $tracking->idTracking,
            'from_user_id' => $sender->id,
            'support_type' => 'Dana',
            'amount' => 2_000_000,
            'description' => 'Dukungan awal.',
            'status' => 'pending',
            ...$attributes,
        ]);
    }

    private function tokenCount(User $user, string $feature): int
    {
        return UsageToken::query()
            ->where('user_id', $user->id)
            ->where('feature', $feature)
            ->count();
    }
}
