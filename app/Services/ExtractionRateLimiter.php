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
 *
 * KF-2.1: akun Premium mendapat batas per pengguna lebih longgar (default 3x
 * batas Reguler), BUKAN tanpa batas karena kuota global Gemini terbatas.
 * Batas global harian tetap berlaku sama untuk semua akun.
 */
class ExtractionRateLimiter
{
    public function perUserLimit(User $user): int
    {
        $base = max(1, (int) config('extraction.rate_limit.per_user', 10));

        if (! app(SubscriptionService::class)->isPremium($user)) {
            return $base;
        }

        $explicit = config('extraction.rate_limit.premium_per_user');

        if (is_numeric($explicit) && (int) $explicit > 0) {
            return (int) $explicit;
        }

        $multiplier = max(1, (int) config('extraction.rate_limit.premium_per_user_multiplier', 3));

        return $base * $multiplier;
    }

    public function assertAllowed(?User $user): void
    {
        $globalKey = $this->globalKey();
        $globalLimit = max(1, (int) config('extraction.rate_limit.global_daily', 200));
        $globalTtl = max(60, (int) now()->endOfDay()->diffInSeconds(now()));

        Cache::add($globalKey, 0, $globalTtl);

        if ((int) Cache::get($globalKey, 0) >= $globalLimit) {
            throw new RuntimeException('RATE_LIMIT_GLOBAL');
        }

        if ($user !== null) {
            $decay = max(1, (int) config('extraction.rate_limit.per_user_decay_seconds', 3600));
            $limit = $this->perUserLimit($user);
            $userKey = $this->userKey($user, $decay);

            Cache::add($userKey, 0, $decay);

            if ((int) Cache::get($userKey, 0) >= $limit) {
                throw new RuntimeException('RATE_LIMIT_USER');
            }

            Cache::increment($userKey);
        }

        Cache::increment($globalKey);
    }

    /**
     * Kembalikan 1 kuota bila percobaan gagal karena keterbatasan waktu
     * (`WAKTU_TIDAK_CUKUP` / `TIMEOUT`) agar kuota pengguna tidak terbuang.
     */
    public function release(?User $user): void
    {
        $globalKey = $this->globalKey();
        $globalCurrent = (int) Cache::get($globalKey, 0);

        if ($globalCurrent > 0) {
            Cache::decrement($globalKey);
        }

        if ($user !== null) {
            $decay = max(1, (int) config('extraction.rate_limit.per_user_decay_seconds', 3600));
            $userKey = $this->userKey($user, $decay);
            $userCurrent = (int) Cache::get($userKey, 0);

            if ($userCurrent > 0) {
                Cache::decrement($userKey);
            }
        }
    }

    private function userKey(User $user, int $decay): string
    {
        $window = intdiv(now()->timestamp, $decay);

        return 'ai-extraction:user:'.$user->id.':'.$window;
    }

    private function globalKey(): string
    {
        return 'ai-extraction:global:'.now()->toDateString();
    }
}
