<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Jejak perubahan status sebuah laporan (`report_histories`).
 */
#[Fillable([
    'report_id',
    'from_status',
    'to_status',
    'actor_user_id',
    'note',
])]
class ReportHistory extends Model
{
    protected $table = 'report_histories';

    /**
     * @return BelongsTo<Report, $this>
     */
    public function report(): BelongsTo
    {
        return $this->belongsTo(Report::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id', 'id')->withTrashed();
    }
}
