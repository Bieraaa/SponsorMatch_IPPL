<?php

namespace App\Services;

use App\Exceptions\XenditConfigurationException;
use App\Exceptions\XenditRequestException;
use App\Models\Payment;
use App\Models\PaymentWebhookEvent;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\PaymentProblemNotification;
use App\Notifications\PaymentSuccessNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Pembuatan invoice dan aktivasi langganan Xendit (sandbox).
 *
 * Dua aturan utama:
 *  1. Status pembayaran HANYA MAJU. PAID/SETTLED final; EXPIRED setelah
 *     PAID diabaikan. Pengecualian eksplisit: pembayaran yang sempat
 *     expired/failed lokal tetap diaktifkan bila Xendit menyatakan paid
 *     dan nominal cocok.
 *  2. Aktivasi terjadi dalam SATU transaksi dengan `lockForUpdate()` pada
 *     baris payment. `subscriptions.payment_id` UNIQUE menjamin satu
 *     pembayaran = satu langganan juga di level database.
 *
 * Pemeriksaan akun (verified/active/bukan admin/role sesuai paket) HANYA
 * saat membuat pembayaran. Webhook tidak memeriksa status akun — pembayaran
 * yang sudah masuk tetap diproses walau akun kemudian di-suspend.
 */
class PaymentService
{
    public function __construct(
        private readonly XenditClient $xendit,
        private readonly SubscriptionService $subscriptions,
    ) {}

    /**
     * Buat (atau pakai ulang) invoice pending untuk paket milik user.
     *
     * @throws XenditConfigurationException|ValidationException
     */
    public function createPayment(User $user, ?string $requestedPlan = null): Payment
    {
        // Penjaga yang SAMA dengan halaman Billing, gagal tertutup (D12).
        $this->xendit->assertConfigured();

        $role = $this->subscriptions->roleKey($user);
        $planKey = (string) config("subscription.plans.{$role}.key");

        if ($user->isAdmin() || $role === null || ! $user->canUseMainFeatures()) {
            throw ValidationException::withMessages([
                'billing' => 'Akun ini tidak dapat membeli langganan.',
            ]);
        }

        // Harga dan paket selalu dari server; nilai client hanya dibandingkan.
        if ($requestedPlan !== null && $requestedPlan !== '' && $requestedPlan !== $planKey) {
            throw ValidationException::withMessages([
                'plan' => 'Paket tidak sesuai dengan peran akun kamu.',
            ]);
        }

        $amount = (int) config("subscription.plans.{$role}.price");
        $durationHours = max(1, (int) config('subscription.invoice.expires_hours', 24));

        // Pakai ulang invoice pending yang belum kedaluwarsa (idempoten UI).
        $reusable = Payment::query()
            ->where('user_id', $user->id)
            ->where('plan_key', $planKey)
            ->where('status', 'pending')
            ->where(function ($query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->latest('id')
            ->first();

        if ($reusable !== null) {
            return $reusable;
        }

        $payment = Payment::create([
            'user_id' => $user->id,
            'external_id' => 'SM-'.(string) Str::uuid(),
            'plan_key' => $planKey,
            'role' => $role,
            'amount' => $amount,
            'currency' => 'IDR',
            'status' => 'pending',
            'expires_at' => now()->addHours($durationHours),
        ]);

        try {
            $invoice = $this->xendit->createInvoice([
                'external_id' => $payment->external_id,
                'amount' => $amount,
                'currency' => 'IDR',
                'description' => 'Langganan Premium SponsorMatch ('.(string) config("subscription.plans.{$role}.name").')',
                'payer_email' => $user->email,
                'invoice_duration' => $durationHours * 3600,
                'success_redirect_url' => route('billing.payment.callback'),
                'failure_redirect_url' => route('billing.payment.callback'),
            ]);
        } catch (XenditRequestException $exception) {
            $payment->update([
                'status' => 'failed',
                'payload' => ['error' => 'invoice_creation_failed', 'message' => $exception->getMessage()],
            ]);

            throw ValidationException::withMessages([
                'billing' => $exception->getMessage(),
            ]);
        }

        $invoiceUrl = is_string($invoice['invoice_url'] ?? null) ? $invoice['invoice_url'] : null;

        $payment->update([
            'xendit_invoice_id' => is_string($invoice['id'] ?? null) ? $invoice['id'] : null,
            'invoice_url' => $invoiceUrl,
            'checkout_url' => $invoiceUrl,
        ]);

        return $payment;
    }

    /**
     * Pengecekan status server-ke-server (fallback webhook).
     * Memakai LOGIKA AKTIVASI YANG SAMA dengan webhook.
     */
    public function checkStatus(User $user, Payment $payment): Payment
    {
        abort_unless($payment->user_id === $user->id, 403, 'Pembayaran ini bukan milik kamu.');

        $this->xendit->assertConfigured();

        abort_unless(filled($payment->xendit_invoice_id), 422, 'Invoice tidak ditemukan.');

        $invoice = $this->xendit->getInvoice((string) $payment->xendit_invoice_id);

        $status = strtoupper((string) ($invoice['status'] ?? ''));
        $amount = isset($invoice['paid_amount']) ? (int) $invoice['paid_amount'] : null;
        $currency = strtoupper((string) ($invoice['currency'] ?? 'IDR'));

        $this->applyStatus($payment, $status, $amount, $currency, $invoice, 'manual_check');

        return $payment->fresh() ?? $payment;
    }

    /**
     * Dipanggil webhook setelah token terverifikasi.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleWebhook(string $externalId, string $status, ?int $amount, string $currency, array $payload): ?Payment
    {
        $payment = Payment::query()->where('external_id', $externalId)->first();

        // External id tidak dikenal → 200 tanpa efek (jangan bocorkan info).
        if ($payment === null) {
            return null;
        }

        $this->applyStatus($payment, strtoupper($status), $amount, $currency, $payload, 'webhook');

        return $payment->fresh() ?? $payment;
    }

    /**
     * Tandai tagihan pending yang sudah lewat expires_at (lazy, tanpa
     * scheduler). Dipanggil saat halaman Billing dibuka user yang login.
     */
    public function expireStalePayments(User $user): void
    {
        $stale = Payment::query()
            ->where('user_id', $user->id)
            ->where('status', 'pending')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->get(['id', 'user_id']);

        foreach ($stale as $row) {
            $affected = Payment::query()
                ->whereKey($row->id)
                ->where('status', 'pending')
                ->update(['status' => 'expired']);

            if ($affected > 0) {
                $owner = User::query()->withTrashed()->find($row->user_id);

                $owner?->notify(new PaymentProblemNotification(expired: true));
            }
        }
    }

    /**
     * SATU titik aktivasi untuk webhook maupun pengecekan manual.
     *
     * @param  array<string, mixed>  $payload
     */
    private function applyStatus(
        Payment $payment,
        string $status,
        ?int $amount,
        string $currency,
        array $payload,
        string $source,
    ): void {
        DB::transaction(function () use ($payment, $status, $amount, $currency, $payload, $source): void {
            // Kunci BARIS PEMBAYARAN sebelum menghitung/menulis status.
            $locked = Payment::query()
                ->whereKey($payment->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Idempoten: satu kunci per (external_id, status, sumber).
            $eventKey = $locked->external_id.':'.$status.':'.$source;
            $inserted = PaymentWebhookEvent::query()->insertOrIgnore([
                'provider' => 'xendit',
                'event_id' => $eventKey,
                'external_id' => $locked->external_id,
                'event_type' => $status,
                // Query builder melewati cast Eloquent, jadi payload harus
                // sudah berupa string JSON sebelum insertOrIgnore.
                'payload' => json_encode($this->safePayload($payload), JSON_THROW_ON_ERROR),
                'processed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($inserted === 0) {
                return;
            }

            // PAID/SETTLED bersifat final: webhook EXPIRED setelahnya
            // diabaikan, dan webhook PAID ganda tidak memperpanjang lagi.
            if ($locked->status === 'paid') {
                return;
            }

            if (in_array($status, ['PAID', 'SETTLED'], true)) {
                $matches = $amount !== null
                    && $amount === (int) $locked->amount
                    && $currency === strtoupper((string) $locked->currency);

                if (! $matches) {
                    $locked->update([
                        'status' => 'failed',
                        'payload' => ['error' => 'amount_or_currency_mismatch'],
                    ]);
                    $this->notifyProblem($locked, expired: false);

                    return;
                }

                // Perpanjangan bertumpuk dari ends_at langganan aktif terakhir.
                $last = Subscription::query()
                    ->where('user_id', $locked->user_id)
                    ->whereNotNull('ends_at')
                    ->orderByDesc('ends_at')
                    ->first();

                $startsAt = $last !== null && $last->ends_at->greaterThan(now())
                    ? $last->ends_at->copy()
                    : now();

                $durationDays = (int) config(
                    'subscription.plans.'.$locked->role.'.duration_days',
                    30,
                );

                // UNIQUE(payment_id) di database menjamin satu pembayaran
                // hanya menghasilkan satu langganan.
                $subscription = $this->subscriptions->grant(
                    $this->owner($locked),
                    $locked->plan_key,
                    $startsAt,
                    $durationDays,
                    $locked->id,
                );

                $locked->update([
                    'status' => 'paid',
                    'paid_at' => now(),
                    'subscription_id' => $subscription->id,
                    'payload' => ['paid_status' => $status],
                ]);

                $owner = $this->owner($locked);
                $owner->notify(new PaymentSuccessNotification(
                    (string) config('subscription.plans.'.$locked->role.'.name', 'Premium'),
                    $subscription->ends_at->translatedFormat('d M Y'),
                ));

                return;
            }

            if ($status === 'EXPIRED') {
                if ($locked->status === 'expired') {
                    return;
                }

                $locked->update(['status' => 'expired']);
                $this->notifyProblem($locked, expired: true);
            }
        });
    }

    private function owner(Payment $payment): User
    {
        $owner = User::query()->withTrashed()->find($payment->user_id);

        if ($owner === null) {
            throw ValidationException::withMessages([
                'billing' => 'Pemilik pembayaran tidak ditemukan.',
            ]);
        }

        return $owner;
    }

    private function notifyProblem(Payment $payment, bool $expired): void
    {
        $this->owner($payment)->notify(new PaymentProblemNotification(expired: $expired));
    }

    /**
     * Simpan hanya field yang diperlukan; tidak pernah menyimpan token/key.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function safePayload(array $payload): array
    {
        return array_intersect_key($payload, array_flip([
            'id',
            'status',
            'external_id',
            'paid_amount',
            'currency',
        ]));
    }
}
