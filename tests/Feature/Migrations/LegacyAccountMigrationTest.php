<?php

namespace Tests\Feature\Migrations;

use App\Enums\AccountStatus;
use App\Enums\VerificationStatus;
use App\Models\AccountSanction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Menguji pemetaan data lama (D1) pada skema LEGACY, tanpa menjalankan
 * seluruh migration aplikasi.
 *
 * Aturan D1:
 *   - akun aktif                    → verified + active
 *   - `isActive = false`            → suspended
 *   - `anonymized_at` terisi        → banned
 *   - soft-deleted (`deleted_at`)   → banned
 *   - semua akun nonaktif mendapat `account_sanctions` alasan
 *     "migrasi: akun nonaktif".
 */
class LegacyAccountMigrationTest extends TestCase
{
    /**
     * Skema `users` sebelum migrasi status akun.
     */
    private function createLegacyUsersTable(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->boolean('isActive')->default(true);
            $table->timestamp('anonymized_at')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    private function runMigration(): Migration
    {
        /** @var Migration $migration */
        $migration = require database_path(
            'migrations/2026_11_24_000002_add_account_verification_and_admin.php'
        );

        $migration->up();

        return $migration;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function insertLegacyUser(string $email, array $overrides = []): int
    {
        return DB::table('users')->insertGetId([
            'name' => $email,
            'email' => $email,
            'isActive' => true,
            'anonymized_at' => null,
            'deleted_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
            ...$overrides,
        ]);
    }

    public function test_legacy_accounts_are_mapped_without_opening_access(): void
    {
        $this->createLegacyUsersTable();

        $activeId = $this->insertLegacyUser('aktif@legacy.test');
        $inactiveId = $this->insertLegacyUser('nonaktif@legacy.test', ['isActive' => false]);
        $anonymizedId = $this->insertLegacyUser('anonim@legacy.test', ['anonymized_at' => now()]);
        $deletedId = $this->insertLegacyUser('dihapus@legacy.test', ['deleted_at' => now()]);

        $this->runMigration();

        $active = DB::table('users')->find($activeId);
        $this->assertSame(VerificationStatus::Verified->value, $active->verification_status);
        $this->assertSame(AccountStatus::Active->value, $active->account_status);
        $this->assertSame(1, (int) $active->isActive);
        $this->assertSame(0, DB::table('account_sanctions')->where('user_id', $activeId)->count());

        $inactive = DB::table('users')->find($inactiveId);
        $this->assertSame(AccountStatus::Suspended->value, $inactive->account_status);
        $this->assertSame(0, (int) $inactive->isActive);
        $this->assertMigrationSanction($inactiveId, AccountSanction::TYPE_SUSPENSION);

        foreach ([$anonymizedId, $deletedId] as $bannedId) {
            $banned = DB::table('users')->find($bannedId);
            $this->assertSame(AccountStatus::Banned->value, $banned->account_status);
            $this->assertSame(0, (int) $banned->isActive);
            $this->assertMigrationSanction($bannedId, AccountSanction::TYPE_BAN);
        }
    }

    public function test_migrated_suspension_has_no_end_date_so_it_is_not_recovered_automatically(): void
    {
        $this->createLegacyUsersTable();

        $inactiveId = $this->insertLegacyUser('nonaktif@legacy.test', ['isActive' => false]);

        $this->runMigration();

        $sanction = DB::table('account_sanctions')->where('user_id', $inactiveId)->first();

        $this->assertNotNull($sanction);
        $this->assertNull($sanction->ends_at);
        $this->assertNull($sanction->lifted_at);
    }

    public function test_legacy_migration_is_idempotent(): void
    {
        $this->createLegacyUsersTable();

        $this->insertLegacyUser('nonaktif@legacy.test', ['isActive' => false]);

        $migration = $this->runMigration();
        $countAfterFirstRun = DB::table('account_sanctions')->count();

        $migration->up();

        $this->assertSame($countAfterFirstRun, DB::table('account_sanctions')->count());
        $this->assertSame(1, $countAfterFirstRun);
    }

    public function test_legacy_migration_sanctions_are_marked_as_legacy_source(): void
    {
        $this->createLegacyUsersTable();

        $inactiveId = $this->insertLegacyUser('nonaktif@legacy.test', ['isActive' => false]);

        $this->runMigration();

        $this->assertSame(
            'legacy_migration',
            DB::table('account_sanctions')->where('user_id', $inactiveId)->value('source')
        );

        // Pengecekan kecocokan NIB/NPWP/NIK dengan akun banned nantinya
        // hanya boleh menghitung ban yang dijatuhkan admin, bukan D1.
        $this->assertSame(
            0,
            DB::table('account_sanctions')
                ->where('type', AccountSanction::TYPE_BAN)
                ->where(function ($query): void {
                    $query->whereNull('source')
                        ->orWhere('source', '!=', 'legacy_migration');
                })
                ->count()
        );
    }

    public function test_down_is_safe_when_admin_rows_exist(): void
    {
        $this->createLegacyUsersTable();
        // Tambah kolom role agar sesuai skema lama yang sudah punya role.
        if (! Schema::hasColumn('users', 'role')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('role', 20)->default('eo');
            });
        }

        DB::table('users')->insert([
            'name' => 'Admin',
            'email' => 'admin@legacy.test',
            'role' => 'admin',
            'isActive' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = $this->runMigration();

        // Harus tidak melempar error meskipun ada baris admin.
        $migration->down();

        $this->assertFalse(Schema::hasColumn('users', 'verification_status'));
        $this->assertFalse(Schema::hasColumn('users', 'account_status'));
        $this->assertFalse(Schema::hasTable('account_sanctions'));
    }

    private function assertMigrationSanction(int $userId, string $type): void
    {
        $sanction = DB::table('account_sanctions')->where('user_id', $userId)->first();

        $this->assertNotNull($sanction, "Sanksi migrasi tidak dibuat untuk user {$userId}.");
        $this->assertSame($type, $sanction->type);
        $this->assertSame(AccountSanction::MIGRATION_REASON, $sanction->reason_public);
        $this->assertSame('legacy_migration', $sanction->source);
    }
}
