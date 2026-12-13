<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Filter lanjutan tersimpan milik akun Premium (KF-3.4, tabel `saved_filters`).
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string $context
 * @property array<string, mixed> $filters
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['user_id', 'name', 'context', 'filters'])]
class SavedFilter extends Model
{
    public const CONTEXT_RECOMMENDATIONS_EO = 'recommendations_eo';

    public const CONTEXT_RECOMMENDATIONS_COMPANY = 'recommendations_company';

    public const CONTEXT_SEARCH = 'search';

    public const MAX_PER_USER = 10;

    /** @var array<int, string> */
    public const CONTEXTS = [
        self::CONTEXT_RECOMMENDATIONS_EO,
        self::CONTEXT_RECOMMENDATIONS_COMPANY,
        self::CONTEXT_SEARCH,
    ];

    protected $table = 'saved_filters';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'filters' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }
}
