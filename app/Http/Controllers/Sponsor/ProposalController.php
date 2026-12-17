<?php

namespace App\Http\Controllers\Sponsor;

use App\Http\Controllers\Controller;
use App\Models\Offer;
use App\Models\Proposal;
use App\Models\ProposalEvent;
use App\Models\SupportConfirmation;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Notifications\OfferActivityNotification;
use App\Services\FeatureGate;
use App\Services\InteractionGuard;
use App\Services\OfferEventService;
use App\Services\ProposalService;
use App\Services\SubscriptionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProposalController extends Controller
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly FeatureGate $gate,
        private readonly OfferEventService $offerEvents,
        private readonly InteractionGuard $interactions,
    ) {}

    protected function success(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }

    protected function error(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

        return back();
    }

    public function index(Request $request): Response
    {
        $user = $this->sponsor($request);

        $items = TrackingPipeline::query()
            ->with(['proposal.user', 'proposal.kategori', 'offers'])
            ->where('company_user_id', $user->id)
            ->orderByDesc('updatedAt')
            ->get()
            ->map(function (TrackingPipeline $tracking) {
                $proposal = $tracking->proposal;

                return [
                    'trackingId' => $tracking->idTracking,
                    'proposalId' => $tracking->idProposal,
                    'title' => $proposal?->title,
                    'kategori' => $proposal?->kategori?->name,
                    'eoName' => $proposal?->user?->name,
                    'location' => $proposal?->location,
                    'budgetMin' => (int) ($proposal?->budgetMin ?? 0),
                    'budgetMax' => (int) ($proposal?->budgetMax ?? 0),
                    'stage' => $tracking->stage,
                    'stageLabel' => $this->stageLabel($tracking->stage),
                    'sentAt' => $tracking->createdAt?->toIso8601String(),
                    'offerCount' => $tracking->offers->count(),
                ];
            })
            ->values();

        return Inertia::render('sponsor/proposals/Index', [
            'items' => $items,
            'counts' => [
                'all' => $items->count(),
                'new' => $items->whereIn('stage', ['sent', 'viewed'])->count(),
                'negotiating' => $items->where('stage', 'negotiating')->count(),
                'deal' => $items->whereIn('stage', ['deal', 'waiting_report', 'done'])->count(),
                'rejected' => $items->where('stage', 'rejected')->count(),
            ],
            'usage' => $this->subscriptions->usage($user, 'offer_send'),
        ]);
    }

    public function show(Request $request, TrackingPipeline $tracking): Response
    {
        $user = $this->sponsor($request);
        $this->authorizeTracking($tracking, $user->id);

        $tracking->load([
            'proposal.user.eoProfile',
            'proposal.kategori',
            'proposal.events',
            'offers' => fn ($query) => $query->with('events')->orderByDesc('createdAt'),
            'followUps',
            'supportConfirmation',
            'report',
            'campaign',
        ]);
        $user->loadMissing('companyProfile');

        $proposal = $tracking->proposal;
        $eoName = $proposal->user?->eoProfile?->eo_name ?: ($proposal->user?->name ?? 'Event Organizer');
        $companyName = $user->companyProfile?->companyName ?: $user->name;
        $support = $tracking->supportConfirmation;
        $eventReport = $tracking->report;
        $reportDisk = (string) config('sponsormatch.event_report.disk', 'local');
        $reportFileAvailable = $eventReport !== null
            && filled($eventReport->file_path)
            && Storage::disk($reportDisk)->exists($eventReport->file_path);
        $proofConfig = config('sponsormatch.support_proof');

        // Catat kunjungan sponsor (KF-5.3) & kirim notifikasi EO Premium (KF-8.3).
        app(ProposalService::class)->recordCompanyView($proposal, $user);

        if ($tracking->stage === 'sent') {
            $tracking->update(['stage' => 'viewed']);
            $tracking->refresh();
        }

        $documentAvailable = $this->documentExists($proposal);
        $events = $proposal->events->map(fn (ProposalEvent $event): array => [
            'id' => (int) $event->id,
            'title' => $event->title,
            'type' => $event->type,
            'description' => $event->description,
            'target' => $event->target,
            'location' => $event->location,
            'startsAt' => $event->starts_at?->toDateString(),
            'endsAt' => $event->ends_at?->toDateString(),
            'expectedParticipants' => $event->expected_participants,
            'budgetNeeded' => $event->budget_needed,
            'sponsorBenefits' => $event->sponsor_benefits,
        ])->values()->all();
        $eventsBudgetTotal = (int) $proposal->events->sum('budget_needed');

        return Inertia::render('sponsor/proposals/Show', [
            'tracking' => [
                'id' => $tracking->idTracking,
                'stage' => $tracking->stage,
                'stageLabel' => $this->stageLabel($tracking->stage),
                'initiatedBy' => $tracking->initiatedBy,
                'message' => $tracking->message,
                'sentAt' => $tracking->createdAt?->toIso8601String(),
            ],
            'proposal' => [
                'id' => $proposal->idProposal,
                'title' => $proposal->title,
                'tema' => $proposal->tema,
                'description' => $proposal->desctiption,
                'targetAudience' => $proposal->target_audience,
                'location' => $proposal->location,
                'needType' => $proposal->needType,
                'budgetMin' => (int) $proposal->budgetMin,
                'budgetMax' => (int) $proposal->budgetMax,
                'benefits' => $proposal->benefits,
                'startDate' => $proposal->start_date?->toDateString(),
                'endDate' => $proposal->end_date?->toDateString(),
                'kategori' => $proposal->kategori?->name,
                'eoName' => $eoName,
                'eoAvatar' => $proposal->user?->avatar,
                'eoProfileUrl' => $proposal->user !== null
                    ? route('accounts.show', $proposal->user->id)
                    : null,
                'documentAvailable' => $documentAvailable,
                'documentPreviewUrl' => $documentAvailable
                    ? route('sponsor.proposals.dokumen', ['proposal' => $proposal->idProposal, 'preview' => 1])
                    : null,
                'documentDownloadUrl' => $documentAvailable
                    ? route('sponsor.proposals.dokumen', ['proposal' => $proposal->idProposal])
                    : null,
                'events' => $events,
                'eventsSummary' => [
                    'count' => count($events),
                    'totalBudget' => $eventsBudgetTotal,
                    'generalBudget' => max(0, (int) $proposal->budgetMax - $eventsBudgetTotal),
                ],
            ],
            'campaignTitle' => $tracking->campaign?->title,
            'eventReport' => $eventReport !== null
                ? [
                    'description' => (string) ($eventReport->decription ?? ''),
                    'goalAchieved' => $eventReport->goal_achieved,
                    'submittedAt' => $eventReport->submittedAt?->toIso8601String(),
                    'fileName' => $eventReport->file_name,
                    'available' => $reportFileAvailable,
                    'previewUrl' => $reportFileAvailable
                        ? route('collaborations.report.download', ['tracking' => $tracking->idTracking, 'preview' => 1])
                        : null,
                    'downloadUrl' => $reportFileAvailable
                        ? route('collaborations.report.download', $tracking->idTracking)
                        : null,
                ]
                : null,
            'support' => $support !== null
                ? [
                    'supportType' => $support->support_type,
                    'summary' => $support->summary(),
                    'amount' => $support->amount === null ? null : (int) $support->amount,
                    'itemName' => $support->item_name,
                    'serviceForm' => $support->service_form,
                    'notes' => $support->notes,
                    'eventIds' => $support->event_ids ?? [],
                    'events' => collect($support->event_ids ?? [])
                        ->map(fn (int $id): ?string => $proposal->events->firstWhere('id', $id)?->title)
                        ->filter()
                        ->values()
                        ->all(),
                    'confirmedAt' => $support->createdAt?->toIso8601String(),
                    'proof' => [
                        'available' => filled($support->proof_path),
                        'label' => $support->proof_label,
                        'uploadedAt' => $support->proof_uploaded_at?->toIso8601String(),
                        'url' => filled($support->proof_path) ? route('sponsor.proposals.proof.show', $tracking) : null,
                    ],
                ]
                : null,
            'supportTypes' => ['Dana', 'Barang', 'Jasa'],
            'eventOptions' => $this->offerEvents->options($proposal),
            'proofConfig' => [
                'max_kb' => (int) ($proofConfig['max_kb'] ?? 5120),
                'extensions' => $proofConfig['extensions'] ?? ['pdf', 'jpg', 'jpeg', 'png'],
            ],
            'offers' => $tracking->offers->map(function (Offer $offer) use ($user, $companyName, $eoName): array {
                $fromSponsor = (int) $offer->from_user_id === (int) $user->id;

                return [
                    'id' => $offer->idOffer,
                    'fromSponsor' => $fromSponsor,
                    'senderName' => $fromSponsor ? $companyName : $eoName,
                    'senderRole' => $fromSponsor ? 'Perusahaan' : 'Event Organizer',
                    'supportType' => $offer->support_type,
                    'amount' => $offer->amount === null ? null : (int) $offer->amount,
                    'status' => $offer->status,
                    'statusLabel' => $this->offerLabel($offer->status),
                    'message' => $offer->description,
                    'eventIds' => $this->offerEvents->idsFor($offer),
                    'events' => $this->offerEvents->targets($offer),
                    'createdAt' => $offer->createdAt?->toIso8601String(),
                ];
            })->values(),
            'usage' => $this->subscriptions->usage($user, 'offer_send'),
        ]);
    }

    public function offer(Request $request, TrackingPipeline $tracking): RedirectResponse
    {
        $user = $this->sponsor($request);
        $this->authorizeTracking($tracking, $user->id);
        $this->interactions->ensureTrackingCounterpartActive($tracking, $user);

        if (in_array($tracking->stage, ['deal', 'done', 'rejected'], true)) {
            return $this->error('Proposal ini sudah selesai diproses.');
        }

        $proposal = $tracking->proposal;
        abort_if($proposal === null, 404);

        $rawAmount = $request->input('amount');
        if (is_string($rawAmount) && preg_replace('/\D/', '', $rawAmount) !== '') {
            $request->merge(['amount' => (int) preg_replace('/\D/', '', $rawAmount)]);
        }

        $validated = $request->validate([
            'support_type' => ['required', 'string', 'in:Dana,Barang,Jasa,Produk,Dana & produk'],
            'amount' => ['nullable', 'required_unless:support_type,Barang,Jasa', 'integer', 'min:1'],
            'detail' => ['nullable', 'required_if:support_type,Barang,Jasa', 'string', 'max:255'],
            'message' => ['nullable', 'string', 'max:1000'],
            ...$this->offerEvents->rules($proposal),
        ], [
            'amount.required_unless' => 'Nominal bantuan wajib diisi untuk bentuk dana/produk.',
            'detail.required_if' => 'Isi nama barang atau bentuk jasa bantuan.',
        ]);

        $createdOffer = DB::transaction(function () use ($tracking, $proposal, $user, $validated): Offer {
            $lockedUser = User::query()
                ->whereKey($user->id)
                ->lockForUpdate()
                ->firstOrFail();

            $offer = Offer::create([
                'idTracking' => $tracking->idTracking,
                'from_user_id' => $lockedUser->id,
                'origin' => 'direct_offer',
                'support_type' => $validated['support_type'],
                'amount' => isset($validated['amount']) ? (int) $validated['amount'] : null,
                'description' => $validated['message'] ?? null,
                'benefits' => $validated['detail'] ?? null,
                'status' => 'pending',
            ]);

            $this->offerEvents->sync(
                $proposal,
                $offer,
                $this->offerEvents->normalize($validated['event_ids'] ?? []),
            );

            $this->gate->consume($lockedUser, 'offer_send', 'offer', $offer->idOffer);

            if (in_array($tracking->stage, ['sent', 'viewed'], true)) {
                $tracking->update(['stage' => 'negotiating']);
            }

            return $offer;
        });

        $proposal->loadMissing('user');
        $user->loadMissing('companyProfile');
        $companyName = $user->companyProfile?->companyName ?: $user->name;

        $proposal->user?->notify(new OfferActivityNotification(
            kind: 'offer_received',
            proposalId: (int) $proposal->idProposal,
            proposalTitle: (string) $proposal->title,
            partyName: $companyName,
            title: 'Penawaran baru masuk',
            message: "{$companyName} mengirim penawaran untuk proposal \"{$proposal->title}\".",
            url: route('offers.index'),
            offerId: (int) $createdOffer->idOffer,
        ));

        return $this->success('Penawaran berhasil dikirim ke EO.');
    }

    public function respond(Request $request, TrackingPipeline $tracking): RedirectResponse
    {
        $user = $this->sponsor($request);
        $this->authorizeTracking($tracking, $user->id);
        $this->interactions->ensureTrackingCounterpartActive($tracking, $user);

        if (in_array($tracking->stage, ['deal', 'done', 'rejected'], true)) {
            return $this->error('Proposal ini sudah selesai diproses.');
        }

        $validated = $request->validate([
            'action' => ['required', 'string', 'in:accept,reject'],
        ]);

        $accepted = $validated['action'] === 'accept';

        DB::transaction(function () use ($tracking, $accepted) {
            $tracking->update(['stage' => $accepted ? 'deal' : 'rejected']);

            // Semua penawaran yang masih menggantung ikut diselesaikan.
            $tracking->offers()
                ->where('status', 'pending')
                ->update(['status' => $accepted ? 'accepted' : 'rejected']);

            /*
             * Saat disetujui, siapkan konfirmasi bantuan agar form bukti
             * langsung tersedia. Target selalu diambil dari pivot offer_events
             * penawaran terakhir, termasuk bila konfirmasinya sudah ada.
             */
            if ($accepted) {
                $offer = $tracking->offers()->orderByDesc('createdAt')->first();
                $confirmation = $tracking->supportConfirmation()->first();

                if ($confirmation === null) {
                    $confirmation = SupportConfirmation::create([
                        'idTracking' => $tracking->idTracking,
                        'support_type' => $this->normalizeSupportType($offer?->support_type),
                        'amount' => $offer?->amount,
                        'item_name' => $offer?->support_type === 'Barang' ? $offer?->benefits : null,
                        'service_form' => $offer?->support_type === 'Jasa' ? $offer?->benefits : null,
                        'notes' => $offer?->description,
                        'confirmed_by' => $tracking->company_user_id,
                    ]);
                }

                if ($offer !== null) {
                    $this->offerEvents->recordDeal($confirmation, $offer);
                }
            }
        });

        $tracking->loadMissing(['proposal.user.eoProfile', 'company.companyProfile']);
        $proposal = $tracking->proposal;

        if ($proposal !== null) {
            $companyName = $user->companyProfile?->companyName ?: $user->name;
            $eo = $proposal->user;
            $eoName = $eo?->eoProfile?->eo_name ?: ($eo !== null ? $eo->name : 'Event Organizer');

            if ($accepted) {
                $eo?->notify(new OfferActivityNotification(
                    kind: 'offer_accepted',
                    proposalId: (int) $proposal->idProposal,
                    proposalTitle: (string) $proposal->title,
                    partyName: $companyName,
                    title: 'Proposal disetujui',
                    message: "{$companyName} menyetujui proposal \"{$proposal->title}\".",
                    url: route('offers.index'),
                ));

                $user->notify(new OfferActivityNotification(
                    kind: 'offer_accepted',
                    proposalId: (int) $proposal->idProposal,
                    proposalTitle: (string) $proposal->title,
                    partyName: $eoName,
                    title: 'Proposal disetujui',
                    message: "Anda menyetujui proposal \"{$proposal->title}\" dari {$eoName}.",
                    url: route('offers.index'),
                ));
            } else {
                $eo?->notify(new OfferActivityNotification(
                    kind: 'offer_rejected',
                    proposalId: (int) $proposal->idProposal,
                    proposalTitle: (string) $proposal->title,
                    partyName: $companyName,
                    title: 'Proposal ditolak',
                    message: "{$companyName} menolak proposal \"{$proposal->title}\".",
                    url: route('proposals.index', ['selected' => $proposal->idProposal]),
                ));
            }
        }

        return $this->success($accepted ? 'Proposal disetujui. Kolaborasi siap dijalankan.' : 'Proposal ditolak.');
    }

    public function download(Request $request, Proposal $proposal): StreamedResponse|RedirectResponse
    {
        $user = $this->sponsor($request);

        if (! $proposal->trackings()->where('company_user_id', $user->id)->exists()) {
            abort(403);
        }

        // P2b.0: unduh dokumen proposal oleh perusahaan juga dihitung sebagai kunjungan.
        app(ProposalService::class)->recordCompanyView($proposal, $user);

        $path = (string) $proposal->file_path;

        if ($path === '') {
            return $this->error('Proposal ini belum memiliki dokumen.');
        }

        $inlinePreview = $request->boolean('preview');
        $safeFilename = preg_replace('/[^A-Za-z0-9._-]+/', '-', basename($path)) ?: 'proposal.pdf';

        foreach (['local', 'public'] as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                if ($inlinePreview) {
                    return Storage::disk($disk)->response($path, $safeFilename, [
                        'Content-Type' => 'application/pdf',
                        'Content-Disposition' => 'inline; filename="'.$safeFilename.'"',
                        'Cache-Control' => 'private, no-store, max-age=0',
                        'X-Content-Type-Options' => 'nosniff',
                    ]);
                }

                return Storage::disk($disk)->download($path);
            }
        }

        return $this->error('Dokumen proposal belum tersedia di server.');
    }

    /**
     * Unggah bukti bantuan SETELAH konfirmasi bentuk bantuan tersimpan.
     *
     * Bukti bisa berupa bukti transfer (dana), berita serah terima
     * (barang), atau bukti bantuan jasa.
     */
    public function uploadProof(Request $request, TrackingPipeline $tracking): RedirectResponse
    {
        $user = $this->sponsor($request);
        $this->authorizeTracking($tracking, $user->id);
        $this->interactions->ensureTrackingCounterpartActive($tracking, $user);

        $tracking->loadMissing('supportConfirmation');
        $support = $tracking->supportConfirmation;

        if ($support === null) {
            return $this->error('Konfirmasi bentuk bantuan terlebih dahulu sebelum mengunggah bukti.');
        }

        if (! in_array($tracking->stage, ['deal', 'waiting_report', 'done'], true)) {
            return $this->error('Bukti hanya dapat diunggah setelah bantuan dikonfirmasi.');
        }

        $config = config('sponsormatch.support_proof');

        $validated = $request->validate([
            'proof' => [
                'required',
                'file',
                'mimes:'.implode(',', $config['extensions']),
                'max:'.$config['max_kb'],
            ],
            'proof_label' => ['nullable', 'string', 'max:100'],
        ], [
            'proof.required' => 'Pilih file bukti terlebih dahulu.',
            'proof.mimes' => 'Bukti harus berupa PDF atau gambar (JPG/PNG).',
            'proof.max' => 'Ukuran bukti maksimal '
                .round($config['max_kb'] / 1024)
                .' MB.',
        ]);

        $oldPath = $support->proof_path;
        $path = $request->file('proof')->store($config['directory'], $config['disk'] ?? 'local');

        if ($path === false) {
            return $this->error('Bukti gagal disimpan. Silakan coba lagi.');
        }

        $support->update([
            'proof_path' => $path,
            'proof_label' => filled($validated['proof_label'] ?? null)
                ? trim((string) $validated['proof_label'])
                : 'Bukti bantuan',
            'proof_uploaded_at' => now(),
        ]);

        if (filled($oldPath) && $oldPath !== $path) {
            Storage::disk($config['disk'] ?? 'local')->delete($oldPath);
        }

        return $this->success('Bukti bantuan berhasil diunggah.');
    }

    /**
     * Unduh bukti bantuan (hanya untuk perusahaan penerima proposal).
     */
    public function downloadProof(Request $request, TrackingPipeline $tracking): StreamedResponse|RedirectResponse
    {
        $user = $this->sponsor($request);
        $this->authorizeTracking($tracking, $user->id);

        $tracking->loadMissing('supportConfirmation');
        $path = (string) ($tracking->supportConfirmation?->proof_path ?? '');

        if ($path === '') {
            return $this->error('Bukti bantuan belum diunggah.');
        }

        $disk = config('sponsormatch.support_proof.disk', 'local');

        if (! Storage::disk($disk)->exists($path)) {
            return $this->error('File bukti tidak ditemukan di server.');
        }

        return Storage::disk($disk)->download($path);
    }

    /**
     * Pastikan akun yang mengakses benar-benar sponsor (perusahaan).
     */
    private function sponsor(Request $request): User
    {
        $user = $request->user();

        abort_unless($user && $user->isCompany(), 403, 'Halaman ini khusus akun sponsor.');

        return $user;
    }

    private function authorizeTracking(TrackingPipeline $tracking, int $userId): void
    {
        abort_unless((int) $tracking->company_user_id === $userId, 403);
    }

    private function documentExists(Proposal $proposal): bool
    {
        $path = (string) $proposal->file_path;

        if ($path === '') {
            return false;
        }

        return Storage::disk('local')->exists($path) || Storage::disk('public')->exists($path);
    }

    private function stageLabel(string $stage): string
    {
        return match ($stage) {
            'sent' => 'Baru dikirim',
            'viewed' => 'Sudah dibuka',
            'negotiating' => 'Negosiasi',
            'deal' => 'Disetujui',
            'waiting_report' => 'Menunggu laporan',
            'done' => 'Selesai',
            'rejected' => 'Ditolak',
            default => $stage,
        };
    }

    /**
     * Samakan jenis dukungan lama (Produk/Dana & produk) ke tiga bentuk
     * bantuan yang dipakai pada konfirmasi & bukti.
     */
    private function normalizeSupportType(?string $type): string
    {
        return match ($type) {
            'Barang', 'Produk' => 'Barang',
            'Jasa' => 'Jasa',
            default => 'Dana',
        };
    }

    private function offerLabel(string $status): string
    {
        return match ($status) {
            'pending' => 'Menunggu respons',
            'accepted' => 'Diterima',
            'rejected' => 'Ditolak',
            'counter' => 'Penawaran balik',
            default => $status,
        };
    }
}
