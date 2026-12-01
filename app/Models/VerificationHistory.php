<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Jejak perubahan status verifikasi identitas akun.
 *
 * Riwayat ini hanya untuk audit; keputusan akses selalu membaca
 * `users.verification_status`.
 */
#[Fillable([
    'user_id',
    'from_status',
    'to_status',
    'actor_id',
    'note',
])]
class VerificationHistory extends Model
{
    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id', 'id')->withTrashed();
    }
}
