<?php

namespace App\Http\Controllers;

use App\Models\Campaign;
use App\Models\Proposal;
use App\Models\SponsorMatch;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Services\CompanyPresenter;
use App\Services\RecommendationRankingService;
use App\Services\RecommendationScoringService;
use App\Services\SponsorMatchingService;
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

        $items = $proposal !== null ? $this->buildItems($proposal) : collect();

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
                ]),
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
            'recommendation_status' => $recommendationStatus,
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
    private function buildItems(Proposal $proposal): Collection
    {
        $matches = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_EO_TO_COMPANY)
            ->where('idProposal', $proposal->idProposal)
            ->get();

        if ($matches->isEmpty()) {
            return collect();
        }

        // Urutan dalam pita seri memakai benih stabil yang sama saat generate.
        $ordered = $this->ranking->rank($matches->map(fn (SponsorMatch $match): array => [
            'idMatches' => (int) $match->idMatches,
            'company_id' => (int) $match->company_user_id,
            'score' => (int) $match->score,
        ])->all());
        $byId = $matches->keyBy('idMatches');
        $matches = collect(array_column($ordered, 'idMatches'))
            ->map(fn (int $id) => $byId->get($id))
            ->filter()
            ->values();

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

        return $matches
            ->map(function (SponsorMatch $match) use ($proposal, $companies, $campaigns, $sentTo): ?array {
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
                    'description' => $profile->description,
                    'rating' => $company->rating,
                    'score' => (int) $match->score,
                    'level' => $this->scoring->level((int) $match->score),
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
}
