<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Periode langganan Premium (tabel `subscriptions`, PLURAL).
 *
 * JANGAN tertukar dengan tabel legacy `subscription` (singular) hasil
 * import ERD. Tabel legacy memakai Midtrans dan TIDAK dipakai aplikasi.
 *
 * Sumber kebenaran status Premium adalah kolom `ends_at`:
 *   premium = status 'active' DAN ends_at > sekarang (UTC).
 * `users.status_subscription` hanya kolom turunan yang disinkronkan oleh
 * SubscriptionService.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $payment_id
 * @property string $plan_key
 * @property string $role
 * @property string $status
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property Carbon|null $expiry_notified_at
 */
#[Fillable([
    'user_id',
    'payment_id',
    'plan_key',
    'role',
    'status',
    'starts_at',
    'ends_at',
    'expiry_notified_at',
])]
class Subscription extends Model
{
    protected $table = 'subscriptions';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'expiry_notified_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id')->withTrashed();
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'subscription_id', 'id');
    }
}
