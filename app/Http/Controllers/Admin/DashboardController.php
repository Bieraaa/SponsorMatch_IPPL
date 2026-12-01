<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AccountStatus;
use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Models\AccountReport;
use App\Models\AccountSanction;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Dashboard admin ringkas.
 *
 * Tahap ini hanya menampilkan antrean kerja: pengajuan verifikasi yang
 * menunggu, akun yang sedang disanksi, dan laporan akun yang belum ditutup.
 * Aksi admin dibangun pada tahap berikutnya.
 */
class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        $pendingVerifications = User::query()
            ->where('verification_status', VerificationStatus::Pending->value)
            ->count();

        $revisionVerifications = User::query()
            ->where('verification_status', VerificationStatus::Revision->value)
            ->count();

        $suspended = User::query()
            ->where('account_status', AccountStatus::Suspended->value)
            ->count();

        $banned = User::query()
            ->where('account_status', AccountStatus::Banned->value)
            ->count();

        $openReports = AccountReport::query()
            ->whereIn('status', ['pending', 'reviewed'])
            ->count();

        $latestSanctions = AccountSanction::query()
            ->with('user')
            ->orderByDesc('id')
            ->limit(5)
            ->get()
            ->map(fn (AccountSanction $sanction): array => [
                'id' => (int) $sanction->id,
                'type' => $sanction->type,
                'user_name' => $sanction->user?->name,
                'reason' => $sanction->reason_public,
                'ends_at' => $sanction->ends_at?->toIso8601String(),
                'created_at' => $sanction->created_at?->toIso8601String(),
            ]);

        return Inertia::render('admin/Dashboard', [
            'admin' => [
                'name' => $request->user()->name,
                'email' => $request->user()->email,
            ],
            'stats' => [
                'pending_verifications' => $pendingVerifications,
                'revision_verifications' => $revisionVerifications,
                'suspended' => $suspended,
                'banned' => $banned,
                'open_reports' => $openReports,
            ],
            'latest_sanctions' => $latestSanctions,
        ]);
    }
}
