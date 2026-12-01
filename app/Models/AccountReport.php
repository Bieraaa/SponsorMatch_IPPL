<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Laporan akun yang dikirim dari profil publik.
 *
 * Status awal `pending`. Nantinya role admin dapat menindaklanjuti
 * (mis. `reviewed`/`resolved`), jadi tabel ini sengaja tidak terikat
 * pada tabel admin mana pun.
 *
 * @property int $idReport
 * @property int $reporter_user_id
 * @property int $reported_user_id
 * @property string $reason
 * @property string|null $description
 * @property string $status
 * @property Carbon $createdAt
 * @property Carbon $updateAt
 */
#[Fillable([
    'reporter_user_id',
    'reported_user_id',
    'reason',
    'description',
    'status',
])]
class AccountReport extends Model
{
    protected $table = 'account_reports';

    protected $primaryKey = 'idReport';

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = 'updateAt';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'createdAt' => 'datetime',
            'updateAt' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_user_id', 'id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reported(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_user_id', 'id');
    }
}
