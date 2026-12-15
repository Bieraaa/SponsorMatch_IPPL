<?php

namespace App\Http\Controllers;

use App\Models\Offer;
use App\Models\Proposal;
use App\Models\SupportConfirmation;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Notifications\OfferActivityNotification;
use App\Services\FeatureGate;
use App\Services\InteractionGuard;
use App\Services\OfferEventService;
use App\Services\SubscriptionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Halaman negosiasi "Penawaran" untuk kedua peran.
 *
 * Satu baris `offer` selalu dikirim oleh salah satu pihak:
 *   - perusahaan → EO (penawaran awal / balasan)
 *   - EO → perusahaan (counter offer)
 *
 * Hanya PIHAK PENERIMA yang boleh merespons, dan hanya selama statusnya
 * masih `pending`. Aksi yang tersedia:
 *   accept  → penawaran diterima, tracking menjadi `deal`, penawaran lain
 *             pada tracking yang sama ditutup.
 *   reject  → penawaran ditolak. Tracking tetap terbuka (kembali ke
 *             `viewed`) bila tidak ada penawaran lain yang menggantung.
 *   counter → penerima mengirim penawaran balik sebagai baris baru
 *             (parent_offer_id), sedangkan penawaran lama menjadi `counter`.
 *
 * Halaman dan endpoint ini TIDAK menduplikasi alur pengiriman proposal.
 * Semuanya memakai `trackingpipeline` + `offer` yang sudah ada.
 */
class OfferController extends Controller
{
    /** Jenis dukungan yang sama dengan form penawaran sponsor. */
    private const SUPPORT_TYPES = ['Dana', 'Produk', 'Dana & produk', 'Jasa'];

    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly FeatureGate $gate,
        private readonly OfferEventService $offerEvents,
        private readonly InteractionGuard $interactions,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->participant($request);

        $offers = Offer::query()
            ->whereHas('tracking', fn (Builder $query) => $this->scopeForUser($query, $user))
            ->with([
                'tracking.proposal.kategori',
                'tracking.proposal.user.eoProfile',
                'tracking.proposal.events',
                'events',
                'tracking.company.companyProfile',
                'tracking.campaign',
                'fromUser.companyProfile',
                'fromUser.eoProfile',
            ])
            ->orderByDesc('createdAt')
            ->orderByDesc('idOffer')
            ->get();

        $items = $offers
            ->map(fn (Offer $offer) => $this->present($offer, $user))
            ->filter()
            ->values();

        $statCards = $this->buildStatCards($items, $user);

        return Inertia::render('offers/Index', [
            'items' => $items,
            'counts' => [
                'all' => $items->count(),
                'action' => $items->where('can_respond', true)->count(),
                'negotiating' => $items->whereIn('status', ['pending', 'counter'])->count(),
                'accepted' => $items->where('status', 'accepted')->count(),
                'rejected' => $items->where('status', 'rejected')->count(),
                'completed' => $items->where('is_completed', true)->count(),
            ],
            'statCards' => $statCards,
            'supportTypes' => self::SUPPORT_TYPES,
            'role' => $user->isCompany() ? 'company' : 'eo',
            'usage' => $this->subscriptions->usage($user, 'offer_send'),
        ]);
    }

    public function respond(Request $request, Offer $offer): RedirectResponse
    {
        $user = $this->participant($request);

        $offer->loadMissing(['tracking.proposal', 'tracking.company.companyProfile']);
        $tracking = $offer->tracking;

        abort_if($tracking === null, 404);
        abort_if($tracking->proposal === null, 404);
        $proposal = $tracking->proposal;

        $this->authorizeParticipant($tracking, $user);

        // Pekerjaan 1: pembekuan penawaran saat pihak lain disanksi.
        $this->interactions->ensureTrackingCounterpartActive($tracking, $user);

        // Pengirim tidak boleh merespons penawarannya sendiri.
        abort_if(
            (int) $offer->from_user_id === (int) $user->id,
            403,
            'Anda tidak dapat merespons penawaran yang Anda kirim sendiri.',
        );

        if ($offer->status !== 'pending') {
            return $this->error('Penawaran ini sudah direspons.');
        }

        if (in_array($tracking->stage, ['deal', 'done', 'rejected'], true)) {
            return $this->error('Negosiasi untuk proposal ini sudah selesai.');
        }

        // Nilai rupiah boleh dikirim dengan pemisah ribuan.
        $rawAmount = $request->input('amount');

        if (is_string($rawAmount) && preg_replace('/\D/', '', $rawAmount) !== '') {
            $request->merge(['amount' => (int) preg_replace('/\D/', '', $rawAmount)]);
        }

        $validated = $request->validate([
            'action' => ['required', 'string', 'in:accept,reject,counter'],
            'reject_reason' => ['nullable', 'string', 'max:1000'],
            'support_type' => [
                'nullable',
                'required_if:action,counter',
                'string',
                'in:'.implode(',', self::SUPPORT_TYPES),
            ],
            'amount' => ['nullable', 'required_if:action,counter', 'integer', 'min:1'],
            'message' => ['nullable', 'string', 'max:1000'],
            'benefits' => ['nullable', 'string', 'max:1000'],
            ...$this->offerEvents->rules($proposal),
        ]);

        // EO hanya boleh counter bila Premium. Accept/reject tetap gratis.
        if ($validated['action'] === 'counter' && $user->isEventOrganizer()) {
            $this->gate->ensurePremium($user, 'offer_counter');
        }

        return match ($validated['action']) {
            'accept' => $this->accept($offer, $tracking, $proposal, $user),
            'reject' => $this->reject($offer, $tracking, $proposal, $user, $validated),
            'counter' => $this->counter($offer, $tracking, $proposal, $user, $validated),
        };
    }

    private function accept(Offer $offer, TrackingPipeline $tracking, Proposal $proposal, User $acceptor): RedirectResponse
    {
        DB::transaction(function () use ($offer, $tracking): void {
            $offer->update(['status' => 'accepted']);
            $tracking->update(['stage' => 'deal']);

            // Negosiasi selesai: semua penawaran lain yang masih terbuka
            // ditutup agar tidak ada dua kesepakatan pada tracking yang sama.
            $tracking->offers()
                ->where('idOffer', '!=', $offer->idOffer)
                ->whereIn('status', ['pending', 'counter'])
                ->update(['status' => 'rejected', 'rejectReason' => 'Negosiasi ditutup karena ada penawaran lain yang disetujui.']);

            // Data kesepakatan harus menyimpan target rangkaian yang disetujui,
            // baik konfirmasinya baru dibuat maupun sudah ada sebelumnya.
            $confirmation = $tracking->supportConfirmation()->first();

            if ($confirmation === null) {
                $supportType = $this->dealSupportType($offer->support_type);
                $confirmation = SupportConfirmation::create([
                    'idTracking' => $tracking->idTracking,
                    'support_type' => $supportType,
                    'amount' => $offer->amount,
                    'item_name' => in_array($supportType, ['Barang', 'Produk'], true) ? $offer->benefits : null,
                    'service_form' => $supportType === 'Jasa' ? $offer->benefits : null,
                    'notes' => $offer->description,
                    'confirmed_by' => $tracking->company_user_id,
                ]);
            }

            $this->offerEvents->recordDeal($confirmation, $offer);
        });

        $this->notifyOfferAccepted($offer, $tracking, $proposal, $acceptor);

        return $this->success('Penawaran disetujui. Proposal ini sekarang berstatus deal.');
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function reject(Offer $offer, TrackingPipeline $tracking, Proposal $proposal, User $rejector, array $validated): RedirectResponse
    {
        DB::transaction(function () use ($offer, $tracking, $validated): void {
            $offer->update([
                'status' => 'rejected',
                'rejectReason' => filled($validated['reject_reason'] ?? null)
                    ? trim((string) $validated['reject_reason'])
                    : null,
            ]);

            $stillOpen = $tracking->offers()
                ->whereIn('status', ['pending', 'counter'])
                ->exists();

            // Penolakan tidak otomatis menutup jalur negosiasi. Bila tidak
            // ada penawaran lain, tracking kembali ke `viewed` supaya salah
            // satu pihak masih bisa mengirim penawaran baru.
            if (! $stillOpen && $tracking->stage === 'negotiating') {
                $tracking->update(['stage' => 'viewed']);
            }
        });

        $this->notifyOfferRejected($offer, $tracking, $proposal, $rejector);

        return $this->success('Penawaran ditolak.');
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function counter(Offer $offer, TrackingPipeline $tracking, Proposal $proposal, User $user, array $validated): RedirectResponse
    {
        $counterOffer = DB::transaction(function () use ($offer, $tracking, $proposal, $user, $validated): Offer {
            $lockedUser = User::query()
                ->whereKey($user->id)
                ->lockForUpdate()
                ->firstOrFail();

            $counter = Offer::create([
                'idTracking' => $tracking->idTracking,
                'from_user_id' => $lockedUser->id,
                'parent_offer_id' => $offer->idOffer,
                'origin' => 'counter_offer',
                'support_type' => $validated['support_type'],
                'amount' => (int) $validated['amount'],
                'description' => filled($validated['message'] ?? null)
                    ? trim((string) $validated['message'])
                    : null,
                'benefits' => filled($validated['benefits'] ?? null)
                    ? trim((string) $validated['benefits'])
                    : null,
                'status' => 'pending',
            ]);

            // Tanpa `event_ids`, counter mewarisi target induk. Bila field
            // dikirim (termasuk array kosong), target diganti/ dikosongkan.
            if (array_key_exists('event_ids', $validated)) {
                $this->offerEvents->sync(
                    $proposal,
                    $counter,
                    $this->offerEvents->normalize($validated['event_ids']),
                );
            } else {
                $this->offerEvents->inherit($proposal, $offer, $counter);
            }

            // Counter adalah baris penawaran baru. Perusahaan Gratis memakai
            // token D5; EO Premium tidak memakai token.
            if ($lockedUser->isCompany()) {
                $this->gate->consume($lockedUser, 'offer_send', 'offer', $counter->idOffer);
            }

            // Penawaran lama ditandai sebagai counter agar rantai negosiasi
            // tetap terlihat di riwayat.
            $offer->update(['status' => 'counter']);

            if ($tracking->stage !== 'negotiating') {
                $tracking->update(['stage' => 'negotiating']);
            }

            return $counter;
        });

        $this->notifyOfferCountered($counterOffer, $tracking, $proposal, $user);

        return $this->success('Penawaran balik berhasil dikirim.');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function present(Offer $offer, User $user): ?array
    {
        $tracking = $offer->tracking;
        $proposal = $tracking?->proposal;

        if ($tracking === null || $proposal === null) {
            return null;
        }

        $company = $tracking->company;
        $companyProfile = $company?->companyProfile;
        $companyName = $companyProfile?->companyName
            ?: ($company?->name ?? 'Perusahaan');

        $eo = $proposal->user;
        $eoProfile = $eo?->eoProfile;
        $eoName = $eoProfile?->eo_name
            ?: ($eo?->name ?? 'Event Organizer');

        $fromMe = (int) $offer->from_user_id === (int) $user->id;
        $viewerIsCompany = (int) $tracking->company_user_id === (int) $user->id;

        $counterpartId = $viewerIsCompany ? (int) $eo?->id : (int) $company?->id;
        $counterpartName = $viewerIsCompany ? $eoName : $companyName;
        $counterpartAvatar = $viewerIsCompany ? $eo?->avatar : $companyProfile?->logoUrl();
        $counterpartUrl = $viewerIsCompany
            ? ($eo !== null ? route('accounts.show', $eo->id) : null)
            : ($company !== null ? route('companies.show', $company->id) : null);
        $counterpartRoleLabel = $viewerIsCompany ? 'Event Organizer' : 'Perusahaan';

        $senderIsCompany = (int) $offer->from_user_id === (int) $tracking->company_user_id;
        $senderName = $senderIsCompany ? $companyName : $eoName;
        $senderRoleLabel = $senderIsCompany ? 'Perusahaan' : 'Event Organizer';
        $senderAvatar = $senderIsCompany ? $companyProfile?->logoUrl() : $eo?->avatar;
        $senderUrl = $senderIsCompany
            ? ($company !== null ? route('companies.show', $company->id) : null)
            : ($eo !== null ? route('accounts.show', $eo->id) : null);

        $canRespond = ! $fromMe
            && $offer->status === 'pending'
            && ! in_array($tracking->stage, ['deal', 'done', 'rejected'], true);

        $proposalUrl = $viewerIsCompany
            ? route('sponsor.proposals.show', $tracking->idTracking)
            : route('proposals.index', ['selected' => $proposal->idProposal]);

        $proposalEnded = $proposal->hasEnded();
        $isCompleted = $tracking->stage === 'done' || $proposalEnded;

        return [
            'id' => (int) $offer->idOffer,
            'parent_id' => $offer->parent_offer_id === null ? null : (int) $offer->parent_offer_id,
            'status' => $offer->status,
            'status_label' => $this->statusLabel($offer->status),
            'from_me' => $fromMe,
            'can_respond' => $canRespond,
            'support_type' => $offer->support_type,
            'amount' => $offer->amount === null ? null : (int) $offer->amount,
            'description' => $offer->description,
            'benefits' => $offer->benefits,
            'reject_reason' => $offer->rejectReason,
            'event_ids' => $this->offerEvents->idsFor($offer),
            'events' => $this->offerEvents->targets($offer),
            'available_events' => $this->offerEvents->options($proposal),
            'created_at' => $offer->createdAt?->toIso8601String(),
            'proposal' => [
                'id' => (int) $proposal->idProposal,
                'title' => $proposal->title,
                'category' => $proposal->kategori?->name,
                'location' => $proposal->location,
                'period' => $this->formatProposalPeriod($proposal),
                'owner_name' => $eoName,
                'ended' => $proposalEnded,
                'url' => $proposalUrl,
            ],
            'company_name' => $companyName,
            'counterpart_id' => $counterpartId,
            'counterpart_name' => $counterpartName,
            'counterpart_avatar' => $counterpartAvatar,
            'counterpart_url' => $counterpartUrl,
            'counterpart_role_label' => $counterpartRoleLabel,
            'sender_name' => $senderName,
            'sender_role_label' => $senderRoleLabel,
            'sender_avatar' => $senderAvatar,
            'sender_url' => $senderUrl,
            'sender_label' => $fromMe
                ? 'Anda'
                : $counterpartName,
            'campaign_title' => $tracking->campaign?->title,
            'deal' => in_array($tracking->stage, ['deal', 'waiting_report', 'done'], true),
            'is_completed' => $isCompleted,
        ];
    }

    /**
     * Lima kartu statistik halaman Penawaran mengikuti struktur Proposal Saya
     * dan disesuaikan dengan peran (perusahaan vs Event Organizer).
     *
     * Jendela waktu: "Total keseluruhan" (sesuai daftar penawaran yang tampil).
     *
     * @param  iterable<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function buildStatCards(iterable $items, User $user): array
    {
        $collection = collect($items);
        $isCompany = $user->isCompany();
        $primaryCount = $isCompany
            ? $collection->where('from_me', true)->count()
            : $collection->where('from_me', false)->count();
        $approvedCount = $collection->where('status', 'accepted')->count();
        $waitingCount = $collection
            ->filter(fn (array $item): bool => $item['status'] === 'pending' && ! $item['is_completed'])
            ->count();
        $rejectedCount = $collection->where('status', 'rejected')->count();
        $completedCount = $collection->where('is_completed', true)->count();

        return [
            [
                'key' => $isCompany ? 'sent' : 'incoming',
                'label' => $isCompany ? 'Penawaran Terkirim' : 'Penawaran Masuk',
                'value' => $primaryCount,
                'icon' => $isCompany ? 'send' : 'inbox',
                'tone' => 'blue',
                'hint' => $isCompany
                    ? 'Penawaran yang dikirim ke Event Organizer'
                    : 'Penawaran sponsor yang masuk ke proposal',
                'windowLabel' => 'Total keseluruhan',
            ],
            [
                'key' => 'approved',
                'label' => 'Disetujui',
                'value' => $approvedCount,
                'icon' => 'check',
                'tone' => 'emerald',
                'hint' => 'Kesepakatan yang sudah tercapai',
                'windowLabel' => 'Total keseluruhan',
            ],
            [
                'key' => 'waiting',
                'label' => 'Menunggu Respons',
                'value' => $waitingCount,
                'icon' => 'clock',
                'tone' => 'amber',
                'hint' => 'Penawaran aktif yang menunggu jawaban',
                'windowLabel' => 'Total keseluruhan',
            ],
            [
                'key' => 'rejected',
                'label' => 'Ditolak',
                'value' => $rejectedCount,
                'icon' => 'x',
                'tone' => 'red',
                'hint' => 'Penawaran yang tidak dilanjutkan',
                'windowLabel' => 'Total keseluruhan',
            ],
            [
                'key' => 'completed',
                'label' => 'Selesai',
                'value' => $completedCount,
                'icon' => 'flag',
                'tone' => 'slate',
                'hint' => 'Kolaborasi selesai atau acara telah berakhir',
                'windowLabel' => 'Total keseluruhan',
            ],
        ];
    }

    private function formatProposalPeriod(Proposal $proposal): string
    {
        if ($proposal->start_date->isSameDay($proposal->end_date)) {
            return $proposal->start_date->translatedFormat('d M Y');
        }

        if ($proposal->start_date->isSameMonth($proposal->end_date)) {
            return $proposal->start_date->format('d')
                .'–'
                .$proposal->end_date->translatedFormat('d M Y');
        }

        return $proposal->start_date->translatedFormat('d M Y')
            .' – '
            .$proposal->end_date->translatedFormat('d M Y');
    }

    /**
     * Batasi query tracking sesuai peran: EO sebagai pemilik proposal,
     * perusahaan sebagai penerima proposal.
     *
     * @param  Builder<TrackingPipeline>  $query
     */
    private function scopeForUser(Builder $query, User $user): Builder
    {
        if ($user->isCompany()) {
            return $query->where('company_user_id', $user->id);
        }

        return $query->whereHas(
            'proposal',
            fn (Builder $proposal) => $proposal->where('idUser', $user->id),
        );
    }

    private function authorizeParticipant(TrackingPipeline $tracking, User $user): void
    {
        $isCompany = (int) $tracking->company_user_id === (int) $user->id;
        $isOwner = (int) $tracking->proposal?->idUser === (int) $user->id;

        abort_unless($isCompany || $isOwner, 403, 'Anda tidak berhak mengakses penawaran ini.');
    }

    private function participant(Request $request): User
    {
        $user = $request->user();

        abort_unless(
            $user && ($user->isCompany() || $user->isEventOrganizer()),
            403,
            'Halaman ini hanya untuk akun Event Organizer atau Perusahaan.',
        );

        return $user;
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            'pending' => 'Menunggu respons',
            'accepted' => 'Diterima',
            'rejected' => 'Ditolak',
            'counter' => 'Penawaran balik',
            default => $status,
        };
    }

    private function dealSupportType(?string $supportType): string
    {
        return match ($supportType) {
            'Barang', 'Produk' => 'Barang',
            'Jasa' => 'Jasa',
            default => 'Dana',
        };
    }

    private function notifyOfferAccepted(Offer $offer, TrackingPipeline $tracking, Proposal $proposal, User $acceptor): void
    {
        $tracking->loadMissing(['company.companyProfile', 'proposal.user.eoProfile']);
        $company = $tracking->company;
        $eo = $proposal->user;

        $companyName = $company?->companyProfile?->companyName ?: ($company !== null ? $company->name : 'Perusahaan');
        $eoName = $eo?->eoProfile?->eo_name ?: ($eo !== null ? $eo->name : 'Event Organizer');
        $acceptorName = $acceptor->isCompany() ? $companyName : $eoName;
        $senderName = (int) $offer->from_user_id === (int) $tracking->company_user_id ? $companyName : $eoName;

        $url = route('offers.index');

        // Kirim notifikasi ke KEDUA pihak: pengirim penawaran dan penerima (konfirmasi).
        if ($eo !== null) {
            $eoIsAcceptor = (int) $eo->id === (int) $acceptor->id;
            $eo->notify(new OfferActivityNotification(
                kind: 'offer_accepted',
                proposalId: (int) $proposal->idProposal,
                proposalTitle: (string) $proposal->title,
                partyName: $companyName,
                title: $eoIsAcceptor ? 'Penawaran disetujui' : 'Penawaran Anda disetujui',
                message: $eoIsAcceptor
                    ? "Anda menyetujui penawaran dari {$companyName} untuk proposal \"{$proposal->title}\"."
                    : "{$acceptorName} menyetujui penawaran untuk proposal \"{$proposal->title}\".",
                url: $url,
                offerId: (int) $offer->idOffer,
            ));
        }

        if ($company !== null) {
            $companyIsAcceptor = (int) $company->id === (int) $acceptor->id;
            $company->notify(new OfferActivityNotification(
                kind: 'offer_accepted',
                proposalId: (int) $proposal->idProposal,
                proposalTitle: (string) $proposal->title,
                partyName: $eoName,
                title: $companyIsAcceptor ? 'Penawaran disetujui' : 'Penawaran Anda disetujui',
                message: $companyIsAcceptor
                    ? "Anda menyetujui penawaran dari {$senderName} untuk proposal \"{$proposal->title}\"."
                    : "{$acceptorName} menyetujui penawaran untuk proposal \"{$proposal->title}\".",
                url: $url,
                offerId: (int) $offer->idOffer,
            ));
        }
    }

    private function notifyOfferRejected(Offer $offer, TrackingPipeline $tracking, Proposal $proposal, User $rejector): void
    {
        $tracking->loadMissing(['company.companyProfile', 'proposal.user.eoProfile']);
        $company = $tracking->company;
        $eo = $proposal->user;

        $companyName = $company?->companyProfile?->companyName ?: ($company !== null ? $company->name : 'Perusahaan');
        $eoName = $eo?->eoProfile?->eo_name ?: ($eo !== null ? $eo->name : 'Event Organizer');

        $sender = (int) $offer->from_user_id === (int) $tracking->company_user_id ? $company : $eo;
        $rejectorName = $rejector->isCompany() ? $companyName : $eoName;

        if ($sender === null) {
            return;
        }

        $sender->notify(new OfferActivityNotification(
            kind: 'offer_rejected',
            proposalId: (int) $proposal->idProposal,
            proposalTitle: (string) $proposal->title,
            partyName: $rejectorName,
            title: 'Penawaran ditolak',
            message: "{$rejectorName} menolak penawaran untuk proposal \"{$proposal->title}\".",
            url: route('offers.index'),
            offerId: (int) $offer->idOffer,
        ));
    }

    private function notifyOfferCountered(Offer $counterOffer, TrackingPipeline $tracking, Proposal $proposal, User $sender): void
    {
        $tracking->loadMissing(['company.companyProfile', 'proposal.user.eoProfile']);
        $company = $tracking->company;
        $eo = $proposal->user;

        $companyName = $company?->companyProfile?->companyName ?: ($company !== null ? $company->name : 'Perusahaan');
        $eoName = $eo?->eoProfile?->eo_name ?: ($eo !== null ? $eo->name : 'Event Organizer');

        $senderIsCompany = (int) $sender->id === (int) $tracking->company_user_id;
        $recipient = $senderIsCompany ? $eo : $company;
        $senderName = $senderIsCompany ? $companyName : $eoName;

        if ($recipient === null) {
            return;
        }

        $recipient->notify(new OfferActivityNotification(
            kind: 'offer_countered',
            proposalId: (int) $proposal->idProposal,
            proposalTitle: (string) $proposal->title,
            partyName: $senderName,
            title: 'Penawaran balik masuk',
            message: "{$senderName} mengirim penawaran balik untuk proposal \"{$proposal->title}\".",
            url: route('offers.index'),
            offerId: (int) $counterOffer->idOffer,
        ));
    }

    private function success(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }

    private function error(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

        return back();
    }
}
