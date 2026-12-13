<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Hasil matching AI untuk satu proposal dan satu perusahaan (tabel `matches`).
 *
 * Nama kelas sengaja BUKAN `Match` karena `match` adalah kata kunci PHP.
 *
 * Satu baris mewakili satu rekomendasi. `company_user_id` memastikan satu
 * perusahaan hanya muncul sekali untuk satu proposal, sedangkan
 * `idCampaign` menyimpan campaign paling relevan (boleh NULL untuk
 * rekomendasi berbasis profil).
 *
 * @property int $idMatches
 * @property int $idProposal
 * @property int|null $idCampaign
 * @property int $company_user_id
 * @property int $score
 * @property string|null $reason
 * @property array<int, string>|null $factors
 * @property string $source
 * @property string $direction
 * @property string|null $input_hash
 * @property Carbon|null $recomputed_at
 * @property array<int, array<string, mixed>>|null $event_scores
 * @property string|null $partial_sponsorship
 * @property string|null $slot_label
 * @property int|null $ai_relevance
 * @property float|null $ai_confidence
 * @property int|null $ai_bonus
 * @property int|null $ai_final_score
 * @property string|null $ai_reason
 * @property array<int, string>|null $ai_opportunities
 * @property string|null $ai_model
 * @property string|null $ai_prompt_version
 * @property string|null $ai_input_hash
 * @property string|null $ai_status
 * @property string|null $ai_error
 * @property Carbon|null $ai_generated_at
 * @property Carbon|null $ai_next_retry_at
 * @property string|null $ai_data_policy
 * @property bool $ai_cross_category
 * @property bool $ai_exploration
 * @property int|null $ai_list_position
 */
#[Fillable([
    'idProposal',
    'idCampaign',
    'company_user_id',
    'score',
    'reason',
    'factors',
    'source',
    'direction',
    'input_hash',
    'recomputed_at',
    'event_scores',
    'partial_sponsorship',
    'slot_label',
    'generateAt',
    'notifiedAt',
    'ai_relevance',
    'ai_confidence',
    'ai_bonus',
    'ai_final_score',
    'ai_reason',
    'ai_opportunities',
    'ai_model',
    'ai_prompt_version',
    'ai_input_hash',
    'ai_status',
    'ai_error',
    'ai_generated_at',
    'ai_next_retry_at',
    'ai_data_policy',
    'ai_cross_category',
    'ai_exploration',
    'ai_list_position',
])]
class SponsorMatch extends Model
{
    protected $table = 'matches';

    protected $primaryKey = 'idMatches';

    /** Arah rekomendasi: EO → perusahaan. */
    public const DIRECTION_EO_TO_COMPANY = 'eo_to_company';

    /** Arah rekomendasi: perusahaan → proposal EO. */
    public const DIRECTION_COMPANY_TO_EO = 'company_to_eo';

    /** Penanda khusus pada `ai_model` untuk balasan sintetis `--stub`. */
    public const STUB_MODEL = 'stub';

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'score' => 'integer',
            'company_user_id' => 'integer',
            'factors' => 'array',
            'recomputed_at' => 'datetime',
            'event_scores' => 'array',
            'generateAt' => 'datetime',
            'notifiedAt' => 'datetime',
            'ai_confidence' => 'float',
            'ai_bonus' => 'integer',
            'ai_final_score' => 'integer',
            'ai_relevance' => 'integer',
            'ai_opportunities' => 'array',
            'ai_generated_at' => 'datetime',
            'ai_next_retry_at' => 'datetime',
            'ai_cross_category' => 'boolean',
            'ai_exploration' => 'boolean',
            'ai_list_position' => 'integer',
        ];
    }

    /**
     * Baris dari sebelum Tahap 4 memakai skor/alasan lama. UI harus
     * menyembunyikan penjelasannya sampai baris dihitung ulang.
     */
    public function isLegacy(): bool
    {
        return $this->recomputed_at === null;
    }

    /**
     * Apakah baris AI ini dihasilkan dari mode `--stub` (bukan Gemini sungguhan).
     */
    public function isStubAi(): bool
    {
        return strtolower((string) $this->ai_model) === self::STUB_MODEL;
    }

    /**
     * Apakah hasil AI pada baris ini layak dipakai untuk peringkat, slot
     * eksplorasi, dan label UI pada environment saat ini.
     *
     * Baris `ai_model = 'stub'` TIDAK pernah dipakai di luar `APP_ENV=testing`.
     */
    public function hasUsableAiResult(): bool
    {
        if (! in_array((string) $this->ai_status, ['ok', 'stale'], true)) {
            return false;
        }

        if ($this->ai_final_score === null) {
            return false;
        }

        if ($this->isStubAi() && ! app()->environment('testing')) {
            return false;
        }

        return true;
    }

    /**
     * Data penjelasan yang aman untuk baris lama: alasan/skor per rangkaian
     * dari Gemini TIDAK dikirim ke UI sampai baris dihitung ulang.
     *
     * @return array<string, mixed>
     */
    public function maskedExplanation(): array
    {
        return [
            'reason' => null,
            'factors' => [],
            'data_less' => [],
            'explanation' => [
                'pros' => [],
                'cons' => [],
                'data_less' => [],
                'events' => [],
                'partial' => null,
            ],
            'event_scores' => [],
            'partial_sponsorship' => null,
            'legacy_explanation' => true,
        ];
    }

    /**
     * @return BelongsTo<Proposal, $this>
     */
    public function proposal(): BelongsTo
    {
        return $this->belongsTo(Proposal::class, 'idProposal', 'idProposal');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(User::class, 'company_user_id', 'id');
    }

    /**
     * @return BelongsTo<Campaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class, 'idCampaign', 'idCampaign');
    }
}
