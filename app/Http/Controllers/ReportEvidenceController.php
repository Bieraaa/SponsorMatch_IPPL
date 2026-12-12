<?php

namespace App\Http\Controllers;

use App\Models\AdminActivityLog;
use App\Models\ReportEvidence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Unduh bukti laporan akun.
 *
 * Dilindungi Policy (pengunggah atau admin) dan selalu mengirim header
 * `no-store` serta `nosniff`.
 */
class ReportEvidenceController extends Controller
{
    public function show(Request $request, ReportEvidence $evidence): StreamedResponse
    {
        Gate::authorize('view', $evidence);

        $disk = (string) config('moderation.reports.evidence.disk', 'local');
        abort_unless(Storage::disk($disk)->exists($evidence->file_path), 404);

        if ($request->user()?->isAdmin()) {
            AdminActivityLog::create([
                'admin_user_id' => $request->user()->id,
                'target_user_id' => $evidence->report?->reported_user_id,
                'action' => AdminActivityLog::ACTION_REPORT_VIEW_EVIDENCE,
                'metadata' => [
                    'report_id' => (int) $evidence->report_id,
                    'evidence_id' => (int) $evidence->id,
                ],
            ]);
        }

        return Storage::disk($disk)->download(
            $evidence->file_path,
            $evidence->original_name ?: basename($evidence->file_path),
            [
                'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
                'Pragma' => 'no-cache',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }
}
