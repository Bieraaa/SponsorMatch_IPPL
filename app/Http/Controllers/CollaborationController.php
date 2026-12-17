<?php

namespace App\Http\Controllers;

use App\Models\CollaborationFeedback;
use App\Models\EventReport;
use App\Models\Offer;
use App\Models\Review;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Services\InteractionGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Riwayat kolaborasi EO ↔ perusahaan.
 *
 * Riwayat dikelompokkan per proposal (nama event = judul proposal).
 * Dalam satu event bisa ada beberapa perusahaan yang bekerja sama.
 *
 * - EO mengunggah laporan pertanggungjawaban event (PDF) untuk event.
 *   Satu laporan event diterapkan ke semua tracking pada proposal yang
 *   sama agar status kolaborasi konsisten.
 * - EO dan perusahaan dapat saling memberi masukan/kritik pada setiap
 *   tracking kolaborasi.
 * - Kedua pihak dapat menulis satu ulasan setelah kolaborasi selesai.
 */
class CollaborationController extends Controller
{
    /** Stage yang dianggap bagian dari riwayat kerja sama. */
    private const STAGES = ['deal', 'waiting_report', 'done'];

    public function __construct(private readonly InteractionGuard $interactions) {}

    public function index(Request $request): Response
    {
        $user = $this->participant($request);

        $trackings = $this->scopedQuery($user)
            ->with([
                'proposal.kategori',
                'proposal.user.eoProfile',
                'company.companyProfile',
                'campaign',
                'offers',
                'report',
                'feedbacks.author.companyProfile',
                'feedbacks.author.eoProfile',
            ])
            ->orderByDesc('updatedAt')
            ->get();

        $reviewedTrackingIds = Review::query()
            ->where('from_user_id', $user->id)
            ->whereIn('idTracking', $trackings->pluck('idTracking')->all())
            ->pluck('idTracking')
            ->map(fn ($id) => (int) $id)
            ->all();

        $acceptedOffers = Offer::query()
            ->whereIn('idTracking', $trackings->pluck('idTracking')->all())
            ->where('status', 'accepted')
            ->orderBy('createdAt')
            ->get()
            ->keyBy('idTracking');

        $items = $trackings
            ->map(fn (TrackingPipeline $tracking) => $this->present(
                $tracking,
                $user,
                $reviewedTrackingIds,
                $acceptedOffers->get($tracking->idTracking),
            ))
            ->values();

        $groups = $items
            ->groupBy('proposal_id')
            ->map(function ($group) {
                $first = $group->first();
                $collaborations = $group->values()->all();
                $stages = collect($collaborations)->pluck('stage')->all();

                return [
                    'proposal_id' => $first['proposal_id'],
                    'title' => $first['title'],
                    'category' => $first['category'],
                    'location' => $first['location'],
                    'period' => $first['period'],
                    'owner_name' => $first['owner_name'],
                    'stage' => in_array('waiting_report', $stages, true) || in_array('deal', $stages, true)
                        ? (in_array('deal', $stages, true) ? 'deal' : 'waiting_report')
                        : 'done',
                    'report' => $first['report'],
                    'can_submit_report' => collect($collaborations)->contains('can_submit_report', true),
                    'report_tracking_id' => collect($collaborations)
                        ->firstWhere('can_submit_report', true)['id'] ?? $first['id'],
                    'collaborations' => $collaborations,
                    'partner_count' => collect($collaborations)->pluck('counterpart_id')->unique()->count(),
                    'completed_count' => collect($collaborations)->where('stage', 'done')->count(),
                ];
            })
            ->values();

        $totalValue = $items->sum(fn (array $item) => (int) ($item['amount'] ?? 0));
        $partners = $items->pluck('counterpart_id')->filter()->unique()->count();

        $reportMaxKb = (int) config('sponsormatch.event_report.max_kb', 30720);
        $openReport = (int) $request->query('report', 0);

        return Inertia::render('collaborations/Index', [
            'role' => $user->isCompany() ? 'company' : 'eo',
            'groups' => $groups,
            'items' => $items, // kompatibilitas sementara
            'openReport' => $openReport > 0 ? $openReport : null,
            'stats' => [
                'total' => $items->count(),
                'active' => $items->whereIn('stage', ['deal', 'waiting_report'])->count(),
                'completed' => $items->where('stage', 'done')->count(),
                'partners' => $partners,
                'total_value' => $totalValue,
                'total_value_label' => 'Rp '.number_format($totalValue, 0, ',', '.'),
            ],
            'reportConfig' => [
                'max_kb' => $reportMaxKb,
                'max_mb' => (int) round($reportMaxKb / 1024),
                'extensions' => config('sponsormatch.event_report.extensions', ['pdf']),
            ],
        ]);
    }

    /**
     * EO mengirim laporan realisasi event (PDF) untuk satu proposal.
     * Laporan diterapkan ke seluruh tracking kolaborasi pada proposal
     * yang sama.
     */
    public function report(Request $request, TrackingPipeline $tracking): RedirectResponse
    {
        $user = $this->participant($request);
        $tracking->loadMissing('proposal.trackings');

        abort_unless(
            $user->isEventOrganizer()
            && (int) $tracking->proposal?->idUser === (int) $user->id,
            403,
            'Hanya Event Organizer pemilik proposal yang dapat mengirim laporan.',
        );

        $this->interactions->ensureTrackingCounterpartActive($tracking, $user);

        $proposal = $tracking->proposal;
        $targetTrackings = $proposal->trackings
            ->whereIn('stage', ['deal', 'waiting_report', 'done'])
            ->values();

        abort_unless($targetTrackings->isNotEmpty(), 422, 'Tidak ada kolaborasi aktif untuk event ini.');
        abort_unless(
            $targetTrackings->contains(fn (TrackingPipeline $item) => in_array($item->stage, ['deal', 'waiting_report'], true)),
            422,
            'Laporan hanya dapat dikirim untuk kolaborasi yang sedang berjalan.',
        );

        $maxKb = (int) config('sponsormatch.event_report.max_kb', 30720);
        $maxMb = (int) round($maxKb / 1024);

        $validated = $request->validate([
            'description' => ['required', 'string', 'max:5000'],
            'goal_achieved' => ['sometimes', 'boolean'],
            'report_file' => ['required', 'file', 'mimes:pdf', 'max:'.$maxKb],
        ], [
            'report_file.required' => 'Laporan pertanggungjawaban harus diunggah dalam bentuk PDF.',
            'report_file.mimes' => 'Laporan pertanggungjawaban harus berupa file PDF.',
            'report_file.max' => 'Ukuran file laporan maksimal '.$maxMb.' MB.',
        ]);

        $file = $request->file('report_file');
        $disk = (string) config('sponsormatch.event_report.disk', 'local');
        $dir = (string) config('sponsormatch.event_report.directory', 'event-reports');
        $storedPath = $file->store($dir, $disk);
        $originalName = $file->getClientOriginalName();

        DB::transaction(function () use ($targetTrackings, $validated, $storedPath, $originalName, $disk): void {
            $oldPaths = [];

            foreach ($targetTrackings as $item) {
                $existing = EventReport::query()->where('idTracking', $item->idTracking)->first();

                if ($existing !== null && filled($existing->file_path) && $existing->file_path !== $storedPath) {
                    $oldPaths[] = $existing->file_path;
                }

                EventReport::updateOrCreate(
                    ['idTracking' => $item->idTracking],
                    [
                        'decription' => trim($validated['description']),
                        'goal_achieved' => array_key_exists('goal_achieved', $validated)
                            ? (bool) $validated['goal_achieved']
                            : null,
                        'file_path' => $storedPath,
                        'file_name' => $originalName,
                    ],
                );

                $item->update(['stage' => 'done']);
            }

            foreach (array_unique($oldPaths) as $oldPath) {
                Storage::disk($disk)->delete($oldPath);
            }
        });

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Laporan pertanggungjawaban berhasil dikirim. Kolaborasi event ditandai selesai.',
        ]);

        return back();
    }

    public function downloadReport(Request $request, TrackingPipeline $tracking): StreamedResponse
    {
        $user = $this->participant($request);
        $tracking->loadMissing('proposal', 'report');

        abort_unless($this->isParticipant($tracking, $user), 403);

        $report = $tracking->report;
        abort_unless($report !== null && filled($report->file_path), 404, 'Laporan belum tersedia.');

        $disk = (string) config('sponsormatch.event_report.disk', 'local');
        abort_unless(Storage::disk($disk)->exists($report->file_path), 404, 'File laporan tidak ditemukan.');

        $rawName = $report->file_name ?: basename((string) $report->file_path) ?: 'laporan-event.pdf';
        $safeName = preg_replace('/[^A-Za-z0-9._-]+/', '-', $rawName) ?: 'laporan-event.pdf';

        if ($request->boolean('preview')) {
            return Storage::disk($disk)->response($report->file_path, $safeName, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$safeName.'"',
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return Storage::disk($disk)->download($report->file_path, $safeName);
    }

    /**
     * Masukan/kritik dua arah antara EO dan perusahaan.
     */
    public function feedback(Request $request, TrackingPipeline $tracking): RedirectResponse
    {
        $user = $this->participant($request);
        $tracking->loadMissing('proposal');

        abort_unless($this->isParticipant($tracking, $user), 403);
        $this->interactions->ensureTrackingCounterpartActive($tracking, $user);
        abort_unless(in_array($tracking->stage, self::STAGES, true), 422);

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
        ]);

        CollaborationFeedback::create([
            'idTracking' => $tracking->idTracking,
            'from_user_id' => $user->id,
            'message' => trim($validated['message']),
        ]);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Masukan berhasil dikirim.',
        ]);

        return back();
    }

    /**
     * Ulasan setelah kolaborasi selesai (satu ulasan per pihak).
     */
    public function review(Request $request, TrackingPipeline $tracking): RedirectResponse
    {
        $user = $this->participant($request);
        $tracking->loadMissing('proposal');

        abort_unless($this->isParticipant($tracking, $user), 403);
        $this->interactions->ensureTrackingCounterpartActive($tracking, $user);
        abort_unless($tracking->stage === 'done', 422, 'Ulasan hanya dapat dikirim setelah kolaborasi selesai.');

        $alreadyReviewed = Review::query()
            ->where('idTracking', $tracking->idTracking)
            ->where('from_user_id', $user->id)
            ->exists();

        if ($alreadyReviewed) {
            return $this->error('Anda sudah mengirim ulasan untuk kolaborasi ini.');
        }

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        $toUserId = $user->isCompany()
            ? (int) $tracking->proposal->idUser
            : (int) $tracking->company_user_id;

        abort_if($toUserId === (int) $user->id, 422, 'Tidak dapat mengulas diri sendiri.');

        DB::transaction(function () use ($tracking, $user, $toUserId, $validated): void {
            Review::create([
                'idTracking' => $tracking->idTracking,
                'from_user_id' => $user->id,
                'to_user_id' => $toUserId,
                'rating' => (int) $validated['rating'],
                'comment' => filled($validated['comment'] ?? null)
                    ? trim((string) $validated['comment'])
                    : null,
            ]);
        });

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Terima kasih! Ulasan Anda sudah tersimpan.',
        ]);

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(
        TrackingPipeline $tracking,
        User $viewer,
        array $reviewedTrackingIds,
        ?Offer $acceptedOffer,
    ): array {
        $proposal = $tracking->proposal;
        $company = $tracking->company;
        $companyProfile = $company?->companyProfile;
        $eo = $proposal?->user;
        $eoProfile = $eo?->eoProfile;

        $viewerIsCompany = (int) $tracking->company_user_id === (int) $viewer->id;

        $counterpartId = $viewerIsCompany ? (int) $eo?->id : (int) $company?->id;
        $counterpartName = $viewerIsCompany
            ? ($eoProfile?->eo_name ?? $eo?->name ?? 'Event Organizer')
            : ($companyProfile?->companyName ?? $company?->name ?? 'Perusahaan');
        $counterpartAvatar = $viewerIsCompany
            ? $eo?->avatar
            : $companyProfile?->logoUrl();
        $counterpartUrl = $viewerIsCompany
            ? route('accounts.show', $counterpartId)
            : route('companies.show', $counterpartId);

        $report = $tracking->report;
        $hasReviewed = in_array((int) $tracking->idTracking, $reviewedTrackingIds, true);

        return [
            'id' => (int) $tracking->idTracking,
            'proposal_id' => (int) $tracking->idProposal,
            'title' => $proposal?->title ?? 'Proposal',
            'category' => $proposal?->kategori?->name,
            'location' => $proposal?->location,
            'period' => $this->period($proposal?->start_date, $proposal?->end_date),
            'owner_name' => $eoProfile?->eo_name ?? $eo?->name ?? 'Event Organizer',
            'stage' => $tracking->stage,
            'stage_label' => $this->stageLabel($tracking->stage),
            'counterpart_id' => $counterpartId,
            'counterpart_name' => $counterpartName,
            'counterpart_avatar' => $counterpartAvatar,
            'counterpart_url' => $counterpartUrl,
            'campaign_title' => $tracking->campaign?->title,
            'amount' => $acceptedOffer?->amount === null ? null : (int) $acceptedOffer->amount,
            'amount_label' => $acceptedOffer?->amount === null
                ? 'Belum ada nominal'
                : 'Rp '.number_format((int) $acceptedOffer->amount, 0, ',', '.'),
            'support_type' => $acceptedOffer?->support_type,
            'agreed_at' => $acceptedOffer?->createdAt?->toIso8601String(),
            'updated_at' => $tracking->updatedAt?->toIso8601String(),
            'report' => $report === null
                ? null
                : [
                    'description' => $report->decription,
                    'goal_achieved' => $report->goal_achieved,
                    'submitted_at' => $report->submittedAt?->toIso8601String(),
                    'file_name' => $report->file_name,
                    'preview_url' => filled($report->file_path)
                        ? route('collaborations.report.download', ['tracking' => $tracking->idTracking, 'preview' => 1])
                        : null,
                    'download_url' => filled($report->file_path)
                        ? route('collaborations.report.download', $tracking->idTracking)
                        : null,
                ],
            'feedbacks' => $tracking->feedbacks
                ->map(fn (CollaborationFeedback $feedback) => $this->presentFeedback($feedback, $tracking, $viewer))
                ->values()
                ->all(),
            'can_submit_report' => $viewer->isEventOrganizer()
                && (int) $proposal?->idUser === (int) $viewer->id
                && in_array($tracking->stage, ['deal', 'waiting_report'], true),
            'can_feedback' => $this->isParticipant($tracking, $viewer),
            'can_review' => $tracking->stage === 'done' && ! $hasReviewed,
            'reviewed' => $hasReviewed,
            'detail_url' => $viewerIsCompany
                ? route('sponsor.proposals.show', $tracking->idTracking)
                : route('proposals.index', ['selected' => $tracking->idProposal]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentFeedback(CollaborationFeedback $feedback, TrackingPipeline $tracking, User $viewer): array
    {
        $author = $feedback->author;
        $isCompanyAuthor = (int) $feedback->from_user_id === (int) $tracking->company_user_id;
        $authorName = $isCompanyAuthor
            ? ($author?->companyProfile?->companyName ?? $author?->name ?? 'Perusahaan')
            : ($author?->eoProfile?->eo_name ?? $author?->name ?? 'Event Organizer');

        return [
            'id' => (int) $feedback->idFeedback,
            'message' => $feedback->message,
            'created_at' => $feedback->createdAt?->toIso8601String(),
            'author_name' => $authorName,
            'author_role' => $isCompanyAuthor ? 'Perusahaan' : 'Event Organizer',
            'is_self' => (int) $feedback->from_user_id === (int) $viewer->id,
        ];
    }

    private function period(mixed $start, mixed $end): string
    {
        if ($start === null) {
            return 'Tanggal belum ditentukan';
        }

        $format = fn ($date) => $date->locale('id')->translatedFormat('d M Y');

        if ($end === null || $start->toDateString() === $end->toDateString()) {
            return $format($start);
        }

        return $format($start).' – '.$format($end);
    }

    private function stageLabel(string $stage): string
    {
        return match ($stage) {
            'deal' => 'Berjalan',
            'waiting_report' => 'Menunggu laporan',
            'done' => 'Selesai',
            default => $stage,
        };
    }

    private function scopedQuery(User $user)
    {
        $query = TrackingPipeline::query()->whereIn('stage', self::STAGES);

        if ($user->isCompany()) {
            return $query->where('company_user_id', $user->id);
        }

        return $query->whereHas(
            'proposal',
            fn ($proposal) => $proposal->where('idUser', $user->id),
        );
    }

    private function isParticipant(TrackingPipeline $tracking, User $user): bool
    {
        return (int) $tracking->company_user_id === (int) $user->id
            || (int) $tracking->proposal?->idUser === (int) $user->id;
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

    private function error(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

        return back();
    }
}
