<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AccountStatus;
use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Models\AccountSanction;
use App\Models\Report;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Dashboard admin ringkas.
 *
 * Menampilkan antrean kerja moderasi (verifikasi, sanksi, laporan). Seluruh
 * statistik moderasi mengecualikan baris dengan `data_origin=dummy` agar
 * data contoh tidak menggeser angka operasional.
 */
class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        $pendingVerifications = $this->realUsers()
            ->where('verification_status', VerificationStatus::Pending->value)
            ->count();

        $revisionVerifications = $this->realUsers()
            ->where('verification_status', VerificationStatus::Revision->value)
            ->count();

        $suspended = $this->realUsers()
            ->where('account_status', AccountStatus::Suspended->value)
            ->count();

        $banned = $this->realUsers()
            ->where('account_status', AccountStatus::Banned->value)
            ->count();

        $openReports = Report::query()
            ->active()
            ->whereHas('reporter', fn (Builder $query) => $this->onlyReal($query))
            ->whereHas('reported', fn (Builder $query) => $this->onlyReal($query))
            ->count();

        $latestSanctions = AccountSanction::query()
            ->with('user')
            ->whereHas('user', fn (Builder $query) => $this->onlyReal($query))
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

    /**
     * @return Builder<User>
     */
    private function realUsers(): Builder
    {
        return $this->onlyReal(User::query());
    }

    /**
     * Batasi query ke baris nyata. Baris tanpa penanda tetap dianggap nyata
     * agar data lama sebelum kolom `data_origin` tidak ikut tersembunyi.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    private function onlyReal(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            $query->where('data_origin', '!=', 'dummy')->orWhereNull('data_origin');
        });
    }
}
