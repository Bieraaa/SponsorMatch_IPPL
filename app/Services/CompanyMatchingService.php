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
 * Rekomendasi proposal EO untuk perusahaan (company → EO).
 *
 * Skor dihitung dari aturan deterministik di `config/recommendation.php`.
 * Tidak ada Gemini/LLM/embedding pada jalur ini.
 */
class CompanyMatchingService
{
    private const DIRECTION = SponsorMatch::DIRECTION_COMPANY_TO_EO;

    public function __construct(
        private readonly RecommendationScoringService $scoring,
        private readonly RecommendationRankingService $ranking,
    ) {}

    /**
     * @return array{generated: bool, message: string|null}
     */
    public function ensure(User $company, bool $force = false): array
    {
        $company->load(['companyProfile.categories', 'campaigns.kategori']);

        $profile = $company->companyProfile;

        if (! $profile instanceof CompanyProfile || ! $profile->isComplete()) {
            $this->clear($company);

            return [
                'generated' => false,
                'message' => 'Lengkapi profil perusahaan (nama dan bidang industri) agar sistem dapat mencocokkan proposal EO.',
            ];
        }

        $candidates = $this->candidates($company);

        if ($candidates->isEmpty()) {
            $this->clear($company);

            return [
                'generated' => false,
                'message' => 'Belum ada proposal yang lolos penyaringan untuk profil dan campaign perusahaan ini.',
            ];
        }

        $hash = $this->inputHash($company, $candidates);

        if (! $force) {
            $existing = SponsorMatch::query()
                ->where('direction', self::DIRECTION)
                ->where('company_user_id', $company->id)
                ->get();

            if ($existing->isNotEmpty()
                && $existing->every(fn (SponsorMatch $match) => $match->input_hash === $hash)) {
                return ['generated' => true, 'message' => null];
            }
        }

        $results = $candidates
            ->map(fn (array $candidate) => $this->localResult($company, $profile, $candidate))
            ->values()
            ->all();
        $results = $this->ranking->rank($results, 'proposal_owner_id');
        $results = $this->ranking->markColdStart(
            $results,
            SponsorMatch::DIRECTION_COMPANY_TO_EO,
            'proposal_owner_id',
        );

        $this->persist($company, $results, $hash);

        return ['generated' => true, 'message' => null];
    }

    /**
     * Hitung ulang SATU baris `matches` tanpa menyentuh tabel lain.
     *
     * Pasangan lama tetap dipertahankan bila sudah tidak lolos pre-filter.
     */
    public function recompute(SponsorMatch $match): bool
    {
        $company = User::query()
            ->with(['companyProfile.categories', 'campaigns.kategori'])
            ->find($match->company_user_id);
        $proposal = Proposal::query()
            ->with(['kategori', 'events'])
            ->find($match->idProposal);

        $profile = $company?->companyProfile;

        if (! $company instanceof User || ! $profile instanceof CompanyProfile || ! $proposal instanceof Proposal) {
            return false;
        }

        // Event yang sudah lewat tidak boleh direkomendasikan lagi. Baris lama
        // dibiarkan (tidak dihapus) tetapi tidak dihitung ulang; tampilan juga
        // menyaringnya lewat scope `notEnded`.
        if ($proposal->hasEnded()) {
            return false;
        }

        $activeCampaigns = $company->campaigns
            ->filter(fn (Campaign $campaign) => $campaign->isActive())
            ->values();

        $categoryKeys = $this->companyCategoryKeys($profile, $activeCampaigns);
        $excludedKeys = $this->exclusionKeys($activeCampaigns);

        $fundingMin = $profile->sponsorship_min;
        $fundingMax = $profile->sponsorship_max;

        if ($fundingMin === null && $fundingMax === null) {
            $fundingMin = $activeCampaigns->min('budgetMin');
            $fundingMax = $activeCampaigns->max('budgetMax');
        }

        $campaign = $this->pickCampaign($proposal, $activeCampaigns, $categoryKeys);
        $proposalKey = $this->scoring->normalizeCategory($proposal->kategori?->name, true);
        $isExcluded = $proposalKey !== null && in_array($proposalKey, $excludedKeys, true);

        $candidate = [
            'proposal' => $proposal,
            'campaign' => $isExcluded ? null : $campaign,
            'categories' => $categoryKeys,
            'category_fit' => false,
            'budget_fit' => false,
            'funding_min' => $fundingMin,
            'funding_max' => $fundingMax,
            'active_campaign_count' => $activeCampaigns->count(),
        ];
        $candidate['local'] = $this->localResult($company, $profile, $candidate);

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

        // KF-8.2: notifikasi proaktif perusahaan Premium saat skor hasil recompute >= ambang.
        app(ProactiveMatchNotificationService::class)->notifyForMatch($match, $company, $proposal);

        return true;
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function candidates(User $company): Collection
    {
        /** @var CompanyProfile $profile */
        $profile = $company->companyProfile;

        $activeCampaigns = $company->campaigns
            ->filter(fn (Campaign $campaign) => $campaign->isActive())
            ->values();

        $categoryKeys = $this->companyCategoryKeys($profile, $activeCampaigns);

        $excludedKeys = $this->exclusionKeys($activeCampaigns);

        $fundingMin = $profile->sponsorship_min;
        $fundingMax = $profile->sponsorship_max;

        if ($fundingMin === null && $fundingMax === null) {
            $fundingMin = $activeCampaigns->min('budgetMin');
            $fundingMax = $activeCampaigns->max('budgetMax');
        }

        $hasCategoryFilter = $categoryKeys !== [];
        $hasBudgetFilter = $fundingMin !== null && $fundingMax !== null;

        if (! $hasCategoryFilter && ! $hasBudgetFilter) {
            return collect();
        }

        $proposals = Proposal::query()
            ->whereNull('deleteAt')
            ->where('status', 'published')
            ->notEnded()
            ->whereHas('user', fn ($query) => $query->visible())
            ->whereDoesntHave('trackings', fn ($query) => $query->where('company_user_id', $company->id))
            ->with(['kategori', 'events'])
            ->orderByDesc('createdAt')
            ->get();

        $rows = $proposals
            ->filter(function (Proposal $proposal) use ($excludedKeys): bool {
                // Pengecualian berasal dari pilihan eksplisit perusahaan, jadi
                // kategori sensitif (agama/politik) juga harus ikut tersaring.
                $key = $this->scoring->normalizeCategory($proposal->kategori?->name, true);

                return $key === null || ! in_array($key, $excludedKeys, true);
            })
            ->map(function (Proposal $proposal) use (
                $company,
                $profile,
                $activeCampaigns,
                $categoryKeys,
                $fundingMin,
                $fundingMax,
            ): array {
                $campaign = $this->pickCampaign($proposal, $activeCampaigns, $categoryKeys);

                $proposalKey = $this->scoring->normalizeCategory($proposal->kategori?->name);
                $categoryFit = $proposalKey !== null && in_array($proposalKey, $categoryKeys, true);
                $budgetFit = $this->budgetOverlaps(
                    (int) $proposal->budgetMin,
                    (int) $proposal->budgetMax,
                    $fundingMin,
                    $fundingMax,
                );

                $candidate = [
                    'proposal' => $proposal,
                    'campaign' => $campaign,
                    'categories' => $categoryKeys,
                    'category_fit' => $categoryFit,
                    'budget_fit' => $budgetFit,
                    'funding_min' => $fundingMin,
                    'funding_max' => $fundingMax,
                    'active_campaign_count' => $activeCampaigns->count(),
                ];

                $candidate['local'] = $this->localResult($company, $profile, $candidate);

                return $candidate;
            })
            ->values();

        $pool = $this->applyFilters($rows, $hasCategoryFilter, $hasBudgetFilter);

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

                return (int) $left['local']['proposal_id'] <=> (int) $right['local']['proposal_id'];
            })
            ->take($limit)
            ->values();
    }

    /**
     * Daftar proposal yang DISOMBONGKAN karena pengecualian campaign,
     * lengkap dengan alasan yang bisa dilihat perusahaan (Bagian 6.1).
     *
     * @return array<int, array{proposal_id: int, title: string, reason: string}>
     */
    public function excludedNotices(User $company): array
    {
        $company->loadMissing('campaigns.kategori');

        $campaigns = $company->campaigns
            ->filter(fn (Campaign $campaign) => $campaign->isActive())
            ->values();

        $excludedKeys = $this->exclusionKeys($campaigns);

        if ($excludedKeys === []) {
            return [];
        }

        return Proposal::query()
            ->whereNull('deleteAt')
            ->where('status', 'published')
            ->notEnded()
            ->with('kategori')
            ->orderBy('idProposal')
            ->get()
            ->filter(function (Proposal $proposal) use ($excludedKeys): bool {
                $key = $this->scoring->normalizeCategory($proposal->kategori?->name, true);

                return $key !== null && in_array($key, $excludedKeys, true);
            })
            ->map(fn (Proposal $proposal) => [
                'proposal_id' => (int) $proposal->idProposal,
                'title' => $proposal->title,
                'reason' => 'Proposal ini disembunyikan karena pengecualian Anda: '
                    .($proposal->kategori?->name ?? 'kategori tertentu').'.',
            ])
            ->values()
            ->all();
    }

    /**
     * Kunci taksonomi dari field `exclusions` campaign aktif.
     * Pengecualian adalah pilihan eksplisit perusahaan, sehingga kategori
     * sensitif (agama/politik) boleh ikut dipertimbangkan di sini.
     *
     * @param  Collection<int, Campaign>  $campaigns
     * @return array<int, string>
     */
    private function exclusionKeys(Collection $campaigns): array
    {
        return $campaigns
            ->flatMap(function (Campaign $campaign): array {
                $raw = $campaign->exclusions;

                if (! is_string($raw) || trim($raw) === '') {
                    return [];
                }

                return array_values(array_filter(array_map('trim', explode(',', $raw))));
            })
            ->map(fn ($value) => $this->scoring->normalizeCategory((string) $value, true))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function applyFilters(Collection $rows, bool $hasCategoryFilter, bool $hasBudgetFilter): Collection
    {
        if ($hasCategoryFilter && $hasBudgetFilter) {
            $both = $rows->filter(fn (array $row) => $row['category_fit'] && $row['budget_fit']);

            if ($both->isNotEmpty()) {
                return $both;
            }

            $category = $rows->filter(fn (array $row) => $row['category_fit']);

            if ($category->isNotEmpty()) {
                return $category;
            }

            return $rows->filter(fn (array $row) => $row['budget_fit']);
        }

        if ($hasCategoryFilter) {
            return $rows->filter(fn (array $row) => $row['category_fit']);
        }

        return $rows->filter(fn (array $row) => $row['budget_fit']);
    }

    /**
     * @param  Collection<int, Campaign>  $campaigns
     * @param  array<int, string>  $categoryKeys
     */
    private function pickCampaign(Proposal $proposal, Collection $campaigns, array $categoryKeys): ?Campaign
    {
        $proposalKey = $this->scoring->normalizeCategory($proposal->kategori?->name);

        return $campaigns
            ->filter(function (Campaign $campaign) use ($proposalKey, $categoryKeys): bool {
                if ($proposalKey === null || ! in_array($proposalKey, $categoryKeys, true)) {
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
     * @return array{proposal_id: int, proposal_owner_id: int, campaign_id: int|null, score: int, reason: string, factors: array<int, string>, source: string, event_scores: array<int, array<string, mixed>>, partial_sponsorship: string|null, slot_label: string|null}
     */
    private function localResult(User $company, CompanyProfile $profile, array $candidate): array
    {
        /** @var Proposal $proposal */
        $proposal = $candidate['proposal'];
        /** @var Campaign|null $campaign */
        $campaign = $candidate['campaign'];

        $candidateCategories = is_array($candidate['categories'] ?? null)
            ? $candidate['categories']
            : $this->companyCategoryKeys($profile, $campaign !== null ? collect([$campaign]) : collect());

        $result = $this->scoring->score([
            'category' => $proposal->kategori?->name,
            'candidate_categories' => $candidateCategories,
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

        return [
            'proposal_id' => (int) $proposal->idProposal,
            'proposal_owner_id' => (int) $proposal->idUser,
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
    private function persist(User $company, array $results, string $hash): void
    {
        try {
            $keptProposalIds = collect($results)
                ->pluck('proposal_id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            SponsorMatch::query()
                ->where('direction', self::DIRECTION)
                ->where('company_user_id', $company->id)
                ->when(
                    $keptProposalIds !== [],
                    fn ($query) => $query->whereNotIn('idProposal', $keptProposalIds),
                )
                ->delete();

            $existingByProposal = SponsorMatch::query()
                ->where('direction', self::DIRECTION)
                ->where('company_user_id', $company->id)
                ->get()
                ->keyBy('idProposal');

            $isPremium = app(SubscriptionService::class)->isPremium($company);
            $notifier = $isPremium ? app(ProactiveMatchNotificationService::class) : null;

            foreach ($results as $result) {
                try {
                    /** @var SponsorMatch|null $existing */
                    $existing = $existingByProposal->get((int) $result['proposal_id']);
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
                        $notifier?->notifyForMatch($existing, $company);

                        continue;
                    }

                    $created = SponsorMatch::query()->create([
                        'idProposal' => $result['proposal_id'],
                        'company_user_id' => $company->id,
                        'notifiedAt' => null,
                        ...$attributes,
                    ]);

                    $notifier?->notifyForMatch($created, $company);
                } catch (Throwable $e) {
                    Log::warning('Gagal menyimpan satu rekomendasi proposal: '.$e->getMessage());
                }
            }
        } catch (Throwable $e) {
            Log::error('Gagal menyimpan rekomendasi proposal: '.$e->getMessage());
        }
    }

    private function clear(User $company): void
    {
        SponsorMatch::query()
            ->where('direction', self::DIRECTION)
            ->where('company_user_id', $company->id)
            ->delete();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $candidates
     */
    private function inputHash(User $company, Collection $candidates): string
    {
        $profile = $company->companyProfile;

        return hash('sha256', (string) json_encode([
            'rules' => [
                'weights' => config('recommendation.weights'),
                'event_scoring' => config('recommendation.event_scoring'),
                'series_band' => config('recommendation.series_band'),
            ],
            'company' => [
                'id' => (int) $company->id,
                'industry' => $profile?->industry,
                'target_audience' => $profile?->target_audience,
                'description' => $profile?->description,
                'categories' => $profile?->categories->pluck('name')->all(),
                'funding' => [$profile?->sponsorship_min, $profile?->sponsorship_max],
                'campaigns' => $company->campaigns
                    ->filter(fn (Campaign $campaign) => $campaign->isActive())
                    ->map(fn (Campaign $campaign): array => [
                        'id' => (int) $campaign->idCampaign,
                        'category' => (int) $campaign->idKategori,
                        'event_categories' => $campaign->event_categories ?? [],
                        'budget' => [(int) $campaign->budgetMin, (int) $campaign->budgetMax],
                        'regions' => $campaign->regions ?? [],
                        'exclusions' => $campaign->exclusions,
                        'updated' => optional($campaign->updateAt)->toDateTimeString(),
                    ])
                    ->values()
                    ->all(),
            ],
            'proposals' => $candidates->map(fn (array $candidate): array => [
                'id' => (int) $candidate['proposal']->idProposal,
                'category' => (int) $candidate['proposal']->idKategori,
                'budget' => [(int) $candidate['proposal']->budgetMin, (int) $candidate['proposal']->budgetMax],
                'events' => $candidate['proposal']->events->map(fn ($event): array => [
                    'id' => $event->id,
                    'title' => $event->title,
                    'type' => $event->type,
                    'budget' => $event->budget_needed,
                    'starts_at' => $event->starts_at?->toDateString(),
                ])->all(),
                'updated' => optional($candidate['proposal']->updateAt)->toDateTimeString(),
            ])->values()->all(),
        ], JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  Collection<int, Campaign>  $activeCampaigns
     * @return array<int, string>
     */
    private function companyCategoryKeys(CompanyProfile $profile, Collection $activeCampaigns): array
    {
        $raw = $profile->categories
            ->pluck('name')
            ->map(fn ($name) => (string) $name)
            ->merge($activeCampaigns->pluck('kategori')->filter()->map(fn ($kategori) => (string) $kategori->name))
            ->merge($activeCampaigns->flatMap(fn (Campaign $campaign): array => array_values(
                array_filter((array) ($campaign->event_categories ?? []), 'is_string'),
            )));

        return $raw
            ->map(fn (string $name) => $this->scoring->normalizeCategory($name, true))
            ->filter()
            ->unique()
            ->values()
            ->all();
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
