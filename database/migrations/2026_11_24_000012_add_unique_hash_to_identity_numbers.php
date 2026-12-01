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

        if (! Schema::hasColumn('identity_numbers', 'unique_hash')) {
            Schema::table('identity_numbers', function (Blueprint $table): void {
                $table->string('unique_hash', 64)->nullable()->after('number_hash');
            });
        }

        $this->backfillUniqueHash();
        $this->addUniqueIndex();
    }

    public function down(): void
    {
        if (! Schema::hasTable('identity_numbers')) {
            return;
        }

        $this->dropUniqueIndex();

        if (Schema::hasColumn('identity_numbers', 'unique_hash')) {
            Schema::table('identity_numbers', function (Blueprint $table): void {
                $table->dropColumn('unique_hash');
            });
        }
    }

    private function backfillUniqueHash(): void
    {
        if (! Schema::hasColumn('identity_numbers', 'unique_hash')) {
            return;
        }

        // Isi unique_hash hanya untuk NIB/NPWP milik akun tidak banned. NIK atau banned = NULL.
        $rows = DB::table('identity_numbers')
            ->join('users', 'users.id', '=', 'identity_numbers.user_id')
            ->whereIn('identity_numbers.type', ['nib', 'npwp'])
            ->where('users.account_status', '!=', 'banned')
            ->select('identity_numbers.id', 'identity_numbers.number_hash')
            ->get();

        foreach ($rows as $row) {
            DB::table('identity_numbers')
                ->where('id', $row->id)
                ->update(['unique_hash' => $row->number_hash]);
        }

        DB::table('identity_numbers')
            ->where(function ($q): void {
                $q->whereNotIn('type', ['nib', 'npwp'])
                    ->orWhereIn('user_id', function ($sub): void {
                        $sub->select('id')->from('users')->where('account_status', 'banned');
                    });
            })
            ->update(['unique_hash' => null]);
    }

    private function addUniqueIndex(): void
    {
        $index = 'identity_numbers_unique_hash_unique';
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            $indexes = DB::select("PRAGMA index_list('identity_numbers')");
            $exists = collect($indexes)->contains(fn ($i) => ($i->name ?? '') === $index);
            if (! $exists) {
                DB::statement('CREATE UNIQUE INDEX "identity_numbers_unique_hash_unique" ON "identity_numbers" ("unique_hash")');
            }

            return;
        }

        $db = DB::getDatabaseName();
        $exists = DB::table('information_schema.statistics')
            ->where('table_schema', $db)
            ->where('table_name', 'identity_numbers')
            ->where('index_name', $index)
            ->exists();

        if (! $exists) {
            Schema::table('identity_numbers', function (Blueprint $table) use ($index): void {
                $table->unique('unique_hash', $index);
            });
        }
    }

    private function dropUniqueIndex(): void
    {
        $index = 'identity_numbers_unique_hash_unique';
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            DB::statement('DROP INDEX IF EXISTS "identity_numbers_unique_hash_unique"');

            return;
        }

        $db = DB::getDatabaseName();
        $exists = DB::table('information_schema.statistics')
            ->where('table_schema', $db)
            ->where('table_name', 'identity_numbers')
            ->where('index_name', $index)
            ->exists();

        if ($exists) {
            Schema::table('identity_numbers', function (Blueprint $table) use ($index): void {
                $table->dropUnique($index);
            });
        }
    }
};
