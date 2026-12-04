<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * Satu rangkaian acara di dalam proposal (opening, lomba, talkshow, dst.).
 *
 * Proposal tanpa rangkaian tetap valid; tabel ini hanya dipakai bila EO
 * memilih memecah acara induk. Baris yang ikut terhapus memakai `deleteAt`
 * supaya mengikuti pola soft delete proposal.
 *
 * @property int $id
 * @property int $proposal_id
 * @property string $title
 * @property string|null $type
 * @property string|null $description
 * @property string|null $target
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property int|null $expected_participants
 * @property int|null $budget_needed
 * @property int $sort_order
 */
#[Fillable([
    'proposal_id',
    'title',
    'type',
    'description',
    'target',
    'starts_at',
    'ends_at',
    'location',
    'expected_participants',
    'budget_needed',
    'sponsor_benefits',
    'sort_order',
    'deleteAt',
])]
class ProposalEvent extends Model
{
    public const TYPES = [
        'opening',
        'kompetisi',
        'seminar/talkshow',
        'pameran/bazar',
        'hiburan',
        'workshop',
        'penutupan',
        'lainnya',
    ];

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = 'updateAt';

    protected $table = 'proposal_events';

    /**
     * Rangkaian yang ikut terhapus tidak boleh muncul di form/detail.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('active', function (Builder $query): void {
            $query->whereNull('proposal_events.deleteAt');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'date',
            'ends_at' => 'date',
            'expected_participants' => 'integer',
            'budget_needed' => 'integer',
            'sort_order' => 'integer',
            'createdAt' => 'datetime',
            'updateAt' => 'datetime',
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
     * Penawaran yang menyasar rangkaian ini.
     *
     * @return BelongsToMany<Offer, $this>
     */
    public function offers(): BelongsToMany
    {
        return $this->belongsToMany(
            Offer::class,
            'offer_events',
            'event_id',
            'offer_id',
        )->orderBy('offer.createdAt')->orderBy('offer.idOffer');
    }
}
