<?php

namespace App\Http\Controllers\Admin;

use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Models\AccountSanction;
use App\Models\IdentityNumber;
use App\Models\User;
use App\Models\VerificationAccessLog;
use App\Models\VerificationDocument;
use App\Models\VerificationSubmission;
use App\Notifications\VerificationResultNotification;
use App\Services\VerificationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class VerificationController extends Controller
{
    public function __construct(private readonly VerificationService $verificationService) {}

    public function index(Request $request): Response
    {
        $status = (string) $request->query('status', 'pending');

        $submissions = VerificationSubmission::query()
            ->with(['user', 'documents'])
            ->whereHas('user', function (Builder $query): void {
                $query->where('data_origin', '!=', 'dummy')->orWhereNull('data_origin');
            })
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString()
            ->through(function (VerificationSubmission $submission): array {
                $user = $submission->user;

                return [
                    'id' => $submission->id,
                    'type' => $submission->type,
                    'status' => $submission->status,
                    'version' => $submission->version,
                    'submitted_at' => $submission->submitted_at?->toIso8601String(),
                    'user' => $user ? [
                        'id' => $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                        'role' => $user->role?->value,
                        'role_label' => $user->role?->label(),
                        'verification_status' => $user->verification_status?->value,
                    ] : null,
                    'documents_count' => $submission->documents->count(),
                ];
            });

        return Inertia::render('admin/verifications/Index', [
            'submissions' => $submissions,
            'filters' => ['status' => $status],
        ]);
    }

    public function show(Request $request, VerificationSubmission $submission): Response
    {
        $submission->load(['user.companyProfile', 'user.eoProfile', 'user.identityNumbers', 'user.verificationHistories.actor', 'documents', 'reviewer']);
        $user = $submission->user;
        abort_if(! $user, 404);

        $identityFlags = $this->identityFlags($user);

        return Inertia::render('admin/verifications/Show', [
            'submission' => [
                'id' => $submission->id,
                'type' => $submission->type,
                'status' => $submission->status,
                'version' => $submission->version,
                'submitted_at' => $submission->submitted_at?->toIso8601String(),
                'reviewed_at' => $submission->reviewed_at?->toIso8601String(),
                'review_note' => $submission->review_note,
                'rejection_reason' => $submission->rejection_reason,
                'payload' => $submission->payload,
                'reviewer' => $submission->reviewer ? [
                    'id' => $submission->reviewer->id,
                    'name' => $submission->reviewer->name,
                ] : null,
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role?->value,
                    'role_label' => $user->role?->label(),
                    'verification_status' => $user->verification_status?->value,
                    'verification_status_label' => $user->verification_status?->label(),
                    'account_status' => $user->account_status?->value,
                    'company_name' => $user->companyProfile?->companyName,
                    'eo_name' => $user->eoProfile?->eo_name,
                ],
                'documents' => $submission->documents->map(fn (VerificationDocument $doc) => [
                    'id' => $doc->id,
                    'document_type' => $doc->document_type,
                    'original_name' => $doc->original_name,
                    'mime_type' => $doc->mime_type,
                    'file_size' => $doc->file_size,
                    'version' => $doc->version,
                    'review_status' => $doc->review_status,
                    'review_note' => $doc->review_note,
                ])->values(),
                'identity_numbers' => $user->identityNumbers->map(fn (IdentityNumber $n) => [
                    'id' => $n->id,
                    'type' => $n->type,
                    'masked' => $this->maskNumber($n->number_encrypted),
                    'verified_at' => $n->verified_at?->toIso8601String(),
                ])->values(),
            ],
            'identity_flags' => $identityFlags,
            'histories' => $user->verificationHistories->take(20)->map(fn ($h) => [
                'id' => $h->id,
                'from_status' => $h->from_status,
                'to_status' => $h->to_status,
                'note' => $h->note,
                'created_at' => $h->created_at?->toIso8601String(),
                'actor' => $h->actor ? ['id' => $h->actor->id, 'name' => $h->actor->name] : null,
            ])->values(),
        ]);
    }

    public function review(Request $request, VerificationSubmission $submission): RedirectResponse
    {
        $validated = $request->validate([
            'decision' => ['required', 'string', 'in:approve,revision,reject,reopen,request_reverify'],
            'note' => ['nullable', 'string', 'max:2000'],
            'document_statuses' => ['nullable', 'array'],
            'document_notes' => ['nullable', 'array'],
            'document_notes.*' => ['nullable', 'string', 'max:500'],
        ]);

        $admin = $request->user();
        $decision = $validated['decision'];

        if ($decision === 'reopen') {
            $fromStatus = $submission->user->verification_status?->value;
            $submission->forceFill([
                'status' => VerificationSubmission::STATUS_PENDING,
                'reviewed_at' => null,
                'reviewed_by' => null,
                'review_note' => $validated['note'] ?? null,
            ])->save();
            $submission->user->forceFill(['verification_status' => VerificationStatus::Pending])->save();
            $submission->user->verificationHistories()->create([
                'from_status' => $fromStatus,
                'to_status' => VerificationStatus::Pending->value,
                'actor_id' => $admin->id,
                'note' => $validated['note'] ?? 'Pengajuan dibuka kembali oleh admin.',
            ]);

            return back();
        }

        if ($decision === 'request_reverify') {
            $fromStatus = $submission->user->verification_status?->value;
            $submission->forceFill([
                'status' => VerificationSubmission::STATUS_REVISION,
                'reviewed_at' => now(),
                'reviewed_by' => $admin->id,
                'review_note' => $validated['note'] ?? 'Admin meminta verifikasi ulang.',
            ])->save();
            $submission->user->forceFill(['verification_status' => VerificationStatus::Revision])->save();
            $submission->user->verificationHistories()->create([
                'from_status' => $fromStatus,
                'to_status' => VerificationStatus::Revision->value,
                'actor_id' => $admin->id,
                'note' => $validated['note'] ?? 'Admin meminta verifikasi ulang.',
            ]);
            $submission->user->notify(new VerificationResultNotification('revision'));

            return back();
        }

        $this->verificationService->review(
            $admin,
            $submission,
            $decision,
            $validated['note'] ?? null,
            $validated['document_statuses'] ?? [],
            $validated['document_notes'] ?? [],
        );

        return back();
    }

    public function document(Request $request, VerificationSubmission $submission, VerificationDocument $document): StreamedResponse
    {
        abort_unless($document->verification_submission_id === $submission->id, 404);
        abort_if(! $document->file_path, 404);

        $admin = $request->user();
        $submission->loadMissing('user');
        $this->verificationService->logAccess(
            $admin,
            $submission->user,
            VerificationAccessLog::ACTION_VIEW_DOCUMENT,
            $submission,
            $document,
            ['document_type' => $document->document_type]
        );

        $disk = (string) config('verification.documents.disk', 'local');
        abort_unless(Storage::disk($disk)->exists($document->file_path), 404);

        $filename = $document->original_name ?: basename($document->file_path);
        $mimeType = strtolower((string) ($document->mime_type ?: Storage::disk($disk)->mimeType($document->file_path) ?: 'application/octet-stream'));
        $headers = [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ];

        $inlineAllowed = in_array($mimeType, [
            'application/pdf',
            'image/jpeg',
            'image/png',
            'image/webp',
        ], true);

        if ($request->boolean('download') || ! $inlineAllowed) {
            return Storage::disk($disk)->download($document->file_path, $filename, $headers);
        }

        return Storage::disk($disk)->response($document->file_path, $filename, array_merge($headers, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => 'inline; filename="'.addslashes($filename).'"',
        ]));
    }

    public function revealNumber(Request $request, VerificationSubmission $submission)
    {
        $validated = $request->validate([
            'type' => ['required', 'string', 'in:nib,npwp,nik'],
        ]);

        $admin = $request->user();
        $submission->loadMissing('user');
        $number = IdentityNumber::query()
            ->where('user_id', $submission->user_id)
            ->where('type', $validated['type'])
            ->first();

        abort_if(! $number, 404);

        $this->verificationService->logAccess(
            $admin,
            $submission->user,
            VerificationAccessLog::ACTION_REVEAL_NUMBER,
            $submission,
            null,
            ['type' => $validated['type']]
        );

        return response()->json([
            'type' => $validated['type'],
            'value' => $number->number_encrypted,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function identityFlags(User $user): array
    {
        $numbers = $user->identityNumbers()->get();
        $flags = [];

        foreach ($numbers as $number) {
            $duplicate = IdentityNumber::query()
                ->where('type', $number->type)
                ->where('number_hash', $number->number_hash)
                ->where('user_id', '!=', $user->id)
                ->exists();

            $bannedMatch = AccountSanction::query()
                ->adminBans()
                ->inForce()
                ->whereHas('user.identityNumbers', function ($q) use ($number): void {
                    $q->where('type', $number->type)
                        ->where('number_hash', $number->number_hash);
                })
                ->exists();

            $flags[$number->type] = [
                'duplicate' => $duplicate,
                'banned_match' => $bannedMatch,
            ];
        }

        return $flags;
    }

    private function maskNumber(string $value): string
    {
        $len = strlen($value);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }

        return str_repeat('*', max(0, $len - 4)).substr($value, -4);
    }
}
