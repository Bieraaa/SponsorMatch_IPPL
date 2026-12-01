<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penanda Tahap 4b: baris `matches` yang sudah dihitung ulang dengan
 * aturan deterministik. Baris lama tetap null sehingga alasannya bisa
 * disembunyikan di UI hingga perintah `recommendations:recompute` dijalankan.
 *
 * Bersifat ADITIF: tidak ada kolom lama yang diubah atau dihapus.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('matches')) {
            return;
        }

        Schema::table('matches', function (Blueprint $table): void {
            if (! Schema::hasColumn('matches', 'recomputed_at')) {
                $table->timestamp('recomputed_at')->nullable()->after('input_hash');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('matches') || ! Schema::hasColumn('matches', 'recomputed_at')) {
            return;
        }

        Schema::table('matches', function (Blueprint $table): void {
            $table->dropColumn('recomputed_at');
        });
    }
};
