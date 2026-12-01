<?php

use App\Enums\AccountStatus;
use App\Enums\VerificationStatus;
use App\Models\AccountSanction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tahap 2 — status verifikasi, status akun, sanksi, dan role admin.
 *
 * Prinsip:
 *   - `users.account_status` menjadi sumber kebenaran.
 *   - `users.isActive` hanya turunan (true saat status `active`).
 *   - Akun lama tidak boleh "hilang" hanya karena kolom baru ditambahkan:
 *     data lama dipetakan ke status yang setara (D1).
 *
 * Migrasi ini aditif dan idempotent: setiap perubahan skema dicek dengan
 * `hasTable`/`hasColumn`, dan migrasi data hanya dijalankan sekali (ditandai
 * oleh record sanksi alasan `migrasi: akun nonaktif`).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->widenRoleEnum();

        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'verification_status')) {
                $table->string('verification_status', 20)
                    ->default(VerificationStatus::Unsubmitted->value)
                    ->after('isActive');
            }

            if (! Schema::hasColumn('users', 'account_status')) {
                $table->string('account_status', 20)
                    ->default(AccountStatus::Active->value)
                    ->after('verification_status');
            }
        });

        if (! Schema::hasTable('verification_histories')) {
            Schema::create('verification_histories', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('from_status', 20)->nullable();
                $table->string('to_status', 20);
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->text('note')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'created_at']);
            });
        }

        if (! Schema::hasTable('account_sanctions')) {
            Schema::create('account_sanctions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('type', 20);
                $table->text('reason_public');
                $table->text('internal_note')->nullable();
                $table->timestamp('starts_at');
                $table->timestamp('ends_at')->nullable();
                $table->timestamp('lifted_at')->nullable();
                $table->foreignId('imposed_by')->nullable()->constrained('users')->nullOnDelete();
                // 'admin' = dijatuhkan admin; 'legacy_migration' = hasil D1.
                $table->string('source', 32)->default('admin');
                $table->timestamps();

                $table->index(['user_id', 'type', 'lifted_at']);
            });
        }

        $this->migrateLegacyAccounts();
    }

    public function down(): void
    {
        Schema::dropIfExists('account_sanctions');
        Schema::dropIfExists('verification_histories');

        Schema::table('users', function (Blueprint $table): void {
            $columns = array_values(array_filter(
                ['account_status', 'verification_status'],
                fn (string $column): bool => Schema::hasColumn('users', $column),
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });

        if ($this->isMySql()) {
            // Kembalikan ke dua peran publik. Baris admin dipindahkan ke 'eo'
            // agar ALTER ENUM tidak memotong data secara diam-diam.
            DB::table('users')->where('role', 'admin')->update(['role' => 'eo']);
            DB::statement("ALTER TABLE `users` MODIFY `role` ENUM('eo', 'sponsor') NOT NULL DEFAULT 'eo'");
        }
    }

    /**
     * MySQL: kolom role masih ENUM('eo','sponsor') sehingga admin tidak bisa
     * disimpan. SQLite tidak memakai ENUM, jadi cukup divalidasi aplikasi.
     */
    private function widenRoleEnum(): void
    {
        if (! $this->isMySql()) {
            return;
        }

        DB::statement(
            "ALTER TABLE `users` MODIFY `role` ENUM('eo', 'sponsor', 'admin') NOT NULL DEFAULT 'eo'"
        );
    }

    /**
     * D1 — petakan akun lama ke status baru tanpa membuka akses yang salah.
     *
     *   - soft-deleted / `anonymized_at` terisi  → banned
     *   - `isActive = false`                     → suspended
     *   - selain itu                             → verified + active
     *
     * Setiap akun yang dipetakan ke banned/suspended mendapat record
     * `account_sanctions` beralasan "migrasi: akun nonaktif". Suspensi hasil
     * migrasi TIDAK punya `ends_at`, sehingga tidak akan dipulihkan otomatis.
     */
    private function migrateLegacyAccounts(): void
    {
        if (DB::table('account_sanctions')
            ->where('reason_public', AccountSanction::MIGRATION_REASON)
            ->exists()) {
            return;
        }

        $now = now();

        DB::table('users')
            ->select(['id', 'isActive', 'anonymized_at', 'deleted_at'])
            ->orderBy('id')
            ->chunk(200, function ($users) use ($now): void {
                foreach ($users as $user) {
                    $anonymized = property_exists($user, 'anonymized_at') && $user->anonymized_at !== null;
                    $deleted = property_exists($user, 'deleted_at') && $user->deleted_at !== null;

                    $status = AccountStatus::Active;
                    $sanctionType = null;

                    if ($deleted || $anonymized) {
                        $status = AccountStatus::Banned;
                        $sanctionType = AccountSanction::TYPE_BAN;
                    } elseif (! (bool) $user->isActive) {
                        $status = AccountStatus::Suspended;
                        $sanctionType = AccountSanction::TYPE_SUSPENSION;
                    }

                    DB::table('users')->where('id', $user->id)->update([
                        'verification_status' => VerificationStatus::Verified->value,
                        'account_status' => $status->value,
                        'isActive' => $status === AccountStatus::Active,
                    ]);

                    if ($sanctionType === null) {
                        continue;
                    }

                    $sanction = [
                        'user_id' => $user->id,
                        'type' => $sanctionType,
                        'reason_public' => AccountSanction::MIGRATION_REASON,
                        'internal_note' => 'Dibuat otomatis saat migrasi status akun lama (D1).',
                        'starts_at' => $now,
                        'ends_at' => null,
                        'lifted_at' => null,
                        'imposed_by' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    if (Schema::hasColumn('account_sanctions', 'source')) {
                        $sanction['source'] = 'legacy_migration';
                    }

                    DB::table('account_sanctions')->insert($sanction);
                }
            });
    }

    private function isMySql(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }
};
