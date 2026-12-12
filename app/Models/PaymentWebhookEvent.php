<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Jejak callback/webhook gateway pembayaran (tabel `payment_webhook_events`).
 *
 * Dipakai untuk memastikan callback gateway yang berulang tidak diproses dua
 * kali. Kunci unik `(provider, event_id)` berisi external_id + status + sumber.
 *
 * @property int $id
 * @property string $provider
 * @property string|null $event_id
 * @property string|null $external_id
 * @property string $event_type
 * @property array<string, mixed>|null $payload
 * @property Carbon|null $processed_at
 */
#[Fillable([
    'provider',
    'event_id',
    'external_id',
    'event_type',
    'payload',
    'processed_at',
])]
class PaymentWebhookEvent extends Model
{
    protected $table = 'payment_webhook_events';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'processed_at' => 'datetime',
        ];
    }
}
