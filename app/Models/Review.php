<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Ulasan antar pengguna setelah kerja sama (tabel `riviews`).
 *
 * Satu baris menghubungkan tracking pipeline dengan dua akun: pengirim
 * ulasan (`from_user_id`) dan akun yang dinilai (`to_user_id`).
 *
 * Nama tabel/kolom mengikuti ERD apa adanya, termasuk `riviews` dan
 * `idRiviews` yang sengaja tidak diubah agar cocok dengan database MySQL.
 *
 * @property int $idRiviews
 * @property int $idTracking
 * @property int $from_user_id
 * @property int $to_user_id
 * @property int $rating
 * @property string|null $comment
 * @property Carbon $createdAt
 * @property Carbon|null $updateAt
 */
#[Fillable([
    'idTracking',
    'from_user_id',
    'to_user_id',
    'rating',
    'comment',
])]
class Review extends Model
{
    protected $table = 'riviews';

    protected $primaryKey = 'idRiviews';

    public const CREATED_AT = 'createdAt';

    public const UPDATED_AT = 'updateAt';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'createdAt' => 'datetime',
            'updateAt' => 'datetime',
        ];
    }

    /**
     * Jaga `users.rating` tetap sama dengan rata-rata ulasan yang tersimpan.
     *
     * Rating pada tabel user adalah nilai cache yang dipakai pencarian dan
     * pengurutan. Tanpa sinkronisasi ini, ulasan baru bisa tampil di profil
     * sementara angka rating di header masih memakai nilai lama.
     */
    protected static function booted(): void
    {
        static::saved(function (Review $review): void {
            static::syncRatingForUsers([(int) $review->to_user_id]);
        });

        static::deleted(function (Review $review): void {
            static::syncRatingForUsers([(int) $review->to_user_id]);
        });
    }

    /**
     * Hitung ulang rating untuk satu atau beberapa akun.
     *
     * @param  array<int, int>  $userIds
     */
    public static function syncRatingForUsers(array $userIds): void
    {
        foreach (array_unique(array_filter($userIds)) as $userId) {
            $average = static::query()
                ->where('to_user_id', $userId)
                ->avg('rating');

            User::query()
                ->whereKey($userId)
                ->update([
                    'rating' => $average === null
                        ? null
                        : round((float) $average, 1),
                ]);
        }
    }

    /**
     * @return BelongsTo<TrackingPipeline, $this>
     */
    public function tracking(): BelongsTo
    {
        return $this->belongsTo(TrackingPipeline::class, 'idTracking', 'idTracking');
    }

    /**
     * Akun yang menulis ulasan.
     *
     * @return BelongsTo<User, $this>
     */
    public function fromUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id', 'id')->withTrashed();
    }

    /**
     * Akun yang menerima ulasan.
     *
     * @return BelongsTo<User, $this>
     */
    public function toUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id', 'id')->withTrashed();
    }
}
