<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Pembatas panggilan Gemini untuk rekomendasi.
 *
 * Dua lapis: per akun perusahaan per hari dan global per hari. Limiter hanya
 * dipanggil saat request nyata akan dikirim; mode stub tidak memakai kuota.
 */
class RecommendationAiRateLimiter
{
    public function assertAllowed(int $accountId): void
    {
        $globalLimit = max(1, (int) config('recommendation_ai.rate_limit.global_daily', 500));
        $accountLimit = max(1, (int) config('recommendation_ai.rate_limit.per_account_daily', 50));
        $today = now()->toDateString();
        $ttl = $this->secondsUntilEndOfDay();

        $globalKey = 'ai-recommendation:global:'.$today;
        $accountKey = 'ai-recommendation:account:'.$accountId.':'.$today;

        Cache::add($globalKey, 0, $ttl);
        Cache::add($accountKey, 0, $ttl);

        if ((int) Cache::get($globalKey, 0) >= $globalLimit) {
            throw new RuntimeException('RATE_LIMIT_GLOBAL');
        }

        if ((int) Cache::get($accountKey, 0) >= $accountLimit) {
            throw new RuntimeException('RATE_LIMIT_ACCOUNT');
        }

        // Kedua batas lolos — baru catat pemakaian agar penolakan per-akun tidak
        // ikut memotong kuota global harian.
        Cache::increment($globalKey);
        Cache::increment($accountKey);
    }

    public function remainingForAccount(int $accountId): int
    {
        $limit = max(1, (int) config('recommendation_ai.rate_limit.per_account_daily', 50));
        $used = (int) Cache::get('ai-recommendation:account:'.$accountId.':'.now()->toDateString(), 0);

        return max(0, $limit - $used);
    }

    public function remainingGlobal(): int
    {
        $limit = max(1, (int) config('recommendation_ai.rate_limit.global_daily', 500));
        $used = (int) Cache::get('ai-recommendation:global:'.now()->toDateString(), 0);

        return max(0, $limit - $used);
    }

    private function secondsUntilEndOfDay(): int
    {
        return max(60, (int) now()->diffInSeconds(now()->endOfDay()));
    }
}
