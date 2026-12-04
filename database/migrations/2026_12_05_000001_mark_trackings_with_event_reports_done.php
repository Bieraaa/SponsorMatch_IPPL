<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Selaraskan data lama: tracking yang sudah punya laporan event dianggap
 * selesai.
 *
 * Sebelum alur laporan otomatis menandai `done`, sebagian baris
 * `trackingpipeline` tetap berstatus `deal` meskipun laporan event-nya
 * sudah tersimpan. Akibatnya kolaborasi tampak masih berjalan dan tombol
 * ulasan tidak pernah muncul. Migrasi ini hanya menyentuh baris yang
 * memang sudah memiliki laporan.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('trackingpipeline') || ! Schema::hasTable('event_reports')) {
            return;
        }

        DB::table('trackingpipeline')
            ->whereIn('stage', ['deal', 'waiting_report'])
            ->whereExists(function ($query): void {
                $query->select(DB::raw(1))
                    ->from('event_reports')
                    ->whereColumn('event_reports.idTracking', 'trackingpipeline.idTracking');
            })
            ->update(['stage' => 'done']);
    }

    public function down(): void
    {
        // Status `done` tetap valid, jadi tidak dikembalikan saat rollback.
    }
};
