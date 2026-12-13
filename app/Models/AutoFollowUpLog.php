<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Ledger pengiriman follow-up otomatis EO Premium ke mitra selesai (KF-8.4).
 *
 * @property int $id
 * @property int $eo_user_id
 * @property int $company_user_id
 * @property int|null $tracking_id
 * @property Carbon $sent_at
 */
#[Fillable(['eo_user_id', 'company_user_id', 'tracking_id', 'sent_at'])]
class AutoFollowUpLog extends Model
{
    protected $table = 'auto_followup_logs';

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function eventOrganizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'eo_user_id', 'id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(User::class, 'company_user_id', 'id');
    }
}
