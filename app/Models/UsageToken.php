<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Ledger pemakaian token akun Gratis (tabel `usage_tokens`).
 *
 * Satu baris = satu data baru yang berhasil dibuat. Token TIDAK dikembalikan
 * saat data dihapus, karena itu tabel ini sengaja tidak memakai foreign key
 * ke subjek (proposal/campaign/offer).
 *
 * Unique (feature, subject_type, subject_id) membuat backfill & retry
 * idempoten.
 *
 * @property int $id
 * @property int $user_id
 * @property string $feature
 * @property string $subject_type
 * @property int $subject_id
 * @property Carbon $consumed_at
 */
#[Fillable([
    'user_id',
    'feature',
    'subject_type',
    'subject_id',
    'consumed_at',
])]
class UsageToken extends Model
{
    protected $table = 'usage_tokens';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
            'consumed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id')->withTrashed();
    }
}
