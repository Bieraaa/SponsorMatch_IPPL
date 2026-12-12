<?php

namespace App\Models;

use App\Enums\ReportStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Laporan akun (tabel `reports`).
 *
 * Laporan hanya dinilai sebagai pelanggaran aturan platform; admin tidak
 * menyelesaikan sengketa atau menagih dana. `closure_note` bersifat internal
 * (hanya admin), sedangkan `context` menyimpan metadata tambahan termasuk
 * jejak migrasi laporan lama.
 *
 * @property int $id
 * @property int $reporter_user_id
 * @property int $reported_user_id
 * @property string $category
 * @property string $chronology
 * @property ReportStatus $status
 * @property array<string, mixed>|null $context
 * @property int|null $legacy_report_id
 * @property int|null $closed_by
 * @property string|null $closure_note
 * @property bool $migrated_from_legacy
 */
#[Fillable([
    'reporter_user_id',
    'reported_user_id',
    'category',
    'chronology',
    'status',
    'context',
    'legacy_report_id',
    'closed_by',
    'closure_note',
    'migrated_from_legacy',
])]
class Report extends Model
{
    protected $table = 'reports';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ReportStatus::class,
            'context' => 'array',
            'migrated_from_legacy' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_user_id', 'id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reported(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_user_id', 'id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by', 'id')->withTrashed();
    }

    /**
     * @return HasMany<ReportHistory, $this>
     */
    public function histories(): HasMany
    {
        return $this->hasMany(ReportHistory::class)->orderBy('created_at')->orderBy('id');
    }

    /**
     * @return HasMany<ReportEvidence, $this>
     */
    public function evidences(): HasMany
    {
        return $this->hasMany(ReportEvidence::class)->orderBy('id');
    }

    /**
     * @param  Builder<Report>  $query
     * @return Builder<Report>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', ReportStatus::activeValues());
    }
}
