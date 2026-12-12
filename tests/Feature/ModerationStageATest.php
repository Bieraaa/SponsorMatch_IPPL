<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\ReportStatus;
use App\Models\AccountSanction;
use App\Models\AdminActivityLog;
use App\Models\Kategori;
use App\Models\Offer;
use App\Models\Proposal;
use App\Models\Report;
use App\Models\ReportEvidence;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Services\AccountStatusService;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Pekerjaan 1 — moderasi akun Tahap A.
 *
 * Fokus pengujian:
 *   - pembatasan route admin dan akses bukti;
 *   - transisi status laporan + jejak riwayat;
 *   - pemberian/pencabutan sanksi dan aturan pemulihan;
 *   - tidak bocarnya identitas pelapor dan isi internal;
 *   - duplikat/jeda/batas laju laporan;
 *   - migrasi laporan lama dan hitungan dashboard;
 *   - pembekuan aksi penawaran/kolaborasi saat pihak lain disanksi.
 *
 * Tidak ada jaringan nyata: HTTP client di-fake dan bukti memakai disk palsu.
 */
class ModerationStageATest extends TestCase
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
            'deskripsiKategori' => 'Seminar dan festival teknologi.',
        ]);
    }

    public function test_non_admin_cannot_access_moderation_routes(): void
    {
        $user = User::factory()->create();
        $report = $this->report($user, User::factory()->create());

        $this->actingAs($user)
            ->get(route('admin.reports.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->get(route('admin.reports.show', $report))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('admin.reports.warn', $report), [
                'reason_public' => 'Peringatan uji.',
            ])
            ->assertForbidden();

        $this->assertSame(0, AccountSanction::count());
        $this->assertSame(0, AdminActivityLog::count());
    }

    public function test_evidence_is_only_downloadable_by_uploader_and_admin(): void
    {
        Storage::fake('local');

        $reporter = User::factory()->create();
        $reported = User::factory()->create();
        $stranger = User::factory()->create();
        $admin = User::factory()->admin()->create();

        $report = $this->report($reporter, $reported);
        Storage::disk('local')->put('report-evidences/bukti.pdf', 'contoh-bukti');

        $evidence = ReportEvidence::create([
            'report_id' => $report->id,
            'uploaded_by' => $reporter->id,
            'file_path' => 'report-evidences/bukti.pdf',
            'original_name' => 'bukti.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 12,
        ]);

        $this->actingAs($stranger)
            ->get(route('reports.evidences.show', $evidence))
            ->assertForbidden();

        $this->actingAs($reporter)
            ->get(route('reports.evidences.show', $evidence))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->actingAs($admin)
            ->get(route('reports.evidences.show', $evidence))
            ->assertOk();

        $this->assertDatabaseHas('admin_activity_logs', [
            'admin_user_id' => $admin->id,
            'action' => AdminActivityLog::ACTION_REPORT_VIEW_EVIDENCE,
        ]);
    }

    public function test_admin_transitions_record_previous_status_in_history(): void
    {
        $admin = User::factory()->admin()->create();
        $report = $this->report(User::factory()->create(), User::factory()->create());

        $this->actingAs($admin)
            ->post(route('admin.reports.under-review', $report))
            ->assertRedirect();

        $this->assertSame(ReportStatus::UnderReview, $report->fresh()->status);
        $this->assertDatabaseHas('report_histories', [
            'report_id' => $report->id,
            'from_status' => ReportStatus::Submitted->value,
            'to_status' => ReportStatus::UnderReview->value,
            'actor_user_id' => $admin->id,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.reports.close', $report), [
                'note' => 'Tidak ditemukan pelanggaran.',
            ])
            ->assertRedirect();

        $report->refresh();
        $this->assertSame(ReportStatus::Rejected, $report->status);
        $this->assertSame($admin->id, (int) $report->closed_by);
        $this->assertSame('Tidak ditemukan pelanggaran.', $report->closure_note);
        $this->assertDatabaseHas('report_histories', [
            'report_id' => $report->id,
            'from_status' => ReportStatus::UnderReview->value,
            'to_status' => ReportStatus::Rejected->value,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.reports.reopen', $report), [
                'note' => 'Ada bukti tambahan.',
            ])
            ->assertRedirect();

        $report->refresh();
        $this->assertSame(ReportStatus::UnderReview, $report->status);
        $this->assertNull($report->closed_by);
        $this->assertNull($report->closure_note);
        $this->assertDatabaseHas('report_histories', [
            'report_id' => $report->id,
            'from_status' => ReportStatus::Rejected->value,
            'to_status' => ReportStatus::UnderReview->value,
        ]);

        $this->assertDatabaseHas('admin_activity_logs', [
            'admin_user_id' => $admin->id,
            'action' => AdminActivityLog::ACTION_REPORT_REOPEN,
        ]);
    }

    public function test_warning_resolves_report_without_changing_account_access(): void
    {
        $admin = User::factory()->admin()->create();
        $reporter = User::factory()->create(['name' => 'Pelapor Rahasia']);
        $target = User::factory()->create();
        $report = $this->report($reporter, $target);

        $this->actingAs($admin)
            ->post(route('admin.reports.warn', $report), [
                'reason_public' => 'Mohon patuhi aturan platform.',
                'internal_note' => 'Catatan internal khusus admin.',
            ])
            ->assertRedirect();

        $target->refresh();
        $report->refresh();

        $this->assertSame(AccountStatus::Active, $target->account_status);
        $this->assertTrue($target->hasActiveAccount());
        $this->assertSame(ReportStatus::Resolved, $report->status);
        $this->assertSame('Catatan internal khusus admin.', $report->closure_note);
        $this->assertDatabaseHas('account_sanctions', [
            'user_id' => $target->id,
            'type' => AccountSanction::TYPE_WARNING,
            'reason_public' => 'Mohon patuhi aturan platform.',
        ]);

        $targetNotifications = $this->notificationsFor($target);
        $this->assertCount(1, $targetNotifications);
        $this->assertStringContainsString(
            'Mohon patuhi aturan platform.',
            (string) $targetNotifications[0]['message'],
        );
        $this->assertStringNotContainsString(
            'Pelapor Rahasia',
            (string) $targetNotifications[0]['message'],
        );
        $this->assertStringNotContainsString(
            $reporter->email,
            (string) $targetNotifications[0]['message'],
        );
        $this->assertArrayNotHasKey('internal_note', $targetNotifications[0]);

        $reporterNotifications = $this->notificationsFor($reporter);
        $this->assertCount(1, $reporterNotifications);
        $this->assertSame('report_closed', $reporterNotifications[0]['kind']);
        $this->assertStringNotContainsString(
            'Mohon patuhi aturan platform.',
            (string) $reporterNotifications[0]['message'],
        );
        $this->assertStringNotContainsString(
            'peringatan',
            mb_strtolower((string) $reporterNotifications[0]['message']),
        );
    }

    public function test_suspension_can_be_shown_to_target_and_lifted_by_admin(): void
    {
        $admin = User::factory()->admin()->create();
        $target = User::factory()->create();
        $report = $this->report(User::factory()->create(), $target);
        $endsAt = now()->addDays(3)->startOfMinute();

        $this->actingAs($admin)
            ->post(route('admin.reports.suspend', $report), [
                'reason_public' => 'Pelanggaran berulang.',
                'internal_note' => 'Catatan pemeriksaan.',
                'ends_at' => $endsAt->format('Y-m-d\TH:i'),
            ])
            ->assertRedirect();

        $target->refresh();
        $this->assertSame(AccountStatus::Suspended, $target->account_status);
        $this->assertFalse($target->hasActiveAccount());

        $sanction = $target->accountSanctions()
            ->where('type', AccountSanction::TYPE_SUSPENSION)
            ->latest('id')
            ->first();

        $this->assertNotNull($sanction);
        $this->assertNotNull($sanction->ends_at);

        $props = $this->actingAs($target)
            ->get(route('account.status'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame('suspended', $props['account']['status']);
        $this->assertSame('Penangguhan sementara', $props['account']['sanction_type_label']);
        $this->assertSame('Pelanggaran berulang.', $props['account']['reason']);
        $this->assertNotNull($props['account']['ends_at']);

        $this->actingAs($admin)
            ->post(route('admin.reports.lift', $report), [
                'reason' => 'Banding diterima.',
            ])
            ->assertRedirect();

        $target->refresh();
        $this->assertSame(AccountStatus::Active, $target->account_status);
        $this->assertTrue($target->hasActiveAccount());
        $this->assertNotNull($sanction->fresh()->lifted_at);
        $this->assertStringContainsString(
            'Banding diterima.',
            (string) $sanction->fresh()->internal_note,
        );

        $types = collect($this->notificationsFor($target))->pluck('type')->all();
        $this->assertContains('suspension', $types);
        $this->assertContains('lift', $types);
    }

    public function test_lift_without_open_sanction_changes_nothing(): void
    {
        $admin = User::factory()->admin()->create();
        $target = User::factory()->create();
        $report = $this->report(User::factory()->create(), $target);

        $this->actingAs($admin)
            ->post(route('admin.reports.lift', $report), [
                'reason' => 'Tidak ada sanksi.',
            ])
            ->assertRedirect();

        $this->assertSame(AccountStatus::Active, $target->fresh()->account_status);
        $this->assertSame(0, AccountSanction::query()->whereNotNull('lifted_at')->count());
    }

    public function test_admin_cannot_sanction_admin_or_self(): void
    {
        $admin = User::factory()->admin()->create();
        $otherAdmin = User::factory()->admin()->create();

        $report = $this->report(User::factory()->create(), $otherAdmin);

        $this->actingAs($admin)
            ->post(route('admin.reports.warn', $report), [
                'reason_public' => 'Tidak boleh.',
            ])
            ->assertStatus(422);

        $this->assertSame(0, AccountSanction::count());

        $this->expectException(ValidationException::class);

        app(ReportService::class)->assertSanctionable($admin, $admin);
    }

    public function test_ban_requires_exact_name_and_revokes_database_sessions(): void
    {
        config(['session.driver' => 'database']);

        $admin = User::factory()->admin()->create();
        $target = User::factory()->create(['name' => 'Nama Target']);
        $report = $this->report(User::factory()->create(), $target);

        DB::table('sessions')->insert([
            'id' => 'session-target-1',
            'user_id' => $target->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'payload' => base64_encode('payload'),
            'last_activity' => now()->getTimestamp(),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.reports.ban', $report), [
                'reason_public' => 'Penipuan terbukti.',
                'confirm_name' => 'Nama Salah',
            ])
            ->assertSessionHasErrors('confirm_name');

        $this->assertSame(AccountStatus::Active, $target->fresh()->account_status);
        $this->assertDatabaseHas('sessions', ['id' => 'session-target-1']);

        $this->actingAs($admin)
            ->post(route('admin.reports.ban', $report), [
                'reason_public' => 'Penipuan terbukti.',
                'internal_note' => 'Bukti lengkap.',
                'confirm_name' => 'Nama Target',
            ])
            ->assertRedirect();

        $target->refresh();
        $this->assertSame(AccountStatus::Banned, $target->account_status);
        $this->assertNull($target->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'session-target-1']);
        $this->assertSame(ReportStatus::Resolved, $report->fresh()->status);
    }

    public function test_suspension_recovery_only_for_expired_suspension_with_end_date(): void
    {
        $statuses = app(AccountStatusService::class);
        $admin = User::factory()->admin()->create();

        $expired = User::factory()->create();
        $statuses->suspend($expired, 'Selesai.', now()->subMinute(), null, $admin);
        $this->assertTrue($statuses->recoverExpiredSuspension($expired->fresh()));
        $this->assertSame(AccountStatus::Active, $expired->fresh()->account_status);

        $permanent = User::factory()->create();
        $statuses->suspend($permanent, 'Tanpa batas.', null, null, $admin);
        $this->assertFalse($statuses->recoverExpiredSuspension($permanent->fresh()));
        $this->assertSame(AccountStatus::Suspended, $permanent->fresh()->account_status);

        $future = User::factory()->create();
        $statuses->suspend($future, 'Masih berjalan.', now()->addDay(), null, $admin);
        $this->assertFalse($statuses->recoverExpiredSuspension($future->fresh()));
        $this->assertSame(AccountStatus::Suspended, $future->fresh()->account_status);
    }

    public function test_report_submission_rejects_active_duplicate_and_rate_limit(): void
    {
        config([
            'moderation.reports.cooldown_days' => 0,
            'moderation.reports.rate_limit' => 1,
            'moderation.reports.rate_window_hours' => 24,
        ]);

        $reporter = User::factory()->create();
        $target = User::factory()->create();
        $otherTarget = User::factory()->create();

        $payload = [
            'category' => 'Penyalahgunaan platform',
            'chronology' => 'Akun mengirim pesan berulang yang mengganggu.',
            'confirmed' => true,
        ];

        $this->actingAs($reporter)
            ->post(route('accounts.report', $target), $payload)
            ->assertRedirect();

        $this->assertSame(1, Report::count());

        $this->actingAs($reporter)
            ->post(route('accounts.report', $target), $payload)
            ->assertSessionHasErrors('report');

        $this->assertSame(1, Report::count());

        $this->actingAs($reporter)
            ->post(route('accounts.report', $otherTarget), $payload)
            ->assertSessionHasErrors('report');

        $this->assertSame(1, Report::count());
    }

    public function test_report_submission_rejects_cooldown_after_closed_report(): void
    {
        config([
            'moderation.reports.cooldown_days' => 7,
            'moderation.reports.rate_limit' => 0,
        ]);

        $reporter = User::factory()->create();
        $target = User::factory()->create();

        $this->report($reporter, $target, ReportStatus::Rejected, [
            'updated_at' => now(),
        ]);

        $this->actingAs($reporter)
            ->post(route('accounts.report', $target), [
                'category' => 'Dugaan penipuan',
                'chronology' => 'Kejadian baru setelah laporan sebelumnya ditutup.',
                'confirmed' => true,
            ])
            ->assertSessionHasErrors('report');

        $this->assertSame(1, Report::count());
    }

    public function test_legacy_reports_are_copied_with_status_mapping_and_kept(): void
    {
        $reporter = User::factory()->create();
        $reported = User::factory()->create();

        DB::table('account_reports')->insert([
            [
                'reporter_user_id' => $reporter->id,
                'reported_user_id' => $reported->id,
                'reason' => 'Spam',
                'description' => 'Menawarkan jasa di luar topik.',
                'status' => 'pending',
                'createdAt' => now()->subDays(2),
                'updateAt' => now()->subDays(2),
            ],
            [
                'reporter_user_id' => $reporter->id,
                'reported_user_id' => $reported->id,
                'reason' => 'Penipuan',
                'description' => 'Meminta transfer di luar platform.',
                'status' => 'reviewed',
                'createdAt' => now()->subDay(),
                'updateAt' => now()->subDay(),
            ],
        ]);

        $legacyIds = DB::table('account_reports')->orderBy('idReport')->pluck('idReport');

        $migration = require database_path('migrations/2026_12_05_000003_create_reports_tables.php');
        $migration->up();

        $this->assertSame(2, DB::table('account_reports')->count());

        $first = Report::query()->where('legacy_report_id', $legacyIds[0])->first();
        $second = Report::query()->where('legacy_report_id', $legacyIds[1])->first();

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertSame('Lainnya', $first->category);
        $this->assertSame(ReportStatus::Submitted, $first->status);
        $this->assertSame(ReportStatus::UnderReview, $second->status);
        $this->assertTrue($first->migrated_from_legacy);
        $this->assertStringContainsString('Spam', $first->chronology);
        $this->assertStringContainsString('Menawarkan jasa di luar topik.', $first->chronology);
        $this->assertSame('pending', $first->context['legacy_status']);
    }

    public function test_admin_dashboard_open_report_count_matches_database(): void
    {
        $admin = User::factory()->admin()->create();

        $this->report(User::factory()->create(), User::factory()->create());
        $this->report(User::factory()->create(), User::factory()->create(), ReportStatus::UnderReview);
        $this->report(User::factory()->create(), User::factory()->create(), ReportStatus::Rejected);

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/Dashboard')
                ->where('stats.open_reports', 2));
    }

    public function test_offer_response_is_frozen_when_counterpart_is_suspended(): void
    {
        $eo = User::factory()->suspended()->create();
        $company = User::factory()->company()->create();
        $tracking = $this->tracking($this->proposal($eo), $company, 'negotiating');
        $offer = $this->offer($tracking, $eo);

        $this->actingAs($company)
            ->post(route('offers.respond', $offer), ['action' => 'accept'])
            ->assertForbidden();

        $this->assertSame('pending', $offer->fresh()->status);
        $this->assertSame('negotiating', $tracking->fresh()->stage);
    }

    public function test_collaboration_feedback_is_frozen_when_counterpart_is_suspended(): void
    {
        $eo = User::factory()->suspended()->create();
        $company = User::factory()->company()->create();
        $tracking = $this->tracking($this->proposal($eo), $company, 'done');

        $this->actingAs($company)
            ->post(route('collaborations.feedback', $tracking), [
                'message' => 'Masukan untuk kolaborasi.',
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('collaboration_feedbacks', 0);
    }

    public function test_actions_still_work_when_counterpart_is_active(): void
    {
        $eo = User::factory()->create();
        $company = User::factory()->company()->create();
        $tracking = $this->tracking($this->proposal($eo), $company, 'negotiating');
        $offer = $this->offer($tracking, $eo);

        $this->actingAs($company)
            ->post(route('offers.respond', $offer), ['action' => 'reject'])
            ->assertRedirect();

        $this->assertSame('rejected', $offer->fresh()->status);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function report(
        User $reporter,
        User $reported,
        ReportStatus $status = ReportStatus::Submitted,
        array $attributes = [],
    ): Report {
        return Report::create([
            'reporter_user_id' => $reporter->id,
            'reported_user_id' => $reported->id,
            'category' => 'Penyalahgunaan platform',
            'chronology' => 'Kronologi laporan untuk pengujian moderasi akun.',
            'status' => $status,
            'context' => null,
            'migrated_from_legacy' => false,
            ...$attributes,
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function notificationsFor(User $user): array
    {
        return DB::table('notifications')
            ->where('notifiable_id', $user->id)
            ->where('notifiable_type', $user->getMorphClass())
            ->orderBy('created_at')
            ->get()
            ->map(fn ($row): array => json_decode((string) $row->data, true))
            ->all();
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

    private function offer(TrackingPipeline $tracking, User $sender, string $status = 'pending'): Offer
    {
        return Offer::create([
            'idTracking' => $tracking->idTracking,
            'from_user_id' => $sender->id,
            'support_type' => 'Dana',
            'amount' => 20_000_000,
            'description' => 'Dukungan awal untuk acara.',
            'status' => $status,
        ]);
    }
}
