<?php

namespace App\Http\Controllers;

use App\Enums\VerificationStatus;
use App\Models\VerificationDocument;
use App\Models\VerificationSubmission;
use App\Services\VerificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class VerificationController extends Controller
{
    public function __construct(private readonly VerificationService $verificationService) {}

    public function show(Request $request): Response|RedirectResponse
    {
        $user = $request->user();

        if ($user->isAdmin()) {
            return to_route('admin.dashboard');
        }

        if ($user->isVerifiedAccount() && ! $request->boolean('change')) {
            return to_route('dashboard');
        }

        $isChange = $request->boolean('change') && $user->isVerifiedAccount();
        $submission = $this->verificationService->latestSubmission($user);
        $activeChange = $isChange
            ? VerificationSubmission::query()
                ->where('user_id', $user->id)
                ->where('type', VerificationSubmission::TYPE_CHANGE)
                ->whereIn('status', [VerificationSubmission::STATUS_PENDING, VerificationSubmission::STATUS_REVISION])
                ->with('documents')
                ->latest('id')
                ->first()
            : null;
        $displaySubmission = $activeChange ?: $submission;
        $proposedFromSubmission = is_array($displaySubmission?->payload['proposed_identity'] ?? null)
            ? $displaySubmission->payload['proposed_identity']
            : [];
        $matrixContext = $proposedFromSubmission;
        if (
            ! $user->isCompany()
            && (! is_string($matrixContext['eo_type'] ?? null) || trim($matrixContext['eo_type']) === '')
            && (! is_string($user->eoProfile?->eo_type) || trim($user->eoProfile->eo_type) === '')
        ) {
            $matrixContext['eo_type'] = 'individu';
        }
        $requirements = $this->verificationService->documentRequirements($user, $matrixContext ?: null);
        $textFieldRequirements = $this->verificationService->textFieldRequirements($user, $matrixContext ?: null);
        $matrix = $this->verificationService->matrixFor($user, $matrixContext ?: null);

        $eoMatrices = null;
        if (! $user->isCompany()) {
            $eoMatrices = [];
            foreach (['individu', 'organisasi', 'badan_usaha'] as $eoType) {
                $ctx = array_merge($proposedFromSubmission, ['eo_type' => $eoType]);
                $eoMatrix = $this->verificationService->matrixFor($user, $ctx);
                $eoMatrices[$eoType] = [
                    'label' => (string) ($eoMatrix['label'] ?? ucfirst($eoType)),
                    'numbers' => array_values($eoMatrix['numbers'] ?? []),
                    'text_fields' => $this->verificationService->textFieldRequirements($user, $ctx),
                    'requirements' => $this->verificationService->documentRequirements($user, $ctx),
                ];
            }
        }

        $numberValues = [];
        $allNumberTypes = $user->isCompany()
            ? array_values($matrix['numbers'] ?? [])
            : ['nik', 'nib', 'npwp'];
        foreach ($allNumberTypes as $type) {
            $numberValues[$type] = data_get($proposedFromSubmission, "numbers.{$type}")
                ?? data_get($proposedFromSubmission, $type)
                ?? $user->identityNumbers()->where('type', $type)->first()?->number_encrypted;
        }
        $textFieldValues = (array) data_get($displaySubmission?->payload, 'text_fields', []);

        $identity = $user->isCompany() ? [
            'name' => $user->name,
            'company_name' => $user->companyProfile?->companyName,
            'business_form' => $user->companyProfile?->business_form,
            'is_authorized_representative' => $user->companyProfile?->is_authorized_representative,
        ] : [
            'name' => $user->name,
            'eo_name' => $user->eoProfile?->eo_name,
            'eo_type' => $user->eoProfile?->eo_type,
            'business_form' => $user->eoProfile?->business_form,
            'is_authorized_representative' => $user->eoProfile?->is_authorized_representative,
        ];

        return Inertia::render('verification/Pending', [
            'verification' => [
                'status' => $user->verification_status?->value ?? VerificationStatus::Unsubmitted->value,
                'status_label' => $user->verification_status?->label() ?? VerificationStatus::Unsubmitted->label(),
                'can_edit_identity' => $user->verification_status?->canEditIdentityDirectly() ?? true,
                'is_rejected' => $user->verification_status === VerificationStatus::Rejected,
                'is_revision' => $user->verification_status === VerificationStatus::Revision,
                'is_pending' => $user->verification_status === VerificationStatus::Pending,
                'is_verified' => $user->verification_status === VerificationStatus::Verified,
                'mode' => $isChange ? 'change' : 'initial',
            ],
            'identity' => $identity,
            'proposed_identity' => $proposedFromSubmission,
            'eo_matrices' => $eoMatrices,
            'requirements' => $requirements,
            'text_field_requirements' => $textFieldRequirements,
            'text_field_values' => $textFieldValues,
            'number_types' => array_values($matrix['numbers'] ?? []),
            'number_values' => $numberValues,
            'submission' => $displaySubmission ? [
                'id' => $displaySubmission->id,
                'type' => $displaySubmission->type,
                'status' => $displaySubmission->status,
                'version' => $displaySubmission->version,
                'submitted_at' => $displaySubmission->submitted_at?->toIso8601String(),
                'review_note' => $displaySubmission->review_note,
                'rejection_reason' => $displaySubmission->rejection_reason,
                'documents' => $displaySubmission->documents->map(fn ($doc) => [
                    'id' => $doc->id,
                    'document_type' => $doc->document_type,
                    'original_name' => $doc->original_name,
                    'mime_type' => $doc->mime_type,
                    'file_size' => $doc->file_size,
                    'version' => $doc->version,
                    'review_status' => $doc->review_status,
                    'review_note' => $doc->review_note,
                ])->values(),
            ] : null,
            'contact' => [
                'email' => config('moderation.contact.email'),
                'hours' => config('moderation.contact.hours'),
            ],
        ]);
    }

    public function submit(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_if($user->isAdmin(), 403);

        $type = (string) $request->input('type', VerificationSubmission::TYPE_INITIAL);
        $proposedIdentity = [
            'name' => $request->input('name'),
            'company_name' => $request->input('company_name'),
            'eo_name' => $request->input('eo_name'),
            'eo_type' => $request->input('eo_type'),
            'business_form' => $request->input('business_form'),
            'is_authorized_representative' => $request->input('is_authorized_representative'),
        ];
        // compute matrix with proposed context for doc/text requirements
        $matrix = $this->verificationService->matrixFor($user, $proposedIdentity);
        $docTypes = array_keys($matrix['documents'] ?? []);
        $numberTypes = array_values($matrix['numbers'] ?? []);

        $rules = [
            'type' => ['nullable', 'string', 'in:initial,change'],
            'name' => ['nullable', 'string', 'max:255'],
            'company_name' => ['nullable', 'string', 'max:100'],
            'eo_name' => ['nullable', 'string', 'max:100'],
            'eo_type' => ['nullable', 'string', 'in:individu,organisasi,badan_usaha'],
            'business_form' => ['nullable', 'string', 'in:pt,cv,ud,koperasi,yayasan,other,PT,CV,UD,Koperasi,Yayasan,Other'],
            'is_authorized_representative' => ['nullable'],
        ];
        foreach ($numberTypes as $numType) {
            $rules["numbers.{$numType}"] = ['required', 'string', 'max:100'];
        }
        foreach (($matrix['text_fields'] ?? []) as $name => $meta) {
            $meta = is_array($meta) ? $meta : [];
            $rules["text_fields.{$name}"] = [($meta['required'] ?? false) ? 'required' : 'nullable', 'string', 'max:2000'];
        }
        foreach ($docTypes as $docType) {
            $rules["documents.{$docType}"] = [
                'nullable',
                'file',
                'max:'.(int) config('verification.documents.max_kb', 5120),
            ];
        }

        $validated = $request->validate($rules);

        $documents = [];
        foreach ($docTypes as $docType) {
            $documents[$docType] = $request->file("documents.{$docType}");
        }

        $numbers = [];
        foreach ($numberTypes as $numType) {
            $numbers[$numType] = (string) data_get($validated, "numbers.{$numType}", '');
        }

        $textFields = [];
        foreach (array_keys($matrix['text_fields'] ?? []) as $name) {
            $textFields[$name] = (string) $request->input("text_fields.{$name}", '');
        }

        $this->verificationService->submit(
            $user,
            $documents,
            $numbers,
            $textFields,
            (string) ($validated['type'] ?? VerificationSubmission::TYPE_INITIAL),
            $proposedIdentity,
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Pengajuan verifikasi berhasil dikirim.']);

        return to_route('verification.pending');
    }

    public function document(Request $request, VerificationSubmission $submission, VerificationDocument $document): StreamedResponse
    {
        $user = $request->user();
        abort_unless($submission->user_id === $user->id, 403);
        abort_unless($document->verification_submission_id === $submission->id, 404);
        abort_if(! $document->file_path, 404);

        $disk = (string) config('verification.documents.disk', 'local');
        abort_unless(Storage::disk($disk)->exists($document->file_path), 404);

        return Storage::disk($disk)->download($document->file_path, $document->original_name ?: basename($document->file_path), [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
