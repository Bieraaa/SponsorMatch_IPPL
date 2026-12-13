<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Pencatatan EO yang membuka campaign perusahaan (KF-5.4, tabel `campaign_view_logs`).
 *
 * @property int $id
 * @property int $campaign_id
 * @property int $viewer_user_id
 * @property Carbon $first_viewed_at
 * @property Carbon $last_viewed_at
 * @property int $view_count
 */
#[Fillable(['campaign_id', 'viewer_user_id', 'first_viewed_at', 'last_viewed_at', 'view_count'])]
class CampaignViewLog extends Model
{
    protected $table = 'campaign_view_logs';

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'first_viewed_at' => 'datetime',
            'last_viewed_at' => 'datetime',
            'view_count' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Campaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class, 'campaign_id', 'idCampaign');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function viewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'viewer_user_id', 'id')->withTrashed();
    }
}
