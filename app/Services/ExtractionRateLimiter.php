<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Pembatas pemakaian ekstraksi Gemini.
 *
 * Dua lapis: per pengguna per jam dan global per hari. Penghitungan hanya
 * dipakai saat jalur AI benar-benar akan dipanggil.
 */
class ExtractionRateLimiter
{
    public function assertAllowed(?User $user): void
    {
        $this->assertGlobalDaily();

        if ($user === null) {
            return;
        }

        $decay = max(1, (int) config('extraction.rate_limit.per_user_decay_seconds', 3600));
        $limit = max(1, (int) config('extraction.rate_limit.per_user', 10));
        $window = intdiv(now()->timestamp, $decay);
        $key = 'ai-extraction:user:'.$user->id.':'.$window;

        Cache::add($key, 0, $decay);

        $used = (int) Cache::get($key, 0);

        if ($used >= $limit) {
            throw new RuntimeException('RATE_LIMIT_USER');
        }

        Cache::increment($key);
    }

    private function assertGlobalDaily(): void
    {
        $limit = max(1, (int) config('extraction.rate_limit.global_daily', 200));
        $key = 'ai-extraction:global:'.now()->toDateString();
        $ttl = max(60, (int) now()->endOfDay()->diffInSeconds(now()));

        Cache::add($key, 0, $ttl);

        if ((int) Cache::get($key, 0) >= $limit) {
            throw new RuntimeException('RATE_LIMIT_GLOBAL');
        }

        Cache::increment($key);
    }
}
