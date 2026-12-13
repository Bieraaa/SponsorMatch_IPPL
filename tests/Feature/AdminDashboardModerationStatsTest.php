<?php

namespace Tests\Feature;

use App\Enums\ReportStatus;
use App\Enums\VerificationStatus;
use App\Models\AccountSanction;
use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Dashboard admin: lima statistik moderasi hanya menghitung akun nyata.
 * Baris `data_origin=dummy` tidak boleh menggeser angka operasional, dan
 * props `business` (pendapatan/langganan) tidak dikirim ke halaman.
 */
class AdminDashboardModerationStatsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Http::preventStrayRequests();
    }

    public function test_dashboard_moderation_stats_exclude_dummy_accounts_and_omit_business_props(): void
    {
        $admin = User::factory()->admin()->create();

        // Empat akun nyata + empat akun `data_origin=dummy` dengan status yang sama.
        $realPending = User::factory()->create([
            'verification_status' => VerificationStatus::Pending->value,
        ]);
        $realRevision = User::factory()->create([
            'verification_status' => VerificationStatus::Revision->value,
        ]);
        $realSuspended = User::factory()->suspended()->create();
        $realBanned = User::factory()->banned()->create();

        $this->dummy(User::factory()->create([
            'verification_status' => VerificationStatus::Pending->value,
        ]));
        $this->dummy(User::factory()->create([
            'verification_status' => VerificationStatus::Revision->value,
        ]));
        $dummySuspended = $this->dummy(User::factory()->suspended()->create());
        $this->dummy(User::factory()->banned()->create());

        // Sanksi terbaru: hanya sanksi akun nyata yang tampil; sanksi akun dummy dikecualikan.
        $this->sanction($realSuspended, AccountSanction::TYPE_SUSPENSION, 'Pelanggaran syarat penggunaan.', $admin);
        $this->sanction($dummySuspended, AccountSanction::TYPE_BAN, 'Sanksi akun internal contoh.', $admin);

        // Laporan aktif: hanya pasangan reporter & reported yang nyata.
        $this->report($realPending, $realSuspended, ReportStatus::Submitted);
        $this->report($this->dummy(User::factory()->create()), $realRevision, ReportStatus::Submitted);
        $this->report($realRevision, $this->dummy(User::factory()->create()), ReportStatus::Submitted);
        $this->report($realPending, $realBanned, ReportStatus::Resolved);

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/Dashboard')
                ->where('stats.pending_verifications', 1)
                ->where('stats.revision_verifications', 1)
                ->where('stats.suspended', 1)
                ->where('stats.banned', 1)
                ->where('stats.open_reports', 1)
                ->has('latest_sanctions', 1)
                ->where('latest_sanctions.0.user_name', $realSuspended->name)
                ->where('latest_sanctions.0.reason', 'Pelanggaran syarat penggunaan.')
                ->missing('business')
            );
    }

    public function test_dashboard_moderation_stats_are_zero_when_only_dummy_accounts_exist(): void
    {
        $admin = User::factory()->admin()->create();

        $dummyPending = $this->dummy(User::factory()->create([
            'verification_status' => VerificationStatus::Pending->value,
        ]));
        $dummyRevision = $this->dummy(User::factory()->create([
            'verification_status' => VerificationStatus::Revision->value,
        ]));
        $dummySuspended = $this->dummy(User::factory()->suspended()->create());
        $this->dummy(User::factory()->banned()->create());

        $this->report($dummyPending, $dummySuspended, ReportStatus::Submitted);
        $this->report($dummyRevision, $dummyPending, ReportStatus::UnderReview);
        $this->sanction($dummySuspended, AccountSanction::TYPE_SUSPENSION, 'Sanksi akun dummy tidak boleh tampil.', $admin);

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/Dashboard')
                ->where('stats.pending_verifications', 0)
                ->where('stats.revision_verifications', 0)
                ->where('stats.suspended', 0)
                ->where('stats.banned', 0)
                ->where('stats.open_reports', 0)
                ->has('latest_sanctions', 0)
                ->missing('business')
            );
    }

    private function dummy(User $user): User
    {
        $user->forceFill(['data_origin' => 'dummy'])->save();

        return $user;
    }

    private function report(User $reporter, User $reported, ReportStatus $status): Report
    {
        return Report::create([
            'reporter_user_id' => $reporter->id,
            'reported_user_id' => $reported->id,
            'category' => 'Spam',
            'chronology' => 'Laporan moderasi dashboard admin.',
            'status' => $status->value,
        ]);
    }

    private function sanction(User $user, string $type, string $reason, User $admin): AccountSanction
    {
        return AccountSanction::create([
            'user_id' => $user->id,
            'type' => $type,
            'reason_public' => $reason,
            'starts_at' => now(),
            'ends_at' => $type === AccountSanction::TYPE_SUSPENSION ? now()->addDays(7) : null,
            'imposed_by' => $admin->id,
            'source' => AccountSanction::SOURCE_ADMIN,
        ]);
    }
}
