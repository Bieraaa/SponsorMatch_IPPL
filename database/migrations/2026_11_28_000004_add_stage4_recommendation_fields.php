<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tambahan Tahap 4 bersifat ADITIF: kolom lama tidak diubah atau dihapus.
     * Baris lama tetap null dan dibaca sebagai "data kurang", bukan nol.
     */
    public function up(): void
    {
        if (! Schema::hasTable('matches')) {
            return;
        }

        Schema::table('matches', function (Blueprint $table): void {
            if (! Schema::hasColumn('matches', 'event_scores')) {
                $table->text('event_scores')->nullable();
            }

            if (! Schema::hasColumn('matches', 'partial_sponsorship')) {
                $table->text('partial_sponsorship')->nullable();
            }

            if (! Schema::hasColumn('matches', 'slot_label')) {
                $table->string('slot_label', 120)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('matches')) {
            return;
        }

        Schema::table('matches', function (Blueprint $table): void {
            foreach (['event_scores', 'partial_sponsorship', 'slot_label'] as $column) {
                if (Schema::hasColumn('matches', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
