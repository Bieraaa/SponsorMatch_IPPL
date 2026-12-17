<?php

namespace App\Http\Controllers;

use App\Http\Requests\Company\StoreCampaignRequest;
use App\Http\Requests\Company\UpdateCampaignRequest;
use App\Models\Campaign;
use App\Models\Kategori;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Services\CampaignInsightService;
use App\Services\CompanyPresenter;
use App\Services\FeatureGate;
use App\Services\PdfExtractionService;
use App\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pengelolaan campaign milik perusahaan.
 *
 * Campaign bersifat OPSIONAL. Perusahaan tanpa campaign tetap dapat
 * menerima proposal karena profil perusahaan sudah cukup untuk rekomendasi.
 *
 * Otorisasi: setiap aksi memeriksa `campaign.idUser === user.id`, sehingga
 * perusahaan tidak bisa mengubah campaign milik perusahaan lain.
 */
class CompanyCampaignController extends Controller
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly FeatureGate $gate,
        private readonly CampaignInsightService $insights,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        abort_unless($user->isCompany(), 403, 'Halaman ini khusus akun perusahaan.');

        $campaigns = Campaign::query()
            ->where('idUser', $user->id)
            ->visible()
            ->with('kategori')
            ->orderByDesc('createdAt')
            ->get();

        $counts = TrackingPipeline::query()
            ->selectRaw('idCampaign, count(*) as aggregate')
            ->whereIn('idCampaign', $campaigns->pluck('idCampaign')->all())
            ->groupBy('idCampaign')
            ->pluck('aggregate', 'idCampaign');

        $collaboratedIds = TrackingPipeline::query()
            ->whereIn('idCampaign', $campaigns->pluck('idCampaign')->all())
            ->where(function ($query): void {
                $query->whereIn('stage', ['deal', 'waiting_report', 'done'])
                    ->orWhereHas('offers', fn ($offers) => $offers->where('status', 'accepted'));
            })
            ->distinct()
            ->pluck('idCampaign')
            ->flip();

        $mapped = $campaigns->map(fn (Campaign $campaign) => CompanyPresenter::campaign(
            $campaign,
            forOwner: true,
            proposalCount: (int) ($counts[$campaign->idCampaign] ?? 0),
            hasCollaboration: $collaboratedIds->has($campaign->idCampaign),
        ))->values();

        $banner = config('sponsormatch.campaign_banner');
        $stats = Campaign::summarizeStats($campaigns, (int) $counts->sum());

        $statCards = [
            [
                'key' => 'total',
                'label' => 'Total Campaign',
                'value' => $stats['total'],
                'icon' => 'list',
                'tone' => 'blue',
                'hint' => 'Seluruh campaign yang dibuat',
                'windowLabel' => 'Total keseluruhan',
            ],
            [
                'key' => 'active',
                'label' => 'Campaign Aktif',
                'value' => $stats['active'],
                'icon' => 'megaphone',
                'tone' => 'emerald',
                'hint' => 'Tayang sebagai peluang sponsor',
                'windowLabel' => 'Total keseluruhan',
            ],
            [
                'key' => 'inactive',
                'label' => 'Draft / Nonaktif',
                'value' => $stats['inactive'],
                'icon' => 'file',
                'tone' => 'amber',
                'hint' => 'Termasuk draft dan campaign yang dijeda',
                'windowLabel' => 'Total keseluruhan',
            ],
            [
                'key' => 'ended',
                'label' => 'Campaign Selesai',
                'value' => $stats['ended'],
                'icon' => 'flag',
                'tone' => 'slate',
                'hint' => 'Periode berakhir atau sudah ditutup',
                'windowLabel' => 'Total keseluruhan',
            ],
            [
                'key' => 'proposals',
                'label' => 'Proposal Masuk',
                'value' => $stats['proposals'],
                'icon' => 'inbox',
                'tone' => 'indigo',
                'hint' => 'Proposal yang masuk ke campaign kamu',
                'windowLabel' => 'Total keseluruhan',
            ],
        ];

        return Inertia::render('company/campaigns/Index', [
            'campaigns' => $mapped,
            'objectiveOptions' => collect(Campaign::OBJECTIVES)
                ->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label])
                ->values()
                ->all(),
            'taxonomyOptions' => collect(config('recommendation.taxonomy', []))
                ->map(fn (array $item, string $key) => [
                    'key' => $key,
                    'label' => (string) ($item['label'] ?? $key),
                ])
                ->values()
                ->all(),
            'categories' => Kategori::query()
                ->orderBy('name')
                ->get()
                ->map(fn (Kategori $kategori) => [
                    'id' => (int) $kategori->idKategori,
                    'name' => $kategori->name,
                    'description' => $kategori->deskripsiKategori,
                ])
                ->values(),
            'stats' => $stats,
            'statCards' => $statCards,
            'bannerConfig' => [
                'max_kb' => $banner['max_kb'],
                'extensions' => $banner['extensions'],
            ],
            'pdfMaxKb' => (int) config('sponsormatch.pdf.max_kb', 30720),
            'usage' => $this->subscriptions->usage($user, 'campaign_create'),
            'insights' => $this->insights->insightsForCompany($user, $this->subscriptions->isPremium($user)),
        ]);
    }

    /**
     * Ekstrak informasi campaign dari PDF menggunakan Gemini.
     *
     * Endpoint ini TIDAK menyimpan campaign. Hasil ekstraksi hanya
     * dikembalikan ke browser untuk mengisi form; penyimpanan tetap
     * terjadi saat form disubmit ke store()/update().
     */
    public function extract(Request $request, PdfExtractionService $extractor): JsonResponse
    {
        $user = $request->user();

        abort_unless($user?->isCompany(), 403, 'Halaman ini khusus akun perusahaan.');

        /** @var User $user */
        $validated = $request->validate([
            'file' => [
                'required',
                'file',
                'mimes:pdf',
                // Samakan dengan batas service ekstraksi supaya pengguna
                // tidak lolos validasi upload lalu gagal FILE_TOO_LARGE.
                'max:'.(int) config('extraction.limits.max_file_kb', 20480),
            ],
            'ai_extraction_consent' => ['sometimes', 'boolean'],
            'scanned_pdf_consent' => ['sometimes', 'boolean'],
        ], [
            'file.required' => 'Pilih file PDF campaign terlebih dahulu.',
            'file.mimes' => 'File harus berformat PDF.',
            'file.max' => 'Ukuran PDF maksimal '
                .(int) round((int) config('extraction.limits.max_file_kb', 20480) / 1024)
                .' MB.',
        ]);

        $consent = (bool) ($validated['ai_extraction_consent'] ?? false);
        $scannedConsent = (bool) ($validated['scanned_pdf_consent'] ?? false);

        try {
            $result = $extractor->extractCampaign(
                $request->file('file')->getRealPath(),
                $user,
                $consent,
                $scannedConsent,
            );
        } catch (\RuntimeException $exception) {
            $code = $exception->getMessage();
            $allowScanned = (bool) config('extraction.allow_scanned_upload', false);
            $message = match ($code) {
                'AI_UNAVAILABLE' => 'Layanan Gemini tidak tersedia. Isi form campaign secara manual.',
                'EMPTY_TEXT' => 'PDF ini tidak berisi teks yang bisa dibaca. Isi form campaign secara manual.',
                'SCANNED_CONSENT_REQUIRED' => $allowScanned
                    ? 'PDF ini terdeteksi sebagai hasil pindai. Isi form campaign secara manual, atau berikan persetujuan khusus untuk mengirim berkas pindai ke layanan ekstraksi.'
                    : 'PDF ini terdeteksi sebagai hasil pindai dan tidak dapat dikirim ke layanan ekstraksi. Isi form campaign secara manual.',
                'RATE_LIMIT_USER' => 'Batas ekstraksi Gemini per jam tercapai. Silakan isi form manual atau coba lagi nanti.',
                'RATE_LIMIT_GLOBAL' => 'Kuota ekstraksi Gemini harian habis. Silakan isi form manual atau coba lagi besok.',
                'FILE_TOO_LARGE' => 'Ukuran dokumen melebihi batas ekstraksi. Silakan isi form manual.',
                'TOO_MANY_PAGES' => 'Jumlah halaman dokumen melebihi batas ekstraksi. Silakan isi form manual.',
                'WAKTU_TIDAK_CUKUP' => 'Waktu proses tidak cukup untuk mengekstrak dokumen ini. PDF pindaian butuh waktu lebih lama; unggah PDF berbasis teks atau isi form secara manual.',
                'TIMEOUT' => 'Koneksi ke layanan ekstraksi melebihi batas waktu. Unggah PDF berbasis teks atau isi form secara manual.',
                default => 'Ekstraksi Gemini gagal. Silakan isi form campaign secara manual.',
            };

            $status = str_starts_with($code, 'RATE_LIMIT_') ? 429 : 422;

            return response()->json([
                'code' => $code,
                'message' => $message,
                'allow_scanned_upload' => $allowScanned,
            ], $status);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json([
                'code' => 'EXTRACTION_FAILED',
                'message' => 'Dokumen PDF tidak bisa dibaca. Pastikan file tidak rusak atau terkunci.',
                'allow_scanned_upload' => (bool) config('extraction.allow_scanned_upload', false),
            ], 422);
        } finally {
            // Hanya catat persetujuan bila Gemini benar-benar dipanggil.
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
                    : 'Tidak ada informasi campaign yang dikenali dari PDF ini. Kamu bisa mengisi form secara manual.',
                'read_sections' => $result['read_sections'],
                'skipped_sections' => $result['skipped_sections'],
                'allow_scanned_upload' => (bool) config('extraction.allow_scanned_upload', false),
            ], 422);
        }

        return response()->json($result);
    }

    public function store(StoreCampaignRequest $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validated();

        $status = $data['status'] ?? 'draft';

        if ($status === Campaign::STATUS_ACTIVE && ! $user->isVerifiedAccount()) {
            Inertia::flash('toast', [
                'type' => 'warning',
                'message' => 'Lengkapi verifikasi identitas di halaman Profil untuk menerbitkan campaign.',
            ]);

            return redirect()->to(route('profile.edit').'#verifikasi-akun');
        }

        if ($status === 'active' && $this->hasEnded($data['periodEnd'])) {
            return back()->withErrors([
                'status' => 'Campaign tidak bisa diaktifkan karena tanggal berakhir sudah lewat.',
            ]);
        }

        // Pra-cek murah sebelum `attributes()` menyimpan banner ke storage.
        // Keputusan final tetap `consume()` di dalam transaksi di bawah.
        $this->gate->ensureQuotaAvailable($user, 'campaign_create');

        $attributes = $this->attributes($data, $request);
        $bannerPath = $attributes['banner_path'] ?? null;

        try {
            $campaign = DB::transaction(function () use ($user, $attributes, $status): Campaign {
                $lockedUser = User::query()
                    ->whereKey($user->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $campaign = new Campaign;
                $campaign->fill($attributes);
                $campaign->idUser = $lockedUser->id;
                $campaign->status = $status;
                $campaign->save();

                $this->gate->consume($lockedUser, 'campaign_create', 'campaign', $campaign->idCampaign);

                return $campaign;
            });
        } catch (\Throwable $exception) {
            // Banner sudah tersimpan sebelum transaksi; bersihkan bila gate
            // atau insert campaign gagal.
            if (filled($bannerPath)) {
                Storage::disk('public')->delete($bannerPath);
            }

            throw $exception;
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $status === Campaign::STATUS_DRAFT
                ? ($user->isVerifiedAccount()
                    ? 'Campaign berhasil disimpan sebagai draft. Aktifkan dari kartu campaign saat siap ditayangkan.'
                    : 'Campaign berhasil disimpan sebagai draft. Lengkapi verifikasi di halaman Profil agar campaign dapat diaktifkan.')
                : 'Campaign berhasil dibuat.',
        ]);

        return to_route('company.campaigns.index');
    }

    public function update(UpdateCampaignRequest $request, Campaign $campaign): RedirectResponse
    {
        $this->authorizeCampaign($request->user(), $campaign);

        $data = $request->validated();

        if (($data['status'] ?? null) === Campaign::STATUS_ACTIVE) {
            if (! $request->user()->isVerifiedAccount()) {
                Inertia::flash('toast', [
                    'type' => 'warning',
                    'message' => 'Lengkapi verifikasi identitas di halaman Profil untuk mengaktifkan campaign.',
                ]);

                return redirect()->to(route('profile.edit').'#verifikasi-akun');
            }

            $objectives = $data['objectives'] ?? $campaign->objectives ?? [];
            $eventCategories = $data['event_categories'] ?? $campaign->event_categories ?? [];

            if ($objectives === [] || $eventCategories === []) {
                return back()->withErrors([
                    'status' => 'Campaign aktif wajib memiliki minimal satu tujuan dan satu kategori event.',
                ]);
            }

            $periodEnd = $data['periodEnd'] ?? $campaign->periodEnd?->toDateString();

            if ($periodEnd !== null && $this->hasEnded($periodEnd)) {
                return back()->withErrors([
                    'status' => 'Campaign tidak bisa diaktifkan karena tanggal berakhir sudah lewat.',
                ]);
            }
        }

        $campaign->fill($this->attributes($data, $request));
        $campaign->save();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Campaign berhasil diperbarui.',
        ]);

        return to_route('company.campaigns.index');
    }

    /**
     * Aktifkan / nonaktifkan / akhiri campaign.
     */
    public function updateStatus(Request $request, Campaign $campaign): RedirectResponse
    {
        $this->authorizeCampaign($request->user(), $campaign);

        $validated = $request->validate([
            'status' => ['required', Rule::in(Campaign::STATUSES)],
        ]);

        if ($validated['status'] === Campaign::STATUS_ACTIVE) {
            $missing = collect([
                'title' => $campaign->title,
                'description' => $campaign->description,
                'idKategori' => $campaign->idKategori,
                'budgetMin' => $campaign->budgetMin,
                'budgetMax' => $campaign->budgetMax,
                'periodStart' => $campaign->periodStart,
                'periodEnd' => $campaign->periodEnd,
                'objectives' => $campaign->objectives,
                'event_categories' => $campaign->event_categories,
            ])->filter(fn ($value) => $value === null || $value === '' || $value === [])->keys()->all();

            if ($missing !== []) {
                return back()->withErrors([
                    'status' => 'Lengkapi data campaign (termasuk tujuan dan kategori) sebelum mengaktifkannya.',
                ]);
            }

            if ($campaign->periodEnd === null || $this->hasEnded($campaign->periodEnd->toDateString())) {
                return back()->withErrors([
                    'status' => 'Campaign tidak bisa diaktifkan karena tanggal berakhir sudah lewat.',
                ]);
            }

            $campaign->deleteAt = null;
        }

        $campaign->status = $validated['status'];
        $campaign->save();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => match ($validated['status']) {
                Campaign::STATUS_ACTIVE => 'Campaign berhasil diaktifkan.',
                Campaign::STATUS_PAUSED => 'Campaign dijeda sementara.',
                Campaign::STATUS_CLOSED => 'Campaign telah diakhiri.',
                default => 'Campaign dinonaktifkan menjadi draft.',
            },
        ]);

        return back();
    }

    /**
     * Akhiri campaign tanpa menghapus data historis.
     */
    public function destroy(Request $request, Campaign $campaign): RedirectResponse
    {
        $this->authorizeCampaign($request->user(), $campaign);

        if ($campaign->hasCollaboration()) {
            $message = 'Campaign tidak dapat dihapus karena masih ada kolaborasi yang berjalan atau sudah memiliki kerja sama.';

            Inertia::flash('toast', [
                'type' => 'error',
                'message' => $message,
            ]);

            return back()->withErrors(['campaign' => $message]);
        }

        $campaign->deleteAt = now();
        $campaign->status = 'close';
        $campaign->save();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Campaign telah diakhiri dan tidak lagi tampil sebagai peluang aktif.',
        ]);

        return back();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data, Request $request): array
    {
        $attributes = [
            // `file_path` kolom lama yang NOT NULL dipakai ulang sebagai brief
            // document. Nilai kosong diperbolehkan bila tidak ada PDF.
            'file_path' => $data['file_path'] ?? '',
            'idKategori' => $data['idKategori'] ?? null,
            'title' => $data['title'] ?? null,
            'description' => $data['description'] ?? null,
            'purpose' => $data['purpose'] ?? null,
            'objectives' => array_values($data['objectives'] ?? []),
            'target_audience' => $data['target_audience'] ?? '',
            'event_categories' => array_values($data['event_categories'] ?? []),
            'budgetMin' => $data['budgetMin'] ?? null,
            'budgetMax' => $data['budgetMax'] ?? null,
            'total_budget' => $data['total_budget'] ?? null,
            'supportType' => $data['supportType'] ?? 'Dana',
            'benefits' => $data['benefits'] ?? null,
            'desired_benefits' => $data['desired_benefits'] ?? null,
            'exclusions' => $data['exclusions'] ?? null,
            'regions' => array_values($data['regions'] ?? []),
            'estimatedParticipant' => $data['estimatedParticipant'] ?? 0,
            'periodStart' => $data['periodStart'] ?? null,
            'periodEnd' => $data['periodEnd'] ?? null,
        ];

        // Saat update, hanya sertakan field yang memang dikirim.
        if ($request->isMethod('patch') || $request->isMethod('put')) {
            $attributes = array_intersect_key($attributes, $data);
        }

        // Kolom lama `file_path` dipakai ulang sebagai brief document
        // (sumber ekstraksi). Berkas disimpan di disk lokal seperti proposal.
        if ($request->hasFile('brief_document')) {
            $oldBrief = $request->isMethod('patch') || $request->isMethod('put')
                ? $request->route('campaign')?->getRawOriginal('file_path')
                : null;

            $attributes['file_path'] = $request->file('brief_document')->store('campaign-briefs', 'local');

            if (filled($oldBrief)) {
                Storage::disk('local')->delete($oldBrief);
            }
        }

        if ($request->hasFile('banner')) {
            $directory = config('sponsormatch.campaign_banner.directory', 'campaign-banners');
            $oldPath = $request->isMethod('patch') || $request->isMethod('put')
                ? $request->route('campaign')?->getRawOriginal('banner_path')
                : null;

            $attributes['banner_path'] = $request->file('banner')->store($directory, 'public');

            if (filled($oldPath)) {
                Storage::disk('public')->delete($oldPath);
            }
        }

        return $attributes;
    }

    private function hasEnded(string $periodEnd): bool
    {
        return now()->startOfDay()->greaterThan(
            Carbon::parse($periodEnd)->startOfDay(),
        );
    }

    private function authorizeCampaign(?User $user, Campaign $campaign): void
    {
        abort_unless($user?->isCompany(), 403);
        abort_unless((int) $campaign->idUser === (int) $user->id, 403, 'Anda tidak berhak mengubah campaign ini.');
    }
}
