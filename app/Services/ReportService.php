<?php

namespace App\Services;

use App\Enums\AccountStatus;
use App\Enums\ReportStatus;
use App\Enums\VerificationStatus;
use App\Models\Report;
use App\Models\User;
use App\Notifications\ReportReceivedNotification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pengiriman laporan akun (Pekerjaan 1 — moderasi Tahap A).
 *
 * Aturan yang ditegakkan di sini (bukan hanya di UI):
 *   - pelapor harus terverifikasi dan aktif;
 *   - tidak boleh melapor diri sendiri atau admin;
 *   - satu laporan aktif per pasangan pelapor-terlapor;
 *   - jeda setelah laporan terakhir ditutup;
 *   - batas jumlah laporan per jendela waktu;
 *   - pengecekan duplikat di dalam transaksi dengan lock.
 */
class ReportService
{
    public function submit(User $reporter, User $reported, string $category, string $chronology, array $files = []): Report
    {
        if ((int) $reporter->id === (int) $reported->id) {
            throw ValidationException::withMessages([
                'report' => 'Anda tidak dapat melaporkan akun sendiri.',
            ]);
        }

        if (! $reporter->isVerifiedAccount()) {
            throw ValidationException::withMessages([
                'report' => 'Akun Anda harus terverifikasi sebelum dapat mengirim laporan.',
            ]);
        }

        if (! $reporter->hasActiveAccount()) {
            throw ValidationException::withMessages([
                'report' => 'Akun Anda harus aktif untuk dapat mengirim laporan.',
            ]);
        }

        if ($reported->isAdmin()) {
            throw ValidationException::withMessages([
                'report' => 'Akun admin tidak dapat dilaporkan.',
            ]);
        }

        $config = config('moderation.reports', []);

        return DB::transaction(function () use ($reporter, $reported, $category, $chronology, $files, $config): Report {
            // Lock baris terlapor agar dua laporan bersamaan tidak lolos
            // pengecekan duplikat pada pasangan yang sama.
            User::query()->whereKey($reported->id)->lockForUpdate()->first();

            $activeExists = Report::query()
                ->where('reporter_user_id', $reporter->id)
                ->where('reported_user_id', $reported->id)
                ->active()
                ->lockForUpdate()
                ->exists();

            if ($activeExists) {
                throw ValidationException::withMessages([
                    'report' => 'Masih ada laporan aktif untuk akun ini. Tunggu hingga laporan sebelumnya ditutup.',
                ]);
            }

            $cooldownDays = (int) ($config['cooldown_days'] ?? 7);

            if ($cooldownDays > 0) {
                $recentlyClosed = Report::query()
                    ->where('reporter_user_id', $reporter->id)
                    ->where('reported_user_id', $reported->id)
                    ->whereIn('status', [ReportStatus::Resolved->value, ReportStatus::Rejected->value])
                    ->where('updated_at', '>', now()->subDays($cooldownDays))
                    ->exists();

                if ($recentlyClosed) {
                    throw ValidationException::withMessages([
                        'report' => "Anda baru saja melaporkan akun ini. Tunggu {$cooldownDays} hari setelah laporan ditutup.",
                    ]);
                }
            }

            $rateLimit = (int) ($config['rate_limit'] ?? 5);
            $windowHours = (int) ($config['rate_window_hours'] ?? 24);

            if ($rateLimit > 0) {
                $recentCount = Report::query()
                    ->where('reporter_user_id', $reporter->id)
                    ->where('created_at', '>', now()->subHours($windowHours))
                    ->count();

                if ($recentCount >= $rateLimit) {
                    throw ValidationException::withMessages([
                        'report' => "Batas {$rateLimit} laporan per {$windowHours} jam telah tercapai.",
                    ]);
                }
            }

            $report = Report::create([
                'reporter_user_id' => $reporter->id,
                'reported_user_id' => $reported->id,
                'category' => $category,
                'chronology' => trim($chronology),
                'status' => ReportStatus::Submitted,
                'context' => null,
                'migrated_from_legacy' => false,
            ]);

            $report->histories()->create([
                'from_status' => null,
                'to_status' => ReportStatus::Submitted->value,
                'actor_user_id' => $reporter->id,
                'note' => 'Laporan dikirim pelapor.',
            ]);

            $this->storeEvidence($report, $reporter, $files);

            $reporter->notify(new ReportReceivedNotification);

            return $report;
        });
    }

    /**
     * @param  array<int, UploadedFile>  $files
     */
    private function storeEvidence(Report $report, User $reporter, array $files): void
    {
        if ($files === []) {
            return;
        }

        $config = config('moderation.reports.evidence', []);
        $disk = (string) ($config['disk'] ?? 'local');
        $directory = (string) ($config['directory'] ?? 'report-evidences');

        foreach ($files as $file) {
            if (! $file instanceof UploadedFile) {
                continue;
            }

            $path = $file->store($directory, $disk);

            $report->evidences()->create([
                'uploaded_by' => $reporter->id,
                'file_path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => (string) $file->getMimeType(),
                'file_size' => (int) $file->getSize(),
            ]);
        }
    }

    /**
     * Nama tampilan akun untuk konfirmasi dua langkah blokir.
     */
    public function displayName(User $user): string
    {
        if ($user->isCompany()) {
            return (string) ($user->companyProfile?->companyName ?: $user->name);
        }

        if ($user->isEventOrganizer()) {
            return (string) ($user->eoProfile?->eo_name ?: $user->name);
        }

        return (string) $user->name;
    }

    /**
     * Pastikan sasaran sanksi bukan diri admin sendiri atau admin lain.
     */
    public function assertSanctionable(User $admin, User $target): void
    {
        if ((int) $admin->id === (int) $target->id) {
            throw ValidationException::withMessages([
                'target' => 'Admin tidak dapat menyanksi dirinya sendiri.',
            ]);
        }

        if ($target->isAdmin()) {
            throw ValidationException::withMessages([
                'target' => 'Akun admin tidak dapat disanksi dari tindak lanjut laporan.',
            ]);
        }

        if ($target->account_status === AccountStatus::Banned) {
            throw ValidationException::withMessages([
                'target' => 'Akun ini sudah diblokir permanen.',
            ]);
        }
    }

    /**
     * Pelapor harus akun terverifikasi, bukan admin.
     */
    public function isEligibleReporter(User $user): bool
    {
        return $user->verification_status === VerificationStatus::Verified
            && $user->hasActiveAccount()
            && ! $user->isAdmin();
    }
}
