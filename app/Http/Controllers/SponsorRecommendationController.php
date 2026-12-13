<?php

namespace App\Http\Controllers;

use App\Models\Campaign;
use App\Models\Kategori;
use App\Models\PartnerBookmark;
use App\Models\Proposal;
use App\Models\SavedFilter;
use App\Models\SponsorMatch;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Services\CompanyPresenter;
use App\Services\RecommendationRankingService;
use App\Services\RecommendationScoringService;
use App\Services\SavedFilterService;
use App\Services\SponsorMatchingService;
use App\Services\SubscriptionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Halaman "Rekomendasi Sponsor" untuk Event Organizer.
 *
 * Alur:
 *   proposal EO → pre-filter (SponsorMatchingService) → skor aturan
 *   deterministik → simpan di `matches` → tampilkan 6 per halaman.
 *
 * Halaman TIDAK memuat seluruh hasil ke frontend: pagination dilakukan
 * di server (LengthAwarePaginator) dan hanya 6 kartu yang dikirim.
 */
class SponsorRecommendationController extends Controller
{
    public function __construct(
        private readonly SponsorMatchingService $matching,
        private readonly RecommendationScoringService $scoring,
        private readonly RecommendationRankingService $ranking,
        private readonly SubscriptionService $subscriptions,
        private readonly SavedFilterService $savedFilters,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        abort_unless($user->isEventOrganizer(), 403, 'Halaman ini khusus Event Organizer.');

        $proposals = Proposal::query()
            ->where('idUser', $user->id)
            ->whereNull('deleteAt')
            ->with('kategori')
            ->orderByDesc('idProposal')
            ->get();

        $proposalOptions = $proposals->map(fn (Proposal $proposal) => [
            'id' => (int) $proposal->idProposal,
            'title' => $proposal->title,
            'kategori' => $proposal->kategori?->name,
            'status' => $proposal->status,
            'budget_min' => (int) $proposal->budgetMin,
            'budget_max' => (int) $proposal->budgetMax,
        ])->values();

        $requestedId = (int) $request->query('proposal', 0);
        $proposal = $proposals->firstWhere('idProposal', $requestedId) ?? $proposals->first();

        $recommendationStatus = $proposal !== null
            ? $this->matching->ensure($proposal)
            : ['generated' => false, 'message' => null];

        $isPremium = $this->subscriptions->isPremium($user);
        $savedFilterId = (int) $request->query('saved_filter', 0);
        $activeFilters = [];
        $activeSavedFilterId = null;

        if ($savedFilterId > 0) {
            abort_unless(
                $isPremium,
                403,
                'Filter tersimpan hanya dapat digunakan oleh akun Premium.',
            );

            $preset = SavedFilter::query()
                ->where('user_id', $user->id)
                ->where('context', SavedFilter::CONTEXT_RECOMMENDATIONS_EO)
                ->findOrFail($savedFilterId);

            $activeFilters = $this->savedFilters->sanitizeQuery(
                SavedFilter::CONTEXT_RECOMMENDATIONS_EO,
                $preset->filters,
            );
            $activeSavedFilterId = (int) $preset->id;
        } elseif ($isPremium) {
            $activeFilters = $this->savedFilters->sanitizeQuery(
                SavedFilter::CONTEXT_RECOMMENDATIONS_EO,
                $request->query(),
            );
        }

        $allItems = $proposal !== null ? $this->buildItems($proposal, $user) : collect();
        $filteredItems = $activeFilters !== []
            ? $this->savedFilters->applyToEoRecommendations($allItems, $activeFilters)
            : $allItems;
        $limit = $this->subscriptions->recommendationLimit($user);
        $totalAvailable = $filteredItems->count();
        // KF-3.3: pemotongan di backend setelah pemeringkatan & slot eksplorasi AI
        // (posisi 4-5) ditempatkan agar slot eksplorasi tetap tampil untuk Reguler.
        $items = $filteredItems->take($limit)->values();

        $perPage = max(1, (int) config('sponsormatch.recommendations.per_page', 6));
        $page = max(1, (int) $request->query('page', 1));

        $paginator = new LengthAwarePaginator(
            $items->forPage($page, $perPage)->values(),
            $items->count(),
            $perPage,
            $page,
            [
                'path' => route('recommendations.index'),
                'query' => array_filter([
                    'proposal' => $proposal?->idProposal,
                    'saved_filter' => $activeSavedFilterId,
                    ...$activeFilters,
                ], static fn (mixed $v): bool => $v !== null && $v !== ''),
            ],
        );

        return Inertia::render('recommendations/Index', [
            'proposals' => $proposalOptions,
            'selectedProposalId' => $proposal?->idProposal,
            'recommendations' => [
                'data' => $paginator->items(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'recommendation_scope' => [
                'is_limited' => ! $isPremium,
                'limit' => $limit,
                'total_available' => $totalAvailable,
                'hidden_count' => max(0, $totalAvailable - $items->count()),
                'has_more_for_premium' => ! $isPremium && $totalAvailable > $items->count(),
            ],
            'recommendation_status' => $recommendationStatus,
            'saved_filters' => $this->savedFilters->listForUser($user, SavedFilter::CONTEXT_RECOMMENDATIONS_EO),
            'active_filters' => $activeFilters,
            'active_saved_filter_id' => $activeSavedFilterId,
            'advanced_filters_locked' => ! $isPremium,
            'filter_categories' => Kategori::query()
                ->orderBy('name')
                ->get(['idKategori', 'name'])
                ->map(fn (Kategori $k): array => ['id' => (int) $k->idKategori, 'name' => $k->name])
                ->values(),
        ]);
    }

    /**
     * Paksa analisis ulang (mis. setelah profil perusahaan diperbarui).
     */
    public function refresh(Request $request): RedirectResponse
    {
        $user = $request->user();

        abort_unless($user->isEventOrganizer(), 403);

        $validated = $request->validate([
            'proposal' => ['required', 'integer', 'exists:proposal,idProposal'],
        ]);

        $proposal = Proposal::query()
            ->where('idUser', $user->id)
            ->where('idProposal', $validated['proposal'])
            ->firstOrFail();

        $result = $this->matching->ensure($proposal, force: true);

        Inertia::flash('toast', [
            'type' => $result['generated'] ? 'success' : 'error',
            'message' => $result['generated']
                ? 'Rekomendasi berhasil dihitung ulang berdasarkan aturan pencocokan.'
                : ($result['message'] ?? 'Rekomendasi berhasil diperbarui.'),
        ]);

        return back();
    }

    /**
     * Susun kartu rekomendasi dari tabel `matches`.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function buildItems(Proposal $proposal, User $eo): Collection
    {
        $matches = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
            ->where('idProposal', $proposal->idProposal)
            ->get();

        if ($matches->isEmpty()) {
            return collect();
        }

        $aiRanking = (bool) config('recommendation_ai.ranking.enabled', false);

        // Urutan dalam pita seri memakai benih stabil yang sama saat generate.
        $ordered = $this->ranking->rank($matches->map(fn (SponsorMatch $match): array => [
            'idMatches' => (int) $match->idMatches,
            'company_id' => (int) $match->company_user_id,
            'score' => $aiRanking && $match->hasUsableAiResult()
                ? (int) $match->ai_final_score
                : (int) $match->score,
        ])->all());
        $byId = $matches->keyBy('idMatches');
        $matches = collect(array_column($ordered, 'idMatches'))
            ->map(fn (int $id) => $byId->get($id))
            ->filter()
            ->values();

        if ($aiRanking) {
            $matches = $this->applyAiExplorationPositions($matches);
        }

        $companies = User::query()
            ->visible()
            ->whereIn('id', $matches->pluck('company_user_id')->unique()->all())
            ->where('role', 'sponsor')
            ->with(['companyProfile.categories'])
            ->get()
            ->keyBy('id');

        $campaigns = Campaign::query()
            ->whereIn('idUser', $companies->keys()->all())
            ->active()
            ->with('kategori')
            ->orderByDesc('periodStart')
            ->get()
            ->groupBy('idUser');

        $sentTo = TrackingPipeline::query()
            ->where('idProposal', $proposal->idProposal)
            ->pluck('company_user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $bookmarkedIds = PartnerBookmark::query()
            ->where('user_id', $eo->id)
            ->whereIn('target_user_id', $companies->keys()->all())
            ->pluck('target_user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return $matches
            ->map(function (SponsorMatch $match) use ($proposal, $companies, $campaigns, $sentTo, $bookmarkedIds, $aiRanking): ?array {
                $company = $companies->get((int) $match->company_user_id);

                if (! $company || ! $company->companyProfile) {
                    return null;
                }

                $profile = $company->companyProfile;

                /** @var Collection<int, Campaign> $activeCampaigns */
                $activeCampaigns = $campaigns->get($company->id, collect());

                $campaign = $activeCampaigns->first(
                    fn (Campaign $item) => (int) $item->idCampaign === (int) $match->idCampaign,
                );

                $source = $campaign !== null ? 'campaign' : 'profile';
                $legacy = $match->isLegacy();
                $profileFallback = $source !== 'campaign' && $activeCampaigns->isEmpty();
                $explanation = $legacy
                    ? $match->maskedExplanation()
                    : [
                        'reason' => $match->reason,
                        'factors' => $this->scoring->calculatedFactors($match->factors ?? []),
                        'data_less' => $this->scoring->dataLessFromFactors($match->factors ?? []),
                        'explanation' => $this->scoring->explanationFromFactors($match->factors ?? []),
                        'event_scores' => $match->event_scores ?? [],
                        'partial_sponsorship' => $match->partial_sponsorship,
                        'legacy_explanation' => false,
                    ];

                $fundingMin = $profile->sponsorship_min ?? $campaign?->budgetMin;
                $fundingMax = $profile->sponsorship_max ?? $campaign?->budgetMax;

                $companyName = $profile->companyName ?? $company->name;

                return [
                    'company_id' => (int) $company->id,
                    'company_name' => $companyName,
                    'company_slug' => Str::slug($companyName),
                    'company_url' => route('companies.show', $company->id),
                    'logo_url' => $profile->logoUrl(),
                    'industry' => $profile->industry,
                    'target_audience' => $campaign !== null
                        ? ($campaign->target_audience ?? $profile->target_audience)
                        : $profile->target_audience,
                    'category_ids' => $profile->categories
                        ->pluck('idKategori')
                        ->merge($campaign !== null ? [$campaign->idKategori] : [])
                        ->filter()
                        ->map(fn ($id): int => (int) $id)
                        ->unique()
                        ->values()
                        ->all(),
                    'description' => $profile->description,
                    'rating' => $company->rating,
                    'score' => (int) $match->score,
                    'level' => $this->scoring->level((int) $match->score),
                    'ai_used' => $aiRanking && $match->hasUsableAiResult(),
                    'ai_label' => ($aiRanking && $match->hasUsableAiResult()) ? 'analisis AI, belum diverifikasi' : null,
                    'is_bookmarked' => in_array((int) $company->id, $bookmarkedIds, true),
                    'data_less' => $explanation['data_less'],
                    'source' => $source,
                    'source_label' => $source === 'campaign'
                        ? 'Berdasarkan Campaign'
                        : ($profileFallback ? 'Berdasarkan profil (lebih kasar)' : 'Berdasarkan Profil'),
                    'profile_fallback' => $profileFallback,
                    'funding_min' => $fundingMin,
                    'funding_max' => $fundingMax,
                    'reason' => $explanation['reason'],
                    'factors' => $explanation['factors'],
                    'explanation' => $explanation['explanation'],
                    'event_scores' => $explanation['event_scores'],
                    'partial_sponsorship' => $explanation['partial_sponsorship'],
                    'legacy_explanation' => $explanation['legacy_explanation'],
                    'slot_label' => $match->slot_label,
                    'campaign' => $campaign !== null
                        ? CompanyPresenter::campaign($campaign)
                        : null,
                    'campaign_options' => $activeCampaigns
                        ->map(fn (Campaign $item) => [
                            'id' => (int) $item->idCampaign,
                            'title' => $item->title,
                            'budget_min' => (int) $item->budgetMin,
                            'budget_max' => (int) $item->budgetMax,
                            'period_end' => $item->periodEnd?->toDateString(),
                        ])
                        ->values()
                        ->all(),
                    'active_campaign_count' => $activeCampaigns->count(),
                    'already_sent' => in_array((int) $company->id, $sentTo, true),
                    'proposal_id' => (int) $proposal->idProposal,
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * Tempatkan kandidat eksplorasi pada posisi 1-based yang dikonfigurasi
     * (default posisi 4-5) sebelum pemotongan kuota Reguler agar slot
     * eksplorasi tetap berfungsi untuk akun Reguler.
     *
     * @param  Collection<int, SponsorMatch>  $matches
     * @return Collection<int, SponsorMatch>
     */
    private function applyAiExplorationPositions(Collection $matches): Collection
    {
        $positions = array_values(array_filter(
            array_map(
                static fn (mixed $position): int => (int) $position,
                (array) config('recommendation_ai.exploration.positions', [4, 5]),
            ),
            static fn (int $position): bool => $position > 0,
        ));

        /** @var Collection<int, SponsorMatch> $exploration */
        $exploration = $matches
            ->filter(fn (SponsorMatch $match): bool => (bool) $match->ai_exploration && $match->hasUsableAiResult())
            ->sortBy(fn (SponsorMatch $match): int => (int) ($match->ai_list_position ?? 0))
            ->values();

        if ($exploration->isEmpty()) {
            return $matches;
        }

        $explorationIds = $exploration->pluck('idMatches')->all();
        $rest = $matches
            ->reject(fn (SponsorMatch $match): bool => in_array((int) $match->idMatches, $explorationIds, true))
            ->values();

        /** @var array<int, SponsorMatch> $result */
        $result = [];
        $cursor = 0;

        foreach ($exploration as $index => $row) {
            $position = $positions[$index] ?? (int) ($row->ai_list_position ?? 0);

            while ($position > 1 && count($result) < $position - 1 && $cursor < $rest->count()) {
                $next = $rest->get($cursor);
                if ($next instanceof SponsorMatch) {
                    $result[] = $next;
                }
                $cursor++;
            }

            $result[] = $row;
        }

        while ($cursor < $rest->count()) {
            $next = $rest->get($cursor);
            if ($next instanceof SponsorMatch) {
                $result[] = $next;
            }
            $cursor++;
        }

        return collect($result);
    }
}
