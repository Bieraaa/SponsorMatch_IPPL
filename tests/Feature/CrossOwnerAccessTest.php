<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\EventReport;
use App\Models\Kategori;
use App\Models\Offer;
use App\Models\Payment;
use App\Models\Proposal;
use App\Models\ProposalEvent;
use App\Models\SponsorMatch;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Models\VerificationDocument;
use App\Models\VerificationSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Regresi akses lintas pemilik (Tahap 2b A).
 *
 * Setiap test memakai dua atau tiga aktor nyata dan memastikan wrong-owner
 * ditolak 403/404 TANPA mengubah tabel domain. Tidak ada jaringan: endpoint
 * berbeda/menolak sebelum klien gateway dipakai.
 */
class CrossOwnerAccessTest extends TestCase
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

    public function test_other_organizer_cannot_publish_send_or_delete_proposal(): void
    {
        $owner = User::factory()->create();
        $attacker = User::factory()->create();
        $proposal = $this->proposal($owner, ['status' => 'draft']);

        $this->actingAs($attacker)
            ->post(route('proposals.publish', $proposal))
            ->assertForbidden();

        $this->actingAs($attacker)
            ->get(route('proposals.send', $proposal))
            ->assertForbidden();

        $this->actingAs($attacker)
            ->post(route('proposals.send.store', $proposal), [
                'sponsor_ids' => [$attacker->id],
            ])
            ->assertForbidden();

        $this->actingAs($attacker)
            ->delete(route('proposals.destroy', $proposal))
            ->assertForbidden();

        $this->assertSame('draft', $proposal->fresh()->status);
        $this->assertNull($proposal->fresh()->deleteAt);
        $this->assertDatabaseCount('trackingpipeline', 0);
    }

    public function test_other_user_cannot_download_or_follow_up_proposal(): void
    {
        $owner = User::factory()->create();
        $company = User::factory()->company()->create();
        $attacker = User::factory()->create();
        $proposal = $this->proposal($owner);
        $tracking = $this->tracking($proposal, $company);

        $this->actingAs($attacker)
            ->get(route('proposals.dokumen', $proposal))
            ->assertForbidden();

        $this->actingAs($attacker)
            ->post(route('proposals.tindak-lanjut', $tracking))
            ->assertForbidden();

        $this->assertDatabaseCount('follow_up_logs', 0);
        $this->assertSame('sent', $tracking->fresh()->stage);
    }

    public function test_proposal_store_ignores_spoofed_owner_id(): void
    {
        Storage::fake('local');

        $owner = User::factory()->create();
        $spoofTarget = User::factory()->create();

        $this->actingAs($owner)
            ->post(route('proposals.store'), [
                'idUser' => $spoofTarget->id,
                'title' => 'Proposal atribusi aman',
                'idKategori' => $this->kategori->idKategori,
                'location' => 'Samarinda',
                'needType' => 'Dana',
                'desctiption' => 'Uji atribusi pemilik.',
                'target_audience' => 'Umum',
                'budgetMin' => 1_000_000,
                'budgetMax' => 2_000_000,
                'start_date' => now()->addMonth()->toDateString(),
                'end_date' => now()->addMonth()->addDay()->toDateString(),
                'file' => UploadedFile::fake()->create('proposal.pdf', 10, 'application/pdf'),
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('proposal', [
            'title' => 'Proposal atribusi aman',
            'idUser' => $owner->id,
        ]);
        $this->assertDatabaseMissing('proposal', [
            'title' => 'Proposal atribusi aman',
            'idUser' => $spoofTarget->id,
        ]);
    }

    public function test_other_owner_cannot_manage_events_and_mismatched_event_is_404(): void
    {
        $owner = User::factory()->create();
        $attacker = User::factory()->create();
        $proposal = $this->proposal($owner);
        $event = $this->event($proposal);
        $attackersProposal = $this->proposal($attacker, ['title' => 'Proposal penyerang']);

        $this->actingAs($attacker)
            ->getJson(route('proposals.events.index', $proposal))
            ->assertForbidden();

        $this->actingAs($attacker)
            ->postJson(route('proposals.events.store', $proposal), ['title' => 'Acara orang lain'])
            ->assertForbidden();

        $this->actingAs($attacker)
            ->postJson(route('proposals.events.reorder', $proposal), ['ids' => []])
            ->assertForbidden();

        $this->actingAs($attacker)
            ->patchJson(route('proposals.events.update', [$proposal, $event]), ['title' => 'Diubah'])
            ->assertForbidden();

        $this->actingAs($attacker)
            ->deleteJson(route('proposals.events.destroy', [$proposal, $event]))
            ->assertForbidden();

        // Pemilik proposal lain lolos owner check, lalu kalah di belongs-to.
        $this->actingAs($attacker)
            ->patchJson(route('proposals.events.update', [$attackersProposal, $event]), ['title' => 'Diubah'])
            ->assertNotFound();

        $this->actingAs($attacker)
            ->deleteJson(route('proposals.events.destroy', [$attackersProposal, $event]))
            ->assertNotFound();

        $this->assertSame(1, ProposalEvent::query()->count());
        $this->assertSame('Opening', $event->fresh()->title);
        $this->assertNull($event->fresh()->deleteAt);
        $this->assertSame(0, (int) $event->fresh()->sort_order);
    }

    public function test_outsider_cannot_report_feedback_review_or_download_collaboration_file(): void
    {
        $owner = User::factory()->create();
        $company = User::factory()->company()->create();
        $outsider = User::factory()->company()->create();
        $proposal = $this->proposal($owner);
        $tracking = $this->tracking($proposal, $company, 'done');

        $this->actingAs($outsider)
            ->post(route('collaborations.report', $tracking), [
                'description' => 'Laporan orang lain',
                'goal_achieved' => 1,
            ])
            ->assertForbidden();

        $this->actingAs($outsider)
            ->post(route('collaborations.feedback', $tracking), ['message' => 'Masukan orang lain'])
            ->assertForbidden();

        $this->actingAs($outsider)
            ->post(route('collaborations.review', $tracking), ['rating' => 5])
            ->assertForbidden();

        $this->actingAs($outsider)
            ->get(route('collaborations.report.download', $tracking))
            ->assertForbidden();

        $this->assertDatabaseCount('event_reports', 0);
        $this->assertDatabaseCount('collaboration_feedbacks', 0);
        $this->assertDatabaseCount('riviews', 0);
    }

    public function test_company_cannot_report_itself(): void
    {
        $company = User::factory()->company()->create();

        $this->actingAs($company)
            ->post(route('companies.report', $company), [
                'category' => 'Penyalahgunaan platform',
                'chronology' => 'Laporan diri sendiri untuk menguji penolakan akses.',
                'confirmed' => true,
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('reports', 0);
    }

    public function test_other_company_cannot_modify_or_end_campaign(): void
    {
        $owner = User::factory()->company()->create();
        $attacker = User::factory()->company()->create();
        $campaign = $this->campaign($owner, ['status' => Campaign::STATUS_ACTIVE]);

        $this->actingAs($attacker)
            ->patch(route('company.campaigns.update', $campaign), ['title' => 'Campaign dicuri'])
            ->assertForbidden();

        $this->actingAs($attacker)
            ->post(route('company.campaigns.status', $campaign), ['status' => Campaign::STATUS_PAUSED])
            ->assertForbidden();

        $this->actingAs($attacker)
            ->delete(route('company.campaigns.destroy', $campaign))
            ->assertForbidden();

        $fresh = $campaign->fresh();
        $this->assertSame('Campaign Uji', $fresh->title);
        $this->assertSame(Campaign::STATUS_ACTIVE, $fresh->status);
        $this->assertNull($fresh->deleteAt);
    }

    public function test_non_company_cannot_refresh_company_recommendations(): void
    {
        $eo = User::factory()->create();
        $before = SponsorMatch::query()->count();

        $this->actingAs($eo)
            ->post(route('company.recommendations.refresh'))
            ->assertForbidden();

        $this->assertSame($before, SponsorMatch::query()->count());
    }

    public function test_company_cannot_confirm_interest_on_unrecommended_proposal(): void
    {
        $owner = User::factory()->create();
        $recommendedCompany = User::factory()->company()->create();
        $attacker = User::factory()->company()->create();
        $proposal = $this->proposal($owner);

        SponsorMatch::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $recommendedCompany->id,
            'score' => 80,
            'source' => 'profile',
            'direction' => SponsorMatch::DIRECTION_COMPANY_TO_EO,
        ]);

        $this->actingAs($attacker)
            ->post(route('company.recommendations.interest', $proposal), [
                'support_type' => 'Dana',
                'amount' => 1_000_000,
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('trackingpipeline', 0);
        $this->assertDatabaseCount('offer', 0);
        $this->assertDatabaseCount('support_confirmations', 0);
    }

    public function test_notifications_are_owner_scoped(): void
    {
        $owner = User::factory()->create();
        $attacker = User::factory()->create();
        $ownerNotification = $this->notification($owner);
        $attackerNotification = $this->notification($attacker);

        $this->actingAs($attacker)
            ->postJson(route('notifications.read', $ownerNotification))
            ->assertForbidden();

        $this->assertNull(DB::table('notifications')->where('id', $ownerNotification)->value('read_at'));

        $this->actingAs($attacker)
            ->postJson(route('notifications.read-all'))
            ->assertOk()
            ->assertJsonPath('unread_count', 0);

        $this->assertNull(DB::table('notifications')->where('id', $ownerNotification)->value('read_at'));
        $this->assertNotNull(DB::table('notifications')->where('id', $attackerNotification)->value('read_at'));
    }

    public function test_eo_recommendation_routes_reject_wrong_role_and_wrong_proposal(): void
    {
        $owner = User::factory()->create();
        $otherOwner = User::factory()->create();
        $company = User::factory()->company()->create();
        $proposal = $this->proposal($owner);
        $otherProposal = $this->proposal($otherOwner, ['title' => 'Proposal EO lain']);
        $before = SponsorMatch::query()->count();

        $this->actingAs($company)
            ->get(route('recommendations.index'))
            ->assertForbidden();

        $this->actingAs($company)
            ->post(route('recommendations.refresh'), ['proposal' => $proposal->idProposal])
            ->assertForbidden();

        $this->actingAs($owner)
            ->post(route('recommendations.refresh'), ['proposal' => $otherProposal->idProposal])
            ->assertNotFound();

        $this->assertSame($before, SponsorMatch::query()->count());
    }

    public function test_other_company_cannot_access_sponsor_proposal_tracking(): void
    {
        $owner = User::factory()->create();
        $recipient = User::factory()->company()->create();
        $attacker = User::factory()->company()->create();
        $proposal = $this->proposal($owner);
        $tracking = $this->tracking($proposal, $recipient);

        $this->actingAs($attacker)
            ->get(route('sponsor.proposals.show', $tracking))
            ->assertForbidden();

        $this->actingAs($attacker)
            ->post(route('sponsor.proposals.offer', $tracking), [
                'support_type' => 'Dana',
                'amount' => 1_000_000,
            ])
            ->assertForbidden();

        $this->actingAs($attacker)
            ->post(route('sponsor.proposals.respond', $tracking), ['action' => 'accept'])
            ->assertForbidden();

        $this->actingAs($attacker)
            ->post(route('sponsor.proposals.proof.store', $tracking))
            ->assertForbidden();

        $this->actingAs($attacker)
            ->get(route('sponsor.proposals.proof.show', $tracking))
            ->assertForbidden();

        $this->actingAs($attacker)
            ->get(route('sponsor.proposals.dokumen', $proposal))
            ->assertForbidden();

        $this->assertDatabaseCount('proposalviewlogs', 0);
        $this->assertDatabaseCount('offer', 0);
        $this->assertDatabaseCount('support_confirmations', 0);
        $this->assertSame('sent', $tracking->fresh()->stage);
    }

    public function test_offer_sender_and_outsider_cannot_respond(): void
    {
        $owner = User::factory()->create();
        $sender = User::factory()->company()->create();
        $outsider = User::factory()->company()->create();
        $tracking = $this->tracking($this->proposal($owner), $sender, 'negotiating');
        $offer = Offer::create([
            'idTracking' => $tracking->idTracking,
            'from_user_id' => $sender->id,
            'support_type' => 'Dana',
            'amount' => 1_000_000,
            'status' => 'pending',
        ]);

        $this->actingAs($sender)
            ->post(route('offers.respond', $offer), ['action' => 'accept'])
            ->assertForbidden();

        $this->actingAs($outsider)
            ->post(route('offers.respond', $offer), ['action' => 'accept'])
            ->assertForbidden();

        $fresh = $offer->fresh();
        $this->assertSame('pending', $fresh->status);
        $this->assertNull($fresh->parent_offer_id);
    }

    public function test_other_user_cannot_check_someones_payment(): void
    {
        $owner = User::factory()->create();
        $attacker = User::factory()->create();
        $payment = Payment::create([
            'user_id' => $owner->id,
            'provider' => 'midtrans',
            'external_id' => 'SM-1-TEST',
            'plan_key' => 'premium',
            'role' => 'eo',
            'amount' => 49_000,
            'currency' => 'IDR',
            'status' => 'pending',
        ]);

        $this->actingAs($attacker)
            ->post(route('billing.payments.check', $payment))
            ->assertForbidden();

        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_other_user_cannot_open_verification_document(): void
    {
        $owner = User::factory()->create();
        $attacker = User::factory()->create();
        $submission = $this->submission($owner);
        $document = $this->document($submission);

        $this->actingAs($attacker)
            ->get(route('verification.documents.show', [$submission, $document]))
            ->assertForbidden();

        $otherSubmission = $this->submission($owner);
        $otherDocument = $this->document($otherSubmission);

        $this->actingAs($owner)
            ->get(route('verification.documents.show', [$submission, $otherDocument]))
            ->assertNotFound();

        $this->assertSame(2, VerificationDocument::query()->count());
    }

    public function test_non_admin_cannot_use_admin_verification_routes(): void
    {
        $eo = User::factory()->create();
        $submission = $this->submission($eo);
        $document = $this->document($submission);

        $this->actingAs($eo)
            ->get(route('admin.verifications.index'))
            ->assertForbidden();

        $this->actingAs($eo)
            ->get(route('admin.verifications.show', $submission))
            ->assertForbidden();

        $this->actingAs($eo)
            ->post(route('admin.verifications.review', $submission), ['status' => 'approved'])
            ->assertForbidden();

        $this->actingAs($eo)
            ->get(route('admin.verifications.documents.show', [$submission, $document]))
            ->assertForbidden();

        $this->actingAs($eo)
            ->post(route('admin.verifications.reveal-number', $submission), ['document_id' => $document->id])
            ->assertForbidden();

        $this->assertSame(VerificationSubmission::STATUS_PENDING, $submission->fresh()->status);
    }

    public function test_non_company_cannot_open_company_profile_edit(): void
    {
        $eo = User::factory()->create();

        $this->actingAs($eo)
            ->get(route('company.profile.edit'))
            ->assertForbidden();
    }

    public function test_other_user_cannot_select_foreign_proposal_in_index(): void
    {
        $owner = User::factory()->create();
        $attacker = User::factory()->create();
        $proposal = $this->proposal($owner, ['title' => 'Proposal korban']);

        $this->actingAs($attacker)
            ->get(route('proposals.index', ['selected' => $proposal->idProposal]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('proposals/Index')
                ->where('selectedProposal', null)
                ->where('proposals.data', []));

        $this->assertSame(1, Proposal::query()->count());
        $this->assertDatabaseHas('proposal', [
            'idProposal' => $proposal->idProposal,
            'idUser' => $owner->id,
            'title' => 'Proposal korban',
        ]);
    }

    public function test_other_company_cannot_see_foreign_campaign_in_index(): void
    {
        $owner = User::factory()->company()->create();
        $attacker = User::factory()->company()->create();
        $campaign = $this->campaign($owner, ['title' => 'Campaign korban']);

        $this->actingAs($attacker)
            ->get(route('company.campaigns.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('company/campaigns/Index')
                ->where('campaigns', []));

        $this->assertSame(1, Campaign::query()->count());
        $this->assertDatabaseHas('campaign', [
            'idCampaign' => $campaign->idCampaign,
            'idUser' => $owner->id,
            'title' => 'Campaign korban',
        ]);
    }

    public function test_outsider_cannot_see_foreign_offers_in_index(): void
    {
        $owner = User::factory()->create();
        $sender = User::factory()->company()->create();
        $outsider = User::factory()->company()->create();
        $tracking = $this->tracking($this->proposal($owner), $sender, 'negotiating');
        $offer = Offer::create([
            'idTracking' => $tracking->idTracking,
            'from_user_id' => $sender->id,
            'support_type' => 'Dana',
            'amount' => 1_000_000,
            'status' => 'pending',
        ]);

        $this->actingAs($outsider)
            ->get(route('offers.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('offers/Index')
                ->where('items', []));

        $this->assertDatabaseHas('offer', [
            'idOffer' => $offer->idOffer,
            'from_user_id' => $sender->id,
            'status' => 'pending',
        ]);
        $this->assertSame('negotiating', $tracking->fresh()->stage);
    }

    public function test_outsider_cannot_see_foreign_collaborations_and_report_metadata(): void
    {
        $owner = User::factory()->create();
        $company = User::factory()->company()->create();
        $outsider = User::factory()->company()->create();
        $tracking = $this->tracking($this->proposal($owner), $company, 'done');
        $report = EventReport::create([
            'idTracking' => $tracking->idTracking,
            'decription' => 'Laporan korban',
            'goal_achieved' => true,
            'file_path' => 'event-reports/korban.pdf',
            'file_name' => 'laporan-korban.pdf',
        ]);

        $this->actingAs($outsider)
            ->get(route('collaborations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('collaborations/Index')
                ->where('groups', [])
                ->where('items', []));

        $this->assertDatabaseHas('event_reports', [
            'idreports' => $report->idreports,
            'idTracking' => $tracking->idTracking,
            'file_name' => 'laporan-korban.pdf',
        ]);
        $this->assertSame('done', $tracking->fresh()->stage);
    }

    public function test_company_cannot_see_foreign_tracking_in_sponsor_index(): void
    {
        $owner = User::factory()->create();
        $recipient = User::factory()->company()->create();
        $attacker = User::factory()->company()->create();
        $tracking = $this->tracking($this->proposal($owner), $recipient);

        $this->actingAs($attacker)
            ->get(route('sponsor.proposals.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('sponsor/proposals/Index')
                ->where('items', []));

        $this->assertSame('sent', $tracking->fresh()->stage);
        $this->assertDatabaseCount('proposalviewlogs', 0);
    }

    public function test_user_cannot_see_foreign_verification_submission(): void
    {
        $owner = User::factory()->company()->unsubmitted()->create();
        $attacker = User::factory()->company()->unsubmitted()->create();
        $submission = $this->submission($owner);

        $this->actingAs($attacker)
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('profile/Index')
                ->where('ownerVerification.submission', null));

        $this->assertSame(1, VerificationSubmission::query()->count());
        $this->assertDatabaseHas('verification_submissions', [
            'id' => $submission->id,
            'user_id' => $owner->id,
        ]);
    }

    public function test_other_user_cannot_see_foreign_payment_in_billing_index(): void
    {
        // Inertia SSR memanggil HTTP client lokal saat render; fake membuat
        // permintaan internal itu tidak dianggap stray, sementara request
        // eksternal tetap dicegah.
        Http::fake();
        Http::preventStrayRequests();

        $owner = User::factory()->create();
        $attacker = User::factory()->create();
        $payment = Payment::create([
            'user_id' => $owner->id,
            'external_id' => 'SM-evidence-only',
            'plan_key' => 'premium',
            'role' => 'eo',
            'amount' => 49_000,
            'currency' => 'IDR',
            'status' => 'pending',
            'expires_at' => now()->addDay(),
        ]);

        $this->actingAs($attacker)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('billing/Index')
                ->where('invoices', []));

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'user_id' => $owner->id,
            'status' => 'pending',
        ]);
    }

    public function test_event_organizer_cannot_report_itself(): void
    {
        $eo = User::factory()->create();

        $this->actingAs($eo)
            ->post(route('accounts.report', $eo), [
                'category' => 'Penyalahgunaan platform',
                'chronology' => 'Laporan diri sendiri untuk menguji penolakan akses.',
                'confirmed' => true,
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('reports', 0);
    }

    public function test_user_cannot_see_foreign_notifications_in_index(): void
    {
        $owner = User::factory()->create();
        $attacker = User::factory()->create();
        $ownerNotification = $this->notification($owner);

        $this->actingAs($attacker)
            ->getJson(route('notifications.index'))
            ->assertOk()
            ->assertJsonCount(0, 'notifications')
            ->assertJsonPath('unread_count', 0);

        $this->assertNull(DB::table('notifications')->where('id', $ownerNotification)->value('read_at'));
    }

    public function test_non_participant_cannot_create_review_without_completed_collaboration(): void
    {
        $owner = User::factory()->create();
        $company = User::factory()->company()->create();
        $outsider = User::factory()->company()->create();
        $this->tracking($this->proposal($owner), $company, 'done');

        $this->actingAs($outsider)
            ->post(route('accounts.reviews.store', $owner), ['rating' => 5])
            ->assertRedirect();

        $this->actingAs($outsider)
            ->post(route('companies.reviews.store', $company), ['rating' => 5])
            ->assertRedirect();

        $this->assertDatabaseCount('riviews', 0);
        $this->assertNull(DB::table('users')->where('id', $owner->id)->value('rating'));
        $this->assertNull(DB::table('users')->where('id', $company->id)->value('rating'));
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

    private function tracking(Proposal $proposal, User $company, string $stage = 'sent'): TrackingPipeline
    {
        return TrackingPipeline::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $company->id,
            'stage' => $stage,
            'initiatedBy' => 'Event_Organizer',
        ]);
    }

    private function event(Proposal $proposal): ProposalEvent
    {
        return ProposalEvent::create([
            'proposal_id' => $proposal->idProposal,
            'title' => 'Opening',
            'type' => 'opening',
            'sort_order' => 0,
        ]);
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
            'status' => Campaign::STATUS_DRAFT,
            ...$attributes,
        ]);
    }

    private function notification(User $user): string
    {
        $id = (string) Str::uuid();

        DB::table('notifications')->insert([
            'id' => $id,
            'type' => 'Tests\\Feature\\CrossOwnerAccessTest',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => json_encode(['url' => '/dashboard']),
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function submission(User $user): VerificationSubmission
    {
        return VerificationSubmission::create([
            'user_id' => $user->id,
            'type' => VerificationSubmission::TYPE_INITIAL,
            'status' => VerificationSubmission::STATUS_PENDING,
            'version' => 1,
            'submitted_at' => now(),
            'payload' => [],
        ]);
    }

    private function document(VerificationSubmission $submission): VerificationDocument
    {
        return VerificationDocument::create([
            'verification_submission_id' => $submission->id,
            'document_type' => 'ktp',
            'file_path' => 'verification/owner.pdf',
            'original_name' => 'owner.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 1024,
            'version' => 1,
            'review_status' => VerificationDocument::STATUS_PENDING,
        ]);
    }
}
