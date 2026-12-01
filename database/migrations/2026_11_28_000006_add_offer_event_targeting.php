<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tahap 5 — penawaran/konfirmasi bisa menyasar satu atau lebih rangkaian.
 *
 * Migrasi ini ADITIF:
 *   - tabel pivot `offer_events` menghubungkan satu offer ke banyak
 *     `proposal_events` (tanpa mengubah tabel `offer`);
 *   - kolom `event_ids` pada `support_confirmations` menyalin target akhir
 *     yang tercatat pada data kesepakatan.
 *
 * Tidak ada tabel lama yang dihapus/diubah, tidak ada backfill, dan tidak ada
 * data yang disalin otomatis. Baris lama tetap valid sebagai "tanpa rangkaian".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('offer_events')) {
            Schema::create('offer_events', function (Blueprint $table): void {
                $table->increments('id');
                // `offer.idOffer` adalah INT signed di skema ERD lama.
                $table->integer('offer_id');
                $table->unsignedInteger('event_id');
                $table->timestamp('createdAt')->useCurrent();

                $table->unique(['offer_id', 'event_id'], 'offer_events_offer_event_unique');
                $table->foreign('offer_id')->references('idOffer')->on('offer')->onDelete('cascade');
                $table->foreign('event_id')->references('id')->on('proposal_events')->onDelete('cascade');
            });
        }

        if (Schema::hasTable('support_confirmations') && ! Schema::hasColumn('support_confirmations', 'event_ids')) {
            Schema::table('support_confirmations', function (Blueprint $table): void {
                $table->json('event_ids')->nullable()->after('notes');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('support_confirmations') && Schema::hasColumn('support_confirmations', 'event_ids')) {
            Schema::table('support_confirmations', function (Blueprint $table): void {
                $table->dropColumn('event_ids');
            });
        }

        Schema::dropIfExists('offer_events');
    }
};
