<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\CompanyProfile;
use App\Models\Proposal;
use App\Models\SponsorMatch;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Mesin rekomendasi sponsor (EO → perusahaan).
 *
 * ALUR
 * ----
 * 1. PRE-FILTER (Laravel): hanya akun visible, role sponsor, profil lengkap,
 *    dengan kategori dan/atau anggaran yang bersinggungan.
 * 2. SKOR: aturan deterministik di `config/recommendation.php`, dihitung oleh
 *    `RecommendationScoringService`. Tidak ada LLM/API eksternal.
 * 3. PENYIMPANAN: satu baris per proposal+perusahaan di `matches`.
 */
class SponsorMatchingService
{
    private const DIRECTION = SponsorMatch::DIRECTION_EO_TO_COMPANY;

    public function __construct(
        private readonly RecommendationScoringService $scoring,
        private readonly RecommendationRankingService $ranking,
    ) {}

    /**
     * @return array{generated: bool, message: string|null}
     */
    public function ensure(Proposal $proposal, bool $force = false): array
    {
        $proposal->loadMissing(['kategori', 'events']);

        $candidates = $this->candidates($proposal);

        if ($candidates->isEmpty()) {
            SponsorMatch::query()
                ->where('direction', self::DIRECTION)
                ->where('idProposal', $proposal->idProposal)
                ->delete();

            return [
                'generated' => false,
                'message' => 'Belum ada perusahaan yang lolos penyaringan untuk proposal ini.',
            ];
        }

        $hash = $this->inputHash($proposal, $candidates);

        if (! $force) {
            $existing = SponsorMatch::query()
                ->where('direction', self::DIRECTION)
                ->where('idProposal', $proposal->idProposal)
                ->get();

            if ($existing->isNotEmpty()
                && $existing->every(fn (SponsorMatch $match) => $match->input_hash === $hash)) {
                return ['generated' => true, 'message' => null];
            }
        }

        $results = $candidates
            ->map(fn (array $candidate) => $this->localResult($proposal, $candidate))
            ->values()
            ->all();
        $results = $this->ranking->rank($results);
        $results = $this->ranking->markColdStart(
            $results,
            SponsorMatch::DIRECTION_EO_TO_COMPANY,
        );

        $this->persist($proposal, $results, $hash);

        return ['generated' => true, 'message' => null];
    }

    /**
     * Hitung ulang SATU baris `matches` tanpa mengubah tabel lain.
     *
     * Dipakai `recommendations:recompute`: baris lama tetap dipertahankan
     * walau pasangannya sudah tidak lolos pre-filter, sehingga tidak ada
     * rekomendasi yang hilang saat administrator menghitung ulang.
     */
    public function recompute(SponsorMatch $match): bool
    {
        $proposal = Proposal::query()
            ->with(['kategori', 'events'])
            ->find($match->idProposal);

        $company = User::query()
            ->with([
                'companyProfile.categories',
                'campaigns' => fn ($query) => $query
                    ->active()
                    ->with('kategori')
                    ->orderByDesc('periodStart'),
            ])
            ->find($match->company_user_id);

        $profile = $company?->companyProfile;

        if (! $proposal instanceof Proposal || ! $company instanceof User || ! $profile instanceof CompanyProfile) {
            return false;
        }

        $activeCampaigns = $company->campaigns
            ->filter(fn (Campaign $campaign) => $campaign->isActive())
            ->values();
        $proposalKey = $this->scoring->normalizeCategory($proposal->kategori?->name);
        $campaign = $this->pickCampaign($proposal, $activeCampaigns, $proposalKey);

        $fundingMin = $profile->sponsorship_min ?? $campaign?->budgetMin;
        $fundingMax = $profile->sponsorship_max ?? $campaign?->budgetMax;

        if ($fundingMin === null && $fundingMax === null) {
            $fundingMin = $activeCampaigns->min('budgetMin');
            $fundingMax = $activeCampaigns->max('budgetMax');
        }

        $categories = $profile->categories
            ->pluck('name')
            ->map(fn ($name) => (string) $name)
            ->all();
        if ($campaign !== null) {
            if ($campaign->kategori?->name) {
                $categories[] = (string) $campaign->kategori->name;
            }
            foreach ((array) ($campaign->event_categories ?? []) as $eventCategory) {
                if (is_string($eventCategory) && trim($eventCategory) !== '') {
                    $categories[] = $eventCategory;
                }
            }
        }

        $categoryKeys = collect($categories)
            ->map(fn (string $name) => $this->scoring->normalizeCategory($name, true))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $candidate = [
            'company' => $company,
            'profile' => $profile,
            'categories' => $categoryKeys,
            'campaigns' => $activeCampaigns,
            'campaign' => $campaign,
            'active_campaign_count' => $activeCampaigns->count(),
            'funding_min' => $fundingMin,
            'funding_max' => $fundingMax,
            'category_fit' => false,
            'budget_fit' => false,
        ];
        $candidate['local'] = $this->localResult($proposal, $candidate);

        $match->update([
            'score' => $candidate['local']['score'],
            'reason' => $candidate['local']['reason'],
            'factors' => $candidate['local']['factors'],
            'source' => $candidate['local']['source'],
            'event_scores' => $candidate['local']['event_scores'],
            'partial_sponsorship' => $candidate['local']['partial_sponsorship'],
            'recomputed_at' => now(),
            'generateAt' => now(),
        ]);

        return true;
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function candidates(Proposal $proposal): Collection
    {
        $companies = User::query()
            ->visible()
            ->where('role', 'sponsor')
            ->whereHas('companyProfile')
            ->with([
                'companyProfile.categories',
                'campaigns' => fn ($query) => $query
                    ->active()
                    ->with('kategori')
                    ->orderByDesc('periodStart'),
            ])
            ->get();

        $proposalKey = $this->scoring->normalizeCategory($proposal->kategori?->name);

        $rows = $companies
            ->map(function (User $company) use ($proposal, $proposalKey): ?array {
                $profile = $company->companyProfile;

                if (! $profile instanceof CompanyProfile || ! $profile->isComplete()) {
                    return null;
                }

                $activeCampaigns = $company->campaigns
                    ->filter(fn (Campaign $campaign) => $campaign->isActive())
                    ->values();

                $campaign = $this->pickCampaign($proposal, $activeCampaigns, $proposalKey);

                $fundingMin = $profile->sponsorship_min ?? $campaign?->budgetMin;
                $fundingMax = $profile->sponsorship_max ?? $campaign?->budgetMax;

                if ($fundingMin === null && $fundingMax === null) {
                    $fundingMin = $activeCampaigns->min('budgetMin');
                    $fundingMax = $activeCampaigns->max('budgetMax');
                }

                $categories = $profile->categories
                    ->pluck('name')
                    ->map(fn ($name) => (string) $name)
                    ->all();
                foreach ($activeCampaigns as $activeCampaign) {
                    if ($activeCampaign->kategori?->name) {
                        $categories[] = (string) $activeCampaign->kategori->name;
                    }
                    foreach ((array) ($activeCampaign->event_categories ?? []) as $eventCategory) {
                        if (is_string($eventCategory) && trim($eventCategory) !== '') {
                            $categories[] = $eventCategory;
                        }
                    }
                }

                $categoryKeys = collect($categories)
                    ->map(fn (string $name) => $this->scoring->normalizeCategory($name, true))
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                $categoryFit = $proposalKey !== null
                    && in_array($proposalKey, $categoryKeys, true);
                $budgetFit = $this->budgetOverlaps(
                    (int) $proposal->budgetMin,
                    (int) $proposal->budgetMax,
                    $fundingMin,
                    $fundingMax,
                );

                $candidate = [
                    'company' => $company,
                    'profile' => $profile,
                    'categories' => $categoryKeys,
                    'campaigns' => $activeCampaigns,
                    'campaign' => $campaign,
                    'active_campaign_count' => $activeCampaigns->count(),
                    'funding_min' => $fundingMin,
                    'funding_max' => $fundingMax,
                    'category_fit' => $categoryFit,
                    'budget_fit' => $budgetFit,
                ];

                $candidate['local'] = $this->localResult($proposal, $candidate);

                return $candidate;
            })
            ->filter()
            ->values();

        $both = $rows->filter(fn (array $row) => $row['category_fit'] && $row['budget_fit']);
        $categoryOnly = $rows->filter(fn (array $row) => $row['category_fit']);
        $budgetOnly = $rows->filter(fn (array $row) => $row['budget_fit']);

        $pool = $both->isNotEmpty()
            ? $both
            : ($categoryOnly->isNotEmpty() ? $categoryOnly : $budgetOnly);

        if ($pool->isEmpty()) {
            return collect();
        }

        $limit = max(1, (int) config('recommendation.limits.max_candidates', 24));

        return $pool
            ->sort(function (array $left, array $right): int {
                $scoreCmp = (int) $right['local']['score'] <=> (int) $left['local']['score'];

                if ($scoreCmp !== 0) {
                    return $scoreCmp;
                }

                return strcmp((string) $left['local']['company_name'], (string) $right['local']['company_name']);
            })
            ->take($limit)
            ->values();
    }

    private function pickCampaign(Proposal $proposal, Collection $campaigns, ?string $proposalKey): ?Campaign
    {
        return $campaigns
            ->filter(function (Campaign $campaign) use ($proposalKey): bool {
                if ($proposalKey === null) {
                    return false;
                }

                $key = $this->scoring->normalizeCategory($campaign->kategori?->name, true);
                if ($key === $proposalKey) {
                    return true;
                }

                foreach ((array) ($campaign->event_categories ?? []) as $eventCategory) {
                    if ($this->scoring->normalizeCategory((string) $eventCategory, true) === $proposalKey) {
                        return true;
                    }
                }

                return false;
            })
            ->sortByDesc(fn (Campaign $campaign) => $this->budgetOverlaps(
                (int) $proposal->budgetMin,
                (int) $proposal->budgetMax,
                $campaign->budgetMin,
                $campaign->budgetMax,
            ) ? 1 : 0)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array{company_id: int, company_name: string, campaign_id: int|null, score: int, reason: string, factors: array<int, string>, source: string, event_scores: array<int, array<string, mixed>>, partial_sponsorship: string|null, slot_label: string|null}
     */
    private function localResult(Proposal $proposal, array $candidate): array
    {
        /** @var User $company */
        $company = $candidate['company'];
        /** @var CompanyProfile $profile */
        $profile = $candidate['profile'];
        /** @var Campaign|null $campaign */
        $campaign = $candidate['campaign'];

        $result = $this->scoring->score([
            'category' => $proposal->kategori?->name,
            'candidate_categories' => $candidate['categories'],
            'budget' => [
                'min' => $proposal->budgetMin,
                'max' => $proposal->budgetMax,
            ],
            'candidate_budget' => [
                'min' => $candidate['funding_min'],
                'max' => $candidate['funding_max'],
            ],
            'audience' => $proposal->target_audience,
            'candidate_audience' => $campaign?->target_audience ?? $profile->target_audience,
            'event_start' => $proposal->start_date?->toDateString(),
            'event_end' => $proposal->end_date?->toDateString(),
            'period_start' => $campaign?->periodStart?->toDateString(),
            'period_end' => $campaign?->periodEnd?->toDateString(),
            'location' => $proposal->location,
            'candidate_regions' => $campaign?->regions,
            'benefits' => $proposal->benefits,
            'candidate_benefits' => $campaign?->desired_benefits ?? $campaign?->benefits ?? $profile->description,
            'events' => $proposal->relationLoaded('events')
                ? $proposal->events->map(fn ($event): array => [
                    'id' => (int) $event->id,
                    'title' => (string) $event->title,
                    'type' => (string) $event->type,
                    'starts_at' => $event->starts_at?->toDateString(),
                    'ends_at' => $event->ends_at?->toDateString(),
                    'location' => $event->location,
                    'budget_needed' => $event->budget_needed,
                    'sponsor_benefits' => $event->sponsor_benefits,
                ])->all()
                : [],
        ]);

        $companyName = $profile->companyName ?? $company->name;

        return [
            'company_id' => (int) $company->id,
            'company_name' => (string) $companyName,
            'campaign_id' => $campaign?->idCampaign,
            'score' => $result['score'],
            'reason' => $result['reason'],
            'factors' => $result['factors'],
            'source' => $campaign !== null ? 'campaign' : 'profile',
            'event_scores' => $result['event_scores'],
            'partial_sponsorship' => $result['partial_sponsorship'],
            'slot_label' => null,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $results
     */
    private function persist(Proposal $proposal, array $results, string $hash): void
    {
        try {
            $keptCompanyIds = collect($results)
                ->pluck('company_id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            SponsorMatch::query()
                ->where('direction', self::DIRECTION)
                ->where('idProposal', $proposal->idProposal)
                ->when(
                    $keptCompanyIds !== [],
                    fn ($query) => $query->whereNotIn('company_user_id', $keptCompanyIds),
                )
                ->delete();

            $existingByCompany = SponsorMatch::query()
                ->where('direction', self::DIRECTION)
                ->where('idProposal', $proposal->idProposal)
                ->get()
                ->keyBy('company_user_id');

            foreach ($results as $result) {
                try {
                    /** @var SponsorMatch|null $existing */
                    $existing = $existingByCompany->get((int) $result['company_id']);
                    $attributes = [
                        'idCampaign' => $result['campaign_id'],
                        'score' => $result['score'],
                        'reason' => $result['reason'],
                        'factors' => $result['factors'],
                        'source' => $result['source'],
                        'event_scores' => $result['event_scores'],
                        'partial_sponsorship' => $result['partial_sponsorship'],
                        'slot_label' => $result['slot_label'],
                        'direction' => self::DIRECTION,
                        'input_hash' => $hash,
                        'recomputed_at' => now(),
                        'generateAt' => now(),
                    ];

                    if ($existing instanceof SponsorMatch) {
                        if ($existing->ai_bonus !== null && in_array((string) $existing->ai_status, ['ok', 'stale'], true)) {
                            $attributes['ai_final_score'] = max(0, min(100, (int) $result['score'] + (int) $existing->ai_bonus));
                            if ($existing->input_hash !== $hash && $existing->ai_status === 'ok') {
                                $attributes['ai_status'] = 'stale';
                            }
                        }

                        $existing->update($attributes);

                        continue;
                    }

                    SponsorMatch::query()->create([
                        'idProposal' => $proposal->idProposal,
                        'company_user_id' => $result['company_id'],
                        'notifiedAt' => null,
                        ...$attributes,
                    ]);
                } catch (Throwable $e) {
                    Log::warning('Gagal menyimpan satu hasil matching: '.$e->getMessage());
                }
            }
        } catch (Throwable $e) {
            Log::error('Gagal menyimpan hasil matching: '.$e->getMessage());
        }
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $candidates
     */
    private function inputHash(Proposal $proposal, Collection $candidates): string
    {
        return hash('sha256', (string) json_encode([
            'rules' => [
                'weights' => config('recommendation.weights'),
                'event_scoring' => config('recommendation.event_scoring'),
                'series_band' => config('recommendation.series_band'),
            ],
            'proposal' => [
                'id' => $proposal->idProposal,
                'updated' => optional($proposal->updateAt)->toDateTimeString(),
                'title' => $proposal->title,
                'category' => $proposal->idKategori,
                'budget' => [$proposal->budgetMin, $proposal->budgetMax],
                'events' => $proposal->events->map(fn ($event): array => [
                    'id' => $event->id,
                    'title' => $event->title,
                    'type' => $event->type,
                    'budget' => $event->budget_needed,
                    'starts_at' => $event->starts_at?->toDateString(),
                ])->all(),
            ],
            'candidates' => $candidates->map(fn (array $candidate): array => [
                'company' => (int) $candidate['company']->id,
                'industry' => $candidate['profile']->industry,
                'target_audience' => $candidate['campaign']?->target_audience ?? $candidate['profile']->target_audience,
                'categories' => $candidate['categories'],
                'funding' => [$candidate['funding_min'], $candidate['funding_max']],
                'campaign' => $candidate['campaign']?->idCampaign,
                'campaign_updated' => optional($candidate['campaign']?->updateAt)->toDateTimeString(),
                'regions' => $candidate['campaign']?->regions ?? [],
            ])->values()->all(),
        ], JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  mixed  $offeredMin
     * @param  mixed  $offeredMax
     */
    private function budgetOverlaps(int $neededMin, int $neededMax, $offeredMin, $offeredMax): bool
    {
        if ($offeredMin === null || $offeredMax === null) {
            return false;
        }

        return $neededMin <= (int) $offeredMax && $neededMax >= (int) $offeredMin;
    }
}
