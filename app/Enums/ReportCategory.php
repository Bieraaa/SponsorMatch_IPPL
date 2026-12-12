<?php

namespace App\Enums;

/**
 * Kategori laporan akun yang tetap (tidak bebas diisi pelapor).
 *
 * Nilai disimpan apa adanya di `reports.category`. Pelapor memilih salah
 * satu; "Lainnya" juga dipakai oleh migrasi laporan lama.
 */
enum ReportCategory: string
{
    case Fraud = 'Dugaan penipuan';
    case BrokenAgreement = 'Mengingkari kesepakatan yang dibuat melalui platform';
    case FakeInformation = 'Informasi atau dokumen palsu';
    case PlatformAbuse = 'Penyalahgunaan platform';
    case Misconduct = 'Perilaku tidak pantas';
    case Other = 'Lainnya';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (self $case): array => ['value' => $case->value, 'label' => $case->value],
            self::cases(),
        );
    }
}
