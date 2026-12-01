<?php

namespace App\Services;

use App\Models\Subscription;
use App\Models\UsageToken;
use App\Models\User;
use App\Notifications\PremiumExpiredNotification;
use Carbon\CarbonInterface;

/**
 * Sumber kebenaran langganan Premium & kuota token.
 *
 * Aturan penting:
 *  - Premium ditentukan oleh `subscriptions.ends_at` (UTC), bukan oleh
 *    kolom `users.status_subscription`.
 *  - `users.status_subscription` adalah kolom TURUNAN. Nilainya hanya
 *    disinkronkan dari sini, dengan UPDATE bersyarat agar aman saat
 *    beberapa request bersamaan.
 *  - Evaluasi kedaluwarsa terjadi SAAT DIBACA, hanya untuk user yang sedang
 *    login (tidak ada scheduler, tidak ada scan seluruh tabel).
 *  - Hasil dibaca di-cache per instance/request (service didaftarkan
 *    singleton) supaya satu request tidak mengulang kueri yang sama.
 *  - Akun dengan `status_subscription = 'Subscription'` lama tetapi tanpa
 *    baris `subscriptions` aktif dianggap Gratis sampai membeli lagi.
 */
class SubscriptionService
{
    /**
     * Cache request-scope: user_id => Subscription|null|false.
     * `false` menandakan "sudah dicek dan tidak ada langganan aktif".
     *
     * @var array<int, Subscription|false>
     */
    private array $subscriptionCache = [];

    /**
     * Batalkan cache setelah aktivasi/grant dalam request yang sama.
     */
    public function forget(User $user): void
    {
        unset($this->subscriptionCache[$user->id]);
    }

    /**
     * Apakah pengguna sedang Premium? Kolom turunan ikut disinkronkan.
     */
    public function isPremium(User $user): bool
    {
        if ($user->isAdmin()) {
            $this->syncStatusColumn($user, false);

            return false;
        }

        $premium = $this->activeSubscription($user) !== null;

        $this->syncStatusColumn($user, $premium);

        return $premium;
    }

    /**
     * Langganan aktif terbaru (status active + ends_at > sekarang).
     *
     * Baris yang sudah lewat `ends_at` ditandai `expired` saat dibaca dan
     * diberi notifikasi sekali, tanpa scheduler.
     */
    public function activeSubscription(User $user): ?Subscription
    {
        if (array_key_exists($user->id, $this->subscriptionCache)) {
            $cached = $this->subscriptionCache[$user->id];

            return $cached === false ? null : $cached;
        }

        $now = now();
        $this->expireDueSubscriptions($user, $now);

        $subscription = Subscription::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->whereNotNull('ends_at')
            ->where('ends_at', '>', $now)
            ->orderByDesc('ends_at')
            ->first();

        $this->subscriptionCache[$user->id] = $subscription ?? false;

        return $subscription;
    }

    /**
     * @return 'free'|'premium'
     */
    public function currentPlan(User $user): string
    {
        return $this->isPremium($user) ? 'premium' : 'free';
    }

    public function planLabel(User $user): string
    {
        return $this->isPremium($user) ? 'Premium' : 'Reguler';
    }

    public function planKey(User $user): ?string
    {
        return $this->activeSubscription($user)?->plan_key;
    }

    public function endsAt(User $user): ?CarbonInterface
    {
        return $this->activeSubscription($user)?->ends_at;
    }

    /**
     * Batas token Gratis untuk fitur tertentu. Null berarti tanpa batas
     * (Premium, admin, atau fitur yang tidak dibatasi).
     */
    public function freeLimit(User $user, string $feature): ?int
    {
        $role = $this->roleKey($user);

        if ($role === null) {
            return null;
        }

        $value = config("subscription.free_limits.{$role}.{$feature}");

        return is_numeric($value) ? (int) $value : null;
    }

    public function usedTokens(User $user, string $feature): int
    {
        return UsageToken::query()
            ->where('user_id', $user->id)
            ->where('feature', $feature)
            ->count();
    }

    /**
     * Sisa token. Null berarti tanpa batas.
     */
    public function remainingTokens(User $user, string $feature): ?int
    {
        // Premium tidak memakai kuota Gratis; sisa token dinyatakan tanpa
        // batas. Setelah Premium berakhir, token yang sudah terpakai tidak
        // berubah sehingga sisa token kembali ke batas Gratis semula.
        if ($this->isPremium($user)) {
            return null;
        }

        $limit = $this->freeLimit($user, $feature);

        if ($limit === null) {
            return null;
        }

        return max(0, $limit - $this->usedTokens($user, $feature));
    }

    /**
     * Ringkasan kuota untuk props Inertia.
     *
     * @return array{
     *     feature: string,
     *     is_premium: bool,
     *     limit: int|null,
     *     used: int,
     *     remaining: int|null,
     *     unlimited: bool
     * }
     */
    public function usage(User $user, string $feature): array
    {
        $premium = $this->isPremium($user);
        $limit = $premium ? null : $this->freeLimit($user, $feature);
        $used = $this->usedTokens($user, $feature);

        return [
            'feature' => $feature,
            'is_premium' => $premium,
            'limit' => $limit,
            'used' => $used,
            'remaining' => $limit === null ? null : max(0, $limit - $used),
            'unlimited' => $limit === null,
        ];
    }

    /**
     * Aktifkan langganan (dipakai seeder dan PaymentService/webhook).
     */
    public function grant(
        User $user,
        ?string $planKey = null,
        ?CarbonInterface $startsAt = null,
        ?int $durationDays = null,
        ?int $paymentId = null,
    ): Subscription {
        $role = $this->roleKey($user) ?? 'eo';
        $plan = config("subscription.plans.{$role}", []);
        $start = ($startsAt ?? now())->copy();
        $days = $durationDays ?? (int) ($plan['duration_days'] ?? 30);

        $subscription = Subscription::create([
            'user_id' => $user->id,
            'payment_id' => $paymentId,
            'plan_key' => $planKey ?? (string) ($plan['key'] ?? 'premium'),
            'role' => $role,
            'status' => 'active',
            'starts_at' => $start,
            'ends_at' => $start->copy()->addDays($days),
        ]);

        $this->forget($user);
        $this->syncStatusColumn($user, true);

        return $subscription;
    }

    /**
     * @return 'eo'|'sponsor'|null
     */
    public function roleKey(User $user): ?string
    {
        if ($user->isCompany()) {
            return 'sponsor';
        }

        if ($user->isEventOrganizer()) {
            return 'eo';
        }

        return null;
    }

    /**
     * Tandai langganan yang sudah lewat ends_at hanya untuk user ini.
     *
     * UPDATE bersyarat (`where status = active`) membuat dua request
     * bersamaan tidak mengirim notifikasi ganda. Notifikasi hanya dikirim
     * sekali per langganan (penanda expiry_notified_at).
     */
    private function expireDueSubscriptions(User $user, CarbonInterface $now): void
    {
        $due = Subscription::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', $now)
            ->get(['id', 'plan_key', 'expiry_notified_at']);

        if ($due->isEmpty()) {
            return;
        }

        $affected = Subscription::query()
            ->whereIn('id', $due->pluck('id')->all())
            ->where('status', 'active')
            ->update([
                'status' => 'expired',
                'expiry_notified_at' => $now,
            ]);

        if ($affected === 0) {
            return;
        }

        foreach ($due as $subscription) {
            if ($subscription->expiry_notified_at !== null) {
                continue;
            }

            $user->notify(new PremiumExpiredNotification((string) $subscription->plan_key));
        }

        $this->forget($user);
    }

    /**
     * Tulis kolom turunan dengan UPDATE bersyarat: tidak menimpa kolom lain
     * pada baris users dan idempoten bila dua request bersamaan.
     */
    private function syncStatusColumn(User $user, bool $premium): void
    {
        $expected = $premium ? 'Subscription' : 'Reguler';

        $changed = User::query()
            ->whereKey($user->id)
            ->where('status_subscription', '!=', $expected)
            ->update(['status_subscription' => $expected]);

        if ($changed > 0) {
            $user->forceFill(['status_subscription' => $expected]);
        }
    }
}
