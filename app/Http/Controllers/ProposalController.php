<?php

namespace App\Http\Controllers;

use App\Enums\ProposalStatus;
use App\Models\Campaign;
use App\Models\Kategori;
use App\Models\Proposal;
use App\Models\Review;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Services\FeatureGate;
use App\Services\PdfExtractionService;
use App\Services\ProactiveMatchNotificationService;
use App\Services\ProposalEventService;
use App\Services\ProposalService;
use App\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Halaman "Proposal Saya" untuk Event Organizer.
 *
 * Semua data diambil dari tabel nyata melalui ProposalService — tidak ada
 * angka dummy. Query string yang didukung:
 *   ?search=...    → cari judul/lokasi/kategori/nama sponsor
 *   ?status=...    → tab status (draft|waiting|sent|approved|rejected)
 *   ?periode=7|30|90 → periode grafik
 *   ?selected=ID   → proposal yang ditampilkan pada panel detail
 */
class ProposalController extends Controller
{
    /** Jumlah baris per halaman pada tabel proposal. */
    private const PER_PAGE = 10;

    /** Periode grafik yang diizinkan. */
    private const PERIODS = [7, 30, 90];

    /** Direktori sementara untuk PDF hasil ekstraksi agar tidak diunggah 2x. */
    private const TEMP_PDF_DIR = 'proposal-temp';

    /** Masa berlaku token PDF sementara (menit). */
    private const TEMP_PDF_TTL_MINUTES = 30;

    public function __construct(
        private readonly ProposalService $proposals,
        private readonly SubscriptionService $subscriptions,
        private readonly FeatureGate $gate,
        private readonly ProposalEventService $events,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        $search = trim((string) $request->query('search', ''));
        $status = ProposalStatus::tryFromRequest($request->query('status'));
        $periode = (int) $request->query('periode', 30);
        $perPage = (int) $request->query('per_page', self::PER_PAGE);

        if (! in_array($periode, self::PERIODS, true)) {
            $periode = 30;
        }

        $perPage = in_array($perPage, [10, 25, 50], true) ? $perPage : self::PER_PAGE;

        // Filter grafik per proposal (opsional). Hanya proposal milik user
        // yang boleh dipakai supaya query tidak bisa membaca data orang lain.
        $chartProposals = $this->proposals->chartProposals($user);
        $chartProposalId = (int) $request->query('chart_proposal', 0);
        $chartProposalId = collect($chartProposals)->contains('id', $chartProposalId)
            ? $chartProposalId
            : null;

        $query = $this->proposals->baseQuery($user, $search);

        // Nomor urut proposal milik user ini (1, 2, 3, ...), dihitung dari
        // SELURUH proposalnya — bukan dari hasil filter/pagination — supaya
        // nomor tetap sama walau tabel sedang dicari atau difilter status.
        $numbers = $this->proposals->numbersFor($user);

        if ($status !== null) {
            $this->proposals->filterByStatus($query, $status);
        }

        $kategoriId = $request->query('kategori');

        if ($kategoriId) {
            $query->where('proposal.idKategori', (int) $kategoriId);
        }

        $paginator = $query
            ->select('proposal.*')
            ->selectRaw($this->proposals->statusSql().' as proposal_status')
            ->orderByDesc('proposal.createdAt')
            ->orderByDesc('proposal.idProposal')
            ->paginate($perPage)
            ->withQueryString();

        $rows = collect($paginator->items())
            ->map(fn (Proposal $proposal) => $this->proposals->row($proposal, $numbers[$proposal->idProposal] ?? 0))
            ->values();

        $selectedId = (int) $request->query('selected', 0);
        $selectedProposal = null;

        if ($selectedId > 0) {
            $selected = $this->proposals->baseQuery($user)
                ->select('proposal.*')
                ->selectRaw($this->proposals->statusSql().' as proposal_status')
                ->where('proposal.idProposal', $selectedId)
                ->first();

            // Proposal milik orang lain / tidak ada → panel detail kosong.
            $selectedProposal = $this->proposals->detail(
                $selected,
                $selected ? ($numbers[$selected->idProposal] ?? 0) : 0,
                $this->subscriptions->isPremium($user),
            );
        }

        $followUps = $this->proposals->followUps($user);

        return Inertia::render('proposals/Index', [
            'stats' => $this->proposals->stats($user, $periode),
            'chart' => $this->proposals->trend($user, $periode, $chartProposalId),
            'chartProposals' => $chartProposals,
            'followUps' => $followUps,
            'proposals' => [
                'data' => $rows,
                'currentPage' => $paginator->currentPage(),
                'lastPage' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'perPage' => $paginator->perPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
                'links' => $paginator->linkCollection()->toArray(),
            ],
            'selectedProposal' => $selectedProposal,
            'statusCounts' => $this->proposals->statusCounts($user, $search),
            'kategori' => Kategori::query()->orderBy('name')->get(['idKategori', 'name'])
                ->map(fn (Kategori $item) => ['id' => $item->idKategori, 'name' => $item->name])
                ->values(),
            'filters' => [
                'search' => $search,
                'status' => $status?->value ?? 'all',
                'periode' => $periode,
                'perPage' => $perPage,
                'kategori' => $request->query('kategori') ? (int) $request->query('kategori') : null,
                'chartProposal' => $chartProposalId,
            ],
            'pdfConfig' => [
                'max_kb' => (int) config('sponsormatch.pdf.max_kb', 30720),
                'max_mb' => (int) round((int) config('sponsormatch.pdf.max_kb', 30720) / 1024),
            ],
            'usage' => $this->subscriptions->usage($user, 'proposal_upload'),
        ]);
    }

    /**
     * Ekstrak isi dokumen PDF menjadi nilai form (JSON).
     *
     * Dipakai tombol "Ekstrak dari PDF" pada dialog Tambah Proposal.
     * Endpoint ini TIDAK menyimpan apa pun: file hanya dibaca dari lokasi
     * sementara upload, hasilnya dikirim ke browser untuk mengisi form.
     * Penyimpanan tetap terjadi saat form disubmit (store()).
     */
    public function extract(Request $request, PdfExtractionService $extractor): JsonResponse
    {
        // Endpoint ekstraksi memakai batas layanan ekstraksi, bukan batas
        // unggah PDF saat menyimpan proposal. Keduanya sengaja berbeda.
        $maxKb = (int) config('extraction.limits.max_file_kb', 20480);
        $maxMb = (int) round($maxKb / 1024);

        $validated = $request->validate([
            'file' => [
                'required',
                'file',
                'mimes:pdf',
                'max:'.$maxKb,
            ],
            'ai_extraction_consent' => ['sometimes', 'boolean'],
            'scanned_pdf_consent' => ['sometimes', 'boolean'],
        ], [
            'file.required' => 'Pilih file PDF proposal terlebih dahulu.',
            'file.mimes' => 'Dokumen proposal harus berupa file PDF.',
            'file.max' => 'Ukuran PDF maksimal '.$maxMb.' MB.',
        ]);

        /** @var User $user */
        $user = $request->user();
        $consent = (bool) ($validated['ai_extraction_consent'] ?? false);
        $scannedConsent = (bool) ($validated['scanned_pdf_consent'] ?? false);
        $uploadedFile = $request->file('file');
        $tempToken = $uploadedFile instanceof UploadedFile
            ? $this->stageTempProposalPdf($user, $uploadedFile)
            : null;

        try {
            $result = $extractor->extractProposal(
                $request->file('file')->getRealPath(),
                $user,
                $consent,
                $scannedConsent,
            );
        } catch (\RuntimeException $exception) {
            $code = $exception->getMessage();
            $allowScanned = (bool) config('extraction.allow_scanned_upload', false);
            $message = match ($code) {
                'AI_UNAVAILABLE' => 'Layanan Gemini tidak tersedia. Isi form proposal secara manual.',
                'EMPTY_TEXT' => 'PDF ini tidak berisi teks yang bisa dibaca. Silakan isi form secara manual.',
                'SCANNED_CONSENT_REQUIRED' => $allowScanned
                    ? 'PDF ini terdeteksi sebagai hasil pindai. Isi form secara manual, atau berikan persetujuan khusus untuk mengirim berkas pindai ke layanan ekstraksi.'
                    : 'PDF ini terdeteksi sebagai hasil pindai dan tidak dapat dikirim ke layanan ekstraksi. Isi form proposal secara manual.',
                'RATE_LIMIT_USER' => 'Batas ekstraksi Gemini per jam tercapai. Silakan isi form manual atau coba lagi nanti.',
                'RATE_LIMIT_GLOBAL' => 'Kuota ekstraksi Gemini harian habis. Silakan isi form manual atau coba lagi besok.',
                'FILE_TOO_LARGE' => 'Ukuran dokumen melebihi batas ekstraksi. Silakan isi form manual.',
                'TOO_MANY_PAGES' => 'Jumlah halaman dokumen melebihi batas ekstraksi. Silakan isi form manual.',
                'WAKTU_TIDAK_CUKUP' => 'Waktu proses tidak cukup untuk mengekstrak dokumen ini. PDF pindaian butuh waktu lebih lama; unggah PDF berbasis teks atau isi form secara manual.',
                'TIMEOUT' => 'Koneksi ke layanan ekstraksi melebihi batas waktu. Unggah PDF berbasis teks atau isi form secara manual.',
                default => 'Ekstraksi Gemini gagal. Silakan isi form secara manual.',
            };

            $status = str_starts_with($code, 'RATE_LIMIT_') ? 429 : 422;

            return response()->json([
                'code' => $code,
                'message' => $message,
                'allow_scanned_upload' => $allowScanned,
                'temp_file_token' => $tempToken,
            ], $status);
        } catch (\Throwable $exception) {
            report($exception);

            if ($tempToken !== null) {
                $this->discardTempProposalPdf($user, $tempToken);
            }

            return response()->json([
                'code' => 'EXTRACTION_FAILED',
                'message' => 'Dokumen PDF tidak bisa dibaca. Pastikan file tidak rusak atau terkunci.',
                'allow_scanned_upload' => (bool) config('extraction.allow_scanned_upload', false),
            ], 422);
        } finally {
            // Persetujuan berlaku per aksi dan hanya dicatat bila Gemini
            // sungguhan dipanggil untuk aksi ini (bukan sekadar dicentang).
            if ($consent && $extractor->aiCalled() && $user->ai_extraction_consent_at === null) {
                $user->ai_extraction_consent_at = now();
                $user->save();
            }
        }

        if ($result['fields'] === []) {
            $isTimeLimited = ($result['ai_error'] ?? null) === 'WAKTU_TIDAK_CUKUP';

            return response()->json([
                'code' => $isTimeLimited ? 'WAKTU_TIDAK_CUKUP' : 'NO_FIELDS_FOUND',
                'message' => $isTimeLimited
                    ? 'Waktu proses tidak cukup untuk mengekstrak dokumen ini. PDF pindaian butuh waktu lebih lama; unggah PDF berbasis teks atau isi form secara manual.'
                    : 'Tidak ada isian yang dikenali dari PDF ini. Kamu bisa mengisi form secara manual.',
                'read_sections' => $result['read_sections'],
                'skipped_sections' => $result['skipped_sections'],
                'allow_scanned_upload' => (bool) config('extraction.allow_scanned_upload', false),
                'temp_file_token' => $tempToken,
            ], 422);
        }

        return response()->json([
            ...$result,
            'temp_file_token' => $tempToken,
        ]);
    }

    /**
     * Terbitkan proposal draft menjadi siap dikirim.
     */
    public function publish(Request $request, Proposal $proposal): RedirectResponse
    {
        $user = $request->user();

        if ((int) $proposal->idUser !== (int) $user->id) {
            abort(403);
        }

        if ($proposal->status !== 'draft') {
            return back();
        }

        $path = (string) $proposal->file_path;

        if ($path === '' || ! Storage::disk('local')->exists($path)) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => 'Unggah dokumen proposal terlebih dahulu untuk menerbitkan.',
            ]);

            return back();
        }

        $proposal->update(['status' => 'published']);

        // KF-8.2: evaluasi notifikasi proaktif untuk perusahaan Premium (tanpa Gemini).
        app(ProactiveMatchNotificationService::class)->notifyForPublishedProposal($proposal);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Proposal berhasil diterbitkan. Kamu bisa mengirimnya ke sponsor.',
        ]);

        return back();
    }

    /**
     * Form/pilihan sponsor untuk mengirim proposal.
     */
    public function showSendForm(Request $request, Proposal $proposal): Response|RedirectResponse
    {
        $user = $request->user();

        if ((int) $proposal->idUser !== (int) $user->id) {
            abort(403);
        }

        // Event sudah selesai → tidak boleh dikirim ke sponsor baru lagi.
        // EO langsung diarahkan ke halaman laporan event; bila belum ada
        // kolaborasi berjalan, halaman riwayat tetap dibuka dengan penjelasan.
        if ($this->proposals->eventEnded($proposal)) {
            return $this->redirectToEventReport($proposal);
        }

        $sentTo = $proposal->trackings()->pluck('company_user_id')->all();

        $sponsors = User::query()
            ->visible()
            ->where('role', 'sponsor')
            ->where('id', '!=', $user->id)
            ->with('companyProfile')
            ->orderBy('name')
            ->get()
            ->map(fn (User $company) => [
                'id' => $company->id,
                'name' => $company->companyProfile?->companyName ?? $company->name,
                'industry' => $company->companyProfile?->industry,
                'email' => $company->email,
                'alreadySent' => in_array($company->id, $sentTo, true),
            ])
            ->values();

        return Inertia::render('proposals/Send', [
            'proposal' => [
                'id' => $proposal->idProposal,
                'nomor' => (string) ($this->proposals->numbersFor($user)[$proposal->idProposal] ?? 1),
                'title' => $proposal->title,
                'kategori' => $proposal->kategori?->name,
                'endDate' => $proposal->end_date?->format('Y-m-d'),
                'eventEnded' => false,
            ],
            'sponsors' => $sponsors,
        ]);
    }

    /**
     * Kirim proposal ke sponsor terpilih.
     */
    public function send(Request $request, Proposal $proposal): RedirectResponse
    {
        $user = $request->user();

        if ((int) $proposal->idUser !== (int) $user->id) {
            abort(403);
        }

        if ($this->proposals->eventEnded($proposal)) {
            return $this->redirectToEventReport($proposal);
        }

        $path = (string) $proposal->file_path;
        if ($path === '' || ! Storage::disk('local')->exists($path)) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => 'Unggah dokumen proposal terlebih dahulu sebelum mengirim ke perusahaan.',
            ]);

            return back();
        }

        $validated = $request->validate([
            'sponsor_ids' => ['required', 'array', 'min:1', 'max:50'],
            'sponsor_ids.*' => ['integer', 'distinct', 'exists:users,id'],
            // Campaign OPSIONAL. NULL berarti dikirim langsung ke perusahaan.
            'campaign_id' => ['nullable', 'integer', 'exists:campaign,idCampaign'],
            'message' => ['nullable', 'string', 'max:1000'],
            // Halaman asal pengiriman: 'recommendations' → kembali ke daftar
            // rekomendasi agar modal tidak melempar EO ke halaman lain.
            'redirect' => ['nullable', 'in:recommendations'],
        ]);

        $sponsors = User::query()
            ->visible()
            ->where('role', 'sponsor')
            ->whereIn('id', $validated['sponsor_ids'])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (empty($sponsors)) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => 'Pilih minimal satu sponsor yang valid.',
            ]);

            return back();
        }

        // Sponsor yang sudah pernah dikirimi proposal ini tidak dikirimi
        // ulang — cukup di-follow up. Hanya sponsor BARU yang diproses.
        $alreadySent = $proposal->trackings()
            ->whereIn('company_user_id', $sponsors)
            ->pluck('company_user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $newSponsors = array_values(array_diff($sponsors, $alreadySent));

        if ($newSponsors === []) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => 'Semua perusahaan yang dipilih sudah pernah dikirimi proposal ini. Gunakan tombol follow-up pada proposal tersebut.',
            ]);

            return back();
        }

        $sponsors = $newSponsors;

        $campaign = null;

        if (! empty($validated['campaign_id'])) {
            $campaign = Campaign::query()->find((int) $validated['campaign_id']);

            if ($campaign === null || ! in_array((int) $campaign->idUser, $sponsors, true)) {
                return back()->withErrors([
                    'campaign_id' => 'Campaign yang dipilih bukan milik perusahaan tujuan.',
                ]);
            }

            if (! $campaign->isActive()) {
                return back()->withErrors([
                    'campaign_id' => 'Campaign sudah tidak aktif atau tanggal berakhirnya sudah lewat.',
                ]);
            }

            if (count($sponsors) > 1) {
                return back()->withErrors([
                    'campaign_id' => 'Campaign hanya dapat dipilih saat mengirim ke satu perusahaan.',
                ]);
            }
        }

        $message = filled($validated['message'] ?? null)
            ? trim((string) $validated['message'])
            : null;

        $wasDraft = $proposal->status === 'draft';

        DB::transaction(function () use ($proposal, $sponsors, $campaign, $message) {
            if ($proposal->status === 'draft') {
                $proposal->update(['status' => 'published']);
            }

            foreach ($sponsors as $sponsorId) {
                $tracking = TrackingPipeline::firstOrCreate(
                    [
                        'idProposal' => $proposal->idProposal,
                        'company_user_id' => $sponsorId,
                    ],
                    [
                        'idCampaign' => $campaign?->idCampaign,
                        'stage' => 'sent',
                        'initiatedBy' => 'Event_Organizer',
                        'message' => $message,
                    ],
                );

                if (! $tracking->wasRecentlyCreated) {
                    $updates = [];

                    if ($campaign !== null && $tracking->idCampaign === null) {
                        $updates['idCampaign'] = $campaign->idCampaign;
                    }

                    if ($message !== null && blank($tracking->message)) {
                        $updates['message'] = $message;
                    }

                    if ($updates !== []) {
                        $tracking->update($updates);
                    }
                }
            }
        });

        if ($wasDraft) {
            app(ProactiveMatchNotificationService::class)->notifyForPublishedProposal($proposal->fresh() ?? $proposal);
        }

        $targets = User::query()
            ->visible()
            ->with('companyProfile')
            ->whereIn('id', $sponsors)
            ->get()
            ->map(fn (User $company) => $company->companyProfile?->companyName ?? $company->name)
            ->values();

        $targetName = $targets->first() ?? 'perusahaan';

        if ($targets->count() > 1) {
            $listed = $targets->take(3)->implode(', ');
            $remaining = $targets->count() - 3;

            $message = "Proposal berhasil dikirim ke {$targets->count()} perusahaan: {$listed}"
                .($remaining > 0 ? " dan {$remaining} perusahaan lain." : '.');
        } else {
            $message = $campaign !== null
                ? "Proposal berhasil dikirim ke {$targetName} untuk campaign {$campaign->title}."
                : "Proposal berhasil dikirim ke {$targetName}.";
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $message,
        ]);

        if (($validated['redirect'] ?? null) === 'recommendations') {
            return back();
        }

        return to_route('proposals.index', ['selected' => $proposal->idProposal]);
    }

    /**
     * Arahkan EO ke laporan event saat proposal tidak boleh dikirim lagi.
     *
     * Bila masih ada kolaborasi berstage `deal`/`waiting_report`, halaman
     * riwayat kolaborasi dibuka dengan dialog laporan untuk proposal itu.
     * Bila tidak ada, halaman tetap dibuka dengan pesan yang menjelaskan
     * bahwa belum ada kolaborasi yang bisa dilaporkan.
     */
    private function redirectToEventReport(Proposal $proposal): RedirectResponse
    {
        $canSubmitReport = $this->proposals->canSubmitReport($proposal);

        Inertia::flash('toast', [
            'type' => 'warning',
            'message' => $canSubmitReport
                ? 'Event proposal ini sudah selesai. Proposal tidak bisa dikirim ke perusahaan baru; silakan buat laporan event.'
                : 'Event proposal ini sudah selesai. Proposal tidak bisa dikirim ke perusahaan baru dan belum ada kolaborasi berjalan yang bisa dilaporkan.',
        ]);

        return to_route(
            'collaborations.index',
            $canSubmitReport ? ['report' => $proposal->idProposal] : [],
        );
    }

    /**
     * Unduh dokumen proposal.
     *
     * Dokumen hanya boleh diunduh oleh pemilik proposal (EO) atau sponsor
     * yang memang menerima proposal tersebut.
     */
    public function download(Request $request, Proposal $proposal): RedirectResponse|StreamedResponse
    {
        $user = $request->user();

        if (! $this->canAccessProposal($user, $proposal)) {
            abort(403, 'Anda tidak berhak mengunduh dokumen proposal ini.');
        }

        $path = (string) $proposal->file_path;

        if ($path === '') {
            return back()->with('error', 'Proposal ini belum memiliki dokumen.');
        }

        foreach (['local', 'public'] as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return Storage::disk($disk)->download($path);
            }
        }

        return back()->with('error', 'Dokumen proposal belum tersedia di server.');
    }

    /**
     * Catat follow-up baru terhadap sponsor (tabel `follow_up_logs`).
     *
     * Aturan batas 1x per 24 jam bergulir (sejak pengiriman atau follow-up
     * terakhir) serta larangan follow-up pada proposal yang sudah berakhir/selesai
     * ditegakkan di SERVER di dalam transaksi dengan `lockForUpdate()` untuk
     * mencegah race condition dari dua permintaan bersamaan.
     */
    public function followUp(Request $request, TrackingPipeline $tracking): RedirectResponse
    {
        $user = $request->user();

        if (! $this->ownsTracking($user, $tracking)) {
            abort(403, 'Anda tidak berhak melakukan follow-up pada proposal ini.');
        }

        $result = DB::transaction(function () use ($tracking): array {
            $locked = TrackingPipeline::query()
                ->whereKey($tracking->idTracking)
                ->lockForUpdate()
                ->with(['proposal', 'company.companyProfile', 'followUps'])
                ->firstOrFail();

            $blockedReason = $this->proposals->manualFollowUpBlockedReason($locked);
            $company = $locked->company;
            $companyName = $company?->companyProfile?->companyName
                ?: ($company !== null ? $company->name : 'sponsor');

            if ($blockedReason !== null) {
                return [
                    'ok' => false,
                    'message' => $blockedReason,
                    'companyName' => $companyName,
                ];
            }

            $locked->followUps()->create([]);

            return [
                'ok' => true,
                'message' => null,
                'companyName' => $companyName,
            ];
        });

        if (! $result['ok']) {
            $message = (string) $result['message'];

            Inertia::flash('toast', [
                'type' => 'error',
                'message' => $message,
            ]);

            return back()->withErrors(['follow_up' => $message]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Follow-up berhasil dicatat untuk '.$result['companyName'].'.',
        ]);

        return back();
    }

    /**
     * Buat proposal baru (status draft) dari tombol "+ Tambah Proposal".
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validateProposalPayload($request, requirePdf: true);

        // Pra-cek murah: bila kuota sudah habis, tolak SEBELUM menyimpan
        // berkas. Pengecekan final tetap ada di dalam transaksi lewat
        // `FeatureGate::consume()` setelah kunci user diambil.
        $this->gate->ensureQuotaAvailable($request->user(), 'proposal_upload');

        [$filePath, $movedFromTempPath, $tempToken] = $this->resolveSubmittedPdf($request, $validated);

        try {
            $proposal = DB::transaction(function () use ($request, $validated, $filePath): Proposal {
                // Kunci baris user pelaku supaya dua request paralel tidak
                // sama-sama lolos dari kuota yang sama.
                $lockedUser = User::query()
                    ->whereKey($request->user()->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $proposal = Proposal::create([
                    'idUser' => $lockedUser->id,
                    ...$this->proposalAttributes($validated),
                    'file_path' => $filePath,
                    'status' => 'draft',
                ]);

                $this->gate->consume($lockedUser, 'proposal_upload', 'proposal', $proposal->idProposal);

                // Rangkaian acara TIDAK memakai token; dibuat dalam transaksi
                // yang sama dengan proposal induk.
                $this->events->createMany($proposal, $validated['events'] ?? []);

                return $proposal;
            });
        } catch (\Throwable $exception) {
            $this->rollbackSubmittedPdf($filePath, $movedFromTempPath);

            throw $exception;
        }

        if ($tempToken !== null && $tempToken !== '') {
            Cache::forget($this->tempPdfCacheKey($tempToken));
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $request->user()->isVerifiedAccount()
                ? 'Proposal "'.$proposal->title.'" dibuat dan disimpan sebagai draft.'
                : 'Proposal "'.$proposal->title.'" disimpan sebagai draft. Lengkapi verifikasi di halaman Profil untuk menerbitkan dan mengirimnya.',
        ]);

        return to_route('proposals.index', ['status' => 'draft', 'selected' => $proposal->idProposal]);
    }

    /**
     * Perbarui isi proposal yang masih berstatus draft.
     */
    public function update(Request $request, Proposal $proposal): RedirectResponse
    {
        $user = $request->user();

        if ((int) $proposal->idUser !== (int) $user->id) {
            abort(403, 'Anda tidak berhak mengubah proposal ini.');
        }

        if ($proposal->status !== 'draft') {
            if ($request->expectsJson()) {
                abort(422, 'Hanya proposal berstatus draft yang isinya dapat diedit.');
            }

            Inertia::flash('toast', [
                'type' => 'error',
                'message' => 'Hanya proposal berstatus draft yang isinya dapat diedit.',
            ]);

            return back();
        }

        $validated = $this->validateProposalPayload($request, requirePdf: false);
        [$newFilePath, $movedFromTempPath, $tempToken] = $this->resolveSubmittedPdf($request, $validated);
        $oldFilePath = (string) $proposal->file_path;
        $syncEvents = $request->boolean('events_present') || $request->has('events');

        try {
            DB::transaction(function () use ($proposal, $validated, $newFilePath, $syncEvents): void {
                $attributes = $this->proposalAttributes($validated);

                if ($newFilePath !== '') {
                    $attributes['file_path'] = $newFilePath;
                }

                $proposal->fill($attributes);
                $proposal->save();

                if ($syncEvents) {
                    $this->events->syncForProposal($proposal, $validated['events'] ?? []);
                } else {
                    $this->events->assertTotalBudget(
                        $proposal,
                        (int) $proposal->events()->sum('budget_needed'),
                    );
                }
            });
        } catch (\Throwable $exception) {
            $this->rollbackSubmittedPdf($newFilePath, $movedFromTempPath);

            throw $exception;
        }

        if ($tempToken !== null && $tempToken !== '') {
            Cache::forget($this->tempPdfCacheKey($tempToken));
        }

        if ($newFilePath !== '' && $oldFilePath !== '' && $oldFilePath !== $newFilePath) {
            Storage::disk('local')->delete($oldFilePath);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Perubahan draft proposal "'.$proposal->title.'" berhasil disimpan.',
        ]);

        return to_route('proposals.index', ['status' => 'draft', 'selected' => $proposal->idProposal]);
    }

    /**
     * Validasi & normalisasi payload pembuatan/pembaruan proposal.
     *
     * @return array<string, mixed>
     */
    private function validateProposalPayload(Request $request, bool $requirePdf): array
    {
        // Input anggaran diformat dengan pemisah ribuan di browser
        // ("100.000.000"). Sebelum divalidasi sebagai integer, bersihkan
        // semua karakter non-angka supaya user bisa mengetik dengan nyaman
        // (bahkan menempel "Rp 100.000.000").
        foreach (['budgetMin', 'budgetMax'] as $field) {
            $raw = $request->input($field);

            if (is_string($raw) && preg_replace('/\D/', '', $raw) !== '') {
                $request->merge([$field => (int) preg_replace('/\D/', '', $raw)]);
            }
        }

        $rawEvents = $request->input('events');

        if (is_string($rawEvents)) {
            $decoded = json_decode($rawEvents, true);
            $request->merge(['events' => is_array($decoded) ? $decoded : []]);
        }

        $eventsInput = $request->input('events', []);

        if (! is_array($eventsInput)) {
            $eventsInput = [];
        }

        $this->events->assertCount(count($eventsInput));

        $fileRules = [
            'nullable',
            'file',
            'mimes:pdf',
            'max:'.(int) config('sponsormatch.pdf.max_kb', 30720),
        ];

        if ($requirePdf) {
            array_unshift($fileRules, 'required_without:temp_file_token');
        }

        $rules = [
            'title' => ['required', 'string', 'max:255'],
            'tema' => ['nullable', 'string', 'max:255'],
            'idKategori' => ['required', 'integer', 'exists:kategori,idKategori'],
            'location' => ['required', 'string', 'max:255'],
            'needType' => ['required', 'string', 'max:255'],
            'desctiption' => ['required', 'string', 'max:2000'],
            'target_audience' => ['required', 'string', 'max:2000'],
            'budgetMin' => ['required', 'integer', 'min:0'],
            'budgetMax' => ['required', 'integer', 'min:0', 'gte:budgetMin'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'benefits' => ['nullable', 'string', 'max:2000'],
            'file' => $fileRules,
            'temp_file_token' => ['nullable', 'uuid'],
            'events' => ['sometimes', 'array'],
        ];

        $normalized = [];

        foreach ($eventsInput as $index => $event) {
            if (! is_array($event)) {
                continue;
            }

            $normalized[$index] = $event;

            foreach (['budget_needed', 'expected_participants', 'sort_order'] as $numeric) {
                $raw = $event[$numeric] ?? null;

                if (is_string($raw) && preg_replace('/\D/', '', $raw) !== '') {
                    $normalized[$index][$numeric] = (int) preg_replace('/\D/', '', $raw);
                }
            }

            $rules['events.'.$index.'.id'] = ['nullable', 'integer'];
            $rules = array_merge($rules, $this->events->rules('events.'.$index.'.'));
        }

        $request->merge(['events' => $normalized]);

        return $request->validate($rules, [
            'file.required' => 'Dokumen proposal PDF wajib diunggah.',
            'file.required_without' => 'Dokumen proposal PDF wajib diunggah.',
            'file.mimes' => 'Dokumen proposal harus berupa file PDF.',
            'file.max' => 'Ukuran PDF maksimal '
                .(int) round((int) config('sponsormatch.pdf.max_kb', 30720) / 1024)
                .' MB.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function proposalAttributes(array $validated): array
    {
        return [
            'idKategori' => $validated['idKategori'],
            'title' => $validated['title'],
            'tema' => $validated['tema'] ?? null,
            'desctiption' => $validated['desctiption'],
            'target_audience' => $validated['target_audience'],
            'location' => $validated['location'],
            'needType' => $validated['needType'],
            'budgetMin' => $validated['budgetMin'],
            'budgetMax' => $validated['budgetMax'],
            'benefits' => $validated['benefits'] ?? '',
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'],
        ];
    }

    /**
     * Simpan file PDF baru (unggah langsung atau dari token ekstraksi).
     *
     * @param  array<string, mixed>  $validated
     * @return array{0: string, 1: string|null, 2: string|null}
     */
    private function resolveSubmittedPdf(Request $request, array $validated): array
    {
        $filePath = '';
        $movedFromTempPath = null;
        $tempToken = is_string($validated['temp_file_token'] ?? null)
            ? trim($validated['temp_file_token'])
            : null;

        if ($request->hasFile('file')) {
            $stored = $request->file('file')->store('proposals', 'local');
            $filePath = is_string($stored) ? $stored : '';

            if ($tempToken !== null && $tempToken !== '') {
                $this->discardTempProposalPdf($request->user(), $tempToken);
                $tempToken = null;
            }
        } elseif ($tempToken !== null && $tempToken !== '') {
            $tempPath = $this->resolveTempProposalPdf($request->user(), $tempToken);

            if ($tempPath === null) {
                throw ValidationException::withMessages([
                    'file' => 'Dokumen PDF sementara sudah kedaluwarsa. Pilih kembali file PDF proposal lalu simpan.',
                ]);
            }

            $targetPath = 'proposals/'.Str::uuid().'.pdf';
            Storage::disk('local')->move($tempPath, $targetPath);
            $filePath = $targetPath;
            $movedFromTempPath = $tempPath;
        }

        return [$filePath, $movedFromTempPath, $tempToken];
    }

    private function rollbackSubmittedPdf(string $filePath, ?string $movedFromTempPath): void
    {
        if ($filePath === '') {
            return;
        }

        if ($movedFromTempPath !== null && Storage::disk('local')->exists($filePath)) {
            Storage::disk('local')->move($filePath, $movedFromTempPath);
        } elseif (Storage::disk('local')->exists($filePath)) {
            Storage::disk('local')->delete($filePath);
        }
    }

    /**
     * Simpan sementara PDF yang sudah diunggah saat ekstraksi agar klik
     * "Simpan Draft" tidak perlu mengunggah file besar yang sama dua kali.
     */
    private function stageTempProposalPdf(User $user, UploadedFile $file): ?string
    {
        $maxBytes = (int) config('sponsormatch.pdf.max_kb', 30720) * 1024;
        if ((int) $file->getSize() > $maxBytes) {
            return null;
        }

        $userDir = self::TEMP_PDF_DIR.'/'.$user->id;
        $disk = Storage::disk('local');

        try {
            $cutoff = now()->subHour()->getTimestamp();
            foreach ($disk->files($userDir) as $existing) {
                if ($disk->lastModified($existing) < $cutoff) {
                    $disk->delete($existing);
                }
            }
        } catch (\Throwable) {
            // Pembersihan file lama bersifat best-effort.
        }

        $token = (string) Str::uuid();
        $path = $disk->putFileAs($userDir, $file, $token.'.pdf');

        if (! is_string($path) || $path === '') {
            return null;
        }

        Cache::put(
            $this->tempPdfCacheKey($token),
            [
                'user_id' => (int) $user->id,
                'path' => $path,
            ],
            now()->addMinutes(self::TEMP_PDF_TTL_MINUTES),
        );

        return $token;
    }

    /**
     * Ambil path PDF sementara hanya jika valid dan milik user peminta.
     */
    private function resolveTempProposalPdf(User $user, string $token): ?string
    {
        $entry = Cache::get($this->tempPdfCacheKey($token));

        if (! is_array($entry) || (int) ($entry['user_id'] ?? 0) !== (int) $user->id) {
            return null;
        }

        $path = $entry['path'] ?? null;
        $expectedPrefix = self::TEMP_PDF_DIR.'/'.$user->id.'/';

        if (! is_string($path) || ! str_starts_with($path, $expectedPrefix)) {
            return null;
        }

        return Storage::disk('local')->exists($path) ? $path : null;
    }

    /**
     * Hapus berkas sementara beserta tokennya milik user ini.
     */
    private function discardTempProposalPdf(User $user, string $token): void
    {
        $path = $this->resolveTempProposalPdf($user, $token);
        if ($path !== null) {
            Storage::disk('local')->delete($path);
        }

        Cache::forget($this->tempPdfCacheKey($token));
    }

    private function tempPdfCacheKey(string $token): string
    {
        return 'proposal_temp_pdf:'.$token;
    }

    /**
     * Apakah user boleh melihat/mengunduh proposal ini?
     */
    private function canAccessProposal(User $user, Proposal $proposal): bool
    {
        if ((int) $proposal->idUser === (int) $user->id) {
            return true;
        }

        // Sponsor yang menerima proposal (ada tracking Towards dia).
        return $proposal->trackings()
            ->where('company_user_id', $user->id)
            ->exists();
    }

    /**
     * Apakah user adalah pemilik proposal yang terkait tracking ini?
     */
    private function ownsTracking(User $user, TrackingPipeline $tracking): bool
    {
        return $tracking->proposal()
            ->where('idUser', $user->id)
            ->exists();
    }

    /**
     * Hapus proposal milik EO.
     *
     * Proposal yang sudah memiliki kolaborasi diterima (`deal`, `waiting_report`,
     * `done`) atau penawaran yang sudah diterima tidak boleh dihapus. Proposal
     * yang hanya terkirim/ditinjau/ditolak masih bisa dihapus; tracking yang
     * belum di-acc ikut dihapus agar tidak menggantung di sisi perusahaan.
     */
    public function destroy(Request $request, Proposal $proposal): RedirectResponse
    {
        $user = $request->user();

        if ((int) $proposal->idUser !== (int) $user->id) {
            abort(403);
        }

        $proposal->loadMissing(['trackings.offers', 'trackings.report', 'trackings.supportConfirmation']);

        if ($proposal->isLockedForEditing()) {
            $message = 'Proposal tidak bisa dihapus karena masih ada kolaborasi yang berjalan atau sudah memiliki kerja sama.';

            Inertia::flash('toast', [
                'type' => 'error',
                'message' => $message,
            ]);

            return back()->withErrors(['proposal' => $message]);
        }

        DB::transaction(function () use ($proposal): void {
            $reviewedUserIds = [];

            foreach ($proposal->trackings as $tracking) {
                $support = $tracking->supportConfirmation;

                if ($support !== null && filled($support->proof_path)) {
                    Storage::disk(config('sponsormatch.support_proof.disk', 'local'))
                        ->delete($support->proof_path);
                }

                $report = $tracking->report;

                if ($report !== null && filled($report->file_path)) {
                    Storage::disk(config('sponsormatch.event_report.disk', 'local'))
                        ->delete($report->file_path);
                }

                // FK trackingpipeline -> proposal adalah RESTRICT di skema ERD,
                // jadi tracking yang belum di-acc harus dibersihkan dulu.
                $reviewedUserIds = array_merge(
                    $reviewedUserIds,
                    $tracking->reviews()->pluck('to_user_id')->all(),
                );

                $tracking->followUps()->delete();
                $tracking->offers()->delete();
                $tracking->reviews()->delete();
                $tracking->feedbacks()->delete();
                $tracking->report()?->delete();
                $tracking->supportConfirmation()?->delete();
                $tracking->delete();
            }

            // Ulasan yang ikut terhapus tidak memicu event model karena
            // dihapus lewat query builder; rating penerima dihitung ulang.
            Review::syncRatingForUsers($reviewedUserIds);

            $proposal->viewLogs()->delete();

            // Soft delete mengikuti proposal induk.
            $proposal->events()->update(['deleteAt' => now()]);

            $path = (string) $proposal->file_path;

            if ($path !== '' && Storage::disk('local')->exists($path)) {
                Storage::disk('local')->delete($path);
            }

            $proposal->deleteAt = now();
            $proposal->file_path = '';
            $proposal->save();
        });

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Proposal berhasil dihapus. Pengiriman yang belum diterima juga ikut dihapus.',
        ]);

        return to_route('proposals.index');
    }
}
