<?php

namespace App\Enums;

/**
 * Peran pengguna SponsorMatch.
 *
 * Ada dua peran publik, sesuai alur "Role Pick" saat pendaftaran:
 *   - EventOrganizer : pihak yang punya event dan mencari sponsor
 *   - Perusahaan     : pihak yang memberi sponsorship
 *
 * Satu peran internal:
 *   - Admin          : memverifikasi akun dan memoderasi laporan. Akun admin
 *                      HANYA dibuat lewat seeder, tidak pernah lewat
 *                      registrasi publik.
 *
 * Nilai yang disimpan di database sengaja PENDEK ('eo', 'sponsor'):
 *   - aman dipakai sebagai kunci di kode & query
 *   - tidak ada spasi/kapitalisasi yang rawan salah ketik
 *
 * Sedangkan LABEL (untuk tampilan ke pengguna) memakai istilah Indonesia
 * sesuai desain Figma: "Event Organizer" dan "Perusahaan".
 *
 * Karena kolom `users.role` berupa ENUM, nilai asing otomatis ditolak
 * database — mencegah user tanpa peran yang valid.
 */
enum UserRole: string
{
    case EventOrganizer = 'eo';
    case Perusahaan = 'sponsor';
    case Admin = 'admin';

    /**
     * Label untuk ditampilkan ke pengguna (sesuai Figma).
     */
    public function label(): string
    {
        return match ($this) {
            self::EventOrganizer => 'Event Organizer',
            self::Perusahaan => 'Perusahaan',
            self::Admin => 'Admin',
        };
    }

    /**
     * Nilai-nilai yang sah, berguna untuk aturan validasi internal.
     *
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Nilai yang boleh dikirim dari formulir registrasi publik.
     *
     * Admin SENGAJA tidak termasuk: satu-satunya jalan membuat admin adalah
     * seeder. Jangan memakai `values()` di validasi registrasi karena akan
     * membuka celah pendaftaran admin.
     *
     * @return array<int, string>
     */
    public static function registrableValues(): array
    {
        return [self::EventOrganizer->value, self::Perusahaan->value];
    }
}
