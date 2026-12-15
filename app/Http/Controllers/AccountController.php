<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreReportRequest;
use App\Models\FollowUpMute;
use App\Models\Review;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Services\ReportService;
use App\Services\SubscriptionService;
use App\Services\VerificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Profil akun publik yang dibuka dari hasil pencarian.
 *
 * Profil perusahaan sudah punya halaman khusus (`companies.show`), jadi akun
 * perusahaan diarahkan ke sana. Halaman ini menjadi profil publik untuk akun
 * Event Organizer: identitas organisasi, rating, dan ulasan yang diterima.
 */
class AccountController extends Controller
{
    public function show(Request $request, User $user): Response|RedirectResponse
    {
        abort_unless(
            $user->isCompany() || $user->isEventOrganizer(),
            404,
        );

        // Profil non-visible hanya boleh dibuka pemilik akun sendiri/admin.
        abort_unless($user->canBeViewedBy($request->user()), 404);

        if ($user->isCompany()) {
            return redirect()->route('companies.show', $user->id);
        }

        $user->loadMissing('eoProfile');

        $reviewsQuery = Review::query()
            ->where('to_user_id', $user->id)
            ->with(['fromUser.companyProfile', 'fromUser.eoProfile', 'tracking.proposal']);

        $summary = $user->reviewSummary();
        $reviewCount = $summary['count'];
        $rating = $summary['average']
            ?? ($user->rating !== null ? round((float) $user->rating, 1) : 0.0);

        $reviews = $reviewsQuery
            ->orderByDesc('createdAt')
            ->orderByDesc('idRiviews')
            ->get()
            ->map(function (Review $review): array {
                $reviewer = $review->fromUser;
                $reviewerProfile = $reviewer?->companyProfile;

                return [
                    'id' => (int) $review->idRiviews,
                    'rating' => (int) $review->rating,
                    'comment' => $review->comment,
                    'created_at' => $review->createdAt?->toIso8601String(),
                    'reviewer_name' => $reviewer?->isCompany()
                        ? ($reviewerProfile?->companyName ?: $reviewer->name)
                        : ($reviewer?->eoProfile?->eo_name ?: $reviewer?->name ?? 'Akun tidak tersedia'),
                    'reviewer_avatar' => $reviewer?->avatar,
                    'reviewer_role' => $reviewer?->isCompany()
                        ? 'Perusahaan'
                        : ($reviewer !== null ? 'Event Organizer' : null),
                    'event_title' => $review->tracking?->proposal?->title,
                ];
            })
            ->values()
            ->all();

        $profile = $user->eoProfile;

        $viewer = $request->user();
        $reviewTrackingId = $this->reviewableTrackingId($viewer, $user);
        $canMuteFollowUp = $viewer !== null
            && $viewer->isCompany()
            && (int) $viewer->id !== (int) $user->id;
        $isFollowUpMuted = $canMuteFollowUp && FollowUpMute::query()
            ->where('company_user_id', $viewer->id)
            ->where('eo_user_id', $user->id)
            ->exists();

        $isSelf = (int) $viewer?->id === (int) $user->id;
        $hasInteraction = $viewer !== null
            && ! $isSelf
            && $viewer->isCompany()
            && TrackingPipeline::query()
                ->where('company_user_id', $viewer->id)
                ->whereHas('proposal', fn ($p) => $p->where('idUser', $user->id))
                ->exists();
        $canViewContact = $isSelf || ($viewer?->isAdmin() ?? false) || $hasInteraction;

        return Inertia::render('accounts/Show', [
            'account' => [
                'id' => (int) $user->id,
                'name' => $profile?->eo_name ?: $user->name,
                'person_name' => $user->name,
                'role_label' => 'Event Organizer',
                'is_premium' => app(SubscriptionService::class)->isPremium($user),
                'can_mute_followup' => $canMuteFollowUp,
                'followup_muted' => $isFollowUpMuted,
                'field' => $profile?->eo_field,
                'can_view_contact' => $canViewContact,
                'email' => $canViewContact ? $user->email : null,
                'phone' => $canViewContact ? $user->nomor_telepon : null,
                'jabatan' => $user->jabatan,
                'avatar_url' => $user->avatar,
                'rating' => $rating,
                'review_count' => $reviewCount,
                'rating_breakdown' => $summary['breakdown'],
                'joined_at' => $user->created_at?->toIso8601String(),
                'is_self' => $isSelf,
                'can_review' => $reviewTrackingId !== null,
                'review_tracking_id' => $reviewTrackingId,
                'can_report' => $viewer !== null && ! $isSelf,
            ],
            'reviews' => $reviews,
            // Kebutuhan registrasi & verifikasi EO HANYA dikirim saat pemilik
            // akun membuka profilnya sendiri. Untuk user lain: selalu null.
            'ownerVerification' => $isSelf
                ? app(VerificationService::class)->ownerEoVerificationSummary($user)
                : null,
        ]);
    }

    public function review(Request $request, User $user): RedirectResponse
    {
        $viewer = $request->user();
        abort_unless($viewer !== null, 403);

        $trackingId = $this->reviewableTrackingId($viewer, $user);
        if ($trackingId === null) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => 'Ulasan hanya bisa diberikan setelah ada kolaborasi selesai dengan akun ini.',
            ]);

            return back();
        }

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($trackingId, $viewer, $user, $validated): void {
            Review::create([
                'idTracking' => $trackingId,
                'from_user_id' => $viewer->id,
                'to_user_id' => $user->id,
                'rating' => (int) $validated['rating'],
                'comment' => filled($validated['comment'] ?? null) ? trim((string) $validated['comment']) : null,
            ]);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Ulasan berhasil dikirim.']);

        return back();
    }

    public function report(StoreReportRequest $request, User $user, ReportService $reports): RedirectResponse
    {
        $viewer = $request->user();
        abort_unless($viewer !== null && (int) $viewer->id !== (int) $user->id, 403);

        $validated = $request->validated();

        $reports->submit(
            $viewer,
            $user,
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
