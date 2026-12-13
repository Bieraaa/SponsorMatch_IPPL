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
        $this->assertGlobalDaily();

        $limit = max(1, (int) config('recommendation_ai.rate_limit.per_account_daily', 50));
        $key = 'ai-recommendation:account:'.$accountId.':'.now()->toDateString();
        $ttl = $this->secondsUntilEndOfDay();

        Cache::add($key, 0, $ttl);

        if ((int) Cache::get($key, 0) >= $limit) {
            throw new RuntimeException('RATE_LIMIT_ACCOUNT');
        }

        Cache::increment($key);
    }

    public function remainingForAccount(int $accountId): int
    {
        $limit = max(1, (int) config('recommendation_ai.rate_limit.per_account_daily', 50));
        $used = (int) Cache::get('ai-recommendation:account:'.$accountId.':'.now()->toDateString(), 0);

        return max(0, $limit - $used);
    }

    private function assertGlobalDaily(): void
    {
        $limit = max(1, (int) config('recommendation_ai.rate_limit.global_daily', 500));
        $key = 'ai-recommendation:global:'.now()->toDateString();
        $ttl = $this->secondsUntilEndOfDay();

        Cache::add($key, 0, $ttl);

        if ((int) Cache::get($key, 0) >= $limit) {
            throw new RuntimeException('RATE_LIMIT_GLOBAL');
        }

        Cache::increment($key);
    }

    private function secondsUntilEndOfDay(): int
    {
        return max(60, (int) now()->diffInSeconds(now()->endOfDay()));
    }
}
