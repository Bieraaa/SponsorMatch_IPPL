<?php

namespace App\Console\Commands;

use App\Models\SponsorMatch;
use App\Services\CompanyMatchingService;
use App\Services\SponsorMatchingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Menghitung ulang baris `matches` lama dengan aturan deterministik Tahap 4.
 *
 * Perintah ini TIDAK otomatis dijalankan. Administrator diharapkan membuat
 * backup dulu, lalu menjalankan `--dry-run`, lalu menjalankan tanpa opsi itu.
 * Satu-satunya tabel yang ditulis adalah `matches`; tidak ada Gemini, jaringan,
 * atau perubahan pada proposal/campaign/profil.
 */
class RecommendationsRecomputeCommand extends Command
{
    protected $signature = 'recommendations:recompute
        {--dry-run : Hanya laporkan jumlah baris, tanpa menulis apa pun}
        {--direction=all : Batasi arah: all|eo_to_company|company_to_eo}';

    protected $description = 'Hitung ulang skor dan alasan baris matches lama dengan aturan deterministic';

    public function handle(
        SponsorMatchingService $sponsorMatching,
        CompanyMatchingService $companyMatching,
    ): int {
        Http::preventStrayRequests();

        $directionOption = $this->option('direction');
        $direction = is_string($directionOption) && $directionOption !== '' ? $directionOption : 'all';

        if (! in_array($direction, ['all', SponsorMatch::DIRECTION_EO_TO_COMPANY, SponsorMatch::DIRECTION_COMPANY_TO_EO], true)) {
            $this->error('Nilai --direction tidak dikenal. Gunakan all, eo_to_company, atau company_to_eo.');

            return self::FAILURE;
        }

        $query = SponsorMatch::query()->whereNull('recomputed_at');

        if ($direction !== 'all') {
            $query->where('direction', $direction);
        }

        $rows = $query->orderBy('idMatches')->get();
        $grouped = $rows->groupBy('direction');

        $counts = [
            SponsorMatch::DIRECTION_EO_TO_COMPANY => ($grouped[SponsorMatch::DIRECTION_EO_TO_COMPANY] ?? collect())->count(),
            SponsorMatch::DIRECTION_COMPANY_TO_EO => ($grouped[SponsorMatch::DIRECTION_COMPANY_TO_EO] ?? collect())->count(),
        ];

        $this->table(
            ['Arah', 'Baris lama belum dihitung ulang'],
            [
                ['EO → perusahaan', (string) $counts[SponsorMatch::DIRECTION_EO_TO_COMPANY]],
                ['Perusahaan → EO', (string) $counts[SponsorMatch::DIRECTION_COMPANY_TO_EO]],
                ['TOTAL', (string) $rows->count()],
            ],
        );

        if ($this->option('dry-run')) {
            $this->warn('Mode DRY-RUN: tidak ada baris yang diubah. Jalankan tanpa --dry-run setelah backup.');
            $this->line('Hanya tabel `matches` yang akan ditulis; tanpa Gemini dan tanpa jaringan.');

            return self::SUCCESS;
        }

        $updated = 0;
        $skipped = 0;

        DB::transaction(function () use ($rows, $sponsorMatching, $companyMatching, &$updated, &$skipped): void {
            foreach ($rows as $match) {
                $ok = $match->direction === SponsorMatch::DIRECTION_EO_TO_COMPANY
                    ? $sponsorMatching->recompute($match)
                    : $companyMatching->recompute($match);

                if ($ok) {
                    $updated++;
                } else {
                    $skipped++;
                }
            }
        });

        $remaining = SponsorMatch::query()->whereNull('recomputed_at')->count();

        $this->info("Selesai: {$updated} baris dihitung ulang, {$skipped} baris dilewati, {$remaining} baris masih lama.");
        $this->line('Penjelasan lama tetap disembunyikan di UI pada baris yang belum dihitung ulang.');

        return self::SUCCESS;
    }
}
