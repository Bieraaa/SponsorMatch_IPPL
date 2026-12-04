<?php

namespace App\Http\Controllers;

use App\Models\Review;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Halaman ulasan milik pengguna yang sedang login.
 *
 * Halaman ini merangkum:
 *  - rating rata-rata dan sebaran bintang dari ulasan yang diterima;
 *  - semua ulasan yang diterima (bukan hanya 10 terbaru);
 *  - semua ulasan yang pernah ditulis pengguna.
 *
 * Ulasan yang diterima juga tetap tampil di profil publik akun
 * (`accounts.show` untuk EO, `companies.show` untuk perusahaan) sehingga
 * mitra lain dapat melihatnya.
 */
class ReviewController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        $received = $user->reviewsReceived()
            ->with([
                'fromUser.companyProfile',
                'fromUser.eoProfile',
                'tracking.proposal',
            ])
            ->orderByDesc('createdAt')
            ->orderByDesc('idRiviews')
            ->get();

        $written = $user->reviewsWritten()
            ->with([
                'toUser.companyProfile',
                'toUser.eoProfile',
                'tracking.proposal',
            ])
            ->orderByDesc('createdAt')
            ->orderByDesc('idRiviews')
            ->get();

        $summary = $user->reviewSummary();

        return Inertia::render('reviews/Index', [
            'summary' => [
                'rating' => $summary['average']
                    ?? ($user->rating !== null ? round((float) $user->rating, 1) : null),
                'review_count' => $summary['count'],
                'breakdown' => $summary['breakdown'],
            ],
            'received' => $received
                ->map(fn (Review $review): array => $this->present($review, true))
                ->values()
                ->all(),
            'written' => $written
                ->map(fn (Review $review): array => $this->present($review, false))
                ->values()
                ->all(),
            'publicProfileUrl' => $user->isCompany()
                ? route('companies.show', $user->id)
                : route('accounts.show', $user->id),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Review $review, bool $received): array
    {
        $counterpart = $received ? $review->fromUser : $review->toUser;
        $companyProfile = $counterpart?->companyProfile;

        $name = $counterpart?->isCompany()
            ? ($companyProfile?->companyName ?: $counterpart->name)
            : ($counterpart?->eoProfile?->eo_name ?: $counterpart?->name);

        return [
            'id' => (int) $review->idRiviews,
            'rating' => (int) $review->rating,
            'comment' => $review->comment,
            'created_at' => $review->createdAt->toIso8601String(),
            'counterpart_name' => $name ?? 'Akun tidak tersedia',
            'counterpart_avatar' => $counterpart?->avatar,
            'counterpart_role' => $counterpart?->isCompany()
                ? 'Perusahaan'
                : ($counterpart !== null ? 'Event Organizer' : null),
            'counterpart_url' => $counterpart === null
                ? null
                : ($counterpart->isCompany()
                    ? route('companies.show', $counterpart->id)
                    : route('accounts.show', $counterpart->id)),
            'event_title' => $review->tracking?->proposal?->title,
        ];
    }
}
