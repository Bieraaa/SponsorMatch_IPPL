<?php

namespace App\Http\Controllers;

use App\Models\SavedFilter;
use App\Models\User;
use App\Services\SavedFilterService;
use App\Services\SubscriptionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pencarian akun pada topbar.
 *
 * Endpoint ini dipakai search bar global untuk mencari akun Event Organizer
 * maupun Perusahaan. Selain nama/email akun, pencarian ikut membaca data
 * profil:
 *  - perusahaan : nama badan usaha, industri, target audiens, kategori
 *  - EO         : nama organisasi dan bidang
 *
 * Saat query kosong (search bar baru dibuka), endpoint mengembalikan daftar
 * akun aktif sebagai saran awal supaya dropdown tidak terlihat kosong.
 */
class SearchController extends Controller
{
    private const DEFAULT_LIMIT = 8;

    private const MAX_LIMIT = 20;

    public function index(Request $request): JsonResponse
    {
        $viewer = $request->user();
        $isPremium = $viewer !== null && app(SubscriptionService::class)->isPremium($viewer);
        $filterService = app(SavedFilterService::class);
        $savedFilterId = (int) $request->query('saved_filter', 0);
        $advanced = [];

        if ($savedFilterId > 0) {
            abort_unless(
                $isPremium,
                403,
                'Filter tersimpan hanya dapat digunakan oleh akun Premium.',
            );

            $preset = SavedFilter::query()
                ->where('user_id', $viewer->id)
                ->where('context', SavedFilter::CONTEXT_SEARCH)
                ->findOrFail($savedFilterId);

            $advanced = $filterService->sanitizeQuery(SavedFilter::CONTEXT_SEARCH, $preset->filters);
        } elseif ($isPremium) {
            $advanced = $filterService->sanitizeQuery(SavedFilter::CONTEXT_SEARCH, $request->query());
        }

        $qRaw = $advanced['q'] ?? $request->query('q', '');
        $q = trim(is_scalar($qRaw) ? (string) $qRaw : '');
        $q = mb_substr($q, 0, 100);
        $limit = (int) $request->query('limit', self::DEFAULT_LIMIT);
        $limit = max(1, min($limit, self::MAX_LIMIT));

        $query = User::query()
            // Hanya akun terverifikasi + aktif + berperan publik.
            ->visible()
            ->with(['companyProfile.categories', 'eoProfile'])
            ->withCount('reviewsReceived')
            ->withAvg('reviewsReceived as reviews_avg_rating', 'rating');

        if ($q !== '') {
            $this->applySearch($query, $q);

            // Akun yang namanya diawali kata kunci tampil lebih dulu.
            $query->orderByRaw(
                'CASE WHEN name LIKE ? OR email LIKE ? THEN 0 ELSE 1 END',
                [$q.'%', $q.'%'],
            );
        }

        if ($advanced !== []) {
            if (isset($advanced['role'])) {
                $query->where('role', (string) $advanced['role']);
            }
            if (isset($advanced['category_id'])) {
                $catId = (int) $advanced['category_id'];
                $query->whereHas('companyProfile.categories', fn (Builder $c) => $c->where('kategori.idKategori', $catId));
            }
            if (isset($advanced['industry'])) {
                $like = '%'.(string) $advanced['industry'].'%';
                $query->whereHas('companyProfile', fn (Builder $p) => $p->where('industry', 'like', $like));
            }
            if (isset($advanced['audience'])) {
                $like = '%'.(string) $advanced['audience'].'%';
                $query->whereHas('companyProfile', fn (Builder $p) => $p->where('target_audience', 'like', $like));
            }
        }

        $results = $query
            // Ulasan nyata diutamakan; nilai `users.rating` hanya cadangan.
            ->orderByRaw('COALESCE(reviews_avg_rating, rating) DESC')
            ->orderBy('name')
            ->limit($limit)
            ->get()
            ->map(fn (User $user): array => $this->present($user, $request))
            ->values();

        return response()->json([
            'query' => $q,
            'count' => $results->count(),
            'results' => $results,
        ]);
    }

    /**
     * Filter akun berdasarkan nama/email akun dan data profilnya.
     *
     * @param  Builder<User>  $query
     */
    private function applySearch(Builder $query, string $q): void
    {
        $like = '%'.$q.'%';

        $query->where(function (Builder $query) use ($like): void {
            $query->where('name', 'like', $like)
                ->orWhere('email', 'like', $like)
                ->orWhere('nomor_telepon', 'like', $like)
                ->orWhereHas('companyProfile', function (Builder $profile) use ($like): void {
                    $profile->where('companyName', 'like', $like)
                        ->orWhere('industry', 'like', $like)
                        ->orWhere('target_audience', 'like', $like)
                        ->orWhere('description', 'like', $like)
                        ->orWhereHas('categories', fn (Builder $category) => $category->where('name', 'like', $like));
                })
                ->orWhereHas('eoProfile', function (Builder $profile) use ($like): void {
                    $profile->where('eo_name', 'like', $like)
                        ->orWhere('eo_field', 'like', $like);
                });
        });
    }

    /**
     * Bentuk data yang aman dikirim ke dropdown search.
     *
     * @return array<string, mixed>
     */
    private function present(User $user, Request $request): array
    {
        $isCompany = $user->isCompany();
        $company = $user->companyProfile;
        $eo = $user->eoProfile;

        $displayName = $isCompany
            ? ($company?->companyName ?: $user->name)
            : ($eo?->eo_name ?: $user->name);

        $subtitle = $isCompany
            ? ($company?->industry ?: 'Perusahaan sponsor')
            : ($eo?->eo_field ?: 'Event Organizer');

        $reviewCount = (int) ($user->reviews_received_count ?? 0);
        $reviewAverage = $user->reviews_avg_rating !== null
            ? round((float) $user->reviews_avg_rating, 1)
            : null;
        $rating = $reviewAverage
            ?? ($user->rating !== null ? round((float) $user->rating, 1) : 0.0);

        return [
            'id' => (int) $user->id,
            'name' => $displayName,
            'account_name' => $user->name,
            'email' => $user->email,
            'role' => $user->role?->value,
            'role_label' => $user->role?->label() ?? 'Akun',
            'subtitle' => $subtitle,
            'industry' => $company?->industry,
            'location' => $company?->target_audience,
            'rating' => $rating,
            'review_count' => $reviewCount,
            'avatar_url' => $user->avatar,
            'logo_url' => $company?->logoUrl(),
            'is_self' => (int) $request->user()?->id === (int) $user->id,
            'url' => $isCompany
                ? route('companies.show', $user->id)
                : route('accounts.show', $user->id),
        ];
    }
}
