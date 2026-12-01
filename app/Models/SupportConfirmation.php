<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Konfirmasi bentuk bantuan sponsor (tabel `support_confirmations`).
 *
 * @property int $idSupportConfirmation
 * @property int $idTracking
 * @property string $support_type
 * @property int|null $amount
 * @property string|null $item_name
 * @property string|null $service_form
 * @property string|null $notes
 * @property array<int, int>|null $event_ids
 * @property string|null $proof_path
 * @property string|null $proof_label
 * @property Carbon|null $proof_uploaded_at
 * @property int|null $confirmed_by
 * @property Carbon|null $createdAt
 * @property Carbon|null $updatedAt
 */
#[Fillable([
    'idTracking',
    'support_type',
    'amount',
    'item_name',
    'service_form',
    'notes',
    'event_ids',
    'proof_path',
    'proof_label',
    'proof_uploaded_at',
    'confirmed_by',
])]
class SupportConfirmation extends Model
{
    protected $table = 'support_confirmations';

    protected $primaryKey = 'idSupportConfirmation';

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = 'updatedAt';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'event_ids' => 'array',
            'proof_uploaded_at' => 'datetime',
            'createdAt' => 'datetime',
            'updatedAt' => 'datetime',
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
     * Akun perusahaan yang mengonfirmasi bantuan.
     *
     * @return BelongsTo<User, $this>
     */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by', 'id');
    }

    /**
     * Label ringkas bentuk bantuan untuk ditampilkan di UI.
     */
    public function summary(): string
    {
        return match ($this->support_type) {
            'Dana' => 'Dana'.($this->amount ? ' Rp'.number_format($this->amount, 0, ',', '.') : ''),
            'Barang' => 'Barang'.($this->item_name ? ': '.$this->item_name : ''),
            'Jasa' => 'Jasa'.($this->service_form ? ': '.$this->service_form : ''),
            default => (string) $this->support_type,
        };
    }
}
