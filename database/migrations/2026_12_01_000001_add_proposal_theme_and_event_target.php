<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Field hasil ekstraksi proposal yang belum ada di skema ERD lama.
 *
 * Migrasi ini ADITIF dan aman diulang:
 *   - `proposal.tema` menyimpan tema/usungan proposal dari cover atau pengantar.
 *   - `proposal_events.target` menyimpan target audiens/spesifik tiap rangkaian.
 *
 * Tabel lama tetap dipakai apa adanya; tidak ada kolom yang dihapus atau
 * diubah tipenya.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('proposal') && ! Schema::hasColumn('proposal', 'tema')) {
            Schema::table('proposal', function (Blueprint $table): void {
                $table->string('tema', 255)->nullable()->after('title');
            });
        }

        if (Schema::hasTable('proposal_events') && ! Schema::hasColumn('proposal_events', 'target')) {
            Schema::table('proposal_events', function (Blueprint $table): void {
                $table->text('target')->nullable()->after('description');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('proposal_events') && Schema::hasColumn('proposal_events', 'target')) {
            Schema::table('proposal_events', function (Blueprint $table): void {
                $table->dropColumn('target');
            });
        }

        if (Schema::hasTable('proposal') && Schema::hasColumn('proposal', 'tema')) {
            Schema::table('proposal', function (Blueprint $table): void {
                $table->dropColumn('tema');
            });
        }
    }
};
