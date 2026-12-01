<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('identity_numbers')) {
            return;
        }

        $driver = DB::getDriverName();
        $indexName = 'identity_numbers_type_number_hash_unique';

        if ($driver === 'sqlite') {
            $indexes = DB::select("PRAGMA index_list('identity_numbers')");
            $hasUnique = collect($indexes)->contains(fn ($i) => ($i->name ?? '') === $indexName && (int) ($i->unique ?? 0) === 1);
            if ($hasUnique) {
                DB::statement("DROP INDEX IF EXISTS \"{$indexName}\"");
                DB::statement('CREATE INDEX IF NOT EXISTS "identity_numbers_type_number_hash_index" ON "identity_numbers" ("type", "number_hash")');
            }

            return;
        }

        // MySQL/MariaDB
        $db = DB::getDatabaseName();
        $exists = DB::table('information_schema.statistics')
            ->where('table_schema', $db)
            ->where('table_name', 'identity_numbers')
            ->where('index_name', $indexName)
            ->exists();

        if ($exists) {
            Schema::table('identity_numbers', function (Blueprint $table) use ($indexName): void {
                $table->dropUnique($indexName);
                $table->index(['type', 'number_hash']);
            });
        }
    }

    public function down(): void
    {
        // No-op: re-adding unique could fail on existing duplicates.
    }
};
