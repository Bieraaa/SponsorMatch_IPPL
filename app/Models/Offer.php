<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Penawaran sponsor terhadap proposal (tabel `offer`).
 *
 * `status`:
 *   pending  → penawaran baru, belum direspons EO
 *   accepted → disetujui (proposal menjadi deal)
 *   rejected → ditolak (disertakan `rejectReason`)
 *   counter  → sponsor countering (perlu revisi EO)
 *
 * @property int $idOffer
 * @property int $idTracking
 * @property int $from_user_id
 * @property int|null $parent_offer_id
 * @property string|null $origin
 * @property string $support_type
 * @property int|null $amount
 * @property string|null $description
 * @property string|null $benefits
 * @property string $status
 * @property string|null $rejectReason
 */
#[Fillable([
    'idTracking',
    'from_user_id',
    'parent_offer_id',
    'origin',
    'support_type',
    'amount',
    'description',
    'benefits',
    'status',
    'rejectReason',
])]
class Offer extends Model
{
    protected $table = 'offer';

    protected $primaryKey = 'idOffer';

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = 'updateAt';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'createdAt' => 'datetime',
            'updateAt' => 'datetime',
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
     * Pengirim penawaran (biasanya akun sponsor).
     *
     * @return BelongsTo<User, $this>
     */
    public function fromUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id', 'id')->withTrashed();
    }

    /**
     * Penawaran induk (null bila ini penawaran awal).
     *
     * @return BelongsTo<Offer, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_offer_id', 'idOffer');
    }

    /**
     * Balasan/counter yang mengacu pada penawaran ini.
     *
     * @return HasMany<Offer, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_offer_id', 'idOffer');
    }

    /**
     * Rangkaian yang menjadi target penawaran ini. Kosong berarti penawaran
     * ditujukan ke proposal induk (termasuk baris lama sebelum Tahap 5).
     *
     * @return BelongsToMany<ProposalEvent, $this>
     */
    public function events(): BelongsToMany
    {
        return $this->belongsToMany(
            ProposalEvent::class,
            'offer_events',
            'offer_id',
            'event_id',
        )->orderBy('proposal_events.sort_order')->orderBy('proposal_events.id');
    }
}
