<?php

namespace Database\Seeders;

use App\Enums\AccountStatus;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Membuat akun admin SponsorMatch.
 *
 * Admin TIDAK PERNAH dibuat lewat registrasi publik. Jalankan seeder ini
 * secara manual setelah mengisi env:
 *
 *   ADMIN_NAME="Admin SponsorMatch"
 *   ADMIN_EMAIL=admin@sponsormatch.id
 *   ADMIN_PASSWORD=...
 *
 * Nilai dibaca lewat `config('admin.seed.*')` (lihat config/admin.php) agar
 * seeder tetap bekerja setelah `config:cache`. Tidak ada nilai default untuk
 * email/password: seeder GAGAL bila kosong.
 */
class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $name = trim((string) config('admin.seed.name', ''));
        $email = trim((string) config('admin.seed.email', ''));
        $password = (string) config('admin.seed.password', '');

        if ($name === '' || $email === '' || $password === '') {
            throw new RuntimeException(
                'ADMIN_NAME, ADMIN_EMAIL, dan ADMIN_PASSWORD wajib diisi. '
                .'AdminSeeder tidak memakai nilai default demi keamanan.'
            );
        }

        $existing = User::withTrashed()->where('email', $email)->first();

        if ($existing !== null && ! $existing->isAdmin()) {
            throw new RuntimeException(
                "Email {$email} sudah dipakai akun non-admin. Gunakan email lain untuk admin."
            );
        }

        $user = $existing ?? new User;

        if ($existing?->trashed()) {
            $user->restore();
        }

        $user->forceFill([
            'name' => $name,
            'email' => $email,
            // Password di-hash cast `hashed` pada model User.
            'password' => $password,
            'role' => UserRole::Admin,
            'verification_status' => VerificationStatus::Verified,
            'account_status' => AccountStatus::Active,
            'isActive' => true,
            'email_verified_at' => $user->email_verified_at ?? now(),
            'remember_token' => null,
        ])->save();

        $this->command?->info("Admin {$email} siap digunakan.");
    }
}
