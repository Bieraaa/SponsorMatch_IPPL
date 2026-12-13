<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Ledger anti-spam notifikasi match proaktif (KF-8.2, tabel `proactive_match_notifications`).
 *
 * @property int $id
 * @property int $proposal_id
 * @property int $company_user_id
 * @property int $score
 * @property Carbon $notified_at
 */
#[Fillable(['proposal_id', 'company_user_id', 'score', 'notified_at'])]
class ProactiveMatchNotificationLog extends Model
{
    protected $table = 'proactive_match_notifications';

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'score' => 'integer',
            'notified_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Proposal, $this>
     */
    public function proposal(): BelongsTo
    {
        return $this->belongsTo(Proposal::class, 'proposal_id', 'idProposal');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(User::class, 'company_user_id', 'id');
    }
}
