<?php

namespace App\Services;

use App\Exceptions\FeatureGateException;
use App\Models\UsageToken;
use App\Models\User;

/**
 * Gate pemakaian fitur berdasarkan langganan & token.
 *
 * `consume()` HARUS dipanggil di dalam transaksi yang sama dengan pembuatan
 * data (dan setelah baris user dikunci dengan `lockForUpdate`). Dengan
 * begitu, kegagalan apa pun membatalkan token bersama datanya.
 */
class FeatureGate
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
    ) {}

    /**
     * Wajib Premium (mis. EO mengirim counter offer).
     */
    public function ensurePremium(User $user, string $feature): void
    {
        if ($this->subscriptions->isPremium($user)) {
            return;
        }

        throw FeatureGateException::premiumRequired($feature);
    }

    /**
     * Catat pemakaian satu token bila akun Gratis masih punya kuota.
     *
     * Akun Premium / admin / fitur tanpa batas tidak mencatat token.
     */
    public function consume(
        User $user,
        string $feature,
        string $subjectType,
        int $subjectId,
    ): void {
        if ($this->subscriptions->isPremium($user)) {
            return;
        }

        $limit = $this->subscriptions->freeLimit($user, $feature);

        if ($limit === null) {
            return;
        }

        $used = $this->subscriptions->usedTokens($user, $feature);

        if ($used >= $limit) {
            throw FeatureGateException::quotaExhausted($feature, $limit);
        }

        UsageToken::create([
            'user_id' => $user->id,
            'feature' => $feature,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'consumed_at' => now(),
        ]);
    }

    /**
     * Pra-cekuota MURAH sebelum menyimpan berkas/aktor mahal.
     *
     * Ini BUKAN penegakan final: `consume()` di dalam transaksi tetap
     * menjadi satu-satunya keputusan, karena kuota bisa berubah antara
     * pra-cek dan transaksi (permintaan serentak).
     */
    public function ensureQuotaAvailable(User $user, string $feature): void
    {
        $remaining = $this->subscriptions->remainingTokens($user, $feature);

        if ($remaining !== null && $remaining <= 0) {
            $limit = $this->subscriptions->freeLimit($user, $feature) ?? 0;

            throw FeatureGateException::quotaExhausted($feature, $limit);
        }
    }

    public function remaining(User $user, string $feature): ?int
    {
        return $this->subscriptions->remainingTokens($user, $feature);
    }
}
