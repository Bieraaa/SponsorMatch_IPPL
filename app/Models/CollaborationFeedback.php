<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Masukan/kritik dua arah pada satu tracking kolaborasi.
 *
 * Satu baris = satu pesan. Percakapan terjadi antara EO pemilik proposal
 * dan perusahaan yang bekerja sama, sehingga keduanya bisa saling
 * memberi masukan setelah kerja sama berjalan.
 *
 * @property int $idFeedback
 * @property int $idTracking
 * @property int $from_user_id
 * @property string $message
 * @property Carbon $createdAt
 */
#[Fillable(['idTracking', 'from_user_id', 'message'])]
class CollaborationFeedback extends Model
{
    protected $table = 'collaboration_feedbacks';

    protected $primaryKey = 'idFeedback';

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'createdAt' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<TrackingPipeline, $this>
     */
    public function tracking(): BelongsTo
    {
        return $this->belongsTo(TrackingPipeline::class, 'idTracking', 'idTracking');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id', 'id');
    }
}
