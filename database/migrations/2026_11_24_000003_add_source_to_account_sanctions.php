<?php

use App\Models\AccountSanction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Menandai asal sanksi.
 *
 * Sanksi hasil migrasi data lama (D1) diberi `source = legacy_migration`
 * agar tidak dihitung sebagai "ban yang dijatuhkan admin" saat pengecekan
 * NIB/NPWP/NIK cocok dengan akun banned.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('account_sanctions')) {
            return;
        }

        if (! Schema::hasColumn('account_sanctions', 'source')) {
            Schema::table('account_sanctions', function (Blueprint $table): void {
                $table->string('source', 32)->default('admin')->after('imposed_by');
            });
        }

        // Backfill: sanksi yang dibuat migrasi D1 punya alasan khusus.
        DB::table('account_sanctions')
            ->where('reason_public', AccountSanction::MIGRATION_REASON)
            ->update(['source' => 'legacy_migration']);
    }

    public function down(): void
    {
        if (Schema::hasColumn('account_sanctions', 'source')) {
            Schema::table('account_sanctions', function (Blueprint $table): void {
                $table->dropColumn('source');
            });
        }
    }
};
