<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Kontrol bisu follow-up otomatis per EO oleh perusahaan (KF-8.5, tabel `followup_mutes`).
 *
 * @property int $id
 * @property int $company_user_id
 * @property int $eo_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['company_user_id', 'eo_user_id'])]
class FollowUpMute extends Model
{
    protected $table = 'followup_mutes';

    /**
     * @return BelongsTo<User, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(User::class, 'company_user_id', 'id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function eventOrganizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'eo_user_id', 'id');
    }
}
