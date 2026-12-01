<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * Penentu skor rekomendasi yang sepenuhnya deterministik dan transparan.
 *
 * Tidak ada Gemini/LLM/embedding di kelas ini. Setiap komponen bernilai
 * 0..1 atau null bila datanya tidak ada. Skor akhir adalah rata-rata
 * tertimbang dari komponen yang tersedia (bobot dinormalisasi ulang).
 */
class RecommendationScoringService
{
    /**
     * Skor dua tingkat: proposal keseluruhan dan tiap rangkaian acara.
     *
     * @param  array<string, mixed>  $input
     * @return array{score: int, factors: array<int, string>, data_less: array<int, string>, reason: string, event_scores: array<int, array<string, mixed>>, event_bonus: int, partial_sponsorship: string|null, explanation: array<string, mixed>}
     */
    public function score(array $input): array
    {
        $components = [];

        $components[] = $this->component(
            'category',
            $this->categoryFit($input['category'] ?? null, $input['candidate_categories'] ?? []),
            'Kategori sesuai dengan minat/campaign perusahaan.'
        );
        $components[] = $this->component(
            'budget',
            $this->budgetFit($input['budget'] ?? null, $input['candidate_budget'] ?? null),
            'Kebutuhan dana berada dalam rentang yang dicari.'
        );
        $components[] = $this->component(
            'audience',
            $this->overlap($input['audience'] ?? null, $input['candidate_audience'] ?? null),
            'Target audiens bertumpang tindih.'
        );
        $components[] = $this->component(
            'timing',
            $this->timingFit($input),
            'Jadwal acara berada dalam periode campaign.'
        );
        $location = $this->component(
            'location',
            $this->locationFit($input['location'] ?? null, $input['candidate_regions'] ?? null),
            'Lokasi termasuk wilayah yang dicari (sinyal lunak).'
        );
        $components[] = $location;
        $components[] = $this->component(
            'benefits',
            $this->overlap($input['benefits'] ?? null, $input['candidate_benefits'] ?? null),
            'Benefit yang ditawarkan sesuai yang diinginkan.'
        );

        $available = collect($components)->filter(fn (array $item) => $item['value'] !== null)->values();

        // Semua komponen kosong BUKAN skor nol bila rangkaian acara punya data.
        $eventScores = $this->scoreEvents($input);
        $baseScore = $available->isEmpty()
            ? ($eventScores === [] ? 0 : (int) round(collect($eventScores)->avg('score') ?: 0))
            : (int) round($available->sum(fn (array $item) => $item['value'] * $item['weight'])
                / max(0.0001, $available->sum(fn (array $item) => $item['weight'])) * 100);

        $eventBonus = $this->eventBonus($eventScores, $input);
        $score = min(100, $baseScore + $eventBonus);

        $factors = $available
            ->filter(fn (array $item) => $item['value'] > 0)
            ->map(fn (array $item) => $item['label'])
            ->values()
            ->all();
        $cons = $available
            ->filter(fn (array $item) => $item['value'] === 0.0)
            ->map(fn (array $item) => 'Kurang cocok: '.$item['label'])
            ->values()
            ->all();
        $dataLess = collect($components)
            ->filter(fn (array $item) => $item['value'] === null)
            ->map(fn (array $item) => $item['label'])
            ->values()
            ->all();

        $maxReasons = max(1, (int) config('recommendation.limits.max_reasons', 3));
        $reasons = array_slice($factors, 0, $maxReasons);
        if ($reasons === []) {
            $reasons[] = $eventScores !== []
                ? 'Skor dihitung dari rangkaian acara yang memiliki data.'
                : 'Data pendukung masih kurang; lengkapi profil atau campaign untuk skor yang lebih spesifik.';
        }

        $softWarnings = [];
        if ($location['value'] === 0.0 && $this->hasRegions($input['candidate_regions'] ?? null)) {
            $softWarnings[] = 'Lokasi di luar wilayah yang dicari campaign (penurun skor lunak).';
            $cons[] = $softWarnings[0];
        }

        $relevant = collect($eventScores)
            ->filter(fn (array $event) => (int) $event['score'] >= (int) config('recommendation.event_scoring.min_event_score', 50))
            ->values()
            ->all();
        $relevantLabels = collect($relevant)
            ->map(fn (array $event) => (string) $event['title'].' ('.$event['level'].')')
            ->values()
            ->all();
        $partialSponsorship = $this->partialSponsorship($input, $eventScores);

        $reason = implode(' ', array_merge($reasons, $softWarnings));
        if ($relevantLabels !== []) {
            $reason .= ' Rangkaian relevan: '.implode(', ', $relevantLabels).'.';
        }
        if ($partialSponsorship !== null) {
            $reason .= ' '.$partialSponsorship;
        }
        if ($dataLess !== []) {
            $reason .= ' Data kurang: '.implode(', ', $dataLess).'.';
        }

        foreach (array_values(array_unique($cons)) as $mismatch) {
            $factors[] = $mismatch;
        }
        foreach ($dataLess as $missing) {
            $factors[] = 'Data kurang: '.$missing;
        }
        foreach ($relevantLabels as $label) {
            $factors[] = 'Rangkaian relevan: '.$label;
        }
        if ($partialSponsorship !== null) {
            $factors[] = $partialSponsorship;
        }

        return [
            'score' => $score,
            'factors' => $factors,
            'data_less' => $dataLess,
            'reason' => $reason,
            'event_scores' => $eventScores,
            'event_bonus' => $eventBonus,
            'partial_sponsorship' => $partialSponsorship,
            'explanation' => [
                'pros' => $reasons,
                'cons' => array_values(array_unique($cons)),
                'data_less' => $dataLess,
                'events' => $relevantLabels,
                'partial' => $partialSponsorship,
            ],
        ];
    }

    /**
     * Skor tiap rangkaian acara terhadap campaign aktif (atau profil).
     *
     * @param  array<string, mixed>  $input
     * @return array<int, array<string, mixed>>
     */
    private function scoreEvents(array $input): array
    {
        if (! (bool) config('recommendation.event_scoring.enabled', true)
            || ! is_array($input['events'] ?? null)) {
            return [];
        }

        $typeCategories = config('recommendation.event_scoring.type_categories', []);
        $scores = [];

        foreach ($input['events'] as $event) {
            if (! is_array($event)) {
                continue;
            }

            $title = trim((string) ($event['title'] ?? ''));

            if ($title === '') {
                continue;
            }

            $type = (string) ($event['type'] ?? 'lainnya');
            $budget = $event['budget_needed'] ?? null;
            $eventInput = [
                'category' => $typeCategories[$type] ?? 'lainnya',
                'candidate_categories' => $input['candidate_categories'] ?? [],
                'budget' => $budget === null ? null : ['min' => $budget, 'max' => $budget],
                'candidate_budget' => $input['candidate_budget'] ?? null,
                'audience' => $input['audience'] ?? null,
                'candidate_audience' => $input['candidate_audience'] ?? null,
                'event_start' => $event['starts_at'] ?? null,
                'event_end' => $event['ends_at'] ?? null,
                'period_start' => $input['period_start'] ?? null,
                'period_end' => $input['period_end'] ?? null,
                'location' => $event['location'] ?? ($input['location'] ?? null),
                'candidate_regions' => $input['candidate_regions'] ?? null,
                'benefits' => $event['sponsor_benefits'] ?? ($input['benefits'] ?? null),
                'candidate_benefits' => $input['candidate_benefits'] ?? null,
            ];

            $result = $this->score($eventInput);

            $scores[] = [
                'id' => isset($event['id']) ? (int) $event['id'] : null,
                'title' => $title,
                'type' => $type,
                'category' => $typeCategories[$type] ?? 'lainnya',
                'score' => $result['score'],
                'level' => $this->level($result['score']),
                'budget_needed' => $budget === null ? null : (int) $budget,
            ];
        }

        return $scores;
    }

    /**
     * Bonus hanya untuk KATEGORI kegiatan yang berbeda dan relevan.
     *
     * @param  array<int, array<string, mixed>>  $eventScores
     * @param  array<string, mixed>  $input
     */
    private function eventBonus(array $eventScores, array $input): int
    {
        if (! (bool) config('recommendation.event_scoring.enabled', true) || $eventScores === []) {
            return 0;
        }

        $main = $this->normalizeCategory(is_scalar($input['category'] ?? null) ? (string) $input['category'] : null);
        $minimum = (int) config('recommendation.event_scoring.min_event_score', 50);

        $categories = collect($eventScores)
            ->filter(fn (array $event) => (int) $event['score'] >= $minimum)
            ->map(fn (array $event) => (string) $event['category'])
            ->filter(fn (string $category) => $category !== 'lainnya' && $category !== $main)
            ->unique()
            ->take(max(0, (int) config('recommendation.event_scoring.max_distinct', 3)))
            ->count();

        return min(
            (int) config('recommendation.event_scoring.max_bonus', 6),
            $categories * (int) config('recommendation.event_scoring.per_distinct_category', 2),
        );
    }

    /**
     * Saran sponsor sebagian hanya untuk rangkaian yang benar-benar punya
     * data dana dan masuk rentang anggaran perusahaan.
     *
     * @param  array<string, mixed>  $input
     * @param  array<int, array<string, mixed>>  $eventScores
     */
    private function partialSponsorship(array $input, array $eventScores): ?string
    {
        $needed = $input['budget'] ?? null;
        $offered = $input['candidate_budget'] ?? null;

        if (! is_array($needed) || ! is_array($offered)
            || ! isset($needed['min'], $offered['max']) || ! is_numeric($needed['min']) || ! is_numeric($offered['max'])
            || (float) $needed['min'] <= (float) $offered['max']) {
            return null;
        }

        $min = (float) ($offered['min'] ?? 0);
        $max = (float) $offered['max'];
        $candidates = collect($eventScores)
            ->filter(fn (array $event) => isset($event['budget_needed'])
                && (float) $event['budget_needed'] >= $min
                && (float) $event['budget_needed'] <= $max)
            ->sortByDesc('score')
            ->values();

        if ($candidates->isEmpty()) {
            return null;
        }

        /** @var array<string, mixed> $event */
        $event = $candidates->first();

        $suggestion = 'Cocok untuk disponsori sebagian: '.(string) $event['title'].' (Rp '
            .number_format((float) $event['budget_needed'], 0, ',', '.').')';

        // ID disimpan secara aditif di akhir teks. UI memakai ID ini untuk
        // preselect, bukan pencocokan judul yang bisa tumpang tindih.
        $id = $event['id'] ?? null;

        return is_numeric($id) && (int) $id > 0
            ? $suggestion.' [event_id='.(int) $id.']'
            : $suggestion;
    }

    /**
     * Ambil daftar komponen tanpa data dari factors yang tersimpan.
     *
     * @param  array<int, mixed>  $factors
     * @return array<int, string>
     */
    public function dataLessFromFactors(array $factors): array
    {
        return collect($factors)
            ->filter(fn ($item) => is_string($item) && str_starts_with($item, 'Data kurang: '))
            ->map(fn (string $item) => trim(Str::after($item, 'Data kurang: '), ' .'))
            ->values()
            ->all();
    }

    /**
     * Faktor yang benar-benar dihitung (tanpa penanda data kurang).
     *
     * @param  array<int, mixed>  $factors
     * @return array<int, string>
     */
    public function calculatedFactors(array $factors): array
    {
        return collect($factors)
            ->filter(fn ($item) => is_string($item) && ! str_starts_with($item, 'Data kurang: '))
            ->values()
            ->all();
    }

    /**
     * Susun penjelasan dari faktor yang benar-benar disimpan skor.
     *
     * @param  array<int, mixed>  $factors
     * @return array{pros: array<int, string>, cons: array<int, string>, data_less: array<int, string>, events: array<int, string>, partial: string|null}
     */
    public function explanationFromFactors(array $factors): array
    {
        $pros = [];
        $cons = [];
        $dataLess = [];
        $events = [];
        $partial = null;

        foreach ($factors as $factor) {
            if (! is_string($factor)) {
                continue;
            }

            if (str_starts_with($factor, 'Data kurang: ')) {
                $dataLess[] = trim(Str::after($factor, 'Data kurang: '), ' .');

                continue;
            }

            if (str_starts_with($factor, 'Kurang cocok: ')
                || str_starts_with($factor, 'Lokasi di luar wilayah')) {
                $cons[] = $factor;

                continue;
            }

            if (str_starts_with($factor, 'Rangkaian relevan: ')) {
                $events[] = $factor;

                continue;
            }

            if (str_starts_with($factor, 'Cocok untuk disponsori sebagian: ')) {
                $partial = $factor;

                continue;
            }

            $pros[] = $factor;
        }

        return [
            'pros' => array_slice($pros, 0, max(1, (int) config('recommendation.limits.max_reasons', 3))),
            'cons' => $cons,
            'data_less' => $dataLess,
            'events' => $events,
            'partial' => $partial,
        ];
    }

    public function level(int $score): string
    {
        foreach (config('recommendation.levels', []) as $label => $threshold) {
            if ($score >= (int) $threshold) {
                return (string) $label;
            }
        }

        return 'Cukup';
    }

    /**
     * Petakan teks bebas ke satu kunci taksonomi. Kategori sensitif hanya
     * boleh dipakai bila data berasal dari pilihan eksplisit perusahaan.
     */
    public function normalizeCategory(?string $text, bool $allowSensitive = false): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }

        $normalized = ' '.Str::lower(Str::ascii(trim($text))).' ';
        $bestKey = null;
        $bestLength = 0;

        foreach (config('recommendation.taxonomy', []) as $key => $definition) {
            if (! empty($definition['sensitive']) && ! $allowSensitive) {
                continue;
            }

            foreach ($definition['synonyms'] ?? [] as $synonym) {
                $synonym = ' '.Str::lower(Str::ascii((string) $synonym)).' ';
                if (str_contains($normalized, $synonym) && strlen($synonym) > $bestLength) {
                    $bestKey = (string) $key;
                    $bestLength = strlen($synonym);
                }
            }
        }

        return $bestKey;
    }

    /**
     * @return array{value: float|null, weight: float, label: string}
     */
    private function component(string $key, ?float $value, string $label): array
    {
        return [
            'value' => $value,
            'weight' => (float) (config('recommendation.weights.'.$key, 0) ?? 0),
            'label' => $label,
        ];
    }

    /**
     * @param  array<int, mixed>  $candidateCategories
     */
    private function categoryFit(?string $category, array $candidateCategories): ?float
    {
        $proposalKey = $this->normalizeCategory($category);

        if ($proposalKey === null) {
            return null;
        }

        $candidateKeys = collect($candidateCategories)
            ->map(fn ($item) => $this->normalizeCategory(is_scalar($item) ? (string) $item : null, true))
            ->filter()
            ->values()
            ->all();

        if ($candidateKeys === []) {
            return null;
        }

        return in_array($proposalKey, $candidateKeys, true) ? 1.0 : 0.0;
    }

    /**
     * @param  array{min: mixed, max: mixed}|null  $needed
     * @param  array{min: mixed, max: mixed}|null  $offered
     */
    private function budgetFit(?array $needed, ?array $offered): ?float
    {
        if ($needed === null || $offered === null
            || $needed['min'] === null || $needed['max'] === null
            || $offered['min'] === null || $offered['max'] === null) {
            return null;
        }

        $neededMin = (float) $needed['min'];
        $neededMax = (float) $needed['max'];
        $offeredMin = (float) $offered['min'];
        $offeredMax = (float) $offered['max'];

        if ($neededMin <= $offeredMax && $neededMax >= $offeredMin) {
            return 1.0;
        }

        $distance = max(0, $offeredMin - $neededMax, $neededMin - $offeredMax);
        $width = max(1, $offeredMax - $offeredMin);

        return round(max(0, 1 - ($distance / $width)), 4);
    }

    private function overlap(?string $a, ?string $b): ?float
    {
        $first = $this->tokens($a);
        $second = $this->tokens($b);

        if ($first === [] || $second === []) {
            return null;
        }

        $intersection = count(array_intersect($first, $second));

        return round($intersection / max(1, min(count($first), count($second))), 4);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function timingFit(array $input): ?float
    {
        $start = $input['event_start'] ?? null;
        $end = $input['event_end'] ?? null;
        $periodStart = $input['period_start'] ?? null;
        $periodEnd = $input['period_end'] ?? null;

        if ($start === null || $periodStart === null || $periodEnd === null) {
            return null;
        }

        $eventStart = (string) $start;
        $eventEnd = (string) ($end ?? $start);
        $from = (string) $periodStart;
        $to = (string) $periodEnd;

        if ($eventStart >= $from && $eventEnd <= $to) {
            return 1.0;
        }

        if ($eventStart <= $to && $eventEnd >= $from) {
            return 0.6;
        }

        return 0.0;
    }

    /**
     * Apakah campaign benar-benar menyebut preferensi wilayah?
     *
     * @param  array<int, mixed>|string|null  $regions
     */
    private function hasRegions($regions): bool
    {
        $values = is_array($regions) ? $regions : ($regions === null || $regions === '' ? [] : [$regions]);

        return collect($values)->contains(
            fn ($item) => is_scalar($item) && trim((string) $item) !== '',
        );
    }

    /**
     * @param  array<int, mixed>|string|null  $regions
     */
    private function locationFit(?string $location, $regions): ?float
    {
        if ($location === null || trim($location) === '') {
            return null;
        }

        $values = $this->regionValues($regions);

        if ($values === []) {
            return null;
        }

        $place = $this->normalizePlace($location);

        foreach ($values as $region) {
            if ($this->isNationalRegion($region)) {
                return 1.0;
            }
        }

        foreach ($values as $region) {
            if ($this->regionMatches($place, $region)) {
                return 1.0;
            }
        }

        return 0.0;
    }

    /**
     * @param  array<int, mixed>|string|null  $regions
     * @return array<int, string>
     */
    private function regionValues($regions): array
    {
        $values = is_array($regions) ? $regions : ($regions === null || $regions === '' ? [] : [$regions]);

        return collect($values)
            ->filter(fn ($item) => is_scalar($item) && trim((string) $item) !== '')
            ->map(fn ($item) => $this->canonicalPlace((string) $item))
            ->filter(fn (string $item) => $item !== '')
            ->values()
            ->all();
    }

    private function isNationalRegion(string $region): bool
    {
        foreach (config('recommendation.regions.national', []) as $needle) {
            if (str_contains($region, Str::lower(Str::ascii((string) $needle)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ubah alias umum menjadi nama wilayah kanonik.
     */
    private function canonicalPlace(string $text): string
    {
        $value = trim(Str::lower(Str::ascii($text)));

        foreach (config('recommendation.regions.aliases', []) as $alias => $canonical) {
            $alias = Str::lower(Str::ascii((string) $alias));

            if ($value === $alias || str_contains($value, ' '.$alias.' ')
                || str_starts_with($value, $alias.' ') || str_ends_with($value, ' '.$alias)) {
                $value = str_replace($alias, (string) $canonical, $value);
            }
        }

        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }

    /**
     * Lokasi proposal dikenali sebagai kota -> provinsi -> pulau.
     *
     * @return array{city: string|null, province: string|null, island: string|null, text: string}|null
     */
    private function normalizePlace(string $location): ?array
    {
        $text = $this->canonicalPlace($location);

        if ($text === '') {
            return null;
        }

        $city = null;
        $province = null;
        $island = null;

        foreach (config('recommendation.regions.cities', []) as $key => $detail) {
            if (str_contains($text, (string) $key)) {
                $city = (string) $key;
                $province = is_array($detail) ? ($detail['province'] ?? null) : null;
                $island = is_array($detail) ? ($detail['island'] ?? null) : null;

                break;
            }
        }

        if ($city === null) {
            foreach (config('recommendation.regions.provinces', []) as $key => $parent) {
                if (str_contains($text, (string) $key)) {
                    $province = (string) $key;
                    $island = is_string($parent) ? $parent : null;

                    break;
                }
            }
        }

        if ($island === null) {
            foreach (['jawa', 'sumatera', 'kalimantan', 'sulawesi', 'bali', 'nusa tenggara', 'papua', 'maluku'] as $candidate) {
                if (str_contains($text, $candidate)) {
                    $island = $candidate;

                    break;
                }
            }
        }

        return [
            'city' => $city,
            'province' => $province,
            'island' => $island,
            'text' => $text,
        ];
    }

    /**
     * @param  array{city: string|null, province: string|null, island: string|null, text: string}|null  $place
     */
    private function regionMatches(?array $place, string $region): bool
    {
        if ($place === null) {
            return false;
        }

        foreach ([$place['city'], $place['province'], $place['island']] as $ancestor) {
            if ($ancestor !== null && $ancestor !== '' && $ancestor === $region) {
                return true;
            }
        }

        return str_contains($place['text'], $region) || str_contains($region, $place['text']);
    }

    /**
     * @return array<int, string>
     */
    private function tokens(?string $text): array
    {
        if ($text === null || trim($text) === '') {
            return [];
        }

        /** @var array<int, mixed> $configuredStopWords */
        $configuredStopWords = config('recommendation.stop_words', []);
        $stop = collect($configuredStopWords)
            ->map(fn ($word) => Str::lower((string) $word))
            ->all();

        return collect(preg_split('/[^\pL\pN]+/u', Str::lower(Str::ascii($text))) ?: [])
            ->filter(fn (string $word) => mb_strlen($word) >= 4 && ! in_array($word, $stop, true))
            ->unique()
            ->values()
            ->all();
    }
}
