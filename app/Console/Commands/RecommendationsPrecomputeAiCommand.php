<?php

namespace App\Console\Commands;

use App\Models\SponsorMatch;
use App\Services\RecommendationAiService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Hitung di muka analisis relevansi AI untuk baris `matches` yang sudah ada.
 *
 * PERHITUNGAN JADWAL
 * ------------------
 * Satu panggilan Gemini dapat memakan waktu sampai `timeout_seconds`
 * (default 35 detik). Agar satu batch selesai sebelum cron berikutnya:
 *
 *     batas_aman = floor(interval_detik * 0.8 / timeout_detik)
 *     limit      = min(limit_config, batas_aman)
 *
 * Contoh default: interval 10 menit = 600 detik, timeout 35 detik →
 * floor(600 * 0.8 / 35) = 13, sehingga `limit` efektif 10 (batch config).
 * Sisa 20% interval menjadi margin untuk I/O database dan refresh slot.
 *
 * Perintah ini memasang `Http::preventStrayRequests()` HANYA bila `--stub`
 * atau `--dry-run` dipakai sehingga tidak ada request jaringan keluar pada
 * kedua mode tersebut. Tanpa `--stub` dan `--dry-run`, panggilan nyata dikirim
 * lewat `RecommendationAiService` apabila policy dan feature flag mengizinkan.
 */
class RecommendationsPrecomputeAiCommand extends Command
{
    protected $signature = 'recommendations:precompute-ai
        {--dry-run : Hitung kandidat dan perkiraan durasi, tanpa menulis apa pun}
        {--show-payload : Cetak payload JSON dan prompt lengkap untuk kandidat pertama (hanya bersama --dry-run)}
        {--stub : Pakai balasan sintetis di dalam proses; tanpa jaringan}
        {--direction=all : Batasi arah: all|eo_to_company|company_to_eo}
        {--limit= : Jumlah baris maksimum; default dihitung dari konfigurasi jadwal}
        {--force : Abaikan cache TTL dan jadwal retry}';

    protected $description = 'Hitung analisis relevansi AI di muka untuk baris matches (default tanpa jaringan)';

    public function handle(RecommendationAiService $service): int
    {
        $isStub = (bool) $this->option('stub');
        $isDryRun = (bool) $this->option('dry-run');

        if ($isStub || $isDryRun) {
            Http::preventStrayRequests();
        }

        $directionOption = $this->option('direction');
        $direction = is_string($directionOption) && $directionOption !== '' ? $directionOption : 'all';

        if (! in_array($direction, ['all', SponsorMatch::DIRECTION_EO_TO_COMPANY, SponsorMatch::DIRECTION_COMPANY_TO_EO], true)) {
            $this->error('Nilai --direction tidak dikenal. Gunakan all, eo_to_company, atau company_to_eo.');

            return self::FAILURE;
        }

        if ($this->option('show-payload') && ! $this->option('dry-run')) {
            $this->error('Opsi --show-payload hanya berlaku bersama --dry-run.');

            return self::FAILURE;
        }

        try {
            $thinkingLevel = $service->thinkingLevel();
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $policy = $service->policy();
        $timeout = max(5, (int) config('recommendation_ai.timeout_seconds', 35));
        $intervalMinutes = max(5, (int) config('recommendation_ai.schedule.interval_minutes', 10));
        $intervalSeconds = $intervalMinutes * 60;
        $safeLimit = max(1, (int) floor(($intervalSeconds * 0.8) / $timeout));
        $configuredBatch = max(1, (int) config('recommendation_ai.limits.batch', 10));
        $requested = $this->option('limit');
        $limit = is_numeric($requested) ? max(1, (int) $requested) : min($configuredBatch, $safeLimit);

        if ($limit > $safeLimit) {
            $this->warn("--limit {$limit} melebihi batas aman {$safeLimit}; dipakai {$safeLimit} agar batch selesai sebelum interval.");
            $limit = $safeLimit;
        }

        $this->table(
            ['Pengaturan', 'Nilai'],
            [
                ['Policy data', $policy],
                ['Fitur AI aktif', $service->enabled() ? 'ya' : 'tidak'],
                ['Thinking level', $thinkingLevel ?? 'default model'],
                ['Interval jadwal', $intervalMinutes.' menit ('.$intervalSeconds.' detik)'],
                ['Timeout per panggilan', $timeout.' detik'],
                ['Batas aman per batch', (string) $safeLimit],
                ['Limit dipakai', (string) $limit],
                ['Perkiraan durasi maksimum', ($limit * $timeout).' detik'],
            ],
        );

        if ($policy === 'off') {
            $this->warn('GEMINI_DATA_POLICY=off: tidak ada baris AI yang dihitung. Hasil lama tetap dipakai sampai TTL.');

            return self::SUCCESS;
        }

        $query = $this->candidateQuery($service, $direction, (bool) $this->option('force'), $isStub);
        $total = (clone $query)->count();

        if ($isDryRun) {
            $this->info("Mode DRY-RUN: {$total} baris memenuhi syarat; tidak ada baris yang ditulis.");
            $this->line('Perkiraan panggilan Gemini: '.min($total, $limit).' (maksimum '.$limit.' per jalan).');

            if ($isStub) {
                $this->line('Mode stub: tidak ada request jaringan pada eksekusi sebenarnya.');
            }

            if ($this->option('show-payload')) {
                $this->renderDryRunPayload($service, $query, $policy);
            }

            return self::SUCCESS;
        }

        if ($total === 0) {
            $this->info('Tidak ada baris yang perlu dihitung ulang.');

            return self::SUCCESS;
        }

        $rows = $query->orderBy('idMatches')->limit($limit)->get();
        $counts = [];
        $owners = [];
        $processed = 0;
        $circuitBreakerCode = null;

        $bar = $this->output->createProgressBar($rows->count());
        $bar->start();

        foreach ($rows as $match) {
            $result = $service->precompute(
                $match,
                (bool) $this->option('force'),
                $isStub ? $this->stubResponse($match) : null,
            );

            $processed++;
            $status = $result['status'];
            $counts[$status] = ($counts[$status] ?? 0) + 1;

            $ownerId = $result['owner_id'] ?? null;
            $resultDirection = $result['direction'] ?? null;

            if (is_int($ownerId) && is_string($resultDirection)) {
                $owners[$resultDirection.':'.$ownerId] = [$resultDirection, $ownerId];
            }

            $bar->advance();

            // Circuit-breaker: hentikan batch segera saat QUOTA atau AUTH agar
            // baris tersisa tidak ikut gagal/retry sia-sia. TIMEOUT tidak memicu henti.
            $errorCode = $result['error'] ?? null;
            if (is_string($errorCode) && in_array($errorCode, ['QUOTA', 'AUTH'], true)) {
                $circuitBreakerCode = $errorCode;
                break;
            }
        }

        $bar->finish();
        $this->newLine(2);

        if ($circuitBreakerCode !== null) {
            $unprocessedInBatch = max(0, $rows->count() - $processed);
            $warningMessage = "Circuit-breaker aktif ({$circuitBreakerCode}): batch dihentikan setelah {$processed} baris diproses; "
                ."{$unprocessedInBatch} baris tersisa dalam batch dibiarkan apa adanya tanpa ditandai error.";

            $this->warn($warningMessage);
            Log::warning('Batch precompute AI dihentikan oleh circuit-breaker.', [
                'error_code' => $circuitBreakerCode,
                'processed' => $processed,
                'unprocessed_in_batch' => $unprocessedInBatch,
            ]);
        }

        $summary = collect($counts)
            ->map(fn (int $count, string $status): array => [$status, (string) $count])
            ->values()
            ->all();

        if ($summary === []) {
            $summary = [['tidak ada', '0']];
        }

        $this->table(['Status', 'Jumlah'], $summary);

        $exploration = 0;

        foreach ($owners as [$ownerDirection, $ownerId]) {
            $exploration += $service->refreshExplorationSlots($ownerDirection, $ownerId);
        }

        $this->info('Selesai: '.$processed.' baris diproses, '.$exploration.' kandidat eksplorasi ditempatkan.');

        if ($total > $processed) {
            $this->line('Masih ada '.($total - $processed).' baris menunggu; jalankan lagi pada jadwal berikutnya.');
        }

        return self::SUCCESS;
    }

    /**
     * Cetak payload JSON dan prompt lengkap hanya untuk kandidat pertama pada
     * mode `--dry-run --show-payload`.
     *
     * @param  Builder<SponsorMatch>  $query
     */
    private function renderDryRunPayload(RecommendationAiService $service, Builder $query, string $policy): void
    {
        if ($policy !== 'dummy_only') {
            $this->warn("PERINGATAN: GEMINI_DATA_POLICY={$policy} (bukan dummy_only); payload dapat berisi data bisnis akun nyata.");
        }

        $first = (clone $query)->orderBy('idMatches')->first();

        if (! $first instanceof SponsorMatch) {
            $this->line('Tidak ada kandidat untuk pratinjau payload.');

            return;
        }

        $preview = $service->previewPayloadAndPrompt($first);

        if ($preview === null) {
            $this->warn("Kandidat pertama (idMatches={$first->idMatches}) tidak lengkap untuk disusun payload-nya.");

            return;
        }

        $json = (string) json_encode(
            $preview['payload'],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        $this->newLine();
        $this->info("=== PRATINJAU PAYLOAD KANDIDAT PERTAMA (idMatches={$first->idMatches}) ===");
        $this->line($json);
        $this->newLine();
        $this->info('=== SYSTEM INSTRUCTION ===');
        $this->line($preview['system_instruction']);
        $this->newLine();
        $this->info('=== PROMPT LENGKAP ===');
        $this->line($preview['prompt']);
    }

    /**
     * @return Builder<SponsorMatch>
     */
    private function candidateQuery(RecommendationAiService $service, string $direction, bool $force, bool $isStub = false)
    {
        $query = SponsorMatch::query();

        if ($direction !== 'all') {
            $query->where('direction', $direction);
        }

        // Hanya pasangan yang sudah jelas lolos gerbang wajib rule-based.
        // Tanpa `matches` yang ada, AI tidak boleh membuat rekomendasi baru.
        $query->whereNotNull('idProposal')
            ->whereNotNull('company_user_id');

        if ($service->policy() === 'dummy_only') {
            $query->whereHas('proposal', fn (Builder $proposal) => $proposal->where('data_origin', 'dummy'))
                ->whereHas('company', fn (Builder $company) => $company->where('data_origin', 'dummy'));
        }

        if ($force) {
            return $query;
        }

        $ttl = max(1, (int) config('recommendation_ai.ttl_days', 14));

        $query->where(function (Builder $query) use ($ttl, $isStub): void {
            $query->whereNull('ai_generated_at')
                ->orWhere('ai_status', '!=', 'ok')
                ->orWhere('ai_status', 'stale')
                ->orWhere('ai_generated_at', '<', now()->subDays($ttl));

            // Precompute nyata (tanpa --stub) harus menimpa baris stub tanpa --force.
            if (! $isStub) {
                $query->orWhere('ai_model', SponsorMatch::STUB_MODEL);
            }
        });

        $query->where(function (Builder $query): void {
            $query->whereNull('ai_next_retry_at')
                ->orWhere('ai_next_retry_at', '<=', now());
        });

        return $query;
    }

    /**
     * Balasan sintetis deterministik untuk mode `--stub`.
     *
     * @return array<string, mixed>
     */
    private function stubResponse(SponsorMatch $match): array
    {
        $seed = (int) sprintf('%u', crc32($match->idMatches.'|'.$match->idProposal.'|'.$match->company_user_id));

        return [
            'relevance' => 55 + ($seed % 41),
            'confidence' => 0.7 + (($seed % 25) / 100),
            'reasons' => [
                'Ada irisan tema dan audiens yang masuk akal.',
            ],
            'opportunities' => [
                'Kolaborasi konten bersama komunitas lokal.',
            ],
        ];
    }
}
