<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Catatan sanksi atau peringatan pada sebuah akun.
 *
 * Sanksi TIDAK mengubah `verification_status`. Dampaknya pada akses
 * ditentukan oleh `AccountStatusService`:
 *   - `warning`    : tidak mengubah akses, hanya catatan.
 *   - `suspension` : akun menjadi `suspended` sampai `ends_at` (bila ada).
 *   - `ban`        : akun menjadi `banned`.
 *
 * `reason_public` boleh dibaca pemilik akun, sedangkan `internal_note`
 * hanya untuk admin.
 */
#[Fillable([
    'user_id',
    'type',
    'reason_public',
    'internal_note',
    'starts_at',
    'ends_at',
    'lifted_at',
    'imposed_by',
    'source',
])]
class AccountSanction extends Model
{
    public const TYPE_WARNING = 'warning';

    public const TYPE_SUSPENSION = 'suspension';

    public const TYPE_BAN = 'ban';

    public const SOURCE_ADMIN = 'admin';

    public const SOURCE_SYSTEM = 'system';

    /**
     * Sanksi yang dibuat oleh migrasi D1. Tidak boleh dihitung sebagai
     * "ban yang dijatuhkan admin" pada pengecekan identitas/NIB/NPWP/NIK.
     */
    public const SOURCE_LEGACY_MIGRATION = 'legacy_migration';

    /**
     * Alasan yang dipakai migrasi data D1 untuk akun lama nonaktif.
     */
    public const MIGRATION_REASON = 'migrasi: akun nonaktif';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'lifted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function imposedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imposed_by', 'id')->withTrashed();
    }

    /**
     * Sanksi yang masih berlaku (belum dicabut dan belum kedaluwarsa).
     */
    public function scopeInForce(Builder $query): Builder
    {
        return $query
            ->whereNull('lifted_at')
            ->where(function (Builder $query): void {
                $query->whereNull('ends_at')
                    ->orWhere('ends_at', '>', now());
            });
    }

    public function isInForce(): bool
    {
        return $this->lifted_at === null
            && ($this->ends_at === null || $this->ends_at->isFuture());
    }

    /**
     * Hanya sanksi ban yang dijatuhkan admin (bukan hasil migrasi D1).
     */
    public function scopeAdminBans(Builder $query): Builder
    {
        return $query
            ->where('type', self::TYPE_BAN)
            ->where(function (Builder $query): void {
                $query->whereNull('source')
                    ->orWhere('source', '!=', self::SOURCE_LEGACY_MIGRATION);
            });
    }
}
