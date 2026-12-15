<?php

namespace App\Services;

use Closure;
use Throwable;

/**
 * Penghitung anggaran waktu eksekusi PHP untuk panggilan HTTP keluar dalam
 * request web agar timeout klien selalu lebih rendah dari `max_execution_time`
 * dan tidak berujung fatal error 500 PHP.
 *
 * Resolver `maxExecutionTime` dan `elapsedSeconds` dapat disuntik untuk tes
 * tanpa bergantung pada `php.ini`.
 */
class PhpExecutionBudget
{
    /**
     * @param  (Closure(): int)|null  $maxExecutionTimeResolver
     * @param  (Closure(): float)|null  $elapsedSecondsResolver
     */
    public function __construct(
        private readonly ?Closure $maxExecutionTimeResolver = null,
        private readonly ?Closure $elapsedSecondsResolver = null,
    ) {}

    public function maxExecutionTime(): int
    {
        if ($this->maxExecutionTimeResolver !== null) {
            return max(0, ($this->maxExecutionTimeResolver)());
        }

        return max(0, (int) ini_get('max_execution_time'));
    }

    public function elapsedSeconds(): float
    {
        if ($this->elapsedSecondsResolver !== null) {
            return max(0.0, ($this->elapsedSecondsResolver)());
        }

        $started = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;

        if (! is_numeric($started)) {
            return 0.0;
        }

        return max(0.0, microtime(true) - (float) $started);
    }

    public function marginSeconds(): int
    {
        return max(1, (int) config('services.http_budget.margin_seconds', 5));
    }

    public function minSeconds(): int
    {
        return max(1, (int) config('services.http_budget.min_seconds', 5));
    }

    /**
     * Sisa anggaran waktu PHP setelah dikurangi margin pengaman (detik).
     * Mengembalikan null bila batas PHP = 0 (tidak dibatasi, mis. CLI).
     */
    public function availableBudgetSeconds(?int $marginSeconds = null): ?float
    {
        $limit = $this->maxExecutionTime();

        if ($limit <= 0) {
            return null;
        }

        $margin = $marginSeconds ?? $this->marginSeconds();

        return $limit - $this->elapsedSeconds() - $margin;
    }

    /**
     * Timeout efektif = min(timeout_config, sisa_anggaran_waktu - margin).
     * Mengembalikan null bila sisa anggaran terlalu kecil (< min_seconds)
     * sehingga panggilan HTTP keluar tidak boleh dimulai.
     */
    public function effectiveTimeout(
        int $configuredTimeout,
        ?int $marginSeconds = null,
        ?int $minSeconds = null,
    ): ?int {
        $configured = max(1, $configuredTimeout);
        $available = $this->availableBudgetSeconds($marginSeconds);

        if ($available === null) {
            return $configured;
        }

        $minimum = $minSeconds ?? $this->minSeconds();

        if ($available < $minimum) {
            return null;
        }

        return max(1, min($configured, (int) floor($available)));
    }

    /**
     * Connect timeout efektif, selalu dibatasi oleh timeout total efektif.
     */
    public function effectiveConnectTimeout(int $configuredConnectTimeout, int $effectiveTimeout): int
    {
        return max(1, min(max(1, $configuredConnectTimeout), max(1, $effectiveTimeout)));
    }

    /**
     * Opsional: coba perpanjang batas eksekusi PHP secara terkendali bila
     * `set_time_limit` tersedia dan tidak masuk `disable_functions`.
     * Jangan bergantung padanya — `effectiveTimeout()` tetap menghitung dari
     * nilai aktual `max_execution_time`.
     */
    public function tryExtend(int $targetSeconds): bool
    {
        // Jangan pernah memutasi batas eksekusi proses PHP global saat budget
        // disuntik (mis. pada tes) atau saat proses berjalan tanpa batas (0).
        if ($this->maxExecutionTimeResolver !== null) {
            return false;
        }

        $current = $this->maxExecutionTime();

        if ($current === 0 || $current >= $targetSeconds) {
            return true;
        }

        if (! function_exists('set_time_limit')) {
            return false;
        }

        $disabled = array_map(
            static fn (string $fn): string => strtolower(trim($fn)),
            explode(',', (string) ini_get('disable_functions')),
        );

        if (in_array('set_time_limit', $disabled, true)) {
            return false;
        }

        try {
            return @set_time_limit($targetSeconds);
        } catch (Throwable) {
            return false;
        }
    }
}
