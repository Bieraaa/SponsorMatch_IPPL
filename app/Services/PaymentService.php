<?php

namespace App\Services;

use App\Exceptions\MidtransConfigurationException;
use App\Exceptions\MidtransRequestException;
use App\Models\Payment;
use App\Models\PaymentWebhookEvent;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\PaymentProblemNotification;
use App\Notifications\PaymentSuccessNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Pembuatan transaksi dan aktivasi langganan Midtrans (sandbox).
 *
 * Dua aturan utama:
 *  1. Status pembayaran HANYA MAJU. PAID final; EXPIRED/FAILED setelah PAID
 *     diabaikan. Pengecualian eksplisit: pembayaran yang sempat expired lokal
 *     tetap diaktifkan bila Status API menyatakan sukses dan nominal cocok.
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
        private readonly MidtransClient $midtrans,
        private readonly SubscriptionService $subscriptions,
    ) {}

    /**
     * Buat (atau pakai ulang) transaksi pending untuk paket milik user.
     *
     * @throws MidtransConfigurationException|ValidationException
     */
    public function createPayment(User $user, ?string $requestedPlan = null): Payment
    {
        // Penjaga yang SAMA dengan halaman Billing, gagal tertutup.
        $this->midtrans->assertConfigured();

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
        $expiryHours = max(1, (int) config('subscription.midtrans.expiry_hours', 24));

        // Pakai ulang transaksi pending Midtrans yang belum kedaluwarsa.
        $reusable = Payment::query()
            ->where('user_id', $user->id)
            ->where('plan_key', $planKey)
            ->where('provider', 'midtrans')
            ->where('status', 'pending')
            ->whereNotNull('invoice_url')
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
            'provider' => 'midtrans',
            'plan_key' => $planKey,
            'role' => $role,
            'amount' => $amount,
            'currency' => 'IDR',
            'status' => 'pending',
            'expires_at' => now()->addHours($expiryHours),
        ]);

        // order_id membutuhkan id pembayaran: SM-{payment_id}-{acak}.
        $orderId = $this->orderId($payment);
        $payment->update(['external_id' => $orderId]);

        try {
            $transaction = $this->midtrans->createTransaction([
                'transaction_details' => [
                    'order_id' => $orderId,
                    'gross_amount' => $amount,
                ],
                'item_details' => [[
                    'id' => $planKey,
                    'price' => $amount,
                    'quantity' => 1,
                    'name' => Str::limit((string) config("subscription.plans.{$role}.name"), 50, ''),
                ]],
                'expiry' => [
                    'unit' => 'hours',
                    'duration' => $expiryHours,
                ],
                'callbacks' => [
                    'finish' => route('billing.payment.callback'),
                ],
            ]);
        } catch (MidtransRequestException $exception) {
            Log::warning('Pembuatan transaksi Midtrans gagal.', [
                'payment_id' => $payment->id,
                'order_id' => $payment->external_id,
                'error_code' => $exception->verificationErrorCode(),
                'http_status' => (int) $exception->getCode(),
            ]);

            $payment->update([
                'status' => 'failed',
                'payload' => [
                    'error' => 'transaction_creation_failed',
                    'code' => $exception->verificationErrorCode(),
                    'message' => Str::limit($exception->getMessage(), 300),
                ],
            ]);

            throw ValidationException::withMessages([
                'billing' => 'Transaksi pembayaran belum dapat dibuat saat ini. Coba lagi sebentar lagi atau hubungi admin.',
            ]);
        }

        $redirectUrl = is_string($transaction['redirect_url'] ?? null) ? $transaction['redirect_url'] : null;

        if ($redirectUrl === null) {
            $payment->update([
                'status' => 'failed',
                'payload' => ['error' => 'redirect_url_missing'],
            ]);

            throw ValidationException::withMessages([
                'billing' => 'Transaksi berhasil dibuat tetapi tautan pembayaran tidak tersedia.',
            ]);
        }

        $payment->update([
            'snap_token' => is_string($transaction['token'] ?? null) ? $transaction['token'] : null,
            'invoice_url' => $redirectUrl,
            'checkout_url' => $redirectUrl,
        ]);

        return $payment;
    }

    /**
     * Pengecekan status server-ke-server (fallback webhook).
     * Memakai LOGIKA AKTIVASI YANG SAMA dengan webhook.
     */
    public function checkStatus(User $user, Payment $payment): Payment
    {
        abort_unless((int) $payment->user_id === (int) $user->id, 403, 'Pembayaran ini bukan milik kamu.');

        abort_unless(
            $payment->provider === 'midtrans',
            422,
            'Pengecekan status otomatis hanya tersedia untuk pembayaran Midtrans.',
        );

        abort_unless(filled($payment->external_id), 422, 'Order Midtrans tidak ditemukan.');

        $this->midtrans->assertConfigured();

        try {
            $status = $this->midtrans->getStatus((string) $payment->external_id);
        } catch (MidtransRequestException $exception) {
            $this->recordVerificationError($payment, $exception);

            throw $exception;
        }

        $this->clearVerificationError($payment);
        $this->applyStatus($payment, $this->normalizeGatewayPayload($status), 'manual_check', $status);

        return $payment->fresh() ?? $payment;
    }

    /**
     * Dipanggil webhook setelah signature terverifikasi.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleNotification(array $payload): ?Payment
    {
        $orderId = (string) ($payload['order_id'] ?? '');
        $payment = Payment::query()->where('external_id', $orderId)->first();

        // Order tidak dikenal → 200 tanpa efek (jangan bocorkan info).
        if ($payment === null || $payment->provider !== 'midtrans') {
            return null;
        }

        $notification = $this->normalizeGatewayPayload($payload);

        // Konfirmasi server-ke-server sebelum aktivasi. Ketidakcocokan
        // sengaja diabaikan (bukan kegagalan sementara), agar Midtrans tidak
        // mengulang notifikasi yang tidak dapat dipercaya.
        if ((bool) config('subscription.midtrans.verify_with_status_api', true)) {
            try {
                $status = $this->midtrans->getStatus($orderId);
            } catch (MidtransRequestException $exception) {
                $this->recordVerificationError($payment, $exception);

                throw $exception;
            }

            if (! $this->statusApiConfirms($notification, $status)) {
                Log::warning('Midtrans webhook diabaikan: status API tidak cocok.', [
                    'order_id' => $orderId,
                ]);

                return null;
            }

            $this->clearVerificationError($payment);
        }

        $this->applyStatus($payment, $notification, 'webhook', $payload);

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
     * @param  array<string, mixed>  $gateway
     * @param  array<string, mixed>  $payload
     */
    private function applyStatus(Payment $payment, array $gateway, string $source, array $payload): void
    {
        $transactionStatus = $gateway['transaction_status'];
        $statusCode = $gateway['status_code'];
        $fraudStatus = $gateway['fraud_status'];
        $grossAmount = $gateway['gross_amount'];
        $currency = $gateway['currency'];

        $isSuccess = $statusCode === '200'
            && ($transactionStatus === 'settlement'
                || ($transactionStatus === 'capture' && $fraudStatus === 'accept'));

        $target = match (true) {
            $isSuccess => 'paid',
            $transactionStatus === 'expire' => 'expired',
            in_array($transactionStatus, ['deny', 'cancel', 'failure'], true) => 'failed',
            default => null,
        };

        DB::transaction(function () use (
            $payment,
            $transactionStatus,
            $statusCode,
            $fraudStatus,
            $grossAmount,
            $currency,
            $target,
            $payload,
        ): void {
            // Kunci BARIS PEMBAYARAN sebelum menghitung/menulis status.
            $locked = Payment::query()
                ->whereKey($payment->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Idempoten: satu kunci per kejadian. `fraud_status` ikut
            // membedakan capture `challenge` dari capture `accept` karena
            // keduanya memakai transaction_status + status_code yang sama.
            $eventKey = $locked->external_id.':'.$transactionStatus.':'.$statusCode
                .($transactionStatus === 'capture' ? ':'.($fraudStatus !== '' ? $fraudStatus : 'none') : '');

            $inserted = PaymentWebhookEvent::query()->insertOrIgnore([
                'provider' => 'midtrans',
                'event_id' => $eventKey,
                'external_id' => $locked->external_id,
                'event_type' => $transactionStatus !== '' ? $transactionStatus : 'unknown',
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

            // PAID final: notifikasi apa pun setelahnya diabaikan.
            if ($locked->status === 'paid') {
                return;
            }

            if ($target === null) {
                return;
            }

            $amountMatches = is_numeric($grossAmount)
                && (float) $grossAmount === (float) $locked->amount
                && $currency === strtoupper((string) $locked->currency);

            if (! $amountMatches) {
                if ($locked->status !== 'failed') {
                    $locked->update([
                        'status' => 'failed',
                        'verification_error_at' => null,
                        'verification_error_code' => null,
                        'payload' => ['error' => 'amount_or_currency_mismatch'],
                    ]);
                    $this->notifyProblem($locked, expired: false);
                }

                Log::warning('Midtrans status tidak cocok dengan nominal pembayaran.', [
                    'order_id' => $locked->external_id,
                ]);

                return;
            }

            if ($target === 'paid') {
                // Status hanya maju: pembayaran failed tidak dihidupkan lagi.
                // Baris expired lokal boleh aktif bila gateway menyatakan
                // sukses dan nominal sudah cocok.
                if (in_array($locked->status, ['failed'], true)) {
                    return;
                }

                // Perpanjangan bertumpuk dari ends_at langganan aktif terakhir.
                $last = Subscription::query()
                    ->where('user_id', $locked->user_id)
                    ->where('status', 'active')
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
                    'verification_error_at' => null,
                    'verification_error_code' => null,
                    'subscription_id' => $subscription->id,
                    'midtrans_transaction_id' => $gateway['transaction_id'] ?? $locked->midtrans_transaction_id,
                    'payload' => ['paid_status' => $transactionStatus],
                ]);

                $owner = $this->owner($locked);
                $owner->notify(new PaymentSuccessNotification(
                    (string) config('subscription.plans.'.$locked->role.'.name', 'Premium'),
                    $subscription->ends_at->translatedFormat('d M Y'),
                ));

                return;
            }

            if ($target === 'expired') {
                if (in_array($locked->status, ['expired', 'failed'], true)) {
                    return;
                }

                $locked->update([
                    'status' => 'expired',
                    'verification_error_at' => null,
                    'verification_error_code' => null,
                ]);
                $this->notifyProblem($locked, expired: true);

                return;
            }

            if ($target === 'failed') {
                if ($locked->status === 'expired') {
                    return;
                }

                $locked->update([
                    'status' => 'failed',
                    'verification_error_at' => null,
                    'verification_error_code' => null,
                ]);
                $this->notifyProblem($locked, expired: false);
            }
        });
    }

    /**
     * Catat penanda aditif saat Status API Midtrans gagal (mis. HTTP 403/5xx).
     * Hanya menyimpan timestamp + kode pendek, TIDAK pernah menyimpan respons
     * mentah gateway dan TIDAK mengaktifkan Premium.
     */
    private function recordVerificationError(Payment $payment, MidtransRequestException $exception): void
    {
        try {
            Payment::query()
                ->whereKey($payment->id)
                ->where('status', 'pending')
                ->update([
                    'verification_error_at' => now(),
                    'verification_error_code' => $exception->verificationErrorCode(),
                ]);
        } catch (Throwable $e) {
            Log::warning('Gagal menyimpan penanda verification_error pembayaran (pastikan migrasi terbaru sudah dijalankan): '.$e->getMessage(), [
                'payment_id' => $payment->id,
                'verification_error_code' => $exception->verificationErrorCode(),
            ]);
        }
    }

    /**
     * Bersihkan penanda gagal verifikasi saat Status API berhasil merespons.
     */
    private function clearVerificationError(Payment $payment): void
    {
        try {
            Payment::query()
                ->whereKey($payment->id)
                ->whereNotNull('verification_error_at')
                ->update([
                    'verification_error_at' => null,
                    'verification_error_code' => null,
                ]);
        } catch (Throwable $e) {
            Log::warning('Gagal membersihkan penanda verification_error pembayaran: '.$e->getMessage(), [
                'payment_id' => $payment->id,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $status
     */
    private function statusApiConfirms(array $notification, array $status): bool
    {
        $api = $this->normalizeGatewayPayload($status);

        if ($api['transaction_status'] !== $notification['transaction_status']) {
            return false;
        }

        if ($api['status_code'] !== $notification['status_code']) {
            return false;
        }

        if ($notification['fraud_status'] !== '' && $api['fraud_status'] !== $notification['fraud_status']) {
            return false;
        }

        if ($api['gross_amount'] !== '' && $notification['gross_amount'] !== '') {
            if (! is_numeric($api['gross_amount']) || ! is_numeric($notification['gross_amount'])) {
                return false;
            }

            if ((float) $api['gross_amount'] !== (float) $notification['gross_amount']) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     order_id: string,
     *     transaction_status: string,
     *     status_code: string,
     *     fraud_status: string,
     *     gross_amount: string,
     *     currency: string,
     *     transaction_id: string|null
     * }
     */
    private function normalizeGatewayPayload(array $payload): array
    {
        return [
            'order_id' => (string) ($payload['order_id'] ?? ''),
            'transaction_status' => strtolower((string) ($payload['transaction_status'] ?? '')),
            'status_code' => (string) ($payload['status_code'] ?? ''),
            'fraud_status' => strtolower((string) ($payload['fraud_status'] ?? '')),
            'gross_amount' => (string) ($payload['gross_amount'] ?? ''),
            'currency' => strtoupper((string) ($payload['currency'] ?? 'IDR')),
            'transaction_id' => isset($payload['transaction_id']) ? (string) $payload['transaction_id'] : null,
        ];
    }

    private function orderId(Payment $payment): string
    {
        do {
            $orderId = 'SM-'.$payment->id.'-'.Str::upper(Str::random(10));
        } while (Payment::query()->where('external_id', $orderId)->exists());

        return $orderId;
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
            'order_id',
            'transaction_id',
            'transaction_status',
            'status_code',
            'gross_amount',
            'currency',
            'fraud_status',
            'payment_type',
        ]));
    }
}
