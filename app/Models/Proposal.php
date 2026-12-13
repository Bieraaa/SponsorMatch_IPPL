<?php

namespace App\Models;

use App\Services\ProposalService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Carbon;

/**
 * Proposal sponsorship (tabel `proposal`, rancangan ERD).
 *
 * Satu proposal dibuat oleh SATU Event Organizer (`idUser`) dan dimiliki
 * oleh satu kategori event (`idKategori`). Setelah dikirim, proposal bisa
 * menyentuh banyak sponsor; hubungan itu dicatat di tabel
 * `trackingpipeline` (satu baris = satu proposal ke satu perusahaan).
 *
 * Relasi:
 *  - `user`     : pemilik proposal (Event Organizer)
 *  - `kategori` : kategori event
 *  - `trackings`: jejak pengiriman ke sponsor (satu proposal bisa > 1)
 *  - `viewLogs` : sponsor yang membuka proposal
 *  - `offers`   : seluruh penawaran sponsor atas proposal ini
 *
 * @property int $idProposal
 * @property int $idUser
 * @property int $idKategori
 * @property string $title
 * @property string|null $tema
 * @property string $desctiption
 * @property string $target_audience
 * @property string $location
 * @property string $needType
 * @property int $budgetMin
 * @property int $budgetMax
 * @property string $benefits
 * @property string $file_path
 * @property string $status
 * @property Carbon $start_date
 * @property Carbon $end_date
 * @property Carbon|null $createdAt
 * @property Carbon|null $updateAt
 * @property string $data_origin Penanda internal `real`/`dummy`; tidak dikirim ke UI.
 */
#[Fillable([
    'idUser',
    'idKategori',
    'title',
    'tema',
    'desctiption',
    'target_audience',
    'location',
    'needType',
    'budgetMin',
    'budgetMax',
    'benefits',
    'file_path',
    'status',
    'start_date',
    'end_date',
])]
#[Hidden(['data_origin'])]
class Proposal extends Model
{
    protected $table = 'proposal';

    protected $primaryKey = 'idProposal';

    /** ERD memakai nama kolom `createdAt` / `updateAt`. */
    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = 'updateAt';

    /**
     * Proposal yang sudah dihapus pemiliknya tidak boleh muncul lagi di
     * daftar, dashboard, rekomendasi, maupun grafik. Penghapusan mengisi
     * `deleteAt` (bukan menghapus baris) supaya data historis tetap utuh.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('active', function (Builder $query): void {
            $query->whereNull('proposal.deleteAt');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'budgetMin' => 'integer',
            'budgetMax' => 'integer',
            'createdAt' => 'datetime',
            'updateAt' => 'datetime',
        ];
    }

    /**
     * Proposal yang tanggal eventnya BELUM lewat (termasuk hari terakhir).
     *
     * Dipakai untuk menyaring rekomendasi: event yang sudah selesai tidak
     * relevan lagi ditawarkan ke perusahaan. Proposal tanpa `end_date`
     * dianggap belum berakhir karena tidak ada tanggal yang bisa dinilai.
     *
     * @param  Builder<Proposal>  $query
     * @return Builder<Proposal>
     */
    public function scopeNotEnded(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            $query->whereNull('proposal.end_date')
                ->orWhereDate('proposal.end_date', '>=', now()->toDateString());
        });
    }

    /**
     * Apakah tanggal event proposal sudah lewat?
     *
     * Batasnya akhir hari `end_date`, sama dengan
     * {@see ProposalService::eventEnded()}: pada hari terakhir
     * event proposal masih dianggap berjalan.
     */
    public function hasEnded(): bool
    {
        return $this->end_date->copy()->endOfDay()->isPast();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'idUser', 'id')->withTrashed();
    }

    /**
     * @return BelongsTo<Kategori, $this>
     */
    public function kategori(): BelongsTo
    {
        return $this->belongsTo(Kategori::class, 'idKategori', 'idKategori');
    }

    /**
     * Jejak proposal yang sudah dikirim ke sponsor.
     *
     * @return HasMany<TrackingPipeline, $this>
     */
    public function trackings(): HasMany
    {
        return $this->hasMany(TrackingPipeline::class, 'idProposal', 'idProposal');
    }

    /**
     * Rangkaian acara proposal (opsional, tanpa token).
     *
     * @return HasMany<ProposalEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(ProposalEvent::class, 'proposal_id', 'idProposal')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /**
     * @return HasMany<ProposalViewLog, $this>
     */
    public function viewLogs(): HasMany
    {
        return $this->hasMany(ProposalViewLog::class, 'idProposal', 'idProposal');
    }

    /**
     * Semua penawaran sponsor atas proposal ini (melalui trackingpipeline).
     *
     * @return HasManyThrough<Offer, TrackingPipeline, $this>
     */
    public function offers(): HasManyThrough
    {
        return $this->hasManyThrough(
            Offer::class,
            TrackingPipeline::class,
            'idProposal',
            'idTracking',
            'idProposal',
            'idTracking',
        );
    }

    /**
     * Proposal yang sudah masuk kolaborasi atau memiliki penawaran diterima
     * dikunci: rangkaian acaranya tidak boleh lagi diubah EO.
     */
    public function isLockedForEditing(): bool
    {
        return $this->trackings()
            ->where(function (Builder $query): void {
                $query->whereIn('stage', ['deal', 'waiting_report', 'done'])
                    ->orWhereHas('offers', fn (Builder $offers) => $offers->where('status', 'accepted'));
            })
            ->exists();
    }
}
