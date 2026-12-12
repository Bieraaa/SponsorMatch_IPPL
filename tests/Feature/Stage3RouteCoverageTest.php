<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CompanyProfile;
use App\Models\EventReport;
use App\Models\Kategori;
use App\Models\Proposal;
use App\Models\ProposalEvent;
use App\Models\Report;
use App\Models\SponsorMatch;
use App\Models\TrackingPipeline;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Tahap 3 — route yang belum disebut secara literal di test sebelumnya.
 *
 * Fokus: jinak, deterministik, tanpa SMTP/jaringan nyata. Rekomendasi
 * memakai skor lokal (Gemini dinonaktifkan) dan HTTP client di-fake.
 */
class Stage3RouteCoverageTest extends TestCase
{
    use RefreshDatabase;

    private Kategori $kategori;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Http::preventStrayRequests();
        config(['services.gemini.key' => null]);

        $this->kategori = Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Seminar dan festival teknologi.',
        ]);
    }

    /** @test */
    public function test_participant_can_download_event_report_file(): void
    {
        Storage::fake('local');

        $eo = User::factory()->create();
        $company = $this->company();
        $tracking = $this->tracking($this->proposal($eo), $company, 'waiting_report');

        $path = 'event-reports/laporan-tahap-3.pdf';
        Storage::disk('local')->put($path, 'isi laporan uji');

        EventReport::create([
            'idTracking' => $tracking->idTracking,
            'decription' => 'Laporan realisasi event.',
            'goal_achieved' => true,
            'file_path' => $path,
            'file_name' => 'laporan-tahap-3.pdf',
        ]);

        $response = $this->actingAs($eo)
            ->get(route('collaborations.report.download', $tracking))
            ->assertOk();

        $this->assertStringContainsString(
            'attachment',
            (string) $response->headers->get('Content-Disposition'),
        );

        // Perusahaan peserta juga boleh mengunduh laporan yang sama.
        $this->actingAs($company)
            ->get(route('collaborations.report.download', $tracking))
            ->assertOk();
    }

    /** @test */
    public function test_non_participant_cannot_download_event_report(): void
    {
        Storage::fake('local');

        $eo = User::factory()->create();
        $tracking = $this->tracking($this->proposal($eo), $this->company(), 'waiting_report');

        Storage::disk('local')->put('event-reports/laporan.pdf', 'isi laporan uji');
        EventReport::create([
            'idTracking' => $tracking->idTracking,
            'file_path' => 'event-reports/laporan.pdf',
            'file_name' => 'laporan.pdf',
        ]);

        $outsider = User::factory()->create();

        $this->actingAs($outsider)
            ->get(route('collaborations.report.download', $tracking))
            ->assertForbidden();
    }

    /** @test */
    public function test_download_returns_not_found_when_report_or_file_is_missing(): void
    {
        Storage::fake('local');

        $eo = User::factory()->create();

        $withoutReport = $this->tracking($this->proposal($eo, ['title' => 'Tanpa laporan']), $this->company(), 'waiting_report');
        $withoutPath = $this->tracking($this->proposal($eo, ['title' => 'Tanpa path']), $this->company(), 'waiting_report');
        $withoutFile = $this->tracking($this->proposal($eo, ['title' => 'Tanpa file']), $this->company(), 'waiting_report');

        EventReport::create(['idTracking' => $withoutPath->idTracking, 'file_path' => null]);
        EventReport::create(['idTracking' => $withoutFile->idTracking, 'file_path' => 'event-reports/hilang.pdf']);

        foreach ([$withoutReport, $withoutPath, $withoutFile] as $tracking) {
            $this->actingAs($eo)
                ->get(route('collaborations.report.download', $tracking))
                ->assertNotFound();
        }
    }

    /** @test */
    public function test_company_report_is_stored_with_pending_status(): void
    {
        $reporter = User::factory()->create();
        $company = $this->company();

        $this->actingAs($reporter)
            ->from(route('companies.show', $company->id))
            ->post(route('companies.report', $company->id), [
                'category' => 'Informasi atau dokumen palsu',
                'chronology' => 'Informasi sponsorship yang diberikan tidak sesuai dokumen.',
                'confirmed' => true,
            ])
            ->assertRedirect(route('companies.show', $company->id));

        $this->assertDatabaseHas('reports', [
            'reporter_user_id' => $reporter->id,
            'reported_user_id' => $company->id,
            'category' => 'Informasi atau dokumen palsu',
            'status' => 'submitted',
        ]);
    }

    /** @test */
    public function test_company_report_rejects_self_report_and_missing_reason(): void
    {
        $company = $this->company();
        $outsider = User::factory()->create();

        $this->actingAs($company)
            ->post(route('companies.report', $company->id), [
                'category' => 'Penyalahgunaan platform',
                'chronology' => 'Mencoba melaporkan diri sendiri untuk uji.',
                'confirmed' => true,
            ])
            ->assertForbidden();

        $this->actingAs($outsider)
            ->post(route('companies.report', $company->id), ['description' => 'Tanpa kategori'])
            ->assertSessionHasErrors('category');

        $this->assertSame(0, Report::count());
    }

    /** @test */
    public function test_eo_can_force_refresh_recommendations_and_input_hash_changes(): void
    {
        $eo = User::factory()->create();
        $proposal = $this->proposal($eo);
        $company = $this->company();

        $this->actingAs($eo)->get(route('recommendations.index', ['proposal' => $proposal->idProposal]))->assertOk();

        $before = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
            ->where('idProposal', $proposal->idProposal)
            ->value('input_hash');

        $this->assertNotNull($before);

        // Ubah input perusahaan dari luar request: refresh(force: true) wajib
        // menghitung ulang walaupun hash lama masih "seg".
        CompanyProfile::query()->where('idUser', $company->id)->update(['sponsorship_min' => 45_000_000]);

        $this->actingAs($eo)
            ->from(route('recommendations.index', ['proposal' => $proposal->idProposal]))
            ->post(route('recommendations.refresh'), ['proposal' => $proposal->idProposal])
            ->assertRedirect();

        $after = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
            ->where('idProposal', $proposal->idProposal)
            ->value('input_hash');

        $this->assertNotSame($before, $after);
    }

    /** @test */
    public function test_eo_recommendation_refresh_rejects_missing_or_foreign_proposal(): void
    {
        $eo = User::factory()->create();
        $other = User::factory()->create();
        $foreign = $this->proposal($other, ['title' => 'Proposal orang lain']);

        $this->actingAs($eo)
            ->post(route('recommendations.refresh'), [])
            ->assertSessionHasErrors('proposal');

        $this->actingAs($eo)
            ->post(route('recommendations.refresh'), ['proposal' => $foreign->idProposal])
            ->assertNotFound();
    }

    /** @test */
    public function test_company_can_force_refresh_recommendations_and_input_hash_changes(): void
    {
        $company = $this->company();
        $eo = User::factory()->create();
        $proposal = $this->proposal($eo);

        $this->actingAs($company)->get(route('company.recommendations.index'))->assertOk();

        $before = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->where('company_user_id', $company->id)
            ->value('input_hash');

        $this->assertNotNull($before);

        Proposal::query()->whereKey($proposal->idProposal)->update(['budgetMin' => 55_000_000]);

        $this->actingAs($company)
            ->from(route('company.recommendations.index'))
            ->post(route('company.recommendations.refresh'))
            ->assertRedirect();

        $after = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->where('company_user_id', $company->id)
            ->value('input_hash');

        $this->assertNotSame($before, $after);
    }

    /** @test */
    public function test_company_recommendation_refresh_requires_company_role(): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('company.recommendations.refresh'))
            ->assertForbidden();
    }

    /** @test */
    public function test_user_can_mark_notification_as_read_and_repeat_is_idempotent(): void
    {
        $user = User::factory()->create();
        $first = $this->notify($user, ['url' => route('proposals.index')]);
        $this->notify($user, ['url' => route('collaborations.index')]);

        $this->assertSame(2, $user->fresh()->unreadNotifications()->count());

        $this->actingAs($user)
            ->postJson(route('notifications.read', $first->id))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('unread_count', 1);

        $this->assertNotNull($first->fresh()->read_at);

        // Notifikasi sudah dibaca: tidak mengurangi hitungan dua kali.
        $this->actingAs($user)
            ->postJson(route('notifications.read', $first->id))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('unread_count', 1);
    }

    /** @test */
    public function test_mark_all_as_read_clears_unread_count(): void
    {
        $user = User::factory()->create();
        $this->notify($user, ['url' => route('proposals.index')]);
        $this->notify($user, ['url' => route('collaborations.index')]);

        $this->actingAs($user)
            ->postJson(route('notifications.read-all'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('unread_count', 0);

        $this->assertSame(0, $user->fresh()->unreadNotifications()->count());
    }

    /** @test */
    public function test_notification_routes_reject_foreign_notification(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $notification = $this->notify($other, ['url' => route('proposals.index')]);

        $this->actingAs($user)
            ->postJson(route('notifications.read', $notification->id))
            ->assertForbidden();

        $this->assertNull($notification->fresh()->read_at);
    }

    /** @test */
    public function test_non_json_notification_read_redirects_to_notification_url(): void
    {
        $user = User::factory()->create();
        $notification = $this->notify($user, ['url' => route('collaborations.index')]);

        $this->actingAs($user)
            ->post(route('notifications.read', $notification->id))
            ->assertRedirect(route('collaborations.index'));
    }

    /** @test */
    public function test_company_can_end_campaign_and_it_disappears_from_lists(): void
    {
        $company = $this->company();
        $campaign = $this->campaign($company);

        $this->actingAs($company)
            ->from(route('company.campaigns.index'))
            ->delete(route('company.campaigns.destroy', $campaign))
            ->assertRedirect();

        $campaign->refresh();
        $this->assertNotNull($campaign->deleteAt);
        $this->assertSame('close', $campaign->status);

        $ownerProps = $this->actingAs($company)
            ->get(route('company.campaigns.index'))
            ->viewData('page')['props'];

        $this->assertCount(0, $ownerProps['campaigns']);

        $publicProps = $this->actingAs($company)
            ->get(route('companies.show', $company->id))
            ->viewData('page')['props'];

        $this->assertCount(0, $publicProps['campaigns']);
    }

    /** @test */
    public function test_other_company_cannot_end_campaign(): void
    {
        $campaign = $this->campaign($this->company());
        $other = $this->company();

        $this->actingAs($other)
            ->delete(route('company.campaigns.destroy', $campaign))
            ->assertForbidden();

        $this->assertNull($campaign->fresh()->deleteAt);
    }

    /** @test */
    public function test_owner_can_reorder_proposal_events(): void
    {
        $owner = User::factory()->create();
        $proposal = $this->proposal($owner);
        $first = $this->event($proposal, 'Pembukaan', 0);
        $second = $this->event($proposal, 'Seminar', 1);
        $third = $this->event($proposal, 'Penutupan', 2);

        $response = $this->actingAs($owner)
            ->postJson(route('proposals.events.reorder', $proposal), [
                'ids' => [$third->id, $first->id, $second->id],
            ])
            ->assertOk()
            ->assertJsonPath('events.0.id', $third->id)
            ->assertJsonPath('events.1.id', $first->id)
            ->assertJsonPath('events.2.id', $second->id);

        $this->assertFalse((bool) $response->json('locked'));
    }

    /** @test */
    public function test_reorder_rejects_missing_or_duplicate_ids(): void
    {
        $owner = User::factory()->create();
        $proposal = $this->proposal($owner);
        $first = $this->event($proposal, 'Pembukaan', 0);
        $second = $this->event($proposal, 'Seminar', 1);
        $third = $this->event($proposal, 'Penutupan', 2);

        foreach ([
            [$first->id, $second->id],
            [$first->id, $first->id, $second->id],
        ] as $ids) {
            $this->actingAs($owner)
                ->postJson(route('proposals.events.reorder', $proposal), ['ids' => $ids])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('ids');
        }

        $this->assertSame(
            [$first->id, $second->id, $third->id],
            $proposal->events()->pluck('id')->all(),
        );
    }

    /** @test */
    public function test_reorder_is_blocked_for_locked_proposal(): void
    {
        $owner = User::factory()->create();
        $proposal = $this->proposal($owner);
        $first = $this->event($proposal, 'Pembukaan', 0);
        $second = $this->event($proposal, 'Seminar', 1);

        $this->tracking($proposal, $this->company(), 'deal');

        $this->actingAs($owner)
            ->postJson(route('proposals.events.reorder', $proposal), [
                'ids' => [$second->id, $first->id],
            ])
            ->assertStatus(423);

        $this->assertSame(
            [$first->id, $second->id],
            $proposal->events()->pluck('id')->all(),
        );
    }

    /** @test */
    public function test_other_user_cannot_reorder_events(): void
    {
        $owner = User::factory()->create();
        $proposal = $this->proposal($owner);
        $first = $this->event($proposal, 'Pembukaan', 0);
        $second = $this->event($proposal, 'Seminar', 1);

        $this->actingAs(User::factory()->create())
            ->postJson(route('proposals.events.reorder', $proposal), [
                'ids' => [$second->id, $first->id],
            ])
            ->assertForbidden();
    }

    private function company(): User
    {
        $user = User::factory()->company()->create();
        $profile = CompanyProfile::create([
            'idUser' => $user->id,
            'companyName' => 'PT Maju Jaya',
            'industry' => 'Teknologi',
            'description' => 'Perusahaan teknologi yang mendukung acara edukatif.',
            'sponsorship_min' => 40_000_000,
            'sponsorship_max' => 120_000_000,
        ]);
        $profile->categories()->sync([$this->kategori->idKategori]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function proposal(User $owner, array $attributes = []): Proposal
    {
        return Proposal::create(array_merge([
            'idUser' => $owner->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => 'Festival Teknologi Tahap 3',
            'desctiption' => 'Festival teknologi tahunan.',
            'target_audience' => 'Mahasiswa dan profesional muda.',
            'location' => 'Samarinda',
            'needType' => 'Dana',
            'budgetMin' => 50_000_000,
            'budgetMax' => 100_000_000,
            'benefits' => 'Logo pada banner dan panggung.',
            'file_path' => 'proposals/test.pdf',
            'status' => 'published',
            'start_date' => now()->addMonth()->toDateString(),
            'end_date' => now()->addMonth()->addDay()->toDateString(),
        ], $attributes));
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
    private function campaign(User $company, array $attributes = []): Campaign
    {
        return Campaign::create(array_merge([
            'idUser' => $company->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => 'Campaign Tahap 3',
            'description' => 'Campaign untuk mendukung event teknologi.',
            'target_audience' => 'Mahasiswa',
            'budgetMin' => 40_000_000,
            'budgetMax' => 120_000_000,
            'supportType' => 'Dana',
            'estimatedParticipant' => 1000,
            'periodStart' => now()->subDay()->toDateString(),
            'periodEnd' => now()->addMonth()->toDateString(),
            'file_path' => 'campaigns/test.pdf',
            'status' => 'active',
        ], $attributes));
    }

    private function event(Proposal $proposal, string $title, int $sortOrder): ProposalEvent
    {
        return ProposalEvent::create([
            'proposal_id' => $proposal->idProposal,
            'title' => $title,
            'type' => 'seminar/talkshow',
            'starts_at' => now()->addMonth()->toDateString(),
            'ends_at' => now()->addMonth()->toDateString(),
            'expected_participants' => 100,
            'budget_needed' => 10_000_000,
            'sort_order' => $sortOrder,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function notify(User $user, array $data): DatabaseNotification
    {
        $user->notify(new Stage3RouteNotification($data));

        return DatabaseNotification::query()
            ->where('notifiable_type', $user->getMorphClass())
            ->where('notifiable_id', $user->id)
            ->latest()
            ->firstOrFail();
    }
}

/**
 * Notification kelas nyata (bukan anonymous) agar serialisasi database
 * stabil dan tidak bergantung pada SMTP.
 */
class Stage3RouteNotification extends Notification
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(private readonly array $data) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return $this->data;
    }
}
