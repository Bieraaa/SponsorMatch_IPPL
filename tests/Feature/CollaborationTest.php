<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\EventReport;
use App\Models\Kategori;
use App\Models\Offer;
use App\Models\Proposal;
use App\Models\Review;
use App\Models\TrackingPipeline;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Riwayat kolaborasi: daftar kerja sama, laporan realisasi event, dan ulasan.
 *
 * Aturan yang diuji:
 *   - hanya peserta tracking yang melihat / mengubah data
 *   - laporan hanya untuk EO pemilik proposal dan hanya saat kerja sama berjalan
 *   - laporan memindahkan tracking ke `done`
 *   - ulasan hanya setelah `done`, satu kali per pihak, dan memperbarui rating
 */
class CollaborationTest extends TestCase
{
    use RefreshDatabase;

    private Kategori $kategori;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kategori = Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Seminar dan festival teknologi.',
        ]);
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get(route('collaborations.index'))
            ->assertRedirect(route('login'));
    }

    public function test_history_only_lists_tracking_owned_by_the_signed_in_user(): void
    {
        $eo = User::factory()->create();
        $company = $this->company();

        $otherEo = User::factory()->create();
        $otherCompany = $this->company();

        $owned = $this->tracking($this->proposal($eo), $company, 'deal');
        $this->tracking($this->proposal($otherEo), $otherCompany, 'deal');

        $eoProps = $this->actingAs($eo)
            ->get(route('collaborations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertCount(1, $eoProps['items']);
        $this->assertSame($owned->idTracking, $eoProps['items'][0]['id']);

        $companyProps = $this->actingAs($otherCompany)
            ->get(route('collaborations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertCount(1, $companyProps['items']);
        $this->assertSame($otherEo->id, $companyProps['items'][0]['counterpart_id']);
    }

    public function test_history_excludes_negotiations_that_are_not_deals(): void
    {
        $eo = User::factory()->create();
        $proposal = $this->proposal($eo);

        $this->tracking($proposal, $this->company(), 'sent');
        $this->tracking($proposal, $this->company(), 'negotiating');
        $deal = $this->tracking($proposal, $this->company(), 'deal');

        $props = $this->actingAs($eo)
            ->get(route('collaborations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertCount(1, $props['items']);
        $this->assertSame($deal->idTracking, $props['items'][0]['id']);
    }

    public function test_eo_can_submit_an_event_report_and_tracking_becomes_done(): void
    {
        Storage::fake('local');

        $eo = User::factory()->create();
        $company = $this->company();
        $tracking = $this->tracking($this->proposal($eo), $company, 'deal');

        $this->actingAs($eo)
            ->post(route('collaborations.report', $tracking), [
                'description' => 'Event berjalan lancar dengan 500 peserta.',
                'goal_achieved' => true,
                'report_file' => UploadedFile::fake()->create('laporan.pdf', 200, 'application/pdf'),
            ])
            ->assertRedirect();

        $report = EventReport::query()->where('idTracking', $tracking->idTracking)->first();

        $this->assertNotNull($report);
        $this->assertSame('Event berjalan lancar dengan 500 peserta.', $report->decription);
        $this->assertTrue($report->goal_achieved);
        $this->assertNotNull($report->file_path);
        Storage::disk('local')->assertExists($report->file_path);
        $this->assertSame('done', $tracking->fresh()->stage);
    }

    public function test_eo_can_submit_an_event_report_without_goal_status(): void
    {
        Storage::fake('local');

        $eo = User::factory()->create();
        $company = $this->company();
        $tracking = $this->tracking($this->proposal($eo), $company, 'deal');

        $this->actingAs($eo)
            ->post(route('collaborations.report', $tracking), [
                'description' => 'Event berjalan lancar dengan 500 peserta.',
                'report_file' => UploadedFile::fake()->create('laporan.pdf', 200, 'application/pdf'),
            ])
            ->assertRedirect();

        $report = EventReport::query()->where('idTracking', $tracking->idTracking)->first();

        $this->assertNotNull($report);
        $this->assertNull($report->goal_achieved);
        $this->assertSame('done', $tracking->fresh()->stage);
    }

    public function test_only_the_eo_owner_can_submit_a_report(): void
    {
        Storage::fake('local');

        $eo = User::factory()->create();
        $company = $this->company();
        $tracking = $this->tracking($this->proposal($eo), $company, 'deal');

        $this->actingAs($company)
            ->post(route('collaborations.report', $tracking), [
                'description' => 'Mencoba mengirim laporan.',
                'goal_achieved' => true,
                'report_file' => UploadedFile::fake()->create('laporan.pdf', 100, 'application/pdf'),
            ])
            ->assertForbidden();

        $this->assertNull(
            EventReport::query()->where('idTracking', $tracking->idTracking)->first(),
        );
        $this->assertSame('deal', $tracking->fresh()->stage);
    }

    public function test_report_is_rejected_when_collaboration_is_already_done(): void
    {
        Storage::fake('local');

        $eo = User::factory()->create();
        $company = $this->company();
        $tracking = $this->tracking($this->proposal($eo), $company, 'done');

        $this->actingAs($eo)
            ->post(route('collaborations.report', $tracking), [
                'description' => 'Laporan tambahan.',
                'goal_achieved' => false,
                'report_file' => UploadedFile::fake()->create('laporan.pdf', 100, 'application/pdf'),
            ])
            ->assertStatus(422);
    }

    public function test_participants_can_review_after_completion_and_rating_is_updated(): void
    {
        $eo = User::factory()->create();
        $company = $this->company();
        $tracking = $this->tracking($this->proposal($eo), $company, 'done');

        $this->actingAs($eo)
            ->post(route('collaborations.review', $tracking), [
                'rating' => 5,
                'comment' => 'Komunikasi cepat dan pembayaran tepat waktu.',
            ])
            ->assertRedirect();

        $review = Review::query()->where('idTracking', $tracking->idTracking)->first();

        $this->assertNotNull($review);
        $this->assertSame($eo->id, $review->from_user_id);
        $this->assertSame($company->id, $review->to_user_id);
        $this->assertSame(5, $review->rating);
        $this->assertSame('5.0', $company->fresh()->rating);
    }

    public function test_a_participant_can_only_review_once(): void
    {
        $eo = User::factory()->create();
        $company = $this->company();
        $tracking = $this->tracking($this->proposal($eo), $company, 'done');

        $this->actingAs($eo)->post(route('collaborations.review', $tracking), [
            'rating' => 4,
        ])->assertRedirect();

        $this->actingAs($eo)->post(route('collaborations.review', $tracking), [
            'rating' => 2,
        ])->assertRedirect();

        $this->assertSame(
            1,
            Review::query()
                ->where('idTracking', $tracking->idTracking)
                ->where('from_user_id', $eo->id)
                ->count(),
        );
    }

    public function test_review_is_rejected_before_the_collaboration_is_done(): void
    {
        $eo = User::factory()->create();
        $company = $this->company();
        $tracking = $this->tracking($this->proposal($eo), $company, 'deal');

        $this->actingAs($eo)
            ->post(route('collaborations.review', $tracking), ['rating' => 5])
            ->assertStatus(422);

        $this->assertSame(0, Review::query()->count());
    }

    public function test_users_outside_the_collaboration_cannot_review(): void
    {
        $eo = User::factory()->create();
        $company = $this->company();
        $intruder = User::factory()->create();
        $tracking = $this->tracking($this->proposal($eo), $company, 'done');

        $this->actingAs($intruder)
            ->post(route('collaborations.review', $tracking), ['rating' => 5])
            ->assertForbidden();

        $this->assertSame(0, Review::query()->count());
    }

    public function test_history_payload_includes_the_accepted_offer_amount(): void
    {
        $eo = User::factory()->create();
        $company = $this->company();
        $tracking = $this->tracking($this->proposal($eo), $company, 'deal');

        Offer::create([
            'idTracking' => $tracking->idTracking,
            'from_user_id' => $company->id,
            'support_type' => 'Dana',
            'amount' => 35_000_000,
            'status' => 'accepted',
        ]);

        $props = $this->actingAs($company)
            ->get(route('collaborations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame(35_000_000, $props['items'][0]['amount']);
        $this->assertSame('Rp 35.000.000', $props['items'][0]['amount_label']);
        $this->assertSame('Rp 35.000.000', $props['stats']['total_value_label']);
    }

    public function test_event_report_applies_to_all_trackings_in_same_proposal(): void
    {
        Storage::fake('local');

        $eo = User::factory()->create();
        $companyA = $this->company();
        $companyB = User::factory()->company()->create();
        CompanyProfile::create(['idUser' => $companyB->id, 'companyName' => 'PT Dua']);

        $proposal = $this->proposal($eo);
        $trackingA = $this->tracking($proposal, $companyA, 'deal');
        $trackingB = $this->tracking($proposal, $companyB, 'waiting_report');

        $this->actingAs($eo)
            ->post(route('collaborations.report', $trackingA), [
                'description' => 'Laporan event bersama.',
                'goal_achieved' => true,
                'report_file' => UploadedFile::fake()->create('laporan.pdf', 200, 'application/pdf'),
            ])
            ->assertRedirect();

        $this->assertSame('done', $trackingA->fresh()->stage);
        $this->assertSame('done', $trackingB->fresh()->stage);
        $this->assertDatabaseHas('event_reports', ['idTracking' => $trackingA->idTracking, 'decription' => 'Laporan event bersama.']);
        $this->assertDatabaseHas('event_reports', ['idTracking' => $trackingB->idTracking, 'decription' => 'Laporan event bersama.']);
    }

    public function test_participants_can_exchange_feedback(): void
    {
        $eo = User::factory()->create();
        $company = $this->company();
        $tracking = $this->tracking($this->proposal($eo), $company, 'deal');

        $this->actingAs($eo)
            ->post(route('collaborations.feedback', $tracking), ['message' => 'Terima kasih dukungannya.'])
            ->assertRedirect();

        $this->actingAs($company)
            ->post(route('collaborations.feedback', $tracking), ['message' => 'Siap, pelaksanaannya bagus.'])
            ->assertRedirect();

        $this->assertDatabaseHas('collaboration_feedbacks', [
            'idTracking' => $tracking->idTracking,
            'from_user_id' => $eo->id,
            'message' => 'Terima kasih dukungannya.',
        ]);
        $this->assertDatabaseHas('collaboration_feedbacks', [
            'idTracking' => $tracking->idTracking,
            'from_user_id' => $company->id,
            'message' => 'Siap, pelaksanaannya bagus.',
        ]);
    }

    public function test_participants_can_preview_and_download_event_report_inline_and_intruder_is_forbidden(): void
    {
        Storage::fake('local');

        $eo = User::factory()->create();
        $company = $this->company();
        $intruder = User::factory()->create();
        $tracking = $this->tracking($this->proposal($eo), $company, 'done');

        Storage::disk('local')->put('event-reports/lpj-acara.pdf', '%PDF-1.4 lpj acara');
        EventReport::create([
            'idTracking' => $tracking->idTracking,
            'decription' => 'Laporan pertanggungjawaban lengkap.',
            'goal_achieved' => true,
            'file_path' => 'event-reports/lpj-acara.pdf',
            'submitted_at' => now(),
        ]);

        // Halaman kolaborasi menyertakan URL pratinjau dan unduh untuk perusahaan.
        $companyProps = $this->actingAs($company)
            ->get(route('collaborations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame(
            route('collaborations.report.download', $tracking),
            $companyProps['items'][0]['report']['download_url'],
        );
        $this->assertSame(
            route('collaborations.report.download', ['tracking' => $tracking, 'preview' => 1]),
            $companyProps['items'][0]['report']['preview_url'],
        );

        // Pratinjau inline (?preview=1)
        $previewResponse = $this->actingAs($company)
            ->get(route('collaborations.report.download', ['tracking' => $tracking, 'preview' => 1]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString(
            'inline',
            (string) $previewResponse->headers->get('Content-Disposition'),
        );

        // Unduh file (tanpa preview)
        $downloadResponse = $this->actingAs($company)
            ->get(route('collaborations.report.download', $tracking))
            ->assertOk();
        $this->assertStringContainsString(
            'attachment',
            (string) $downloadResponse->headers->get('Content-Disposition'),
        );

        // EO pemilik proposal juga boleh melihat pratinjau
        $this->actingAs($eo)
            ->get(route('collaborations.report.download', ['tracking' => $tracking, 'preview' => 1]))
            ->assertOk();

        // Pihak luar ditolak
        $this->actingAs($intruder)
            ->get(route('collaborations.report.download', ['tracking' => $tracking, 'preview' => 1]))
            ->assertForbidden();
    }

    public function test_billing_page_is_a_static_preview_without_transactions(): void
    {
        // Isolasi dari .env lokal: test ini menguji kondisi belum dikonfigurasi.
        config()->set('subscription.midtrans.mode', 'sandbox');
        config()->set('subscription.midtrans.server_key', null);
        config()->set('subscription.midtrans.signature_secret_key', null);

        $user = User::factory()->create(['status_subscription' => 'Reguler']);

        $this->actingAs($user)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('billing/Index')
                ->where('current_plan', 'free')
                ->where('payment_ready', false)
                ->where('payment_message', 'Pembayaran belum dikonfigurasi')
                ->where('invoices', [])
                ->has('plans', 2)
                ->where('plans.1.key', 'premium')
                ->where('plans.1.price', 99000)
                ->where('plans.1.duration_days', 30)
            );
    }

    public function test_help_page_exposes_role_specific_quick_links(): void
    {
        $company = $this->company();

        $this->actingAs($company)
            ->get(route('help.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('help/Index')
                ->where('role', 'company')
                ->has('quickLinks', 6)
                ->has('faqs', 4)
            );
    }

    private function company(): User
    {
        $user = User::factory()->company()->create();

        CompanyProfile::create([
            'idUser' => $user->id,
            'companyName' => 'PT Maju Jaya',
        ]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function proposal(User $owner, array $attributes = []): Proposal
    {
        return Proposal::create([
            'idUser' => $owner->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => 'Festival Teknologi Nusantara',
            'desctiption' => 'Festival teknologi tahunan.',
            'target_audience' => 'Mahasiswa dan profesional muda.',
            'location' => 'Samarinda',
            'needType' => 'Dana',
            'budgetMin' => 25_000_000,
            'budgetMax' => 75_000_000,
            'benefits' => 'Logo pada banner dan panggung.',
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
}
