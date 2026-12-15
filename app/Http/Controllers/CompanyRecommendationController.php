<?php

namespace App\Http\Controllers;

use App\Models\Campaign;
use App\Models\Kategori;
use App\Models\Offer;
use App\Models\Proposal;
use App\Models\SavedFilter;
use App\Models\SponsorMatch;
use App\Models\SupportConfirmation;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Notifications\OfferActivityNotification;
use App\Services\CompanyMatchingService;
use App\Services\InteractionGuard;
use App\Services\OfferEventService;
use App\Services\ProposalService;
use App\Services\RecommendationRankingService;
use App\Services\RecommendationScoringService;
use App\Services\SavedFilterService;
use App\Services\SubscriptionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Halaman "Rekomendasi Event" untuk perusahaan.
 *
 * Alur:
 *   profil + campaign perusahaan → pre-filter proposal (CompanyMatchingService)
 *   → skor aturan deterministik → simpan di `matches` (direction company_to_eo)
 *   → tampilkan 6 per halaman.
 *
 * Tombol "Lihat Proposal" menampilkan isi proposal langsung di halaman
 * (tanpa unduh). Saat perusahaan mengonfirmasi bantuan, sistem mencatat
 * bentuk bantuan (dana/barang/jasa) di `support_confirmations`, lalu
 * bukti transfer / berita serah terima / bukti jasa diunggah setelahnya.
 */
class CompanyRecommendationController extends Controller
{
    /** Bentuk bantuan yang didukung pada konfirmasi perusahaan. */
    public const SUPPORT_TYPES = ['Dana', 'Barang', 'Jasa'];

    /**
     * Label jujur untuk hasil yang urutannya benar-benar dipengaruhi AI.
     * Hanya dikirim saat flag peringkat AI aktif dan baris punya hasil AI.
     */
    private const AI_LABEL = 'analisis AI, belum diverifikasi';

    public function __construct(
        private readonly CompanyMatchingService $matching,
        private readonly RecommendationScoringService $scoring,
        private readonly RecommendationRankingService $ranking,
        private readonly OfferEventService $offerEvents,
        private readonly InteractionGuard $interactions,
        private readonly SubscriptionService $subscriptions,
        private readonly SavedFilterService $savedFilters,
    ) {}

    public function index(Request $request): Response
    {
        $company = $this->company($request);

        $company->loadMissing(['companyProfile.categories', 'campaigns.kategori']);

        $recommendationStatus = $this->matching->ensure($company);

        $isPremium = $this->subscriptions->isPremium($company);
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
                ->where('user_id', $company->id)
                ->where('context', SavedFilter::CONTEXT_RECOMMENDATIONS_COMPANY)
                ->findOrFail($savedFilterId);

            $activeFilters = $this->savedFilters->sanitizeQuery(
                SavedFilter::CONTEXT_RECOMMENDATIONS_COMPANY,
                $preset->filters,
            );
            $activeSavedFilterId = (int) $preset->id;
        } elseif ($isPremium) {
            $activeFilters = $this->savedFilters->sanitizeQuery(
                SavedFilter::CONTEXT_RECOMMENDATIONS_COMPANY,
                $request->query(),
            );
        }

        $allItems = $this->buildItems($company);
        $filteredItems = $activeFilters !== []
            ? $this->savedFilters->applyToCompanyRecommendations($allItems, $activeFilters)
            : $allItems;
        $limit = $this->subscriptions->recommendationLimit($company);
        $totalAvailable = $filteredItems->count();
        // KF-3.3: potong di backend setelah ranking + slot eksplorasi AI (posisi 4-5).
        $items = $filteredItems->take($limit)->values();

        $perPage = max(1, (int) config('sponsormatch.recommendations.per_page', 6));
        $page = max(1, (int) $request->query('page', 1));

        $paginator = new LengthAwarePaginator(
            $items->forPage($page, $perPage)->values(),
            $items->count(),
            $perPage,
            $page,
            [
                'path' => route('company.recommendations.index'),
                'query' => array_filter([
                    'saved_filter' => $activeSavedFilterId,
                    ...$activeFilters,
                ], static fn (mixed $v): bool => $v !== null && $v !== ''),
            ],
        );

        $profile = $company->companyProfile;

        return Inertia::render('company/recommendations/Index', [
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
            'saved_filters' => $this->savedFilters->listForUser($company, SavedFilter::CONTEXT_RECOMMENDATIONS_COMPANY),
            'active_filters' => $activeFilters,
            'active_saved_filter_id' => $activeSavedFilterId,
            'advanced_filters_locked' => ! $isPremium,
            'filter_categories' => Kategori::query()
                ->orderBy('name')
                ->get(['idKategori', 'name'])
                ->map(fn (Kategori $k): array => ['id' => (int) $k->idKategori, 'name' => $k->name])
                ->values(),
            // Alasan proposal yang disembunyikan karena exclusions campaign.
            'excluded_notices' => $this->matching->excludedNotices($company),
            'profile' => [
                'has_profile' => $profile !== null,
                'is_complete' => $profile?->isComplete() ?? false,
                'has_categories' => $profile?->categories->isNotEmpty() ?? false,
                'has_campaigns' => $company->campaigns->isNotEmpty(),
            ],
        ]);
    }

    /**
     * Paksa analisis ulang (mis. profil/campaign baru diperbarui).
     */
    public function refresh(Request $request): RedirectResponse
    {
        $company = $this->company($request);

        $result = $this->matching->ensure($company, force: true);

        Inertia::flash('toast', [
            'type' => $result['generated'] ? 'success' : 'error',
            'message' => $result['generated']
                ? 'Rekomendasi proposal berhasil dihitung ulang berdasarkan aturan pencocokan.'
                : ($result['message'] ?? 'Rekomendasi proposal berhasil diperbarui.'),
        ]);

        return back();
    }

    /**
     * P2b.0: Catat kunjungan perusahaan saat membuka dialog detail proposal
     * pada halaman Rekomendasi Event melalui ProposalService::recordCompanyView().
     */
    public function recordView(Request $request, Proposal $proposal): HttpResponse
    {
        $company = $this->company($request);

        $recommended = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->where('company_user_id', $company->id)
            ->where('idProposal', $proposal->idProposal)
            ->exists();

        abort_unless($recommended, 403, 'Proposal ini bukan bagian dari rekomendasi Anda.');
        abort_unless($proposal->status === 'published' && $proposal->deleteAt === null, 404);

        app(ProposalService::class)->recordCompanyView($proposal, $company);

        return response()->noContent();
    }

    /**
     * Konfirmasi bantuan atas proposal yang direkomendasikan.
     *
     * Selain menyiapkan `trackingpipeline`, endpoint ini mencatat bentuk
     * bantuan yang dipilih perusahaan. Bukti penyaluran TIDAK diunggah di
     * sini — form bukti baru muncul setelah konfirmasi tersimpan.
     */
    public function interest(Request $request, Proposal $proposal): RedirectResponse
    {
        $company = $this->company($request);

        $recommended = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->where('company_user_id', $company->id)
            ->where('idProposal', $proposal->idProposal)
            ->exists();

        abort_unless($recommended, 403, 'Proposal ini bukan bagian dari rekomendasi Anda.');

        abort_unless($proposal->status === 'published' && $proposal->deleteAt === null, 404);

        // Rekomendasi basi (dihitung sebelum event berakhir) tetap ditolak.
        abort_if($proposal->hasEnded(), 404, 'Event proposal ini sudah selesai.');

        // P2b.0: pastikan kunjungan perusahaan tercatat melalui satu jalur terpadu.
        app(ProposalService::class)->recordCompanyView($proposal, $company);

        // Pekerjaan 1: pembekuan kolaborasi bila EO pemilik proposal disanksi.
        $this->interactions->ensureCounterpartActive($proposal->user);

        // Nominal boleh dikirim dengan pemisah ribuan dari browser.
        $rawAmount = $request->input('amount');

        if (is_string($rawAmount) && preg_replace('/\D/', '', $rawAmount) !== '') {
            $request->merge(['amount' => (int) preg_replace('/\D/', '', $rawAmount)]);
        }

        $validated = $request->validate([
            'campaign_id' => ['nullable', 'integer', 'exists:campaign,idCampaign'],
            'support_type' => ['required', 'string', 'in:'.implode(',', self::SUPPORT_TYPES)],
            'amount' => ['nullable', 'required_if:support_type,Dana', 'integer', 'min:1'],
            'item_name' => ['nullable', 'required_if:support_type,Barang', 'string', 'max:255'],
            'service_form' => ['nullable', 'required_if:support_type,Jasa', 'string', 'max:255'],
            'message' => ['nullable', 'string', 'max:1000'],
            ...$this->offerEvents->rules($proposal),
        ], [
            'support_type.required' => 'Pilih bentuk bantuan terlebih dahulu.',
            'amount.required_if' => 'Nominal bantuan dana wajib diisi.',
            'item_name.required_if' => 'Nama barang bantuan wajib diisi.',
            'service_form.required_if' => 'Bentuk bantuan jasa wajib diisi (mis. diskon 20%).',
        ]);

        $campaign = null;

        if (! empty($validated['campaign_id'])) {
            $campaign = Campaign::query()
                ->where('idUser', $company->id)
                ->where('idCampaign', (int) $validated['campaign_id'])
                ->first();

            if ($campaign === null || ! $campaign->isActive()) {
                return back()->withErrors([
                    'campaign_id' => 'Campaign tidak ditemukan, bukan milik Anda, atau sudah tidak aktif.',
                ]);
            }
        }

        $existing = TrackingPipeline::query()
            ->where('idProposal', $proposal->idProposal)
            ->where('company_user_id', $company->id)
            ->first();

        if ($existing !== null && $existing->supportConfirmation()->exists()) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => 'Bantuan untuk proposal ini sudah dikonfirmasi. Unggah bukti pada halaman detail proposal.',
            ]);

            return to_route('sponsor.proposals.show', $existing);
        }

        if ($existing !== null && in_array($existing->stage, ['deal', 'waiting_report', 'done', 'rejected'], true)) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => 'Proposal ini sudah selesai diproses dan tidak bisa dikonfirmasi lagi.',
            ]);

            return back();
        }

        $message = filled($validated['message'] ?? null)
            ? trim((string) $validated['message'])
            : null;

        $details = match ($validated['support_type']) {
            'Dana' => 'Bantuan dana Rp'.number_format((int) $validated['amount'], 0, ',', '.'),
            'Barang' => 'Bantuan barang: '.trim((string) $validated['item_name']),
            'Jasa' => 'Bantuan jasa: '.trim((string) $validated['service_form']),
            default => null,
        };

        $tracking = DB::transaction(function () use ($proposal, $company, $campaign, $validated, $message, $details): TrackingPipeline {
            $tracking = TrackingPipeline::firstOrCreate(
                [
                    'idProposal' => $proposal->idProposal,
                    'company_user_id' => $company->id,
                ],
                [
                    'idCampaign' => $campaign?->idCampaign,
                    'stage' => 'sent',
                    'initiatedBy' => 'Perusahaan',
                    'message' => $message,
                ],
            );

            $updates = ['stage' => 'deal'];

            if ($campaign !== null && $tracking->idCampaign === null) {
                $updates['idCampaign'] = $campaign->idCampaign;
            }

            if ($message !== null && blank($tracking->message)) {
                $updates['message'] = $message;
            }

            $tracking->update($updates);

            // Tandai penawaran lain yang masih terbuka sebagai ditutup, lalu
            // catat penawaran yang disetujui sebagai dasar kerja sama.
            $tracking->offers()
                ->whereIn('status', ['pending', 'counter'])
                ->update(['status' => 'rejected', 'rejectReason' => 'Bantuan lain telah dikonfirmasi perusahaan.']);

            $offer = Offer::create([
                'idTracking' => $tracking->idTracking,
                'from_user_id' => $company->id,
                'origin' => 'interest_confirmation',
                'support_type' => $validated['support_type'],
                'amount' => $validated['support_type'] === 'Dana' ? (int) $validated['amount'] : null,
                'description' => $message,
                'benefits' => $details,
                'status' => 'accepted',
            ]);

            $this->offerEvents->sync(
                $proposal,
                $offer,
                $this->offerEvents->normalize($validated['event_ids'] ?? []),
            );

            $confirmation = SupportConfirmation::updateOrCreate(
                ['idTracking' => $tracking->idTracking],
                [
                    'support_type' => $validated['support_type'],
                    'amount' => $validated['support_type'] === 'Dana' ? (int) $validated['amount'] : null,
                    'item_name' => $validated['support_type'] === 'Barang' ? trim((string) $validated['item_name']) : null,
                    'service_form' => $validated['support_type'] === 'Jasa' ? trim((string) $validated['service_form']) : null,
                    'notes' => $message,
                    'confirmed_by' => $company->id,
                ],
            );

            $this->offerEvents->recordDeal($confirmation, $offer);

            return $tracking;
        });

        $proposal->loadMissing('user.eoProfile');
        $company->loadMissing('companyProfile');
        $companyName = $company->companyProfile?->companyName ?: $company->name;
        $eo = $proposal->user;
        $eoName = $eo?->eoProfile?->eo_name ?: ($eo !== null ? $eo->name : 'Event Organizer');

        $eo?->notify(new OfferActivityNotification(
            kind: 'offer_accepted',
            proposalId: (int) $proposal->idProposal,
            proposalTitle: (string) $proposal->title,
            partyName: $companyName,
            title: 'Dukungan sponsor disetujui',
            message: "{$companyName} mengonfirmasi dukungan untuk proposal \"{$proposal->title}\".",
            url: route('offers.index'),
        ));

        $company->notify(new OfferActivityNotification(
            kind: 'offer_accepted',
            proposalId: (int) $proposal->idProposal,
            proposalTitle: (string) $proposal->title,
            partyName: $eoName,
            title: 'Konfirmasi dukungan tercatat',
            message: "Anda mengonfirmasi dukungan untuk proposal \"{$proposal->title}\" dari {$eoName}.",
            url: route('sponsor.proposals.show', $tracking),
        ));

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Bantuan berhasil dikonfirmasi. Silakan unggah bukti transfer / berita serah terima / bukti jasa pada halaman berikut.',
        ]);

        return to_route('sponsor.proposals.show', $tracking);
    }

    /**
     * Susun kartu rekomendasi dari tabel `matches`.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function buildItems(User $company): Collection
    {
        $matches = SponsorMatch::query()
            ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
            ->where('company_user_id', $company->id)
            ->get();

        if ($matches->isEmpty()) {
            return collect();
        }

        $owners = Proposal::query()
            ->whereIn('idProposal', $matches->pluck('idProposal')->unique()->all())
            ->pluck('idUser', 'idProposal');

        $aiRanking = $this->aiRankingEnabled();
        $ordered = $this->ranking->rank($matches->map(fn (SponsorMatch $match): array => [
            'idMatches' => (int) $match->idMatches,
            'proposal_owner_id' => (int) ($owners[$match->idProposal] ?? 0),
            'proposal_id' => (int) $match->idProposal,
            'score' => $aiRanking && $match->hasUsableAiResult()
                ? (int) $match->ai_final_score
                : (int) $match->score,
        ])->all(), 'proposal_owner_id');
        $byId = $matches->keyBy('idMatches');
        $matches = collect(array_column($ordered, 'idMatches'))
            ->map(fn (int $id) => $byId->get($id))
            ->filter()
            ->values();

        if ($aiRanking) {
            $matches = $this->applyAiExplorationPositions($matches);
        }

        $proposals = Proposal::query()
            ->whereIn('idProposal', $matches->pluck('idProposal')->unique()->all())
            ->whereNull('deleteAt')
            ->notEnded()
            ->whereHas('user', fn ($query) => $query->visible())
            ->with(['kategori', 'user.eoProfile', 'events'])
            ->get()
            ->keyBy('idProposal');

        $campaigns = Campaign::query()
            ->where('idUser', $company->id)
            ->whereIn('idCampaign', $matches->pluck('idCampaign')->filter()->unique()->all())
            ->with('kategori')
            ->get()
            ->keyBy('idCampaign');

        $trackings = TrackingPipeline::query()
            ->with('supportConfirmation')
            ->where('company_user_id', $company->id)
            ->whereIn('idProposal', $proposals->keys()->all())
            ->get()
            ->keyBy('idProposal');

        $activeCampaignCount = Campaign::query()
            ->where('idUser', $company->id)
            ->active()
            ->count();

        return $matches
            ->map(function (SponsorMatch $match) use ($proposals, $campaigns, $trackings, $activeCampaignCount, $aiRanking): ?array {
                /** @var Proposal|null $proposal */
                $proposal = $proposals->get((int) $match->idProposal);

                if (! $proposal) {
                    return null;
                }

                /** @var Campaign|null $campaign */
                $campaign = $campaigns->get((int) $match->idCampaign);
                $campaign = $campaign !== null && $campaign->isActive() ? $campaign : null;
                $tracking = $trackings->get((int) $proposal->idProposal);

                $source = $campaign !== null ? 'campaign' : 'profile';
                $profileFallback = $source !== 'campaign' && $activeCampaignCount === 0;
                $aiUsed = $aiRanking && $match->hasUsableAiResult();
                $legacy = $match->isLegacy();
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
                $support = $tracking?->supportConfirmation;
                $documentPath = (string) $proposal->file_path;

                return [
                    'proposal_id' => (int) $proposal->idProposal,
                    'title' => $proposal->title,
                    'category_id' => (int) $proposal->idKategori,
                    'category' => $proposal->kategori?->name,
                    'description' => $proposal->desctiption,
                    'eo_user_id' => (int) $proposal->idUser,
                    'eo_url' => route('accounts.show', $proposal->idUser),
                    'eo_name' => $proposal->user?->eoProfile?->eo_name ?? $proposal->user?->name,
                    'location' => $proposal->location,
                    'start_date' => $proposal->start_date?->toDateString(),
                    'end_date' => $proposal->end_date?->toDateString(),
                    'event_ended' => $proposal->end_date !== null && $proposal->end_date->copy()->endOfDay()->isPast(),
                    'target_audience' => $proposal->target_audience,
                    'budget_min' => (int) $proposal->budgetMin,
                    'budget_max' => (int) $proposal->budgetMax,
                    'need_type' => $proposal->needType,
                    'benefits' => $proposal->benefits,
                    'document_available' => $documentPath !== ''
                        && (Storage::disk('local')->exists($documentPath) || Storage::disk('public')->exists($documentPath)),
                    'score' => (int) $match->score,
                    'level' => $this->scoring->level((int) $match->score),
                    'ai_used' => $aiUsed,
                    'ai_label' => $aiUsed ? self::AI_LABEL : null,
                    'data_less' => $explanation['data_less'],
                    'source' => $source,
                    'source_label' => $source === 'campaign'
                        ? 'Berdasarkan Campaign'
                        : ($profileFallback ? 'Berdasarkan profil (lebih kasar)' : 'Berdasarkan Profil'),
                    'profile_fallback' => $profileFallback,
                    'reason' => $explanation['reason'],
                    'factors' => $explanation['factors'],
                    'explanation' => $explanation['explanation'],
                    'event_scores' => $explanation['event_scores'],
                    'partial_sponsorship' => $explanation['partial_sponsorship'],
                    'suggested_event_ids' => $this->suggestedEventIds(
                        $explanation['partial_sponsorship'],
                        $explanation['event_scores'],
                    ),
                    'event_options' => $this->offerEvents->options($proposal),
                    'legacy_explanation' => $explanation['legacy_explanation'],
                    'slot_label' => $match->slot_label,
                    'campaign' => $campaign !== null
                        ? [
                            'id' => (int) $campaign->idCampaign,
                            'title' => $campaign->title,
                            'purpose' => $campaign->purpose,
                            'budget_min' => (int) $campaign->budgetMin,
                            'budget_max' => (int) $campaign->budgetMax,
                        ]
                        : null,
                    'already_contacted' => $tracking !== null,
                    'tracking_id' => $tracking?->idTracking,
                    'tracking_stage' => $tracking?->stage,
                    'can_confirm' => $tracking === null
                        || ($support === null && ! in_array($tracking->stage, ['deal', 'waiting_report', 'done', 'rejected'], true)),
                    'support_confirmation' => $support !== null
                        ? [
                            'support_type' => $support->support_type,
                            'summary' => $support->summary(),
                            'event_ids' => $support->event_ids ?? [],
                            'has_proof' => filled($support->proof_path),
                        ]
                        : null,
                    'support_types' => self::SUPPORT_TYPES,
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * Pilih otomatis rangkaian dari penanda `[event_id=...]` pada saran
     * "disponsori sebagian". Hanya ID yang benar-benar ada di `event_scores`
     * yang dikirim; baris lama tanpa penanda tidak di-preselect.
     *
     * @param  array<int, array<string, mixed>>  $eventScores
     * @return array<int, int>
     */
    private function suggestedEventIds(mixed $partial, array $eventScores): array
    {
        if (! is_string($partial) || $partial === '') {
            return [];
        }

        /*
         * RecommendationScoringService menyimpan ID secara aditif:
         * "Cocok untuk disponsori sebagian: {judul} (Rp 1.000) [event_id=42]".
         * Tidak ada pencocokan judul lagi karena "Opening" bisa menjadi
         * substring "Opening Ceremony".
         */
        if (preg_match('/\[event_id=(\d+)\]$/', $partial, $matches) !== 1) {
            return [];
        }

        $suggestedId = (int) $matches[1];

        return collect($eventScores)
            ->filter(fn (array $event) => isset($event['id']) && (int) $event['id'] === $suggestedId)
            ->map(fn (array $event) => (int) $event['id'])
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    private function aiRankingEnabled(): bool
    {
        return (bool) config('recommendation_ai.ranking.enabled', false);
    }

    /**
     * Tempatkan kandidat eksplorasi pada posisi 1-based yang dikonfigurasi.
     * Kandidat lain mempertahankan urutan relatifnya. Hanya dipanggil saat
     * flag peringkat AI aktif.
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

    private function company(Request $request): User
    {
        $user = $request->user();

        abort_unless($user && $user->isCompany(), 403, 'Halaman ini khusus akun perusahaan.');

        return $user;
    }
}
