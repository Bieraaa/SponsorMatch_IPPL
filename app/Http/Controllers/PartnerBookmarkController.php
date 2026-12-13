<?php

namespace App\Http\Controllers;

use App\Models\PartnerBookmark;
use App\Models\User;
use App\Services\SubscriptionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Halaman & aksi "Mitra Tersimpan" (KF-3.5).
 *
 * Aturan bisnis:
 *  - Menambah bookmark baru wajib akun Premium (dicek di backend → HTTP 403).
 *  - Setelah Premium berakhir, bookmark lama tetap tersimpan, bisa dilihat,
 *    dan bisa dihapus, tetapi tidak bisa menambah bookmark baru.
 *  - Tidak boleh menandai diri sendiri, akun admin, atau akun non-aktif/tersuspensi.
 */
class PartnerBookmarkController extends Controller
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user !== null, 403);

        $isPremium = $this->subscriptions->isPremium($user);

        $rows = PartnerBookmark::query()
            ->where('user_id', $user->id)
            ->with(['target.companyProfile.categories', 'target.eoProfile'])
            ->orderByDesc('created_at')
            ->get();

        $bookmarks = [];

        foreach ($rows as $bookmark) {
            $target = $bookmark->target;

            if ($target === null) {
                continue;
            }

            $isCompany = $target->isCompany();
            $companyProfile = $target->companyProfile;
            $eoProfile = $target->eoProfile;

            $name = $isCompany
                ? ($companyProfile?->companyName ?: $target->name)
                : ($eoProfile?->eo_name ?: $target->name);

            $isAvailable = ! $target->trashed() && $target->isVisibleAccount() && $target->hasActiveAccount();

            $bookmarks[] = [
                'id' => (int) $bookmark->id,
                'target_user_id' => (int) $target->id,
                'name' => $name,
                'role_label' => $isCompany ? 'Perusahaan' : 'Event Organizer',
                'subtitle' => $isCompany
                    ? ($companyProfile?->industry ?: 'Perusahaan sponsor')
                    : ($eoProfile?->eo_field ?: 'Event Organizer'),
                'avatar_url' => $isCompany ? $companyProfile?->logoUrl() : $target->avatar,
                'is_premium' => $isAvailable && $this->subscriptions->isPremium($target),
                'is_available' => $isAvailable,
                'profile_url' => $isAvailable
                    ? ($isCompany ? route('companies.show', $target->id) : route('accounts.show', $target->id))
                    : null,
                'note' => $bookmark->note,
                'saved_at' => $bookmark->created_at?->toIso8601String(),
            ];
        }

        return Inertia::render('bookmarks/Index', [
            'bookmarks' => $bookmarks,
            'can_add_bookmark' => $isPremium,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user !== null, 403);

        // Gerbang Premium ditegakkan di backend (bukan hanya disembunyikan di UI).
        abort_unless(
            $this->subscriptions->isPremium($user),
            403,
            'Fitur bookmark mitra potensial hanya tersedia untuk akun Premium.',
        );

        $validated = $request->validate([
            'target_user_id' => ['required', 'integer', 'exists:users,id'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'target_user_id.required' => 'Mitra tujuan wajib dipilih.',
            'target_user_id.exists' => 'Akun mitra tidak ditemukan.',
            'note.max' => 'Catatan maksimal 500 karakter.',
        ]);

        $target = User::query()
            ->withTrashed()
            ->find((int) $validated['target_user_id']);

        if ($target === null) {
            throw ValidationException::withMessages([
                'target_user_id' => 'Akun mitra tidak ditemukan.',
            ]);
        }

        if ((int) $target->id === (int) $user->id) {
            throw ValidationException::withMessages([
                'target_user_id' => 'Kamu tidak dapat menyimpan akun sendiri sebagai mitra.',
            ]);
        }

        if ($target->isAdmin()) {
            throw ValidationException::withMessages([
                'target_user_id' => 'Akun admin tidak dapat disimpan sebagai mitra.',
            ]);
        }

        if ($target->trashed() || ! $target->hasActiveAccount() || ! $target->isVisibleAccount()) {
            throw ValidationException::withMessages([
                'target_user_id' => 'Akun mitra sedang tidak aktif atau tersuspensi sehingga tidak dapat disimpan.',
            ]);
        }

        if (! ($target->isCompany() || $target->isEventOrganizer())) {
            throw ValidationException::withMessages([
                'target_user_id' => 'Akun tujuan tidak dapat disimpan sebagai mitra.',
            ]);
        }

        $note = isset($validated['note']) && trim((string) $validated['note']) !== ''
            ? trim((string) $validated['note'])
            : null;

        PartnerBookmark::query()->updateOrCreate(
            [
                'user_id' => $user->id,
                'target_user_id' => $target->id,
            ],
            [
                'note' => $note,
            ],
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Mitra disimpan ke daftar Mitra Tersimpan.',
        ]);

        return back();
    }

    public function update(Request $request, PartnerBookmark $bookmark): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user !== null && (int) $bookmark->user_id === (int) $user->id, 403);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'note.max' => 'Catatan maksimal 500 karakter.',
        ]);

        $note = isset($validated['note']) && trim((string) $validated['note']) !== ''
            ? trim((string) $validated['note'])
            : null;

        $bookmark->update(['note' => $note]);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Catatan mitra diperbarui.',
        ]);

        return back();
    }

    public function destroy(Request $request, int $targetUserId): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user !== null, 403);

        PartnerBookmark::query()
            ->where('user_id', $user->id)
            ->where('target_user_id', $targetUserId)
            ->delete();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Mitra dihapus dari daftar tersimpan.',
        ]);

        return back();
    }
}
