<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'type',
    'number_encrypted',
    'number_hash',
    'unique_hash',
    'verified_at',
])]
class IdentityNumber extends Model
{
    public const TYPE_NIB = 'nib';

    public const TYPE_NPWP = 'npwp';

    public const TYPE_NIK = 'nik';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number_encrypted' => 'encrypted',
            'verified_at' => 'datetime',
        ];
    }

    public static function normalize(string $value): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $value) ?? $value);
    }

    public static function hashFor(string $value): string
    {
        $normalized = self::normalize($value);
        $key = (string) config('verification.identity_hash_key', '');

        if ($key === '') {
            if (app()->environment('testing')) {
                $key = (string) config('app.key', '');
            } else {
                throw new \RuntimeException('IDENTITY_HASH_KEY wajib dikonfigurasi di luar environment testing.');
            }
        }

        return hash_hmac('sha256', $normalized, $key);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }
}
