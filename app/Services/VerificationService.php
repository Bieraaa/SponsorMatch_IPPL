<?php

namespace App\Services;

use App\Enums\AccountStatus;
use App\Enums\VerificationStatus;
use App\Models\AccountSanction;
use App\Models\IdentityNumber;
use App\Models\User;
use App\Models\VerificationAccessLog;
use App\Models\VerificationDocument;
use App\Models\VerificationSubmission;
use App\Notifications\VerificationResultNotification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class VerificationService
{
    public function __construct(private readonly AccountStatusService $accountStatusService) {}

    /**
     * @return array<string, mixed>
     */
    public function matrixFor(User $user, ?array $proposed = null): array
    {
        $key = $this->matrixKeyFor($user, $proposed);
        $matrix = config("verification.matrix.{$key}", config('verification.matrix.sponsor', []));
        $matrix = is_array($matrix) ? $matrix : [];
        $matrix['numbers'] = array_values($matrix['numbers'] ?? []);
        $matrix['text_fields'] = is_array($matrix['text_fields'] ?? null) ? $matrix['text_fields'] : [];
        $matrix['documents'] = is_array($matrix['documents'] ?? null) ? $matrix['documents'] : [];

        return $matrix;
    }

    public function matrixKeyFor(User $user, ?array $proposed = null): string
    {
        if ($user->isCompany()) {
            return 'sponsor';
        }

        $eoType = $proposed['eo_type'] ?? $user->eoProfile?->eo_type;
        $eoType = is_string($eoType) && trim($eoType) !== '' ? trim($eoType) : null;

        return match ($eoType) {
            'organisasi' => 'eo_organisasi',
            'badan_usaha' => 'eo_badan_usaha',
            'individu' => 'eo_individu',
            default => throw ValidationException::withMessages([
                'eo_type' => 'Pilih tipe EO (individu/organisasi/badan usaha) sebelum mengajukan verifikasi.',
            ]),
        };
    }

    public function isAuthorizedRepresentative(User $user, ?array $proposed = null): bool
    {
        $value = $proposed['is_authorized_representative']
            ?? ($user->isCompany()
                ? $user->companyProfile?->is_authorized_representative
                : $user->eoProfile?->is_authorized_representative);

        // null diperlakukan sebagai false
        return $value === null ? false : (bool) $value;
    }

    private function businessForm(User $user, ?array $proposed = null): ?string
    {
        $value = $proposed['business_form']
            ?? ($user->isCompany()
                ? $user->companyProfile?->business_form
                : $user->eoProfile?->business_form);

        return is_string($value) && trim($value) !== '' ? strtolower(trim($value)) : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function documentRequirements(User $user, ?array $proposed = null): array
    {
        $matrix = $this->matrixFor($user, $proposed);
        $requirements = [];
        foreach (($matrix['documents'] ?? []) as $type => $meta) {
            $meta = is_array($meta) ? $meta : [];
            $requirements[] = [
                'type' => (string) $type,
                'label' => (string) ($meta['label'] ?? $type),
                'required' => $this->isDocumentRequired($user, $meta, $proposed),
            ];
        }

        return $requirements;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function textFieldRequirements(User $user, ?array $proposed = null): array
    {
        $out = [];
        foreach (($this->matrixFor($user, $proposed)['text_fields'] ?? []) as $name => $meta) {
            $meta = is_array($meta) ? $meta : [];
            $out[] = [
                'name' => (string) $name,
                'label' => (string) ($meta['label'] ?? $name),
                'required' => (bool) ($meta['required'] ?? false),
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>|null  $proposed
     */
    private function isDocumentRequired(User $user, array $meta, ?array $proposed = null): bool
    {
        if ((bool) ($meta['required'] ?? false)) {
            return true;
        }
        $requiredIf = $meta['required_if'] ?? null;
        if (! is_array($requiredIf)) {
            return false;
        }

        $field = $requiredIf['field'] ?? null;
        if ($field === 'is_authorized_representative') {
            $isAuth = $this->isAuthorizedRepresentative($user, $proposed);
            if (($requiredIf['false_or_null'] ?? false) === true) {
                return $isAuth === false;
            }

            return array_key_exists('equals', $requiredIf) ? $isAuth === (bool) $requiredIf['equals'] : false;
        }

        if ($field === 'business_form') {
            $form = $this->businessForm($user, $proposed);
            if (is_array($requiredIf['in'] ?? null)) {
                $in = array_map(fn ($v) => strtolower(trim((string) $v)), $requiredIf['in']);

                return $form !== null && in_array($form, $in, true);
            }

            if (array_key_exists('equals', $requiredIf)) {
                return $form === strtolower(trim((string) $requiredIf['equals']));
            }
        }

        return false;
    }

    public function latestSubmission(User $user): ?VerificationSubmission
    {
        return VerificationSubmission::query()
            ->where('user_id', $user->id)
            ->with(['documents', 'reviewer'])
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @param  array<string, UploadedFile|null>  $documents
     * @param  array<string, string|null>  $numbers
     * @param  array<string, string|null>  $textFields
     * @param  array<string, mixed>  $proposedIdentity
     */
    public function submit(User $user, array $documents, array $numbers, array $textFields = [], string $type = VerificationSubmission::TYPE_INITIAL, array $proposedIdentity = []): VerificationSubmission
    {
        if ($user->isAdmin()) {
            throw ValidationException::withMessages(['verification' => 'Admin tidak mengajukan verifikasi.']);
        }

        $type = $type === VerificationSubmission::TYPE_CHANGE ? VerificationSubmission::TYPE_CHANGE : VerificationSubmission::TYPE_INITIAL;

        if ($type === VerificationSubmission::TYPE_CHANGE && $user->verification_status !== VerificationStatus::Verified) {
            throw ValidationException::withMessages(['verification' => 'Pengajuan perubahan data hanya untuk akun terverifikasi.']);
        }

        if ($type !== VerificationSubmission::TYPE_CHANGE && $user->verification_status === VerificationStatus::Pending) {
            throw ValidationException::withMessages(['verification' => 'Pengajuan verifikasi sedang diperiksa.']);
        }

        if ($type !== VerificationSubmission::TYPE_CHANGE && $user->verification_status === VerificationStatus::Verified) {
            throw ValidationException::withMessages(['verification' => 'Akun sudah terverifikasi.']);
        }

        $proposed = $this->normalizeProposedIdentity($user, $proposedIdentity, $numbers, $type);
        $matrix = $this->matrixFor($user, $proposed);
        $docMatrix = $matrix['documents'] ?? [];
        $numberTypes = array_values($matrix['numbers'] ?? []);
        $textReqs = $matrix['text_fields'] ?? [];

        $this->validateNumbers($numberTypes, $numbers);
        $this->validateTextFields($textReqs, $textFields);
        $this->validateDocuments($docMatrix, $documents, $user, $proposed);

        return DB::transaction(function () use ($user, $documents, $numbers, $textFields, $type, $docMatrix, $proposed): VerificationSubmission {
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($type === VerificationSubmission::TYPE_CHANGE) {
                $activeChange = VerificationSubmission::query()
                    ->where('user_id', $lockedUser->id)
                    ->where('type', VerificationSubmission::TYPE_CHANGE)
                    ->whereIn('status', [VerificationSubmission::STATUS_PENDING, VerificationSubmission::STATUS_REVISION])
                    ->lockForUpdate()
                    ->exists();
                if ($activeChange) {
                    throw ValidationException::withMessages(['verification' => 'Masih ada pengajuan perubahan data yang aktif.']);
                }
            } else {
                $this->enforceRejectionLimits($lockedUser);
            }

            $this->assertIdentityNumbersAvailable($lockedUser, $numbers);

            $latest = VerificationSubmission::query()->where('user_id', $lockedUser->id)->lockForUpdate()->orderByDesc('id')->first();
            $version = ((int) ($latest?->version ?? 0)) + 1;

            $submission = VerificationSubmission::create([
                'user_id' => $lockedUser->id,
                'type' => $type,
                'status' => VerificationSubmission::STATUS_PENDING,
                'version' => $version,
                'submitted_at' => now(),
                'payload' => [
                    'numbers' => $this->normalizeNumbers($numbers),
                    'text_fields' => $this->normalizeTextFields($textFields),
                    'proposed_identity' => $proposed,
                ],
            ]);

            foreach ($docMatrix as $docType => $meta) {
                $file = $documents[$docType] ?? null;
                if ($file instanceof UploadedFile) {
                    $this->storeDocument($submission, (string) $docType, $file, $version);
                }
            }

            // Nomor identitas: initial/revisi memutakhirkan kanonik (belum verified);
            // change TIDAK mengubah data aktif sampai disetujui.
            if ($type !== VerificationSubmission::TYPE_CHANGE) {
                foreach ($this->normalizeNumbers($numbers) as $numType => $value) {
                    if ($value === '') {
                        continue;
                    }
                    $this->upsertIdentityNumber($lockedUser, $numType, $value, null);
                }
            }

            $fromStatus = $lockedUser->verification_status?->value;
            if ($type !== VerificationSubmission::TYPE_CHANGE) {
                $lockedUser->forceFill(['verification_status' => VerificationStatus::Pending])->save();
            }

            $lockedUser->verificationHistories()->create([
                'from_status' => $fromStatus,
                'to_status' => $lockedUser->fresh()->verification_status?->value ?? $fromStatus,
                'actor_id' => null,
                'note' => $type === VerificationSubmission::TYPE_CHANGE
                    ? 'Pengajuan perubahan data verifikasi dikirim.'
                    : 'Pengajuan verifikasi dikirim.',
            ]);

            return $submission->load('documents');
        });
    }

    private function enforceRejectionLimits(User $user): void
    {
        $lastRejected = VerificationSubmission::query()
            ->where('user_id', $user->id)
            ->where('type', VerificationSubmission::TYPE_INITIAL)
            ->where('status', VerificationSubmission::STATUS_REJECTED)
            ->orderByDesc('id')
            ->first();

        if ($lastRejected) {
            $waitDays = (int) config('verification.rejected_wait_days', 7);
            $rejectedAt = $lastRejected->reviewed_at ?? $lastRejected->updated_at ?? $lastRejected->created_at;
            if ($rejectedAt && $rejectedAt->gt(now()->subDays($waitDays))) {
                throw ValidationException::withMessages([
                    'verification' => "Pengajuan dapat dikirim kembali setelah {$waitDays} hari sejak penolakan terakhir.",
                ]);
            }

            $max = (int) config('verification.max_rejections', 3);
            $rejections = VerificationSubmission::query()
                ->where('user_id', $user->id)
                ->where('type', VerificationSubmission::TYPE_INITIAL)
                ->where('status', VerificationSubmission::STATUS_REJECTED)
                ->count();
            if ($rejections >= $max) {
                throw ValidationException::withMessages([
                    'verification' => 'Batas pengajuan ditolak telah tercapai. Hubungi admin untuk peninjauan manual.',
                ]);
            }
        }
    }

    /**
     * @param  array<string, string|null>  $numbers
     */
    private function assertIdentityNumbersAvailable(User $user, array $numbers): void
    {
        foreach ($this->normalizeNumbers($numbers) as $type => $value) {
            if ($value === '' || ! in_array($type, ['nib', 'npwp', 'nik'], true)) {
                continue;
            }
            $hash = IdentityNumber::hashFor($value);

            $existsOnOtherNonBanned = IdentityNumber::query()
                ->where('type', $type)
                ->where('number_hash', $hash)
                ->where('user_id', '!=', $user->id)
                ->whereHas('user', fn ($q) => $q->where('account_status', '!=', AccountStatus::Banned->value))
                ->lockForUpdate()
                ->exists();

            if ($existsOnOtherNonBanned) {
                throw ValidationException::withMessages([
                    "numbers.{$type}" => 'Nomor identitas tidak dapat digunakan. Periksa kembali data yang dimasukkan.',
                ]);
            }

            // Kecocokan dengan ban admin aktif: jangan bocorkan alasan; catat untuk admin.
            $bannedMatch = AccountSanction::query()
                ->adminBans()
                ->inForce()
                ->whereHas('user.identityNumbers', fn ($q) => $q->where('type', $type)->where('number_hash', $hash))
                ->exists();
            if ($bannedMatch) {
                // Simpan flag di payload nanti lewat caller? Kita simpan di session flash internal - sederhana: log.
                request()->attributes->set('verification_identity_banned_match_'.$type, true);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $docMatrix
     * @param  array<string, UploadedFile|null>  $documents
     * @param  array<string, mixed>|null  $proposed
     */
    private function validateDocuments(array $docMatrix, array $documents, User $user, ?array $proposed = null): void
    {
        $maxKb = (int) config('verification.documents.max_kb', 5120);
        $allowedMimes = (array) config('verification.documents.mimetypes', []);
        $allowedExt = (array) config('verification.documents.extensions', []);

        foreach ($docMatrix as $docType => $meta) {
            $meta = is_array($meta) ? $meta : [];
            $required = $this->isDocumentRequired($user, $meta, $proposed);
            $file = $documents[$docType] ?? null;

            if (! $file instanceof UploadedFile) {
                if ($required) {
                    throw ValidationException::withMessages(["documents.{$docType}" => 'Dokumen wajib diunggah.']);
                }

                continue;
            }

            if ($file->getSize() > $maxKb * 1024) {
                throw ValidationException::withMessages(["documents.{$docType}" => 'Ukuran dokumen melebihi batas.']);
            }
            $ext = strtolower((string) $file->getClientOriginalExtension());
            if ($allowedExt !== [] && ! in_array($ext, $allowedExt, true)) {
                throw ValidationException::withMessages(["documents.{$docType}" => 'Format dokumen tidak didukung.']);
            }
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $realMime = $finfo->file($file->getRealPath()) ?: '';
            if ($allowedMimes !== [] && ! in_array($realMime, $allowedMimes, true)) {
                throw ValidationException::withMessages(["documents.{$docType}" => 'Isi file tidak sesuai format yang diizinkan.']);
            }
        }
    }

    /**
     * @param  array<int, string>  $numberTypes
     * @param  array<string, string|null>  $numbers
     */
    private function validateNumbers(array $numberTypes, array $numbers): void
    {
        foreach ($numberTypes as $type) {
            $value = trim((string) ($numbers[$type] ?? ''));
            if ($value === '') {
                throw ValidationException::withMessages(["numbers.{$type}" => 'Nomor identitas wajib diisi.']);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $textReqs
     * @param  array<string, string|null>  $textFields
     */
    private function validateTextFields(array $textReqs, array $textFields): void
    {
        foreach ($textReqs as $name => $meta) {
            $meta = is_array($meta) ? $meta : [];
            if (! ($meta['required'] ?? false)) {
                continue;
            }
            $value = trim((string) ($textFields[$name] ?? ''));
            if ($value === '') {
                throw ValidationException::withMessages(["text_fields.{$name}" => 'Field ini wajib diisi.']);
            }
        }
    }

    /**
     * @param  array<string, string|null>  $numbers
     * @return array<string, string>
     */
    private function normalizeNumbers(array $numbers): array
    {
        $out = [];
        foreach ($numbers as $type => $value) {
            $out[(string) $type] = trim((string) ($value ?? ''));
        }

        return $out;
    }

    /**
     * @param  array<string, string|null>  $textFields
     * @return array<string, string>
     */
    private function normalizeTextFields(array $textFields): array
    {
        $out = [];
        foreach ($textFields as $name => $value) {
            $out[(string) $name] = trim((string) ($value ?? ''));
        }

        return $out;
    }

    private function storeDocument(VerificationSubmission $submission, string $docType, UploadedFile $file, int $version): VerificationDocument
    {
        $disk = (string) config('verification.documents.disk', 'local');
        $dir = trim((string) config('verification.documents.directory', 'verification-documents'), '/');
        $ext = strtolower((string) $file->getClientOriginalExtension());
        $filename = Str::uuid()->toString().($ext !== '' ? ".{$ext}" : '');
        $path = $file->storeAs(
            "{$dir}/{$submission->user_id}/{$submission->id}",
            $filename,
            $disk
        );

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $realMime = $finfo->file($file->getRealPath()) ?: $file->getClientMimeType();

        return VerificationDocument::create([
            'verification_submission_id' => $submission->id,
            'document_type' => $docType,
            'file_path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $realMime,
            'file_size' => $file->getSize(),
            'version' => $version,
            'review_status' => VerificationDocument::STATUS_PENDING,
        ]);
    }

    public function logAccess(User $admin, User $target, string $action, ?VerificationSubmission $submission = null, ?VerificationDocument $document = null, array $metadata = []): void
    {
        VerificationAccessLog::create([
            'admin_user_id' => $admin->id,
            'target_user_id' => $target->id,
            'verification_submission_id' => $submission?->id,
            'verification_document_id' => $document?->id,
            'action' => $action,
            'metadata' => $metadata,
        ]);
    }

    public function review(User $admin, VerificationSubmission $submission, string $decision, ?string $note = null, array $documentStatuses = []): VerificationSubmission
    {
        $allowed = ['approve', 'revision', 'reject'];
        if (! in_array($decision, $allowed, true)) {
            throw ValidationException::withMessages(['decision' => 'Keputusan tidak valid.']);
        }

        if (in_array($decision, ['revision', 'reject'], true) && trim((string) $note) === '') {
            throw ValidationException::withMessages(['note' => 'Alasan wajib diisi untuk revisi/tolak.']);
        }

        return DB::transaction(function () use ($admin, $submission, $decision, $note, $documentStatuses): VerificationSubmission {
            $submission = VerificationSubmission::query()->whereKey($submission->id)->lockForUpdate()->with(['documents', 'user'])->firstOrFail();
            $user = $submission->user;

            foreach ($submission->documents as $doc) {
                $status = $documentStatuses[$doc->id] ?? $documentStatuses[(string) $doc->id] ?? null;
                if (is_string($status) && in_array($status, [VerificationDocument::STATUS_APPROVED, VerificationDocument::STATUS_REVISION, VerificationDocument::STATUS_REJECTED, VerificationDocument::STATUS_PENDING], true)) {
                    $doc->forceFill(['review_status' => $status, 'review_note' => $note])->save();
                }
            }

            $submission->load('documents');
            if ($decision === 'approve') {
                $this->assertApprovable($user, $submission);
            }

            $statusMap = [
                'approve' => [VerificationSubmission::STATUS_APPROVED, VerificationStatus::Verified],
                'revision' => [VerificationSubmission::STATUS_REVISION, VerificationStatus::Revision],
                'reject' => [VerificationSubmission::STATUS_REJECTED, VerificationStatus::Rejected],
            ];
            [$submissionStatus, $userStatus] = $statusMap[$decision];

            $submission->forceFill([
                'status' => $submissionStatus,
                'reviewed_at' => now(),
                'reviewed_by' => $admin->id,
                'review_note' => $note,
                'rejection_reason' => $decision === 'reject' ? $note : null,
            ])->save();

            $fromStatus = $user->verification_status?->value;
            if ($submission->type === VerificationSubmission::TYPE_CHANGE) {
                // status user tetap verified saat pending/review; pada approve tetap verified, pada reject/revisi tetap verified.
                $user->forceFill(['verification_status' => VerificationStatus::Verified])->save();
            } else {
                $user->forceFill(['verification_status' => $userStatus])->save();
            }

            $user->verificationHistories()->create([
                'from_status' => $fromStatus,
                'to_status' => $user->fresh()->verification_status?->value,
                'actor_id' => $admin->id,
                'note' => $note,
            ]);

            if ($decision === 'approve') {
                $this->applyApprovedSubmission($user, $submission);
            }

            $result = match ($decision) {
                'approve' => 'approved',
                'revision' => 'revision',
                'reject' => 'rejected',
                default => null,
            };
            if ($result !== null) {
                $user->notify(new VerificationResultNotification($result));
            }

            return $submission->refresh()->load('documents', 'reviewer');
        });
    }

    private function assertApprovable(User $user, VerificationSubmission $submission): void
    {
        $proposed = is_array($submission->payload['proposed_identity'] ?? null) ? $submission->payload['proposed_identity'] : null;
        $requirements = $this->documentRequirements($user, $proposed);
        foreach ($requirements as $req) {
            if (! ($req['required'] ?? false)) {
                continue;
            }
            $doc = $submission->documents->firstWhere('document_type', $req['type']);
            if (! $doc || $doc->review_status !== VerificationDocument::STATUS_APPROVED) {
                throw ValidationException::withMessages([
                    'decision' => "Dokumen wajib '{$req['label']}' belum disetujui.",
                ]);
            }
        }
    }

    private function applyApprovedSubmission(User $user, VerificationSubmission $submission): void
    {
        $numbers = $this->normalizeNumbers((array) data_get($submission->payload, 'numbers', []));
        foreach ($numbers as $type => $value) {
            if ($value === '') {
                continue;
            }
            $this->upsertIdentityNumber($user, $type, $value, now());
            if ($user->isCompany() && in_array($type, [IdentityNumber::TYPE_NIB, IdentityNumber::TYPE_NPWP], true)) {
                $profile = $user->companyProfile;
                if ($profile) {
                    $profile->forceFill([$type => $value])->save();
                }
            }
        }

        $proposed = is_array($submission->payload['proposed_identity'] ?? null) ? $submission->payload['proposed_identity'] : [];
        $this->applyProposedIdentity($user, $proposed);

        $user->forceFill([
            'verification_status' => VerificationStatus::Verified,
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $proposed
     */
    private function applyProposedIdentity(User $user, array $proposed): void
    {
        if ($proposed === []) {
            return;
        }

        $name = trim((string) ($proposed['name'] ?? ''));
        if ($name !== '') {
            $user->forceFill(['name' => $name])->save();
        }

        if ($user->isCompany()) {
            $profile = $user->companyProfile;
            if ($profile) {
                $updates = [];
                if (array_key_exists('company_name', $proposed) && $proposed['company_name'] !== null) {
                    $updates['companyName'] = $proposed['company_name'];
                }
                if (array_key_exists('business_form', $proposed)) {
                    $updates['business_form'] = $proposed['business_form'];
                }
                if (array_key_exists('is_authorized_representative', $proposed)) {
                    $v = $proposed['is_authorized_representative'];
                    $updates['is_authorized_representative'] = $v === null ? false : (bool) $v;
                }
                if ($updates !== []) {
                    $profile->forceFill($updates)->save();
                }
            }

            return;
        }

        $profile = $user->eoProfile;
        if ($profile) {
            $updates = [];
            foreach (['eo_name' => 'eo_name', 'eo_type' => 'eo_type', 'business_form' => 'business_form'] as $key => $col) {
                if (array_key_exists($key, $proposed)) {
                    $updates[$col] = $proposed[$key];
                }
            }
            if (array_key_exists('is_authorized_representative', $proposed)) {
                $v = $proposed['is_authorized_representative'];
                $updates['is_authorized_representative'] = $v === null ? false : (bool) $v;
            }
            if ($updates !== []) {
                $profile->forceFill($updates)->save();
            }
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, string|null>  $numbers
     * @return array<string, mixed>
     */
    private function normalizeProposedIdentity(User $user, array $input, array $numbers, string $type): array
    {
        $str = function ($v): ?string {
            if ($v === null) {
                return null;
            }
            $s = trim((string) $v);

            return $s === '' ? null : $s;
        };
        $boolOrNull = function ($v): ?bool {
            if ($v === null || $v === '') {
                return null;
            }
            if (is_bool($v)) {
                return $v;
            }
            if ($v === 1 || $v === '1' || $v === 'true') {
                return true;
            }
            if ($v === 0 || $v === '0' || $v === 'false') {
                return false;
            }

            return null;
        };

        $normalizedNumbers = $this->normalizeNumbers($numbers);
        $proposed = [
            'name' => $str($input['name'] ?? null) ?? $user->name,
            'is_authorized_representative' => $boolOrNull($input['is_authorized_representative'] ?? null),
        ];

        if ($proposed['is_authorized_representative'] === null) {
            $proposed['is_authorized_representative'] = $user->isCompany()
                ? $user->companyProfile?->is_authorized_representative
                : $user->eoProfile?->is_authorized_representative;
        }
        // 6c/5c: null diperlakukan sebagai false
        if ($proposed['is_authorized_representative'] === null) {
            $proposed['is_authorized_representative'] = false;
        }

        if ($user->isCompany()) {
            $proposed['company_name'] = $str($input['company_name'] ?? null) ?? $user->companyProfile?->companyName;
            $bf = $str($input['business_form'] ?? null) ?? $user->companyProfile?->business_form;
            $proposed['business_form'] = $bf ? strtolower($bf) : null;
        } else {
            $proposed['eo_name'] = $str($input['eo_name'] ?? null) ?? $user->eoProfile?->eo_name;
            $proposed['eo_type'] = $str($input['eo_type'] ?? null) ?? $user->eoProfile?->eo_type;
            $bf = $str($input['business_form'] ?? null) ?? $user->eoProfile?->business_form;
            $proposed['business_form'] = $bf ? strtolower($bf) : null;

            // 6c/5a: EO baru wajib memilih eo_type sebelum Ajukan
            if ($proposed['eo_type'] === null || trim((string) $proposed['eo_type']) === '') {
                throw ValidationException::withMessages(['eo_type' => 'Pilih tipe EO (individu/organisasi/badan usaha) sebelum mengajukan verifikasi.']);
            }
            if ($proposed['eo_type'] === 'badan_usaha' && ($proposed['business_form'] === null || $proposed['business_form'] === '')) {
                throw ValidationException::withMessages(['business_form' => 'Pilih bentuk badan usaha EO sebelum mengajukan verifikasi.']);
            }
        }

        foreach (['nik', 'nib', 'npwp'] as $nt) {
            if (array_key_exists($nt, $normalizedNumbers)) {
                $proposed[$nt] = $normalizedNumbers[$nt];
            }
        }

        return $proposed;
    }

    private function upsertIdentityNumber(User $user, string $type, string $value, $verifiedAt): IdentityNumber
    {
        $hash = IdentityNumber::hashFor($value);
        $uniqueHash = $this->uniqueHashFor($user, $type, $hash);

        return $user->identityNumbers()->updateOrCreate(
            ['type' => $type],
            [
                'number_encrypted' => $value,
                'number_hash' => $hash,
                'unique_hash' => $uniqueHash,
                'verified_at' => $verifiedAt,
            ]
        );
    }

    private function uniqueHashFor(User $user, string $type, string $hash): ?string
    {
        // 6c/3: NIK tidak di-unique-kan lintas akun; akun banned tidak memegang klaim unique.
        if ($type === IdentityNumber::TYPE_NIK) {
            return null;
        }
        if (! in_array($type, [IdentityNumber::TYPE_NIB, IdentityNumber::TYPE_NPWP], true)) {
            return null;
        }
        if ($user->account_status === AccountStatus::Banned) {
            return null;
        }

        return $hash;
    }
}
