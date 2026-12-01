<?php

namespace App\Services;

use App\Models\CompanyProfile;
use App\Models\SponsorMatch;
use App\Models\User;

/**
 * Urutan rekomendasi yang stabil dan adil.
 *
 * Di dalam pita seri (selisih skor sangat kecil dari config) urutan diputus
 * oleh hash stabil `id akun + tanggal`, bukan oleh nama/STATUS akun. Refresh
 * hanya menghitung ulang input yang sama, thus hasilnya deterministik.
 */
class RecommendationRankingService
{
    /**
     * Benih deterministik untuk satu akun pada satu hari.
     */
    public function stableSeed(int $accountId, ?string $date = null): string
    {
        $day = $date ?? now()->toDateString();
        $salt = (string) config('recommendation.series_band.seed_salt', 'sponsormatch-series');

        return substr(hash('sha256', $accountId.'|'.$day.'|'.$salt), 0, 16);
    }

    /**
     * Urutkan skor tertinggi lebih dulu; dalam pita seri pakai benih stabil.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    public function rank(array $items, string $accountKey = 'company_id', ?string $date = null): array
    {
        $delta = (float) config('recommendation.series_band.delta', 2);

        usort($items, function (array $left, array $right) use ($delta, $accountKey, $date): int {
            $leftScore = (int) ($left['score'] ?? 0);
            $rightScore = (int) ($right['score'] ?? 0);

            if (abs($leftScore - $rightScore) > $delta) {
                return $rightScore <=> $leftScore;
            }

            $leftSeed = $this->stableSeed((int) ($left[$accountKey] ?? 0), $date);
            $rightSeed = $this->stableSeed((int) ($right[$accountKey] ?? 0), $date);

            if ($leftSeed !== $rightSeed) {
                return strcmp($leftSeed, $rightSeed);
            }

            return ((int) ($left[$accountKey] ?? 0)) <=> ((int) ($right[$accountKey] ?? 0));
        });

        return $items;
    }

    /**
     * Beri label satu slot cold-start dari N teratas untuk akun yang jarang
     * tampil. Akun yang tidak memenuhi syarat mutlak tidak pernah dipilih.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    public function markColdStart(
        array $items,
        string $direction,
        string $accountKey = 'company_id',
        ?string $date = null,
    ): array {
        $slots = max(0, (int) config('recommendation.cold_start.slots', 1));
        $topN = max(1, (int) config('recommendation.cold_start.top_n', 5));
        $maxImpressions = max(0, (int) config('recommendation.cold_start.max_impressions', 2));

        if ($slots === 0 || $items === []) {
            return $items;
        }

        $top = array_slice($items, 0, $topN);
        $ids = collect($top)
            ->map(fn (array $item) => (int) ($item[$accountKey] ?? 0))
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return $items;
        }

        $eligible = User::query()
            ->visible()
            ->whereIn('id', $ids)
            ->with('companyProfile')
            ->get()
            ->filter(function (User $user) use ($direction): bool {
                if ($user->isAdmin()) {
                    return false;
                }

                if ($direction === SponsorMatch::DIRECTION_EO_TO_COMPANY) {
                    $profile = $user->companyProfile;

                    return $profile instanceof CompanyProfile && $profile->isComplete();
                }

                return true;
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        // Arah EO → perusahaan: paparan dihitung per akun sponsor.
        // Arah perusahaan → EO: paparan dihitung per proposal EO.
        $exposureColumn = $direction === SponsorMatch::DIRECTION_EO_TO_COMPANY
            ? 'company_user_id'
            : 'idProposal';
        $exposureItemKey = $direction === SponsorMatch::DIRECTION_EO_TO_COMPANY
            ? $accountKey
            : 'proposal_id';
        $exposureIds = collect($top)
            ->map(fn (array $item) => (int) ($item[$exposureItemKey] ?? 0))
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $exposures = $exposureIds === []
            ? []
            : SponsorMatch::query()
                ->where('direction', $direction)
                ->whereIn($exposureColumn, $exposureIds)
                ->selectRaw($exposureColumn.', COUNT(*) as total')
                ->groupBy($exposureColumn)
                ->pluck('total', $exposureColumn)
                ->map(fn ($total) => (int) $total)
                ->all();

        $label = (string) config('recommendation.cold_start.label', 'Slot eksposur akun jarang tampil');
        $chosen = [];

        foreach ($top as $item) {
            $id = (int) ($item[$accountKey] ?? 0);
            $exposureId = (int) ($item[$exposureItemKey] ?? 0);

            if (! in_array($id, $eligible, true) || in_array($id, $chosen, true)) {
                continue;
            }

            if (($exposures[$exposureId] ?? 0) > $maxImpressions) {
                continue;
            }

            $chosen[] = $id;

            if (count($chosen) >= $slots) {
                break;
            }
        }

        if ($chosen === []) {
            return $items;
        }

        return array_map(function (array $item) use ($chosen, $accountKey, $label): array {
            if (in_array((int) ($item[$accountKey] ?? 0), $chosen, true)) {
                $item['slot_label'] = $label;
            }

            return $item;
        }, $items);
    }
}
