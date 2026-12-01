<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Laporan realisation event yang dikirim sponsor
 * (tabel `event_reports`).
 *
 * @property int $idreports
 * @property int $idTracking
 * @property string|null $decription
 * @property bool|null $goal_achieved
 * @property string|null $file_path
 * @property string|null $file_name
 * @property Carbon $submittedAt
 */
#[Fillable(['idTracking', 'decription', 'goal_achieved', 'file_path', 'file_name'])]
class EventReport extends Model
{
    protected $table = 'event_reports';

    protected $primaryKey = 'idreports';

    public const CREATED_AT = 'submittedAt';

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'goal_achieved' => 'boolean',
            'submittedAt' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<TrackingPipeline, $this>
     */
    public function tracking(): BelongsTo
    {
        return $this->belongsTo(TrackingPipeline::class, 'idTracking', 'idTracking');
    }
}
