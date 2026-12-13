<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Bookmark mitra potensial untuk akun Premium (KF-3.5, tabel `partner_bookmarks`).
 *
 * Sengaja memakai tabel baru, terpisah dari tabel legacy ERD `bookmark`.
 *
 * @property int $id
 * @property int $user_id
 * @property int $target_user_id
 * @property string|null $note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['user_id', 'target_user_id', 'note'])]
class PartnerBookmark extends Model
{
    protected $table = 'partner_bookmarks';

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
    public function target(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_user_id', 'id')->withTrashed();
    }
}
