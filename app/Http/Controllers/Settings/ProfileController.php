<?php

namespace App\Http\Controllers\Settings;

use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\CompanyProfile;
use App\Models\Kategori;
use App\Models\Review;
use App\Models\User;
use App\Services\CompanyPresenter;
use App\Services\VerificationService;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        $photo = config('sponsormatch.profile_photo');
        $user = $request->user();

        $reviews = $user->reviewsReceived()
            ->with([
                'fromUser.companyProfile',
                'fromUser.eoProfile',
                'tracking.proposal',
            ])
            ->orderByDesc('createdAt')
            ->orderByDesc('idRiviews')
            ->get();

        $summary = $user->reviewSummary();
        $reviewCount = $summary['count'];
        $averageRating = $summary['average'];

        // `users.rating` hanya cadangan untuk akun lama yang belum punya
        // baris ulasan; angka dari ulasan selalu diutamakan.
        $rating = $averageRating
            ?? ($user->rating !== null ? round((float) $user->rating, 1) : null);

        $reviewItems = $reviews->map(function (Review $review): array {
            $reviewer = $review->fromUser;

            return [
                'id' => $review->idRiviews,
                'rating' => $review->rating,
                'comment' => $review->comment,
                'createdAt' => $review->createdAt?->toIso8601String(),
                'reviewerName' => $reviewer?->companyName
                    ?: ($reviewer?->name ?? 'Akun tidak tersedia'),
                'reviewerAvatar' => $reviewer?->avatar,
                'reviewerRole' => $reviewer?->isCompany()
                    ? 'Perusahaan'
                    : ($reviewer !== null ? 'Event Organizer' : null),
                'eventTitle' => $review->tracking?->proposal?->title,
            ];
        })->values();

        /*
         * Profil perusahaan digabung ke halaman ini (bukan halaman terpisah).
         * Hanya akun perusahaan yang menerima props tambahan ini.
         */
        $companyProfile = null;
        $companyCategories = [];
        $companyLogoConfig = null;

        if ($user->isCompany()) {
            $profile = CompanyProfile::query()
                ->where('idUser', $user->id)
                ->with('categories')
                ->first();

            $logo = config('sponsormatch.company_logo');

            $companyProfile = CompanyPresenter::profile($profile);
            $companyCategories = Kategori::query()
                ->orderBy('name')
                ->get()
                ->map(fn (Kategori $kategori) => [
                    'id' => (int) $kategori->idKategori,
                    'name' => $kategori->name,
                    'description' => $kategori->deskripsiKategori,
                ])
                ->values()
                ->all();
            $companyLogoConfig = [
                'max_kb' => $logo['max_kb'],
                'extensions' => $logo['extensions'],
            ];
        }

        return Inertia::render('profile/Index', [
            'mustVerifyEmail' => $user instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
            // Field identitas (nama penanggung jawab & nama perusahaan)
            // dikunci saat verified/pending, tetap bisa diubah saat
            // unsubmitted/revision/rejected.
            'identityLocked' => in_array(
                $user->verification_status,
                [VerificationStatus::Verified, VerificationStatus::Pending],
                true,
            ),
            'verificationStatus' => [
                'value' => $user->verification_status?->value,
                'label' => $user->verification_status?->label(),
                'is_verified' => $user->isVerifiedAccount(),
            ],
            // Data registrasi & kebutuhan verifikasi hanya dikirim ke halaman
            // pengaturan milik pemilik akun sendiri (perusahaan maupun EO).
            'companyVerification' => $user->isCompany()
                ? app(VerificationService::class)->ownerCompanyVerificationSummary($user)
                : null,
            'ownerVerification' => $user->isCompany()
                ? app(VerificationService::class)->ownerCompanyVerificationSummary($user)
                : ($user->isEventOrganizer()
                    ? app(VerificationService::class)->ownerEoVerificationSummary($user)
                    : null),
            'companyProfile' => $companyProfile,
            'companyCategories' => $companyCategories,
            'companyLogoConfig' => $companyLogoConfig,
            'profilePhoto' => [
                'maxSizeKb' => $photo['max_kb'],
                'extensions' => $photo['extensions'],
                'mimetypes' => $photo['mimetypes'],
            ],
            'ratingSummary' => [
                'rating' => $rating,
                'average' => $averageRating,
                'reviewCount' => $reviewCount,
                'breakdown' => $summary['breakdown'],
            ],
            'reviews' => $reviewItems,
            'publicProfileUrl' => $user->isCompany()
                ? route('companies.show', $user->id)
                : route('accounts.show', $user->id),
            'activeCollaborationCount' => $user->activeCollaborationCount(),
            'activeCampaignCount' => $user->activeCampaignCount(),
            'activeProposalCount' => $user->activeProposalCount(),
        ]);
    }

    /**
     * Update the authenticated user's profile.
     *
     * Akun SELALU diambil dari `$request->user()`, tidak pernah dari input
     * klien. Hanya `name`, `nomor_telepon`, dan `avatar` yang bisa berubah;
     * email, role, status subscription, token, dan isActive tidak pernah
     * disentuh di sini.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();
        $validated = $request->validated();
        $avatarFile = $request->file('avatar');

        // Path mentah (bukan URL hasil accessor) — dipakai untuk menghapus
        // file lama dari storage setelah penyimpanan baru berhasil.
        $oldAvatarPath = $user->getRawOriginal('avatar');
        $newAvatarPath = null;

        // `avatar` bukan kolom user biasa; field EO milik eo_profiles.
        $user->fill(Arr::except($validated, ['avatar', 'eo_name', 'eo_type', 'business_form', 'is_authorized_representative']));

        if ($avatarFile !== null) {
            $directory = config('sponsormatch.profile_photo.directory', 'avatars')
                .'/'.$user->getKey();
            $disk = config('sponsormatch.profile_photo.disk', 'public');

            $newAvatarPath = $avatarFile->store($directory, $disk);

            if ($newAvatarPath === false) {
                throw ValidationException::withMessages([
                    'avatar' => 'Foto gagal disimpan. Silakan coba lagi.',
                ]);
            }

            $user->avatar = $newAvatarPath;
        }

        try {
            $user->save();

            if ($user->isEventOrganizer()) {
                $eoPayload = [];
                foreach (['eo_name', 'eo_type', 'business_form'] as $field) {
                    if (array_key_exists($field, $validated)) {
                        $eoPayload[$field] = is_string($validated[$field]) ? trim($validated[$field]) : $validated[$field];
                    }
                }
                if (array_key_exists('is_authorized_representative', $validated)) {
                    $eoPayload['is_authorized_representative'] = $validated['is_authorized_representative'];
                }
                if ($eoPayload !== []) {
                    $user->eoProfile()->updateOrCreate(['idUser' => $user->id], $eoPayload);
                }
            }
        } catch (Throwable $e) {
            // Jangan tinggalkan file yatim kalau penyimpanan DB gagal.
            if ($newAvatarPath !== null) {
                $this->deleteAvatarFile($newAvatarPath, $user->getKey());
            }

            throw $e;
        }

        // Baru setelah foto baru tersimpan permanen, foto lama dibersihkan.
        if ($newAvatarPath !== null && $oldAvatarPath !== null && $oldAvatarPath !== $newAvatarPath) {
            $this->deleteAvatarFile($oldAvatarPath);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profil berhasil diperbarui.')]);

        return to_route('profile.edit');
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(ProfileDeleteRequest $request): RedirectResponse
    {
        $user = $request->user();

        // Kerja sama yang berjalan maupun campaign/proposal aktif harus diselesaikan
        // atau dinonaktifkan terlebih dahulu sebelum akun bisa dihapus.
        $blockers = $user->accountDeletionBlockers();
        if ($blockers['message'] !== null) {
            throw ValidationException::withMessages([
                'account' => $blockers['message'],
            ]);
        }

        Auth::logout();

        // SOFT DELETE: baris user tetap ada (beserta foto & riwayat kerja
        // sama), tetapi tidak bisa login dan tidak muncul pada query biasa.
        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }

    /**
     * Hapus file foto profil dari disk `public` dengan aman.
     *
     * Aturan:
     *  - hanya path relatif di dalam folder foto profil aplikasi;
     *  - file TIDAK dihapus kalau masih direferensikan akun lain;
     *  - nilai kosong / URL eksternal (mis. avatar Google) diabaikan.
     */
    private function deleteAvatarFile(?string $path, ?int $exceptUserId = null): void
    {
        if (blank($path)) {
            return;
        }

        $directory = config('sponsormatch.profile_photo.directory', 'avatars');

        // Jangan pernah menyentuh file di luar folder foto profil.
        if (! str_starts_with($path, $directory.'/')) {
            return;
        }

        $stillUsed = User::query()
            ->where('avatar', $path)
            ->when($exceptUserId !== null, fn ($query) => $query->whereKeyNot($exceptUserId))
            ->exists();

        if ($stillUsed) {
            return;
        }

        Storage::disk(config('sponsormatch.profile_photo.disk', 'public'))->delete($path);
    }
}
