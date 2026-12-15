<?php

namespace App\Http\Controllers;

use App\Models\VerificationDocument;
use App\Models\VerificationSubmission;
use App\Services\VerificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class VerificationController extends Controller
{
    public function __construct(private readonly VerificationService $verificationService) {}

    public function show(Request $request): RedirectResponse
    {
        $user = $request->user();

        if ($user->isAdmin()) {
            return to_route('admin.dashboard');
        }

        // Alur verifikasi disatukan di halaman Profil agar user tidak berpindah
        // ke halaman terpisah; route lama tetap dipertahankan sebagai redirect.
        return redirect()->to(route('profile.edit').'#verifikasi-akun');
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

        return redirect()->to(route('profile.edit').'#verifikasi-akun');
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
