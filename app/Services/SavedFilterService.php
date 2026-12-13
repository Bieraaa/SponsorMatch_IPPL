<?php

namespace App\Services;

use App\Models\SavedFilter;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Validasi whitelist & penerapan filter lanjutan multi-kriteria (KF-3.4).
 *
 * Setiap konteks memiliki daftar kunci filter yang secara ketat dipetakan ke
 * kolom yang benar-benar ada di database.
 */
class SavedFilterService
{
    /**
     * Daftar kunci filter yang diizinkan per konteks.
     *
     * @var array<string, array<int, string>>
     */
    public const ALLOWED_KEYS = [
        SavedFilter::CONTEXT_RECOMMENDATIONS_EO => [
            'category_id',
            'budget_min',
            'budget_max',
            'industry',
            'audience',
            'source',
        ],
        SavedFilter::CONTEXT_RECOMMENDATIONS_COMPANY => [
            'category_id',
            'budget_min',
            'budget_max',
            'location',
            'date_from',
            'date_to',
            'audience',
        ],
        SavedFilter::CONTEXT_SEARCH => [
            'q',
            'role',
            'category_id',
            'industry',
            'audience',
        ],
    ];

    /**
     * Validasi & bersihkan payload filter untuk disimpan.
     * Menolak kunci asing di luar whitelist.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, int|string>
     */
    public function validateAndSanitize(string $context, array $raw): array
    {
        $allowed = self::ALLOWED_KEYS[$context] ?? [];

        if ($allowed === []) {
            throw ValidationException::withMessages([
                'context' => 'Konteks filter tidak dikenali.',
            ]);
        }

        $unknown = array_values(array_diff(array_keys($raw), $allowed));

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'filters' => 'Kunci filter tidak diizinkan: '.implode(', ', $unknown).'.',
            ]);
        }

        return $this->sanitizeQuery($context, $raw);
    }

    /**
     * Ambil dan normalisasi parameter filter dari query string (mengabaikan kunci tak dikenal).
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, int|string>
     */
    public function sanitizeQuery(string $context, array $raw): array
    {
        $allowed = self::ALLOWED_KEYS[$context] ?? [];
        $clean = [];

        foreach ($allowed as $key) {
            if (! array_key_exists($key, $raw)) {
                continue;
            }

            $value = $raw[$key];

            if ($value === null || $value === '') {
                continue;
            }

            if (in_array($key, ['category_id', 'budget_min', 'budget_max'], true)) {
                if (is_numeric($value) && (int) $value >= 0) {
                    $intVal = (int) $value;
                    if ($key === 'category_id' && $intVal <= 0) {
                        continue;
                    }
                    $clean[$key] = $intVal;
                }

                continue;
            }

            if (in_array($key, ['date_from', 'date_to'], true)) {
                $str = trim((string) $value);
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $str) === 1) {
                    $clean[$key] = $str;
                }

                continue;
            }

            if ($key === 'source') {
                $str = trim((string) $value);
                if (in_array($str, ['profile', 'campaign'], true)) {
                    $clean[$key] = $str;
                }

                continue;
            }

            if ($key === 'role') {
                $str = trim((string) $value);
                if (in_array($str, ['eo', 'sponsor'], true)) {
                    $clean[$key] = $str;
                }

                continue;
            }

            $text = mb_substr(trim((string) $value), 0, 100);
            if ($text !== '') {
                $clean[$key] = $text;
            }
        }

        return $clean;
    }

    /**
     * Daftar filter tersimpan milik pengguna untuk satu konteks.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listForUser(User $user, string $context): array
    {
        $rows = SavedFilter::query()
            ->where('user_id', $user->id)
            ->where('context', $context)
            ->orderByDesc('created_at')
            ->get();

        $out = [];

        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row->id,
                'name' => $row->name,
                'context' => $row->context,
                'filters' => $row->filters,
                'created_at' => $row->created_at?->toIso8601String(),
            ];
        }

        return $out;
    }

    /**
     * Terapkan filter lanjutan pada item rekomendasi sponsor (EO).
     *
     * @param  Collection<int, array<string, mixed>>  $items
     * @param  array<string, int|string>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function applyToEoRecommendations(Collection $items, array $filters): Collection
    {
        if ($filters === []) {
            return $items;
        }

        return $items
            ->filter(function (array $item) use ($filters): bool {
                if (isset($filters['category_id'])) {
                    $catIds = is_array($item['category_ids'] ?? null) ? $item['category_ids'] : [];
                    if (! in_array((int) $filters['category_id'], $catIds, true)) {
                        return false;
                    }
                }

                if (isset($filters['source']) && ($item['source'] ?? null) !== $filters['source']) {
                    return false;
                }

                if (isset($filters['industry'])) {
                    $needle = mb_strtolower((string) $filters['industry']);
                    $haystack = mb_strtolower((string) ($item['industry'] ?? ''));
                    if ($haystack === '' || ! str_contains($haystack, $needle)) {
                        return false;
                    }
                }

                if (isset($filters['audience'])) {
                    $needle = mb_strtolower((string) $filters['audience']);
                    $haystack = mb_strtolower((string) ($item['target_audience'] ?? ''));
                    if ($haystack === '' || ! str_contains($haystack, $needle)) {
                        return false;
                    }
                }

                $min = $item['funding_min'] ?? null;
                $max = $item['funding_max'] ?? null;

                if (isset($filters['budget_min'])) {
                    $effectiveMax = $max ?? $min;
                    if ($effectiveMax === null || (int) $effectiveMax < (int) $filters['budget_min']) {
                        return false;
                    }
                }

                if (isset($filters['budget_max'])) {
                    $effectiveMin = $min ?? $max;
                    if ($effectiveMin === null || (int) $effectiveMin > (int) $filters['budget_max']) {
                        return false;
                    }
                }

                return true;
            })
            ->values();
    }

    /**
     * Terapkan filter lanjutan pada item rekomendasi event (Perusahaan).
     *
     * @param  Collection<int, array<string, mixed>>  $items
     * @param  array<string, int|string>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function applyToCompanyRecommendations(Collection $items, array $filters): Collection
    {
        if ($filters === []) {
            return $items;
        }

        return $items
            ->filter(function (array $item) use ($filters): bool {
                if (isset($filters['category_id']) && (int) ($item['category_id'] ?? 0) !== (int) $filters['category_id']) {
                    return false;
                }

                if (isset($filters['location'])) {
                    $needle = mb_strtolower((string) $filters['location']);
                    $haystack = mb_strtolower((string) ($item['location'] ?? ''));
                    if ($haystack === '' || ! str_contains($haystack, $needle)) {
                        return false;
                    }
                }

                if (isset($filters['audience'])) {
                    $needle = mb_strtolower((string) $filters['audience']);
                    $haystack = mb_strtolower((string) ($item['target_audience'] ?? ''));
                    if ($haystack === '' || ! str_contains($haystack, $needle)) {
                        return false;
                    }
                }

                if (isset($filters['budget_min'])) {
                    $bMax = (int) ($item['budget_max'] ?? 0);
                    if ($bMax < (int) $filters['budget_min']) {
                        return false;
                    }
                }

                if (isset($filters['budget_max'])) {
                    $bMin = (int) ($item['budget_min'] ?? 0);
                    if ($bMin > (int) $filters['budget_max']) {
                        return false;
                    }
                }

                $startStr = $item['start_date'] ?? null;
                $endStr = $item['end_date'] ?? $startStr;

                if (isset($filters['date_from'])) {
                    if (! is_string($endStr) || $endStr === '') {
                        return false;
                    }
                    if (Carbon::parse($endStr)->lt(Carbon::parse((string) $filters['date_from']))) {
                        return false;
                    }
                }

                if (isset($filters['date_to'])) {
                    if (! is_string($startStr) || $startStr === '') {
                        return false;
                    }
                    if (Carbon::parse($startStr)->gt(Carbon::parse((string) $filters['date_to']))) {
                        return false;
                    }
                }

                return true;
            })
            ->values();
    }
}
