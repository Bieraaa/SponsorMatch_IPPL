<?php

namespace App\Http\Controllers;

use App\Enums\AccountStatus;
use App\Enums\VerificationStatus;
use App\Http\Requests\Company\UpdateCompanyProfileRequest;
use App\Http\Requests\StoreReportRequest;
use App\Models\Campaign;
use App\Models\CompanyProfile;
use App\Models\IdentityNumber;
use App\Models\Kategori;
use App\Models\Proposal;
use App\Models\Review;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Services\CampaignInsightService;
use App\Services\CompanyPresenter;
use App\Services\ReportService;
use App\Services\SubscriptionService;
use App\Services\VerificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Profil perusahaan.
 *
 * - `show`  : halaman publik (bagi pengguna login) berisi tab Profil dan
 *             Campaign aktif.
 * - `edit`  : formulir profil milik perusahaan yang sedang login.
 * - `update`: simpan profil + logo + minat kategori.
 *
 * Profil WAJIB ada agar perusahaan bisa muncul di rekomendasi, tetapi
 * campaign tetap opsional.
 */
class CompanyProfileController extends Controller
{
    /**
     * Detail perusahaan untuk EO (dan perusahaan itu sendiri).
     */
    public function show(Request $request, int $company): Response
    {
        $companyUser = User::query()
            ->where('role', 'sponsor')
            ->with(['companyProfile.categories'])
            ->findOrFail($company);

        // Profil non-visible hanya boleh dibuka pemilik akun sendiri/admin.
        abort_unless($companyUser->canBeViewedBy($request->user()), 404);

        $profile = $companyUser->companyProfile;

        $activeCampaignModels = Campaign::query()
            ->where('idUser', $companyUser->id)
            ->active()
            ->with('kategori')
            ->orderByDesc('periodStart')
            ->get();

        $viewerForCampaign = $request->user();
        if ($viewerForCampaign !== null && $viewerForCampaign->isEventOrganizer()) {
            $insightService = app(CampaignInsightService::class);
            foreach ($activeCampaignModels as $activeCampaign) {
                $insightService->recordView($activeCampaign, $viewerForCampaign);
            }
        }

        $campaigns = $activeCampaignModels
            ->map(fn (Campaign $campaign) => CompanyPresenter::campaign($campaign))
            ->values();

        /*
         * Rating perusahaan selalu mengikuti ulasan yang benar-benar
         * diterima. `users.rating` hanya cadangan untuk akun lama yang
         * belum memiliki baris ulasan.
         */
        $reviewsQuery = Review::query()
            ->where('to_user_id', $companyUser->id)
            ->with(['fromUser.companyProfile', 'fromUser.eoProfile', 'tracking.proposal']);

        $summary = $companyUser->reviewSummary();
        $reviewCount = $summary['count'];

        $rating = $summary['average']
            ?? ($companyUser->rating !== null ? (float) $companyUser->rating : 0.0);

        $reviews = $reviewsQuery
            ->orderByDesc('createdAt')
            ->orderByDesc('idRiviews')
            ->get()
            ->map(function (Review $review): array {
                $reviewer = $review->fromUser;

                return [
                    'id' => (int) $review->idRiviews,
                    'rating' => (int) $review->rating,
                    'comment' => $review->comment,
                    'created_at' => $review->createdAt?->toIso8601String(),
                    'reviewer_name' => $reviewer?->name ?? 'Akun tidak tersedia',
                    'reviewer_avatar' => $reviewer?->avatar,
                    'reviewer_role' => $reviewer?->isCompany() ? 'Perusahaan' : ($reviewer !== null ? 'Event Organizer' : null),
                    'event_title' => $review->tracking?->proposal?->title,
                ];
            })
            ->values()
            ->all();

        $viewer = $request->user();
        $isSelf = $viewer !== null && (int) $viewer->id === (int) $companyUser->id;
        $reviewTrackingId = $this->reviewableTrackingId($viewer, $companyUser);

        $companyName = $profile?->companyName ?? $companyUser->name;

        $eventTypes = collect(explode(',', (string) $profile?->event_types))
            ->map(fn (string $type) => trim($type))
            ->filter()
            ->values()
            ->all();

        $hasInteraction = $viewer !== null
            && ! $isSelf
            && $viewer->isEventOrganizer()
            && TrackingPipeline::query()
                ->where('company_user_id', $companyUser->id)
                ->whereHas('proposal', fn ($p) => $p->where('idUser', $viewer->id))
                ->exists();
        $canViewContact = $isSelf || ($viewer?->isAdmin() ?? false) || $hasInteraction;

        return Inertia::render('companies/Show', [
            'company' => [
                'id' => (int) $companyUser->id,
                'name' => $companyName,
                'company_name' => $companyName,
                'is_premium' => app(SubscriptionService::class)->isPremium($companyUser),
                'logo_url' => $profile?->logoUrl(),
                'industry' => $profile?->industry,
                'description' => $profile?->description,
                'website' => $profile?->website,
                'funding_min' => $profile?->sponsorship_min,
                'funding_max' => $profile?->sponsorship_max,
                'sponsorship_min' => $profile?->sponsorship_min,
                'sponsorship_max' => $profile?->sponsorship_max,
                'event_types' => $eventTypes,
                'target_audience' => $profile?->target_audience,
                'categories' => $profile
                    ? $profile->categories
                        ->map(fn (Kategori $kategori) => [
                            'id' => (int) $kategori->idKategori,
                            'name' => $kategori->name,
                        ])
                        ->values()
                        ->all()
                    : [],
                'rating' => $rating,
                'review_count' => $reviewCount,
                'rating_breakdown' => $summary['breakdown'],
                'can_view_contact' => $canViewContact,
                'contact_email' => $canViewContact ? $companyUser->email : null,
                'contact_phone' => $canViewContact ? $companyUser->nomor_telepon : null,
                'email' => $canViewContact ? $companyUser->email : null,
                'is_self' => $isSelf,
                'can_review' => $reviewTrackingId !== null,
                'review_tracking_id' => $reviewTrackingId,
                'can_report' => $viewer !== null && ! $isSelf,
            ],
            // Kebutuhan registrasi & verifikasi perusahaan HANYA dikirim saat
            // pemilik akun membuka profilnya sendiri. Untuk user lain: null.
            'ownerVerification' => $isSelf
                ? app(VerificationService::class)->ownerCompanyVerificationSummary($companyUser)
                : null,
            'campaigns' => $campaigns,
            'reviews' => $reviews,
            'proposals' => $viewer?->isEventOrganizer()
                ? Proposal::query()
                    ->where('idUser', $viewer->id)
                    ->with('kategori')
                    ->orderByDesc('idProposal')
                    ->get()
                    ->map(fn (Proposal $proposal) => [
                        'id' => (int) $proposal->idProposal,
                        'title' => $proposal->title,
                        'kategori' => $proposal->kategori?->name,
                        'status' => $proposal->status,
                        'budget_min' => (int) $proposal->budgetMin,
                        'budget_max' => (int) $proposal->budgetMax,
                    ])
                    ->values()
                    ->all()
                : [],
        ]);
    }

    /**
     * Profil perusahaan sudah digabung ke halaman Pengaturan Akun.
     *
     * Route lama tetap dipertahankan sebagai redirect agar tautan/bookmark
     * lama tidak menghasilkan 404.
     */
    public function edit(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isCompany(), 403, 'Halaman ini khusus akun perusahaan.');

        return to_route('profile.edit');
    }

    /**
     * Simpan profil perusahaan.
     */
    public function update(UpdateCompanyProfileRequest $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validated();

        $profile = CompanyProfile::query()->firstOrCreate(
            ['idUser' => $user->id],
            ['companyName' => $data['company_name']],
        );

        $profile->fill([
            'companyName' => $data['company_name'],
            'industry' => $data['industry'],
            'business_form' => array_key_exists('business_form', $data)
                ? $data['business_form']
                : $profile->business_form,
            'is_authorized_representative' => array_key_exists('is_authorized_representative', $data)
                ? $data['is_authorized_representative']
                : $profile->is_authorized_representative,
            'description' => $data['description'] ?? null,
            'website' => $data['website'] ?? null,
            'sponsorship_min' => $data['sponsorship_min'] ?? null,
            'sponsorship_max' => $data['sponsorship_max'] ?? null,
            'event_types' => $data['event_types'] ?? null,
            'target_audience' => $data['target_audience'] ?? null,
        ]);

        foreach (['nib', 'npwp'] as $identityField) {
            if (array_key_exists($identityField, $data) && filled($data[$identityField])) {
                $profile->{$identityField} = $data[$identityField];
            }
        }

        if ($request->hasFile('logo')) {
            $directory = config('sponsormatch.company_logo.directory', 'company-logos');
            $oldPath = $profile->getRawOriginal('logo_path');

            $path = $request->file('logo')->store($directory, 'public');

            if ($path === false) {
                return back()->withErrors(['logo' => 'Logo gagal disimpan. Silakan coba lagi.']);
            }

            $profile->logo_path = $path;

            if (filled($oldPath)) {
                Storage::disk('public')->delete($oldPath);
            }
        }

        $profile->save();

        // Sumber kanonik identity_numbers (opsi B) - sinkron saat field identitas ada.
        DB::transaction(function () use ($user, $profile, $data): void {
            $pairs = ['nib' => $profile->nib, 'npwp' => $profile->npwp];
            if (array_key_exists('nik', $data) && filled($data['nik'])) {
                $pairs['nik'] = $data['nik'];
            }

            foreach ($pairs as $type => $value) {
                if (! filled($value)) {
                    continue;
                }
                $hash = IdentityNumber::hashFor((string) $value);
                $existsOnOtherNonBanned = IdentityNumber::query()
                    ->where('type', $type)
                    ->where('number_hash', $hash)
                    ->where('user_id', '!=', $user->id)
                    ->whereHas('user', fn ($q) => $q->where('account_status', '!=', AccountStatus::Banned->value))
                    ->lockForUpdate()
                    ->exists();
                if ($existsOnOtherNonBanned) {
                    throw ValidationException::withMessages([
                        $type => 'Nomor identitas tidak dapat digunakan. Periksa kembali data yang dimasukkan.',
                    ]);
                }

                $user->identityNumbers()->updateOrCreate(
                    ['type' => $type],
                    [
                        'number_encrypted' => (string) $value,
                        'number_hash' => $hash,
                        'verified_at' => $user->verification_status === VerificationStatus::Verified
                            ? ($user->identityNumbers()->where('type', $type)->value('verified_at') ?? now())
                            : null,
                    ]
                );
            }
        });

        $profile->categories()->sync($data['categories'] ?? []);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Profil perusahaan berhasil disimpan.',
        ]);

        return to_route('profile.edit');
    }

    public function review(Request $request, int $company): RedirectResponse
    {
        $companyUser = User::query()->where('role', 'sponsor')->findOrFail($company);
        $viewer = $request->user();
        abort_unless($viewer !== null, 403);

        $trackingId = $this->reviewableTrackingId($viewer, $companyUser);
        if ($trackingId === null) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => 'Ulasan hanya bisa diberikan setelah ada kolaborasi selesai dengan perusahaan ini.',
            ]);

            return back();
        }

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($trackingId, $viewer, $companyUser, $validated): void {
            Review::create([
                'idTracking' => $trackingId,
                'from_user_id' => $viewer->id,
                'to_user_id' => $companyUser->id,
                'rating' => (int) $validated['rating'],
                'comment' => filled($validated['comment'] ?? null) ? trim((string) $validated['comment']) : null,
            ]);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Ulasan berhasil dikirim.']);

        return back();
    }

    public function report(StoreReportRequest $request, int $company, ReportService $reports): RedirectResponse
    {
        $companyUser = User::query()->where('role', 'sponsor')->findOrFail($company);
        $viewer = $request->user();
        abort_unless($viewer !== null && (int) $viewer->id !== (int) $companyUser->id, 403);

        $validated = $request->validated();

        $reports->submit(
            $viewer,
            $companyUser,
            (string) $validated['category'],
            (string) $validated['chronology'],
            $request->file('evidences', []),
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Laporan akun berhasil dikirim. Tim kami akan meninjaunya.',
        ]);

        return back();
    }

    /**
     * Catat kunjungan EO saat membuka detail campaign secara eksplisit (KF-5.4).
     */
    public function recordCampaignView(Request $request, Campaign $campaign): HttpResponse
    {
        $viewer = $request->user();
        abort_unless($viewer !== null, 403);
        abort_unless($campaign->isActive(), 404);

        app(CampaignInsightService::class)->recordView($campaign, $viewer);

        return response()->noContent();
    }

    private function reviewableTrackingId(?User $viewer, User $target): ?int
    {
        if ($viewer === null || (int) $viewer->id === (int) $target->id) {
            return null;
        }

        $query = TrackingPipeline::query()->where('stage', 'done');

        if ($viewer->isCompany() && $target->isEventOrganizer()) {
            $query->where('company_user_id', $viewer->id)
                ->whereHas('proposal', fn ($p) => $p->where('idUser', $target->id));
        } elseif ($viewer->isEventOrganizer() && $target->isCompany()) {
            $query->where('company_user_id', $target->id)
                ->whereHas('proposal', fn ($p) => $p->where('idUser', $viewer->id));
        } else {
            return null;
        }

        $tracking = $query
            ->whereDoesntHave('reviews', fn ($r) => $r->where('from_user_id', $viewer->id))
            ->orderByDesc('updatedAt')
            ->first();

        return $tracking?->idTracking;
    }
}
