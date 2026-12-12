<?php

namespace App\Enums;

/**
 * Status laporan akun (tabel `reports`).
 *
 * Alur: submitted → under_review → resolved/rejected, dan laporan yang
 * ditutup dapat dibuka kembali menjadi under_review oleh admin.
 */
enum ReportStatus: string
{
    case Submitted = 'submitted';
    case UnderReview = 'under_review';
    case Resolved = 'resolved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Submitted => 'Dikirim',
            self::UnderReview => 'Sedang diperiksa',
            self::Resolved => 'Selesai dengan tindakan',
            self::Rejected => 'Ditutup tanpa tindakan',
        };
    }

    public function isClosed(): bool
    {
        return in_array($this, [self::Resolved, self::Rejected], true);
    }

    /**
     * Status yang dihitung sebagai laporan aktif (belum ditutup).
     *
     * @return array<int, string>
     */
    public static function activeValues(): array
    {
        return [self::Submitted->value, self::UnderReview->value];
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
