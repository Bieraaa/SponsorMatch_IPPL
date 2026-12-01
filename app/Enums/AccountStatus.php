<?php

namespace App\Enums;

/**
 * Status efektif akun.
 *
 * `users.account_status` adalah satu-satunya sumber kebenaran. Kolom lama
 * `users.isActive` hanya turunan (`true` saat status `active`) dan tidak
 * boleh diubah sendiri tanpa melewati `AccountStatusService`.
 */
enum AccountStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
    case Banned = 'banned';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Aktif',
            self::Suspended => 'Ditangguhkan sementara',
            self::Banned => 'Diblokir',
        };
    }

    public function allowsMainFeatures(): bool
    {
        return $this === self::Active;
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
