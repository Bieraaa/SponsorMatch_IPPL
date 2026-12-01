<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penanda asal baris `offer` (ADITIF).
 *
 * Nilai yang dipakai aplikasi:
 *   - direct_offer           → penawaran awal perusahaan
 *   - counter_offer          → penawaran balik (EO maupun perusahaan)
 *   - interest_confirmation  → offer yang dibuat dari konfirmasi bantuan
 *   - proposal_acceptance    → disiapkan untuk alur penerimaan proposal
 *
 * Data lama akan bernilai NULL. Backfill sengaja MENGHITUNG data lama
 * sebagai penawaran biasa karena tidak ada penanda yang bisa diandalkan
 * untuk membedakannya dari konfirmasi bantuan.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('offer')) {
            return;
        }

        if (! Schema::hasColumn('offer', 'origin')) {
            Schema::table('offer', function (Blueprint $table) {
                $table->string('origin', 40)->nullable()->after('parent_offer_id');
                $table->index(['from_user_id', 'origin'], 'offer_from_user_origin_index');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('offer') || ! Schema::hasColumn('offer', 'origin')) {
            return;
        }

        Schema::table('offer', function (Blueprint $table) {
            $table->dropIndex('offer_from_user_origin_index');
            $table->dropColumn('origin');
        });
    }
};
