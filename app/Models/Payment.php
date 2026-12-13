<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Tagihan/pembayaran langganan (tabel `payments`).
 *
 * Tabel ini baru dan TIDAK sama dengan tabel legacy `transaksi` (Midtrans).
 * Baris baru memakai `provider = midtrans`: `external_id` adalah order_id
 * Midtrans sekaligus kunci idempotensi lokal, `snap_token`/`invoice_url`
 * hasil SNAP, dan `midtrans_transaction_id` dari Status API/notifikasi.
 * Baris Xendit lama dibiarkan terbaca dengan `provider = xendit`.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $subscription_id
 * @property string $provider
 * @property string|null $external_id
 * @property string|null $xendit_invoice_id
 * @property string|null $snap_token
 * @property string|null $midtrans_transaction_id
 * @property string $plan_key
 * @property string $role
 * @property int $amount
 * @property string $currency
 * @property string $status
 * @property string|null $payment_method
 * @property string|null $payment_channel
 * @property string|null $checkout_url
 * @property string|null $invoice_url
 * @property Carbon|null $expires_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $verification_error_at
 * @property string|null $verification_error_code
 * @property array<string, mixed>|null $payload
 */
#[Fillable([
    'user_id',
    'subscription_id',
    'provider',
    'external_id',
    'xendit_invoice_id',
    'snap_token',
    'midtrans_transaction_id',
    'plan_key',
    'role',
    'amount',
    'currency',
    'status',
    'payment_method',
    'payment_channel',
    'checkout_url',
    'invoice_url',
    'expires_at',
    'paid_at',
    'verification_error_at',
    'verification_error_code',
    'payload',
])]
class Payment extends Model
{
    protected $table = 'payments';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'verification_error_at' => 'datetime',
            'payload' => 'array',
        ];
    }

    public function isAwaitingVerification(): bool
    {
        return $this->status === 'pending' && $this->verification_error_at !== null;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id')->withTrashed();
    }

    /**
     * @return BelongsTo<Subscription, $this>
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class, 'subscription_id', 'id');
    }
}
