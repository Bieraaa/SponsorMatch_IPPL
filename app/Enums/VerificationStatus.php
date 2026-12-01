<?php

namespace App\Enums;

/**
 * Status verifikasi identitas akun.
 *
 * Dipisahkan dari status akun (`AccountStatus`). Suspensi atau pemblokiran
 * tidak mengubah status verifikasi.
 */
enum VerificationStatus: string
{
    case Unsubmitted = 'unsubmitted';
    case Pending = 'pending';
    case Revision = 'revision';
    case Verified = 'verified';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Unsubmitted => 'Belum mengajukan',
            self::Pending => 'Menunggu verifikasi',
            self::Revision => 'Perlu revisi',
            self::Verified => 'Terverifikasi',
            self::Rejected => 'Ditolak',
        };
    }

    /**
     * Status yang masih boleh mengubah field identitas secara langsung.
     *
     * `pending` sengaja TIDAK termasuk: pengajuan yang sedang diperiksa
     * harus stabil agar admin memeriksa data yang sama dengan yang dikirim.
     *
     * @return array<int, self>
     */
    public static function editableIdentityStatuses(): array
    {
        return [self::Unsubmitted, self::Revision, self::Rejected];
    }

    public function canEditIdentityDirectly(): bool
    {
        return in_array($this, self::editableIdentityStatuses(), true);
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
