<?php

namespace App\Services;

use App\Enums\ProposalStatus;
use App\Models\FollowUpLog;
use App\Models\Offer;
use App\Models\Proposal;
use App\Models\ProposalViewLog;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Notifications\ProposalViewedNotification;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Seluruh logika data untuk halaman "Proposal Saya".
 *
 * Prinsip: TIDAK ADA angka dummy. Semua statistik, grafik, daftar tindak
 * lanjut, dan panel detail dihitung dari tabel nyata
 * (proposal, trackingpipeline, offer, follow_up_logs, proposalviewlogs,
 * event_reports).
 *
 * Status proposal tidak disimpan terpisah di database, tapi DITURUNKAN:
 *   proposal.status = 'draft'                        → Draft
 *   tracking stage 'deal'/'done' atau offer accepted → Disetujui
 *   tracking stage 'viewed'/'negotiating'/...        → Menunggu Respons
 *   tracking stage 'rejected' atau offer rejected    → Ditolak
 *   sisanya                                          → Terkirim
 *
 * Ekspresi SQL yang sama dipakai untuk SELECT (isi tabel) dan WHERE
 * (filter tab), jadi hasil filter selalu konsisten dengan isi tabel.
 */
class ProposalService
{
    /** Batas cooldown follow-up manual: maks 1x per 24 jam bergulir per (proposal, perusahaan). */
    public const MANUAL_FOLLOW_UP_COOLDOWN_HOURS = 24;

    /** Periode tampil di panel "Perlu Follow Up Proposal": dianggap sudah ditindaklanjuti bila ada log < 7 hari. */
    private const FOLLOW_UP_WINDOW_DAYS = 7;

    /** Jumlah item maksimal pada panel "Perlu Tindak Lanjut". */
    private const FOLLOW_UP_LIMIT = 5;

    /** Tahap tracking yang sudah selesai/final sehingga tidak lagi perlu follow-up proposal. */
    private const FINAL_TRACKING_STAGES = ['deal', 'waiting_report', 'done', 'rejected'];

    /**
     * Apakah tanggal event proposal sudah lewat?
     *
     * Batasnya akhir hari `end_date`, sehingga pada hari terakhir event EO
     * masih boleh mengirim proposal ke sponsor baru.
     */
    public function eventEnded(Proposal $proposal): bool
    {
        $end = $proposal->end_date;

        return $end !== null && $end->copy()->endOfDay()->isPast();
    }

    /**
     * Proposal masih boleh dikirim ke sponsor BARU bila sudah terbit dan
     * eventnya belum selesai. Sponsor yang sudah pernah dikirimi hanya bisa
     * di-follow up.
     */
    public function canSendMore(Proposal $proposal): bool
    {
        return $proposal->status !== 'draft' && ! $this->eventEnded($proposal);
    }

    /**
     * Apakah proposal punya kolaborasi yang masih bisa dilaporkan?
     *
     * Sama dengan syarat pengiriman laporan event: minimal satu tracking
     * berstage `deal` atau `waiting_report`. Setelah laporan dikirim, semua
     * tracking berubah menjadi `done` sehingga tidak bisa dilaporkan lagi.
     */
    public function canSubmitReport(Proposal $proposal): bool
    {
        return $proposal->trackings->contains(
            fn (TrackingPipeline $tracking): bool => in_array($tracking->stage, ['deal', 'waiting_report'], true),
        );
    }

    /**
     * Ekspresi SQL status proposal yang diturunkan dari tracking & offer.
     *
     * @param  string  $alias  nama tabel/alias proposal pada query
     */
    public function statusSql(string $alias = 'proposal'): string
    {
        return <<<SQL
            CASE
                WHEN {$alias}.status = 'draft' THEN 'draft'
                WHEN EXISTS (
                        SELECT 1 FROM trackingpipeline t
                        WHERE t.idProposal = {$alias}.idProposal
                          AND t.stage IN ('deal', 'done')
                    )
                  OR EXISTS (
                        SELECT 1 FROM trackingpipeline t
                        JOIN offer o ON o.idTracking = t.idTracking
                        WHERE t.idProposal = {$alias}.idProposal
                          AND o.status = 'accepted'
                    )
                    THEN 'approved'
                WHEN EXISTS (
                        SELECT 1 FROM trackingpipeline t
                        WHERE t.idProposal = {$alias}.idProposal
                          AND t.stage IN ('viewed', 'negotiating', 'waiting_report')
                    )
                    THEN 'waiting'
                WHEN EXISTS (
                        SELECT 1 FROM trackingpipeline t
                        WHERE t.idProposal = {$alias}.idProposal
                          AND t.stage = 'rejected'
                    )
                  OR EXISTS (
                        SELECT 1 FROM trackingpipeline t
                        JOIN offer o ON o.idTracking = t.idTracking
                        WHERE t.idProposal = {$alias}.idProposal
                          AND o.status = 'rejected'
                    )
                    THEN 'rejected'
                WHEN EXISTS (
                        SELECT 1 FROM trackingpipeline t
                        WHERE t.idProposal = {$alias}.idProposal
                    )
                    THEN 'sent'
                WHEN {$alias}.status = 'published' THEN 'ready'
                ELSE 'sent'
            END
        SQL;
    }

    /**
     * Query dasar daftar proposal milik user (EO) + eager loading relasi.
     *
     * @param  Builder<Proposal>  $query
     * @return Builder<Proposal>
     */
    public function baseQuery(User $user, string $search = ''): Builder
    {
        $query = Proposal::query()
            ->where('proposal.idUser', $user->id)
            ->with([
                'kategori',
                'trackings.company.companyProfile',
                'trackings.campaign.kategori',
                'trackings.offers',
            ]);

        $search = trim($search);

        if ($search !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';

            $query->where(function (Builder $q) use ($like) {
                $q->where('proposal.title', 'like', $like)
                    ->orWhere('proposal.location', 'like', $like)
                    ->orWhereHas('kategori', fn (Builder $k) => $k->where('name', 'like', $like))
                    ->orWhereHas('trackings.company', fn (Builder $c) => $c->where('name', 'like', $like))
                    ->orWhereHas('trackings.company.companyProfile', fn (Builder $p) => $p->where('companyName', 'like', $like));
            });
        }

        return $query;
    }

    /**
     * Filter berdasarkan status turunan.
     *
     * @param  Builder<Proposal>  $query
     * @return Builder<Proposal>
     */
    public function filterByStatus(Builder $query, ProposalStatus $status): Builder
    {
        return $query->whereRaw($this->statusSql().' = ?', [$status->value]);
    }

    /**
     * Jumlah proposal per status (untuk angka pada tab).
     *
     * @return array<string, int>
     */
    public function statusCounts(User $user, string $search = ''): array
    {
        $query = DB::table('proposal as p')
            ->where('p.idUser', $user->id)
            ->whereNull('p.deleteAt');

        $search = trim($search);

        if ($search !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';

            $query->where(function ($sub) use ($like) {
                $sub->where('p.title', 'like', $like)
                    ->orWhere('p.location', 'like', $like)
                    ->orWhereExists(function ($q) use ($like) {
                        $q->select(DB::raw(1))
                            ->from('kategori as k')
                            ->whereColumn('k.idKategori', 'p.idKategori')
                            ->where('k.name', 'like', $like);
                    })
                    ->orWhereExists(function ($q) use ($like) {
                        $q->select(DB::raw(1))
                            ->from('trackingpipeline as t')
                            ->join('users as u', 'u.id', '=', 't.company_user_id')
                            ->leftJoin('company_profiles as cp', 'cp.idUser', '=', 'u.id')
                            ->whereColumn('t.idProposal', 'p.idProposal')
                            ->where(fn ($q2) => $q2->where('u.name', 'like', $like)->orWhere('cp.companyName', 'like', $like));
                    });
            });
        }

        $rows = $query
            ->selectRaw($this->statusSql('p').' as proposal_status')
            ->selectRaw('count(*) as total')
            ->groupBy('proposal_status')
            ->get();

        $counts = ['all' => 0];

        foreach (ProposalStatus::tabs() as $status) {
            $counts[$status->value] = 0;
        }

        foreach ($rows as $row) {
            $counts['all'] += (int) $row->total;
            $counts[(string) $row->proposal_status] = (int) $row->total;
        }

        return $counts;
    }

    /**
     * Hitung proposal per tahap pipeline untuk Dashboard EO.
     *
     * Memakai statusSql() supaya tiap proposal dihitung SATU kali dan angkanya
     * sama dengan halaman "Proposal Saya". Status 'waiting' dipecah menjadi
     * 'viewed' (Ditinjau) dan 'negotiating' (Negosiasi).
     *
     * @return array<string, int>
     */
    public function pipelineCounts(User $user): array
    {
        $base = $this->statusSql('p');

        $rows = DB::table('proposal as p')
            ->where('p.idUser', $user->id)
            ->whereNull('p.deleteAt')
            ->selectRaw("CASE
                WHEN ({$base}) = 'waiting' THEN (
                    CASE WHEN EXISTS (
                        SELECT 1 FROM trackingpipeline t
                        WHERE t.idProposal = p.idProposal AND t.stage = 'negotiating'
                    ) THEN 'negotiating' ELSE 'viewed' END
                )
                ELSE ({$base})
            END as tahap")
            ->selectRaw('count(*) as total')
            ->groupBy('tahap')
            ->get()
            ->pluck('total', 'tahap');

        return [
            'draft' => (int) $rows->get('draft', 0),
            'dikirim' => (int) $rows->get('sent', 0),
            'ditinjau' => (int) $rows->get('viewed', 0),
            'negosiasi' => (int) $rows->get('negotiating', 0),
            'disetujui' => (int) $rows->get('approved', 0),
            'ditolak' => (int) $rows->get('rejected', 0),
            'siap_dikirim' => (int) $rows->get('ready', 0),
        ];
    }

    /**
     * Lima kartu statistik + indikator perubahan vs periode sebelumnya.
     *
     * Angka dihitung dari proposal yang DIKIRIM ke sponsor (ada tracking)
     * dalam periode berjalan (`$days` hari terakhir), dibandingkan dengan
     * periode sebelumnya (`$days` hari sebelum itu).
     *
     * Hubungan antar kartu:
     *  - `sent`      : volume seluruh proposal yang dikirim pada periode ini (induk).
     *  - `approved`  : proposal berstatus disetujui (dapat tumpang tindih dengan
     *                  `completed` bila acara yang disetujui sudah lewat/selesai).
     *  - `waiting`   : menunggu respons dan BELUM selesai (saling lepas dengan `completed`).
     *  - `rejected`  : proposal ditolak.
     *  - `completed` : tanggal selesai acara sudah lewat atau tracking sudah `done`.
     *
     * @return array<int, array<string, mixed>>
     */
    public function stats(User $user, int $days = 30): array
    {
        $now = Carbon::now();
        $current = $this->countStatuses($user, $now->copy()->subDays($days), $now);
        $previous = $this->countStatuses($user, $now->copy()->subDays($days * 2), $now->copy()->subDays($days));
        $windowLabel = $days.' hari terakhir';

        $definitions = [
            ['key' => 'sent', 'label' => 'Proposal Terkirim'],
            ['key' => 'approved', 'label' => 'Proposal Disetujui'],
            ['key' => 'waiting', 'label' => 'Menunggu Respons'],
            ['key' => 'rejected', 'label' => 'Proposal Ditolak'],
            ['key' => 'completed', 'label' => 'Proposal Selesai'],
        ];

        return array_map(function (array $definition) use ($current, $previous, $windowLabel) {
            $value = $current[$definition['key']] ?? 0;
            $before = $previous[$definition['key']] ?? 0;

            return [
                'key' => $definition['key'],
                'label' => $definition['label'],
                'value' => $value,
                'previous' => $before,
                // null = tidak ada pembanding (periode sebelumnya kosong -> UI menampilkan "—")
                'change' => $before > 0 ? round((($value - $before) / $before) * 100, 1) : null,
                'windowLabel' => $windowLabel,
            ];
        }, $definitions);
    }

    /**
     * Hitung jumlah proposal per status dalam rentang tanggal tertentu.
     *
     * "sent" dihitung sebagai VOLUME pengiriman: jumlah proposal berbeda
     * yang DIKIRIM ke sponsor pada periode tersebut (apa pun statusnya
     * sekarang). Proposal yang tanggal acaranya sudah lewat atau sudah
     * memiliki tracking `done` dihitung pada `completed` dan TIDAK dihitung
     * pada `waiting`.
     *
     * @return array<string, int>
     */
    private function countStatuses(User $user, Carbon $from, Carbon $to): array
    {
        $rows = DB::table('proposal as p')
            ->where('p.idUser', $user->id)
            ->whereNull('p.deleteAt')
            ->whereExists(function ($query) use ($from, $to) {
                $query->select(DB::raw(1))
                    ->from('trackingpipeline as t')
                    ->whereColumn('t.idProposal', 'p.idProposal')
                    ->whereBetween('t.createdAt', [$from, $to]);
            })
            ->select([
                'p.idProposal',
                'p.end_date',
            ])
            ->selectRaw($this->statusSql('p').' as proposal_status')
            ->selectRaw("CASE WHEN EXISTS (SELECT 1 FROM trackingpipeline td WHERE td.idProposal = p.idProposal AND td.stage = 'done') THEN 1 ELSE 0 END as has_done")
            ->get();

        $counts = [];

        foreach (ProposalStatus::tabs() as $status) {
            $counts[$status->value] = 0;
        }

        $counts['completed'] = 0;
        $total = 0;

        foreach ($rows as $row) {
            $total++;
            $status = (string) $row->proposal_status;
            $endPassed = $row->end_date !== null
                && Carbon::parse((string) $row->end_date)->endOfDay()->isPast();
            $isCompleted = $endPassed || (int) $row->has_done === 1;

            if ($isCompleted) {
                $counts['completed']++;
            }

            if ($status === 'waiting' && $isCompleted) {
                continue;
            }

            $counts[$status] = ($counts[$status] ?? 0) + 1;
        }

        // Volume pengiriman = semua proposal yang masuk ke sponsor pada periode berjalan.
        $counts['sent'] = $total;

        return $counts;
    }

    /**
     * Data grafik tren (2 seri: proposal terkirim & proposal disetujui).
     *
     * - "Terkirim" dihitung dari tanggal proposal dikirim ke sponsor
     *   (`trackingpipeline.createdAt`).
     * - "Disetujui" dihitung dari tanggal deal tercatat
     *   (`trackingpipeline.updatedAt`).
     *
     * Untuk periode > 30 hari, data harian digabung per minggu supaya
     * grafik tetap terbaca.
     *
     * `$proposalId` (opsional) memfilter grafik ke SATU proposal saja,
     * sehingga EO bisa melihat "proposal A dikirim berapa kali bulan ini
     * dan ke perusahaan mana".
     *
     * @return array<string, mixed>
     */
    public function trend(User $user, int $days = 30, ?int $proposalId = null): array
    {
        $now = Carbon::now();
        $from = $now->copy()->subDays($days - 1)->startOfDay();

        $sent = $this->dailySeries(
            $user,
            $from,
            $now,
            't.createdAt',
            fn ($query) => $query
                ->selectRaw('date(t.createdAt) as d, count(distinct t.idTracking) as c')
                ->groupByRaw('date(t.createdAt)'),
            $proposalId,
        );

        $approved = $this->dailySeries(
            $user,
            $from,
            $now,
            't.updatedAt',
            fn ($query) => $query
                ->leftJoin('offer as ao', function ($join) {
                    $join->on('ao.idTracking', '=', 't.idTracking')->where('ao.status', 'accepted');
                })
                ->where(fn ($q) => $q->whereIn('t.stage', ['deal', 'done'])->orWhereNotNull('ao.idOffer'))
                ->selectRaw('date(t.updatedAt) as d, count(distinct t.idTracking) as c')
                ->groupByRaw('date(t.updatedAt)'),
            $proposalId,
        );

        $labels = [];
        $sentValues = [];
        $approvedValues = [];

        if ($days > 30) {
            // Gabung per minggu (Senin sebagai awal minggu).
            $buckets = [];

            for ($i = 0; $i < $days; $i++) {
                $date = $from->copy()->addDays($i);
                $key = $date->copy()->startOfWeek()->toDateString();
                $buckets[$key] ??= ['label' => $date->copy()->startOfWeek()->format('d M'), 'sent' => 0, 'approved' => 0];
            }

            // Data harian dipetakan ke awal minggunya. Kunci `$sent` adalah
            // tanggal pengiriman (bisa hari apa saja), bukan selalu Senin,
            // jadi tidak boleh dicari langsung dengan kunci bucket.
            foreach ($sent as $date => $count) {
                $key = Carbon::parse($date)->startOfWeek()->toDateString();

                if (isset($buckets[$key])) {
                    $buckets[$key]['sent'] += $count;
                }
            }

            foreach ($approved as $date => $count) {
                $key = Carbon::parse($date)->startOfWeek()->toDateString();

                if (isset($buckets[$key])) {
                    $buckets[$key]['approved'] += $count;
                }
            }

            foreach ($buckets as $bucket) {
                $labels[] = $bucket['label'];
                $sentValues[] = $bucket['sent'];
                $approvedValues[] = $bucket['approved'];
            }
        } else {
            for ($i = 0; $i < $days; $i++) {
                $date = $from->copy()->addDays($i);
                $key = $date->toDateString();
                $labels[] = $date->format('d M');
                $sentValues[] = $sent[$key] ?? 0;
                $approvedValues[] = $approved[$key] ?? 0;
            }
        }

        $selected = null;

        if ($proposalId !== null) {
            $proposal = Proposal::query()
                ->where('idUser', $user->id)
                ->where('idProposal', $proposalId)
                ->first();

            $selected = $proposal !== null
                ? [
                    'id' => (int) $proposal->idProposal,
                    'title' => $proposal->title,
                    'endDate' => $proposal->end_date?->format('Y-m-d'),
                    'ended' => $this->eventEnded($proposal),
                ]
                : null;
        }

        return [
            'labels' => $labels,
            'sent' => $sentValues,
            'approved' => $approvedValues,
            'totalSent' => array_sum($sentValues),
            'proposal' => $selected,
            'companies' => $proposalId === null
                ? []
                : $this->sentCompanies($user, $from, $now, $proposalId),
        ];
    }

    /**
     * Daftar perusahaan tujuan pengiriman proposal pada periode grafik.
     *
     * @return array<int, array<string, mixed>>
     */
    private function sentCompanies(User $user, Carbon $from, Carbon $to, int $proposalId): array
    {
        return DB::table('trackingpipeline as t')
            ->join('proposal as p', 'p.idProposal', '=', 't.idProposal')
            ->join('users as u', 'u.id', '=', 't.company_user_id')
            ->leftJoin('company_profiles as cp', 'cp.idUser', '=', 'u.id')
            ->where('p.idUser', $user->id)
            ->whereNull('p.deleteAt')
            ->where('t.idProposal', $proposalId)
            ->whereBetween('t.createdAt', [$from, $to])
            ->orderByDesc('t.createdAt')
            ->select([
                't.idTracking as trackingId',
                't.createdAt as sentAt',
                't.stage',
                DB::raw('COALESCE(cp.companyName, u.name) as companyName'),
            ])
            ->get()
            ->map(fn ($row) => [
                'trackingId' => (int) $row->trackingId,
                'companyName' => (string) $row->companyName,
                'stage' => (string) $row->stage,
                'sentAt' => $row->sentAt,
            ])
            ->values()
            ->all();
    }

    /**
     * Hitung jumlah per tanggal untuk satu seri grafik.
     *
     * @param  callable(\Illuminate\Database\Query\Builder): \Illuminate\Database\Query\Builder  $shape
     * @return array<string, int>
     */
    private function dailySeries(
        User $user,
        Carbon $from,
        Carbon $to,
        string $dateColumn,
        callable $shape,
        ?int $proposalId = null,
    ): array {
        $rows = DB::table('trackingpipeline as t')
            ->join('proposal as p', 'p.idProposal', '=', 't.idProposal')
            ->where('p.idUser', $user->id)
            ->whereNull('p.deleteAt')
            ->when($proposalId !== null, fn ($query) => $query->where('t.idProposal', $proposalId))
            ->whereNotNull($dateColumn)
            ->whereBetween($dateColumn, [$from, $to])
            ->tap($shape)
            ->get();

        $series = [];

        foreach ($rows as $row) {
            $series[(string) $row->d] = (int) $row->c;
        }

        return $series;
    }

    /**
     * Opsi filter grafik: seluruh proposal milik EO beserta status event.
     *
     * @return array<int, array<string, mixed>>
     */
    public function chartProposals(User $user): array
    {
        return Proposal::query()
            ->where('idUser', $user->id)
            ->withCount('trackings')
            ->orderByDesc('createdAt')
            ->orderByDesc('idProposal')
            ->get()
            ->map(fn (Proposal $proposal) => [
                'id' => (int) $proposal->idProposal,
                'title' => $proposal->title,
                'endDate' => $proposal->end_date?->format('Y-m-d'),
                'ended' => $this->eventEnded($proposal),
                'sentCount' => (int) $proposal->trackings_count,
            ])
            ->values()
            ->all();
    }

    /**
     * Panel "Perlu Tindak Lanjut" — proposal yang benar-benar butuh aksi.
     *
     * @return array{total: int, items: array<int, array<string, mixed>>}
     */
    public function followUps(User $user): array
    {
        $trackings = TrackingPipeline::query()
            ->whereIn('idProposal', Proposal::query()->where('idUser', $user->id)->select('idProposal'))
            ->with([
                'proposal.kategori',
                'company.companyProfile',
                'offers.fromUser',
                'followUps',
            ])
            ->orderByDesc('createdAt')
            ->get();

        $items = [];

        foreach ($trackings as $tracking) {
            $action = $this->followUpAction($tracking);

            if ($action === null) {
                continue;
            }

            $companyName = $tracking->company?->companyProfile?->companyName
                ?? $tracking->company?->name
                ?? 'Sponsor';

            $items[] = [
                'id' => $tracking->idTracking,
                'proposalId' => $tracking->idProposal,
                'proposalTitle' => $tracking->proposal?->title ?? '-',
                'companyName' => $companyName,
                'action' => $action['action'],
                'actionLabel' => $action['label'],
                'description' => $action['description'],
                'sentAt' => $tracking->createdAt?->toIso8601String(),
                'lastFollowUpAt' => $tracking->followUps->max('sentAt')?->toIso8601String(),
            ];
        }

        return [
            'total' => count($items),
            'items' => array_slice($items, 0, self::FOLLOW_UP_LIMIT),
        ];
    }

    /**
     * Waktu paling cepat follow-up manual berikutnya boleh dikirim untuk
     * pasangan (proposal, perusahaan) ini — 24 jam bergulir sejak pengiriman
     * proposal atau follow-up manual terakhir (mana yang lebih baru).
     */
    public function nextManualFollowUpAt(TrackingPipeline $tracking): CarbonInterface
    {
        $reference = $tracking->createdAt;
        $lastFollowUpRaw = $tracking->relationLoaded('followUps')
            ? $tracking->followUps->max('sentAt')
            : $tracking->followUps()->max('sentAt');

        $lastFollowUp = $lastFollowUpRaw instanceof CarbonInterface
            ? $lastFollowUpRaw
            : ($lastFollowUpRaw !== null ? Carbon::parse((string) $lastFollowUpRaw) : null);

        if ($lastFollowUp !== null && $lastFollowUp->gt($reference)) {
            $reference = $lastFollowUp;
        }

        return $reference->copy()->addHours(self::MANUAL_FOLLOW_UP_COOLDOWN_HOURS);
    }

    /**
     * Alasan mengapa follow-up manual ditolak di server (null = boleh dilakukan).
     *
     * Memeriksa:
     *  1. Tanggal acara proposal sudah lewat.
     *  2. Tahap tracking sudah selesai/final (`deal`, `waiting_report`, `done`, `rejected`).
     *  3. Cooldown 24 jam bergulir sejak proposal dikirim atau follow-up terakhir (ditampilkan dalam WIB).
     */
    public function manualFollowUpBlockedReason(TrackingPipeline $tracking): ?string
    {
        $tracking->loadMissing('proposal');
        $proposal = $tracking->proposal;

        if ($proposal === null || $this->eventEnded($proposal)) {
            return 'Proposal tidak dapat di-follow up karena tanggal acara sudah berakhir.';
        }

        if (in_array($tracking->stage, self::FINAL_TRACKING_STAGES, true)) {
            return 'Proposal tidak dapat di-follow up karena proses kolaborasi sudah selesai.';
        }

        $nextAt = $this->nextManualFollowUpAt($tracking);

        if ($nextAt->isFuture()) {
            $wib = $nextAt->copy()
                ->timezone('Asia/Jakarta')
                ->locale('id')
                ->translatedFormat('d M Y \p\u\k\u\l H.i').' WIB';

            $hasPriorFollowUp = $tracking->relationLoaded('followUps')
                ? $tracking->followUps->isNotEmpty()
                : $tracking->followUps()->exists();

            if ($hasPriorFollowUp) {
                return "Follow-up hanya dapat dilakukan maksimal 1 kali dalam 24 jam. Coba lagi pada {$wib}.";
            }

            return "Proposal yang baru dikirim baru dapat di-follow up setelah 24 jam. Tersedia pada {$wib}.";
        }

        return null;
    }

    public function canManualFollowUp(TrackingPipeline $tracking): bool
    {
        return $this->manualFollowUpBlockedReason($tracking) === null;
    }

    /**
     * Tentukan aksi yang dibutuhkan sebuah tracking (null = tidak perlu).
     *
     * Proposal yang tanggal acaranya sudah lewat atau tahapnya sudah selesai
     * (`deal`, `waiting_report`, `done`, `rejected`) TIDAK pernah dimunculkan
     * di panel "Perlu Follow Up Proposal".
     *
     * @return array{action: string, label: string, description: string}|null
     */
    private function followUpAction(TrackingPipeline $tracking): ?array
    {
        $proposal = $tracking->proposal;

        if ($proposal === null || $this->eventEnded($proposal)) {
            return null;
        }

        if (in_array($tracking->stage, self::FINAL_TRACKING_STAGES, true)) {
            return null;
        }

        $companyName = $tracking->company?->companyProfile?->companyName
            ?? $tracking->company?->name
            ?? 'sponsor';

        $companyOffers = $tracking->offers->where('from_user_id', $tracking->company_user_id);

        // Penawaran sponsor yang belum direspons → perlu konfirmasi.
        $pending = $companyOffers->firstWhere('status', 'pending');

        if ($pending !== null) {
            return [
                'action' => 'konfirmasi',
                'label' => 'Konfirmasi penawaran dengan '.$companyName,
                'description' => $pending->amount
                    ? 'Penawaran '.ucfirst((string) $pending->support_type).' senilai Rp'.number_format($pending->amount, 0, ',', '.').' menunggu respons.'
                    : 'Sponsor mengirim penawaran baru yang menunggu respons.',
            ];
        }

        // Counter offer → proposal perlu direvisi.
        $counter = $companyOffers->firstWhere('status', 'counter');

        if ($counter !== null) {
            return [
                'action' => 'revisi',
                'label' => 'Revisi proposal '.$companyName,
                'description' => $counter->amount
                    ? 'Sponsor countering '.ucfirst((string) $counter->support_type).' Rp'.number_format($counter->amount, 0, ',', '.').'.'
                    : 'Sponsor countering penawaran — proposal perlu disesuaikan.',
            ];
        }

        // Belum boleh follow-up (kurang dari 24 jam sejak kirim atau follow-up terakhir).
        if (! $this->canManualFollowUp($tracking)) {
            return null;
        }

        // Sudah ada follow-up dalam 7 hari terakhir → tidak perlu menagih lagi di panel.
        $recentFollowUp = $tracking->followUps
            ->filter(fn (FollowUpLog $log) => $log->sentAt && $log->sentAt->gt(Carbon::now()->subDays(self::FOLLOW_UP_WINDOW_DAYS)))
            ->last();

        if ($recentFollowUp !== null) {
            return null;
        }

        // Menunggu sponsor → perlu follow-up.
        if (in_array($tracking->stage, ['sent', 'viewed'], true)) {
            return [
                'action' => 'follow-up',
                'label' => 'Follow-up proposal '.$companyName,
                'description' => $tracking->stage === 'sent'
                    ? 'Belum ada respons sponsor sejak proposal dikirim.'
                    : 'Sponsor sudah membuka proposal tapi belum memberi jawaban.',
            ];
        }

        return null;
    }

    /**
     * Nomor urut proposal per Event Organizer (1, 2, 3, ...).
     *
     * Nomor ini BUKAN id database dan bukan nomor global: setiap user punya
     * urutan sendiri berdasarkan waktu pembuatan. Jadi proposal pertama
     * seorang user selalu bernomor 1, berapa pun id-nya di tabel `proposal`.
     * Urutan memakai `createdAt` lalu `idProposal` sebagai penentu terakhir
     * supaya hasilnya stabil (tidak berubah saat difilter/di-paginate).
     *
     * @return array<int, int> [idProposal => nomor]
     */
    public function numbersFor(User $user): array
    {
        return Proposal::query()
            ->where('idUser', $user->id)
            ->orderBy('createdAt')
            ->orderBy('idProposal')
            ->pluck('idProposal')
            ->values()
            ->mapWithKeys(fn (int $id, int $index) => [$id => $index + 1])
            ->all();
    }

    /**
     * Payload satu baris tabel proposal.
     *
     * @return array<string, mixed>
     */
    public function row(Proposal $proposal, int $number = 1): array
    {
        $status = $this->statusOf($proposal);
        $tracking = $this->primaryTracking($proposal);
        $company = $tracking?->company;
        $profile = $company?->companyProfile;
        $documentPath = (string) $proposal->file_path;
        $accepted = $this->hasAcceptedCollaboration($proposal);

        return [
            'id' => $proposal->idProposal,
            'nomor' => (string) $number,
            'title' => $proposal->title,
            'status' => $status->value,
            'statusLabel' => $status->label(),
            'kategori' => $proposal->kategori?->name,
            'eventName' => $tracking?->campaign?->title ?? $proposal->title,
            'eventDate' => ($tracking?->campaign?->periodStart ?? $proposal->start_date)?->format('Y-m-d'),
            'eventEndDate' => $proposal->end_date?->format('Y-m-d'),
            'eventEnded' => $this->eventEnded($proposal),
            'canSendMore' => $this->canSendMore($proposal),
            'canEdit' => $proposal->status === 'draft',
            'canSubmitReport' => $this->canSubmitReport($proposal),
            'canDelete' => ! $accepted,
            'deleteBlockedReason' => $accepted
                ? 'Proposal tidak bisa dihapus karena masih ada kolaborasi yang berjalan atau sudah memiliki kerja sama.'
                : null,
            'sponsorName' => $profile?->companyName ?? $company?->name,
            'sponsorIndustry' => $profile?->industry,
            'sponsorInitials' => $this->initials($profile?->companyName ?? $company?->name ?? '?'),
            'sentAt' => $tracking?->createdAt?->toIso8601String() ?? $proposal->createdAt?->toIso8601String(),
            'budgetMin' => $proposal->budgetMin,
            'budgetMax' => $proposal->budgetMax,
            'trackingId' => $tracking?->idTracking,
            'canFollowUp' => $tracking !== null && $this->canManualFollowUp($tracking) && in_array($tracking->stage, ['sent', 'viewed'], true),
            'followUpBlockedReason' => $tracking !== null ? $this->manualFollowUpBlockedReason($tracking) : null,
            'documentAvailable' => $documentPath !== '' && Storage::disk('local')->exists($documentPath),
        ];
    }

    public function hasAcceptedCollaboration(Proposal $proposal): bool
    {
        return $proposal->trackings->contains(function (TrackingPipeline $tracking): bool {
            return in_array($tracking->stage, ['deal', 'waiting_report', 'done'], true)
                || $tracking->offers->contains(fn (Offer $offer) => $offer->status === 'accepted');
        });
    }

    /**
     * Status turunan dari proposal (dibaca dari kolom alias `proposal_status`).
     */
    public function statusOf(Proposal $proposal): ProposalStatus
    {
        $raw = $proposal->getAttribute('proposal_status');

        return ($raw ? ProposalStatus::tryFrom((string) $raw) : null) ?? ProposalStatus::Sent;
    }

    /**
     * Tracking sponsor yang paling menentukan status proposal.
     */
    public function primaryTracking(Proposal $proposal): ?TrackingPipeline
    {
        $priority = [
            'deal' => 5,
            'done' => 5,
            'negotiating' => 4,
            'viewed' => 3,
            'waiting_report' => 3,
            'rejected' => 2,
            'sent' => 1,
        ];

        return $proposal->trackings
            ->sortByDesc(fn (TrackingPipeline $tracking) => $priority[$tracking->stage] ?? 0)
            ->first();
    }

    /**
     * Catat kunjungan perusahaan saat membuka proposal dan kirim notifikasi
     * in-app (KF-8.3) bila EO pemilik proposal berlangganan Premium.
     *
     * Aturan:
     *  - Pemilik proposal yang membuka sendiri tidak dicatat / tidak dinotifikasi.
     *  - Satu baris `proposalviewlogs` per (proposal, viewer) diperbarui
     *    waktu terakhir membukanya (`viewedAt`).
     *  - EO Reguler tidak menerima notifikasi.
     *  - Deduplikasi notifikasi: maks 1 per perusahaan per proposal per 24 jam.
     *  - Akun `data_origin=dummy` tetap diizinkan (untuk kebutuhan demo).
     */
    public function recordCompanyView(Proposal $proposal, User $viewer): void
    {
        if ((int) $viewer->id === (int) $proposal->idUser) {
            return;
        }

        $now = now();

        $existingLog = ProposalViewLog::query()
            ->where('idProposal', $proposal->idProposal)
            ->where('idViewer', $viewer->id)
            ->orderByDesc('viewedAt')
            ->first();

        if ($existingLog !== null) {
            $existingLog->forceFill(['viewedAt' => $now])->save();
        } else {
            ProposalViewLog::create([
                'idProposal' => $proposal->idProposal,
                'idViewer' => $viewer->id,
            ]);
        }

        $proposal->loadMissing('user');
        $owner = $proposal->user;

        if ($owner === null || ! app(SubscriptionService::class)->isPremium($owner)) {
            return;
        }

        $cutoff = $now->copy()->subHours(24);
        $recentNotifications = $owner->notifications()
            ->where('type', ProposalViewedNotification::class)
            ->where('created_at', '>=', $cutoff)
            ->get();

        $alreadyNotified = false;
        foreach ($recentNotifications as $notification) {
            if (! $notification instanceof DatabaseNotification) {
                continue;
            }

            /** @var array<string, mixed> $data */
            $data = $notification->data;

            if (
                (int) ($data['proposal_id'] ?? 0) === (int) $proposal->idProposal
                && (int) ($data['viewer_id'] ?? 0) === (int) $viewer->id
            ) {
                $alreadyNotified = true;
                break;
            }
        }

        if ($alreadyNotified) {
            return;
        }

        $viewer->loadMissing('companyProfile');
        $companyName = $viewer->companyProfile?->companyName ?: $viewer->name;

        $owner->notify(new ProposalViewedNotification(
            proposalId: (int) $proposal->idProposal,
            viewerId: (int) $viewer->id,
            companyName: $companyName,
            proposalTitle: (string) $proposal->title,
        ));
    }

    /**
     * Payload panel detail proposal.
     *
     * @return array<string, mixed>|null
     */
    public function detail(?Proposal $proposal, int $number = 1, bool $isPremium = false): ?array
    {
        if ($proposal === null) {
            return null;
        }

        $proposal->loadMissing([
            'kategori',
            'trackings.company.companyProfile',
            'trackings.campaign.kategori',
            'trackings.offers',
            'trackings.followUps',
            'trackings.report',
            'viewLogs.viewer.companyProfile',
        ]);

        $status = $this->statusOf($proposal);
        $tracking = $this->primaryTracking($proposal);
        $campaign = $tracking?->campaign;
        $company = $tracking?->company;
        $profile = $company?->companyProfile;
        $offer = $tracking?->offers?->sortByDesc(fn (Offer $item) => $item->createdAt ?? now())->first();

        $documentPath = (string) $proposal->file_path;
        $documentExists = $documentPath !== '' && Storage::disk('local')->exists($documentPath);

        $uniqueViewLogs = $proposal->viewLogs
            ->filter(fn (ProposalViewLog $log): bool => (int) $log->idViewer !== (int) $proposal->idUser)
            ->sortByDesc(fn (ProposalViewLog $log): int => $log->viewedAt->getTimestamp())
            ->unique('idViewer')
            ->values();

        // KF-5.3: penguncian di backend. EO Reguler hanya menerima jumlah
        // pembuka tanpa nama/ID perusahaan sama sekali.
        $viewerItems = [];

        if ($isPremium) {
            foreach ($uniqueViewLogs as $log) {
                $viewer = $log->viewer;
                $companyName = $viewer !== null
                    ? ($viewer->companyProfile?->companyName ?: $viewer->name)
                    : 'Perusahaan sponsor';

                $viewerItems[] = [
                    'company_id' => (int) $log->idViewer,
                    'name' => $companyName,
                    'profile_url' => $viewer !== null ? route('companies.show', $viewer->id) : null,
                    'viewed_at' => $log->viewedAt->toIso8601String(),
                ];
            }
        }

        $viewersPayload = [
            'count' => $uniqueViewLogs->count(),
            'locked' => ! $isPremium,
            'items' => $viewerItems,
        ];

        return [
            'id' => $proposal->idProposal,
            'nomor' => (string) $number,
            'title' => $proposal->title,
            'tema' => $proposal->tema,
            'idKategori' => (int) $proposal->idKategori,
            'status' => $status->value,
            'statusLabel' => $status->label(),
            'kategori' => $proposal->kategori?->name,
            'description' => $proposal->desctiption,
            'needType' => $proposal->needType,
            'startDate' => $proposal->start_date?->format('Y-m-d'),
            'endDate' => $proposal->end_date?->format('Y-m-d'),
            'benefitsText' => (string) ($proposal->benefits ?? ''),
            'event' => [
                'name' => $campaign?->title ?? $proposal->title,
                'kategori' => $campaign?->kategori?->name ?? $proposal->kategori?->name,
                'date' => ($campaign?->periodStart ?? $proposal->start_date)?->format('Y-m-d'),
                'endDate' => ($campaign?->periodEnd ?? $proposal->end_date)?->format('Y-m-d'),
                'ended' => $this->eventEnded($proposal),
                'location' => $proposal->location,
                'targetAudience' => $proposal->target_audience,
                'estimatedParticipant' => $campaign?->estimatedParticipant,
                // Tabel `campaign` tidak punya kolom gambar, jadi thumbnail
                // memakai warna kategori (lihat komponen frontend).
                'thumbnail' => null,
            ],
            'sponsor' => [
                'name' => $profile?->companyName ?? $company?->name,
                'industry' => $profile?->industry,
                'initials' => $this->initials($profile?->companyName ?? $company?->name ?? '?'),
            ],
            'offer' => [
                'budgetMin' => $proposal->budgetMin,
                'budgetMax' => $proposal->budgetMax,
                'amount' => $offer?->amount,
                'supportType' => $offer?->support_type,
                'status' => $offer?->status,
                'benefits' => $this->splitBenefits($proposal->benefits),
            ],
            'events' => app(ProposalEventService::class)->summary($proposal),
            'document' => [
                'fileName' => $documentPath === '' ? '-' : basename($documentPath),
                'path' => $documentPath,
                'size' => $documentExists ? Storage::disk('local')->size($documentPath) : null,
                'uploadedAt' => $proposal->createdAt?->toIso8601String(),
                'available' => $documentExists,
            ],
            'timeline' => $this->timeline($proposal, $isPremium),
            'viewers' => $viewersPayload,
            'report' => $tracking?->report
                ? [
                    'description' => (string) ($tracking->report->decription ?? ''),
                    'goalAchieved' => (bool) $tracking->report->goal_achieved,
                    'submittedAt' => $tracking->report->submittedAt?->toIso8601String(),
                ]
                : null,
            'actions' => [
                'hasReport' => $tracking?->report !== null,
                'canFollowUp' => $tracking !== null && $this->canManualFollowUp($tracking) && in_array($tracking->stage, ['sent', 'viewed'], true),
                'followUpBlockedReason' => $tracking !== null ? $this->manualFollowUpBlockedReason($tracking) : null,
                'canSendMore' => $this->canSendMore($proposal),
                'canEdit' => $proposal->status === 'draft',
                'canSubmitReport' => $this->canSubmitReport($proposal),
                'canDelete' => ! $this->hasAcceptedCollaboration($proposal),
                'deleteBlockedReason' => $this->hasAcceptedCollaboration($proposal)
                    ? 'Proposal tidak bisa dihapus karena masih ada kolaborasi yang berjalan atau sudah memiliki kerja sama.'
                    : null,
                'trackingId' => $tracking?->idTracking,
            ],
        ];
    }

    /**
     * Kronologi status proposal — hanya dari data yang benar-benar ada.
     *
     * @return array<int, array<string, mixed>>
     */
    private function timeline(Proposal $proposal, bool $isPremium = false): array
    {
        $events = [];

        if ($proposal->createdAt) {
            $events[] = [
                'label' => 'Proposal dibuat',
                // Proposal selalu dibuat sebagai draft; status sekarang bisa
                // sudah berubah, jadi jangan memakai $proposal->status di sini.
                'description' => 'Proposal dibuat dan disimpan sebagai draft.',
                'at' => $proposal->createdAt->toIso8601String(),
            ];
        }

        foreach ($proposal->trackings as $tracking) {
            $companyName = $tracking->company?->companyProfile?->companyName
                ?? $tracking->company?->name
                ?? 'sponsor';

            $events[] = [
                'label' => 'Proposal dikirim',
                'description' => 'Dikirim ke '.$companyName.' (status: '.$tracking->stage.').',
                'at' => $tracking->createdAt?->toIso8601String(),
            ];

            foreach ($tracking->followUps as $followUp) {
                $events[] = [
                    'label' => 'Follow-up dikirim',
                    'description' => 'Tindak lanjut dikirim ke '.$companyName.'.',
                    'at' => $followUp->sentAt?->toIso8601String(),
                ];
            }

            foreach ($tracking->offers as $offer) {
                $events[] = [
                    'label' => 'Penawaran '.strtoupper((string) $offer->status),
                    'description' => trim(ucfirst((string) $offer->support_type).' dari '.$companyName
                        .($offer->amount ? ' senilai Rp'.number_format($offer->amount, 0, ',', '.') : '')),
                    'at' => $offer->createdAt?->toIso8601String(),
                ];
            }

            if ($tracking->report !== null) {
                $events[] = [
                    'label' => 'Laporan acara dikirim',
                    'description' => trim((string) ($tracking->report->decription ?? '')),
                    'at' => $tracking->report->submittedAt?->toIso8601String(),
                ];
            }
        }

        foreach ($proposal->viewLogs as $viewLog) {
            if ((int) $viewLog->idViewer === (int) $proposal->idUser) {
                continue;
            }

            $viewer = $viewLog->viewer;
            $viewerName = $viewer !== null
                ? ($viewer->companyProfile?->companyName ?: $viewer->name)
                : 'sponsor';

            $events[] = [
                'label' => 'Proposal dibuka',
                'description' => $isPremium
                    ? 'Dibuka oleh '.$viewerName.'.'
                    : 'Dibuka oleh perusahaan sponsor.',
                'at' => $viewLog->viewedAt->toIso8601String(),
            ];
        }

        return collect($events)
            ->filter(fn (array $event) => $event['at'] !== null)
            ->sortByDesc('at')
            ->values()
            ->all();
    }

    /**
     * Pisahkan teks benefits menjadi daftar poin.
     *
     * @return array<int, string>
     */
    private function splitBenefits(?string $benefits): array
    {
        if ($benefits === null || trim($benefits) === '') {
            return [];
        }

        return collect(preg_split('/\r\n|\r|\n|;|,/', $benefits) ?: [])
            ->map(fn (string $item) => trim($item))
            ->filter(fn (string $item) => $item !== '')
            ->values()
            ->all();
    }

    /**
     * Inisial nama sponsor untuk avatar.
     */
    private function initials(?string $name): string
    {
        $name = trim((string) $name);

        if ($name === '') {
            return '?';
        }

        $words = preg_split('/\s+/', $name) ?: [];

        return Str::upper(collect($words)->take(2)->map(fn (string $word) => mb_substr($word, 0, 1))->implode(''));
    }
}
