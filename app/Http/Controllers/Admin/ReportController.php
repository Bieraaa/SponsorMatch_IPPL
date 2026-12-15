<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ReportStatus;
use App\Http\Controllers\Controller;
use App\Models\AccountSanction;
use App\Models\AdminActivityLog;
use App\Models\Report;
use App\Models\ReportEvidence;
use App\Models\User;
use App\Notifications\AccountSanctionNotification;
use App\Notifications\ReportClosedNotification;
use App\Services\AccountStatusService;
use App\Services\ReportService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tindak lanjut laporan akun oleh admin (Pekerjaan 1 — moderasi Tahap A).
 *
 * Semua perubahan status akun melewati `AccountStatusService`. Setiap aksi
 * menulis `report_histories` dan `admin_activity_logs` tanpa isi dokumen
 * atau data pribadi.
 */
class ReportController extends Controller
{
    public function __construct(
        private readonly AccountStatusService $statuses,
        private readonly ReportService $reports,
    ) {}

    public function index(Request $request): Response
    {
        $status = (string) $request->query('status', 'all');
        $search = trim((string) $request->query('q', ''));

        $reports = Report::query()
            ->with(['reporter', 'reported'])
            ->whereHas('reporter', function (Builder $query): void {
                $query->where('data_origin', '!=', 'dummy')->orWhereNull('data_origin');
            })
            ->whereHas('reported', function (Builder $query): void {
                $query->where('data_origin', '!=', 'dummy')->orWhereNull('data_origin');
            })
            ->when(
                in_array($status, ReportStatus::values(), true),
                fn ($query) => $query->where('status', $status),
            )
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($inner) use ($search): void {
                    $inner->whereHas('reporter', fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))
                        ->orWhereHas('reported', fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"));
                });
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (Report $report): array => [
                'id' => (int) $report->id,
                'category' => $report->category,
                'status' => $report->status->value,
                'status_label' => $report->status->label(),
                'reporter_name' => $this->displayName($report->reporter),
                'reported_name' => $this->displayName($report->reported),
                'migrated_from_legacy' => (bool) $report->migrated_from_legacy,
                'created_at' => $report->created_at?->toIso8601String(),
                'updated_at' => $report->updated_at?->toIso8601String(),
            ]);

        return Inertia::render('admin/reports/Index', [
            'reports' => $reports,
            'filters' => [
                'status' => $status,
                'q' => $search,
            ],
            'statuses' => collect(ReportStatus::cases())
                ->map(fn (ReportStatus $case): array => [
                    'value' => $case->value,
                    'label' => $case->label(),
                ])
                ->values()
                ->all(),
        ]);
    }

    public function show(Request $request, Report $report): Response
    {
        $report->load([
            'reporter.companyProfile',
            'reporter.eoProfile',
            'reported.companyProfile',
            'reported.eoProfile',
            'closedBy',
            'histories.actor',
            'evidences',
        ]);

        $reporter = $report->reporter;
        $reported = $report->reported;

        $sanctions = $reported !== null
            ? $reported->accountSanctions()
                ->orderByDesc('id')
                ->get()
                ->map(fn (AccountSanction $sanction): array => [
                    'id' => (int) $sanction->id,
                    'type' => $sanction->type,
                    'type_label' => $this->sanctionLabel($sanction->type),
                    'reason_public' => $sanction->reason_public,
                    'internal_note' => $sanction->internal_note,
                    'starts_at' => $sanction->starts_at?->toIso8601String(),
                    'ends_at' => $sanction->ends_at?->toIso8601String(),
                    'lifted_at' => $sanction->lifted_at?->toIso8601String(),
                    'in_force' => $sanction->isInForce(),
                ])
            : collect();

        $reporterStats = $reporter !== null
            ? [
                'total_reports' => Report::query()->where('reporter_user_id', $reporter->id)->count(),
                'open_reports' => Report::query()->where('reporter_user_id', $reporter->id)->active()->count(),
                'closed_reports' => Report::query()
                    ->where('reporter_user_id', $reporter->id)
                    ->whereIn('status', [ReportStatus::Resolved->value, ReportStatus::Rejected->value])
                    ->count(),
                'last_report_at' => Report::query()
                    ->where('reporter_user_id', $reporter->id)
                    ->max('created_at'),
            ]
            : null;

        return Inertia::render('admin/reports/Show', [
            'report' => [
                'id' => (int) $report->id,
                'category' => $report->category,
                'chronology' => $report->chronology,
                'status' => $report->status->value,
                'status_label' => $report->status->label(),
                'context' => $report->context,
                'closure_note' => $report->closure_note,
                'migrated_from_legacy' => (bool) $report->migrated_from_legacy,
                'created_at' => $report->created_at?->toIso8601String(),
                'updated_at' => $report->updated_at?->toIso8601String(),
                'closed_by' => $report->closedBy?->name,
                'reporter' => $reporter !== null ? [
                    'id' => (int) $reporter->id,
                    'name' => $this->displayName($reporter),
                    'email' => $reporter->email,
                    'role' => $reporter->role?->value,
                    'role_label' => $reporter->role?->label(),
                    'account_status' => $reporter->account_status?->value,
                ] : null,
                'reported' => $reported !== null ? [
                    'id' => (int) $reported->id,
                    'name' => $this->displayName($reported),
                    'email' => $reported->email,
                    'role' => $reported->role?->value,
                    'role_label' => $reported->role?->label(),
                    'account_status' => $reported->account_status?->value,
                    'account_status_label' => $reported->account_status?->label(),
                    'is_admin' => $reported->isAdmin(),
                    'is_self' => (int) $reported->id === (int) $request->user()->id,
                ] : null,
                'evidences' => $report->evidences->map(fn (ReportEvidence $evidence): array => [
                    'id' => (int) $evidence->id,
                    'original_name' => $evidence->original_name,
                    'mime_type' => $evidence->mime_type,
                    'file_size' => (int) $evidence->file_size,
                    'url' => route('reports.evidences.show', $evidence),
                ])->values()->all(),
                'histories' => $report->histories->map(fn ($history): array => [
                    'id' => (int) $history->id,
                    'from_status' => $history->from_status,
                    'to_status' => $history->to_status,
                    'note' => $history->note,
                    'actor' => $history->actor?->name,
                    'created_at' => $history->created_at?->toIso8601String(),
                ])->values()->all(),
            ],
            'sanctions' => [
                'count' => $sanctions->count(),
                'in_force' => $sanctions->where('in_force', true)->count(),
                'items' => $sanctions->values()->all(),
            ],
            'reporter_stats' => $reporterStats,
            'ban_confirmation_name' => $reported?->isAdmin() ? null : $this->displayName($reported),
            'sanction_type_labels' => [
                AccountSanction::TYPE_WARNING => 'Peringatan',
                AccountSanction::TYPE_SUSPENSION => 'Penangguhan sementara',
                AccountSanction::TYPE_BAN => 'Blokir permanen',
            ],
        ]);
    }

    public function markUnderReview(Request $request, Report $report): RedirectResponse
    {
        $admin = $request->user();
        $this->guardReportable($report);

        if ($report->status === ReportStatus::UnderReview) {
            return back();
        }

        $this->changeStatus(
            $report,
            ReportStatus::UnderReview,
            $admin,
            AdminActivityLog::ACTION_REPORT_MARK_UNDER_REVIEW,
            'Laporan ditandai sedang diperiksa.',
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Laporan ditandai sedang diperiksa.']);

        return back();
    }

    public function closeNoAction(Request $request, Report $report): RedirectResponse
    {
        $validated = $request->validate([
            'note' => ['required', 'string', 'max:2000'],
        ], [
            'note.required' => 'Catatan penutupan wajib diisi.',
        ]);

        $admin = $request->user();
        $this->guardReportable($report);
        $fromStatus = $report->status->value;

        $report->forceFill([
            'status' => ReportStatus::Rejected,
            'closed_by' => $admin->id,
            'closure_note' => trim((string) $validated['note']),
        ])->save();

        $this->recordHistory($report, $admin, 'Laporan ditutup tanpa tindakan: '.trim((string) $validated['note']), $fromStatus);
        $this->log($admin, $report, AdminActivityLog::ACTION_REPORT_CLOSE_NO_ACTION);
        $report->reporter?->notify(new ReportClosedNotification);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Laporan ditutup tanpa tindakan.']);

        return back();
    }

    public function warn(Request $request, Report $report): RedirectResponse
    {
        $validated = $request->validate($this->sanctionRules());
        $admin = $request->user();
        $target = $this->sanctionTarget($admin, $report);

        $this->statuses->warn(
            $target,
            trim((string) $validated['reason_public']),
            $this->nullableString($validated['internal_note'] ?? null),
            $admin,
        );

        $this->resolveReport($report, $admin, $validated['internal_note'] ?? null);
        $this->log($admin, $report, AdminActivityLog::ACTION_REPORT_WARN, ['type' => AccountSanction::TYPE_WARNING]);
        $target->notify(new AccountSanctionNotification(
            AccountSanction::TYPE_WARNING,
            trim((string) $validated['reason_public']),
        ));
        $report->reporter?->notify(new ReportClosedNotification);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Peringatan dikirim ke akun terlapor.']);

        return back();
    }

    public function suspend(Request $request, Report $report): RedirectResponse
    {
        $validated = $request->validate([
            ...$this->sanctionRules(),
            'ends_at' => ['required', 'date', 'after:now'],
        ], [
            'ends_at.required' => 'Tanggal berakhir penangguhan wajib diisi.',
            'ends_at.after' => 'Tanggal berakhir harus setelah sekarang.',
        ]);

        $admin = $request->user();
        $target = $this->sanctionTarget($admin, $report);
        $endsAt = Carbon::parse((string) $validated['ends_at']);

        $this->statuses->suspend(
            $target,
            trim((string) $validated['reason_public']),
            $endsAt,
            $this->nullableString($validated['internal_note'] ?? null),
            $admin,
        );

        $this->resolveReport($report, $admin, $validated['internal_note'] ?? null);
        $this->log($admin, $report, AdminActivityLog::ACTION_REPORT_SUSPEND, [
            'type' => AccountSanction::TYPE_SUSPENSION,
            'ends_at' => $endsAt->toIso8601String(),
        ]);
        $target->notify(new AccountSanctionNotification(
            AccountSanction::TYPE_SUSPENSION,
            trim((string) $validated['reason_public']),
            $endsAt->format('d-m-Y H:i'),
        ));
        $report->reporter?->notify(new ReportClosedNotification);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Akun terlapor ditangguhkan sementara.']);

        return back();
    }

    public function ban(Request $request, Report $report): RedirectResponse
    {
        $validated = $request->validate([
            ...$this->sanctionRules(),
            'confirm_name' => ['required', 'string', 'max:255'],
        ], [
            'confirm_name.required' => 'Ketik nama akun untuk mengonfirmasi blokir permanen.',
        ]);

        $admin = $request->user();
        $target = $this->sanctionTarget($admin, $report);
        $expected = $this->displayName($target);

        if (mb_strtolower(trim((string) $validated['confirm_name'])) !== mb_strtolower($expected)) {
            throw ValidationException::withMessages([
                'confirm_name' => 'Nama akun tidak cocok. Ketik persis: '.$expected,
            ]);
        }

        $this->statuses->ban(
            $target,
            trim((string) $validated['reason_public']),
            $this->nullableString($validated['internal_note'] ?? null),
            $admin,
        );

        $this->resolveReport($report, $admin, $validated['internal_note'] ?? null);
        $this->log($admin, $report, AdminActivityLog::ACTION_REPORT_BAN, ['type' => AccountSanction::TYPE_BAN]);
        $target->notify(new AccountSanctionNotification(
            AccountSanction::TYPE_BAN,
            trim((string) $validated['reason_public']),
        ));
        $report->reporter?->notify(new ReportClosedNotification);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Akun terlapor diblokir permanen.']);

        return back();
    }

    public function liftSanction(Request $request, Report $report): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ], [
            'reason.required' => 'Alasan pencabutan sanksi wajib diisi.',
        ]);

        $admin = $request->user();
        $target = $this->sanctionTarget($admin, $report);

        $sanction = $this->statuses->liftSanction($target, trim((string) $validated['reason']), $admin);

        if ($sanction === null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'Tidak ada sanksi suspensi/blokir yang terbuka untuk dicabut.']);

            return back();
        }

        $this->recordHistory($report, $admin, 'Sanksi dicabut: '.trim((string) $validated['reason']));
        $this->log($admin, $report, AdminActivityLog::ACTION_REPORT_LIFT_SANCTION, [
            'type' => $sanction->type,
        ]);
        $target->notify(new AccountSanctionNotification(
            'lift',
            trim((string) $validated['reason']),
        ));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Sanksi berhasil dicabut.']);

        return back();
    }

    public function reopen(Request $request, Report $report): RedirectResponse
    {
        $validated = $request->validate([
            'note' => ['required', 'string', 'max:2000'],
        ], [
            'note.required' => 'Catatan pembukaan kembali wajib diisi.',
        ]);

        $admin = $request->user();
        $this->guardReportable($report);
        $fromStatus = $report->status->value;

        $report->forceFill([
            'status' => ReportStatus::UnderReview,
            'closed_by' => null,
            'closure_note' => null,
        ])->save();

        $this->recordHistory($report, $admin, 'Laporan dibuka kembali: '.trim((string) $validated['note']), $fromStatus);
        $this->log($admin, $report, AdminActivityLog::ACTION_REPORT_REOPEN);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Laporan dibuka kembali.']);

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function sanctionRules(): array
    {
        return [
            'reason_public' => ['required', 'string', 'max:2000'],
            'internal_note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    private function sanctionTarget(User $admin, Report $report): User
    {
        $this->guardReportable($report);
        $target = $report->reported;
        abort_if($target === null, 404);

        $this->reports->assertSanctionable($admin, $target);

        return $target;
    }

    private function guardReportable(Report $report): void
    {
        abort_if($report->reported === null, 404);

        if ($report->reported->isAdmin()) {
            abort(422, 'Akun admin tidak dapat ditindaklanjuti dari laporan.');
        }
    }

    private function resolveReport(Report $report, User $admin, ?string $internalNote): void
    {
        $fromStatus = $report->status->value;

        $report->forceFill([
            'status' => ReportStatus::Resolved,
            'closed_by' => $admin->id,
            'closure_note' => $this->nullableString($internalNote),
        ])->save();

        $this->recordHistory($report, $admin, 'Laporan diselesaikan dengan sanksi.', $fromStatus);
    }

    private function changeStatus(Report $report, ReportStatus $status, User $admin, string $action, ?string $note): void
    {
        $fromStatus = $report->status->value;

        $report->forceFill(['status' => $status])->save();
        $this->recordHistory($report, $admin, $note, $fromStatus);
        $this->log($admin, $report, $action);
    }

    private function recordHistory(Report $report, User $admin, ?string $note, ?string $fromStatus = null): void
    {
        $report->histories()->create([
            'from_status' => $fromStatus ?? $report->status->value,
            'to_status' => $report->status->value,
            'actor_user_id' => $admin->id,
            'note' => $note,
        ]);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function log(User $admin, Report $report, string $action, array $metadata = []): void
    {
        AdminActivityLog::create([
            'admin_user_id' => $admin->id,
            'target_user_id' => $report->reported_user_id,
            'action' => $action,
            'metadata' => [
                'report_id' => (int) $report->id,
                ...$metadata,
            ],
        ]);
    }

    private function displayName(?User $user): string
    {
        if ($user === null) {
            return 'Akun tidak tersedia';
        }

        return $this->reports->displayName($user);
    }

    private function sanctionLabel(string $type): string
    {
        return match ($type) {
            AccountSanction::TYPE_WARNING => 'Peringatan',
            AccountSanction::TYPE_SUSPENSION => 'Penangguhan sementara',
            AccountSanction::TYPE_BAN => 'Blokir permanen',
            default => $type,
        };
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
