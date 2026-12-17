<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Campaign sponsorship milik perusahaan (tabel `campaign`).
 *
 * Campaign adalah penawaran/kebutuhan sponsorship yang dibuat perusahaan.
 * Campaign bersifat OPSIONAL: perusahaan tetap bisa muncul di rekomendasi
 * EO hanya dengan profil perusahaan.
 *
 * Status tersimpan: `draft`, `active`, `paused`, `close`. Nilai `close`
 * dipertahankan demi data lama dan ditampilkan sebagai "Selesai". Campaign
 * `active` yang sudah melewati `periodEnd` juga DIBACA sebagai `ended`
 * tanpa scheduler (lihat `effectiveStatus()`).
 *
 * CATATAN KOLOM
 * -------------
 * `file_path` adalah kolon lama yang DIPAKAI ULANG sebagai berkas BRIEF
 * campaign (dokumen penjelas kebutuhan sponsorship). Kolom ini menjadi
 * sumber ekstraksi campaign; `banner_path` tetap terpisah untuk gambar
 * banner. Form menyebut berkas ini `brief_document` tetapi yang tersimpan
 * di database adalah `file_path`.
 *
 * @property int $idCampaign
 * @property int $idUser
 * @property int $idKategori
 * @property string $title
 * @property string $description
 * @property string|null $purpose
 * @property string|null $benefits
 * @property string|null $target_audience
 * @property int $budgetMin
 * @property int $budgetMax
 * @property int|null $total_budget
 * @property array<int, string>|null $objectives
 * @property array<int, string>|null $event_categories
 * @property array<int, string>|null $regions
 * @property string|null $desired_benefits
 * @property string|null $exclusions
 * @property string $supportType
 * @property int $estimatedParticipant
 * @property Carbon $periodStart
 * @property Carbon $periodEnd
 * @property string $file_path berkas brief campaign (dulunya kolom dokumen umum)
 * @property string|null $banner_path
 * @property string $status
 * @property Carbon|null $deleteAt
 * @property string $data_origin Penanda internal `real`/`dummy`; tidak dikirim ke UI.
 */
#[Fillable([
    'idUser',
    'idKategori',
    'title',
    'description',
    'purpose',
    'objectives',
    'target_audience',
    'event_categories',
    'budgetMin',
    'budgetMax',
    'total_budget',
    'regions',
    'desired_benefits',
    'exclusions',
    'supportType',
    'benefits',
    'estimatedParticipant',
    'periodStart',
    'periodEnd',
    'file_path',
    'banner_path',
    'status',
    'deleteAt',
])]
#[Hidden(['data_origin'])]
class Campaign extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_CLOSED = 'close';

    public const STATUS_ENDED = 'ended';

    /** @var array<int, string> */
    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_ACTIVE,
        self::STATUS_PAUSED,
        self::STATUS_CLOSED,
    ];

    /** Tujuan yang diizinkan (dapat dipilih lebih dari satu). */
    public const OBJECTIVES = [
        'brand_awareness' => 'Brand awareness',
        'lead_generation' => 'Lead generation',
        'penjualan' => 'Penjualan / sampling produk',
        'csr' => 'CSR',
        'employer_branding' => 'Employer branding',
        'edukasi_pasar' => 'Edukasi pasar',
    ];

    protected $table = 'campaign';

    protected $primaryKey = 'idCampaign';

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = 'updateAt';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'budgetMin' => 'integer',
            'budgetMax' => 'integer',
            'total_budget' => 'integer',
            'objectives' => 'array',
            'event_categories' => 'array',
            'regions' => 'array',
            'estimatedParticipant' => 'integer',
            'periodStart' => 'date',
            'periodEnd' => 'date',
            'deleteAt' => 'datetime',
            'createdAt' => 'datetime',
            'updateAt' => 'datetime',
        ];
    }

    /**
     * Campaign yang belum dihapus/berakhir secara manual.
     */
    public function scopeVisible(Builder $query): Builder
    {
        return $query->whereNull('deleteAt');
    }

    /**
     * Campaign yang benar-benar aktif sebagai peluang sponsorship:
     * status `active`, belum dihapus, dan `periodEnd` belum lewat.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query
            ->where('status', self::STATUS_ACTIVE)
            ->whereNull('deleteAt')
            ->whereDate('periodEnd', '>=', now()->toDateString());
    }

    /**
     * Status yang DIBACA pengguna, tanpa mengubah data tersimpan.
     *
     * `close` tetap dipertahankan di database tetapi dilaporkan `ended`,
     * begitu pula campaign non-draft (`active`/`paused`) yang sudah melewati
     * `periodEnd`.
     */
    public function effectiveStatus(): string
    {
        if (
            $this->status === self::STATUS_CLOSED
            || ($this->status !== self::STATUS_DRAFT && $this->hasEnded())
        ) {
            return self::STATUS_ENDED;
        }

        return $this->status;
    }

    /**
     * Ringkas angka statistik campaign perusahaan secara terpusat.
     *
     * Status `paused` yang belum berakhir dihitung ke `inactive` (Draft / Nonaktif)
     * agar tidak ada campaign yang tercecer di luar kartu statistik, sementara
     * campaign `close` atau melewati `periodEnd` dihitung ke `ended` (Campaign Selesai).
     *
     * @param  iterable<int, self>  $campaigns
     * @return array<string, int>
     */
    public static function summarizeStats(iterable $campaigns, int $proposalCount): array
    {
        $total = 0;
        $active = 0;
        $draft = 0;
        $paused = 0;
        $ended = 0;

        foreach ($campaigns as $campaign) {
            $total++;

            match ($campaign->effectiveStatus()) {
                self::STATUS_ACTIVE => $active++,
                self::STATUS_DRAFT => $draft++,
                self::STATUS_PAUSED => $paused++,
                self::STATUS_ENDED => $ended++,
                default => $draft++,
            };
        }

        return [
            'total' => $total,
            'active' => $active,
            'draft' => $draft,
            'paused' => $paused,
            'inactive' => $draft + $paused,
            'ended' => $ended,
            // Kompatibilitas dengan UI/tes lama.
            'closed' => $ended,
            'proposals' => $proposalCount,
        ];
    }

    /**
     * Label UI. `close`/kedaluwarsa sengaja ditampilkan sebagai "Selesai".
     */
    public function statusLabel(): string
    {
        return match ($this->effectiveStatus()) {
            self::STATUS_ACTIVE => 'Aktif',
            self::STATUS_PAUSED => 'Dijeda',
            self::STATUS_ENDED => 'Selesai',
            default => 'Draft',
        };
    }

    public function hasEnded(): bool
    {
        return $this->periodEnd !== null
            && $this->periodEnd->copy()->endOfDay()->isPast();
    }

    /**
     * Apakah campaign ini masih dianggap aktif pada hari ini.
     */
    public function isActive(): bool
    {
        return $this->effectiveStatus() === self::STATUS_ACTIVE
            && $this->deleteAt === null;
    }

    /**
     * URL publik banner campaign (null bila belum diunggah).
     */
    public function bannerUrl(): ?string
    {
        if (blank($this->banner_path)) {
            return null;
        }

        if (str_starts_with((string) $this->banner_path, 'http://')
            || str_starts_with((string) $this->banner_path, 'https://')) {
            return $this->banner_path;
        }

        return Storage::disk('public')->url($this->banner_path);
    }

    /**
     * Nama berkas brief (kolom lama `file_path` dipakai ulang sebagai
     * sumber ekstraksi; `banner_path` tetap terpisah).
     */
    public function briefDocumentName(): ?string
    {
        return filled($this->file_path) ? basename((string) $this->file_path) : null;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'idUser', 'id');
    }

    /**
     * @return BelongsTo<Kategori, $this>
     */
    public function kategori(): BelongsTo
    {
        return $this->belongsTo(Kategori::class, 'idKategori', 'idKategori');
    }

    /**
     * @return HasMany<TrackingPipeline, $this>
     */
    public function trackings(): HasMany
    {
        return $this->hasMany(TrackingPipeline::class, 'idCampaign', 'idCampaign');
    }

    /**
     * Campaign yang sudah memiliki kerja sama atau penawaran yang diterima
     * tidak dapat dihapus agar riwayat kolaborasi tetap terjaga.
     */
    public function hasCollaboration(): bool
    {
        return $this->trackings()
            ->where(function (Builder $query): void {
                $query->whereIn('stage', ['deal', 'waiting_report', 'done'])
                    ->orWhereHas('offers', fn (Builder $offers) => $offers->where('status', 'accepted'));
            })
            ->exists();
    }
}
