<?php

namespace Tests\Qa;

use App\Models\AccountSanction;
use App\Models\Report;
use App\Models\ReportEvidence;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Harness QA moderasi (di luar suite default).
 *
 * Fokus: batas akses admin, bukti laporan lintas pemilik, dan larangan
 * menindak akun admin. Tidak ada jaringan; bukti memakai disk palsu.
 *
 * Jalankan:
 *   php artisan test tests/Qa/QaModerationAccessTest.php
 */
class QaModerationAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Halaman admin memakai Inertia; manifest Vite tidak diperlukan di QA.
        $this->withoutVite();
    }

    public function test_admin_report_routes_reject_non_admin(): void
    {
        $user = User::factory()->create();
        $admin = User::factory()->admin()->create();
        $report = $this->report($user, User::factory()->create());

        $this->actingAs($user)->get(route('admin.reports.index'))->assertForbidden();
        $this->actingAs($user)->get(route('admin.reports.show', $report))->assertForbidden();
        $this->actingAs($user)
            ->post(route('admin.reports.close', $report), ['note' => 'Uji akses.'])
            ->assertForbidden();

        $this->actingAs($admin)->get(route('admin.reports.index'))->assertOk();
        $this->actingAs($admin)->get(route('admin.reports.show', $report))->assertOk();
    }

    public function test_report_evidence_is_scoped_to_uploader_and_admin(): void
    {
        Storage::fake('local');

        $reporter = User::factory()->create();
        $stranger = User::factory()->create();
        $admin = User::factory()->admin()->create();
        $report = $this->report($reporter, User::factory()->create());

        Storage::disk('local')->put('report-evidences/qa.pdf', 'qa');

        $evidence = ReportEvidence::create([
            'report_id' => $report->id,
            'uploaded_by' => $reporter->id,
            'file_path' => 'report-evidences/qa.pdf',
            'original_name' => 'qa.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 2,
        ]);

        $this->actingAs($stranger)
            ->get(route('reports.evidences.show', $evidence))
            ->assertForbidden();

        $this->actingAs($reporter)
            ->get(route('reports.evidences.show', $evidence))
            ->assertOk();

        $this->actingAs($admin)
            ->get(route('reports.evidences.show', $evidence))
            ->assertOk();
    }

    public function test_admin_target_cannot_be_sanctioned_through_a_report(): void
    {
        $admin = User::factory()->admin()->create();
        $targetAdmin = User::factory()->admin()->create();
        $report = $this->report(User::factory()->create(), $targetAdmin);

        $this->actingAs($admin)
            ->post(route('admin.reports.warn', $report), [
                'reason_public' => 'Tidak boleh menindak admin.',
            ])
            ->assertStatus(422);

        $this->assertSame(0, AccountSanction::count());
        $this->assertSame('submitted', $report->fresh()->status->value);
    }

    private function report(User $reporter, User $reported): Report
    {
        return Report::create([
            'reporter_user_id' => $reporter->id,
            'reported_user_id' => $reported->id,
            'category' => 'Penyalahgunaan platform',
            'chronology' => 'Kronologi laporan untuk harness QA moderasi.',
            'status' => 'submitted',
            'migrated_from_legacy' => false,
        ]);
    }
}
