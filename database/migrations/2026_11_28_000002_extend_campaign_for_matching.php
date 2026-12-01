<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Perluasan campaign Bagian 4.2 — SEMUA bersifat aditif dan guarded.
 *
 * Kolom lama (`idKategori`, `title`, `budgetMin`, `budgetMax`, `periodStart`,
 * `periodEnd`, `file_path`, `benefits`, `status`, dll.) sengaja dipertahankan:
 * MySQL produksi sudah memakainya. Field baru ditambahkan hanya bila belum
 * ada. Nilai `close` juga dipertahankan; `paused` ditambahkan di sebelahnya.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('campaign')) {
            return;
        }

        $columns = [
            'objectives' => fn (Blueprint $table) => $table->json('objectives')->nullable(),
            'event_categories' => fn (Blueprint $table) => $table->json('event_categories')->nullable(),
            'total_budget' => fn (Blueprint $table) => $table->bigInteger('total_budget')->nullable(),
            'regions' => fn (Blueprint $table) => $table->json('regions')->nullable(),
            'desired_benefits' => fn (Blueprint $table) => $table->text('desired_benefits')->nullable(),
            'exclusions' => fn (Blueprint $table) => $table->text('exclusions')->nullable(),
        ];

        foreach ($columns as $name => $definition) {
            if (! Schema::hasColumn('campaign', $name)) {
                Schema::table('campaign', function (Blueprint $table) use ($definition): void {
                    $definition($table);
                });
            }
        }

        $this->allowPausedStatus();
    }

    public function down(): void
    {
        // Migrasi aditif: tidak menghapus kolom/data kampanye yang sudah ada.
    }

    private function allowPausedStatus(): void
    {
        if (DB::getDriverName() === 'mysql') {
            // ENUM lama dilebarkan, bukan diganti: draft/active/close tetap valid.
            DB::statement(
                "ALTER TABLE `campaign` MODIFY `status` ENUM('draft', 'active', 'paused', 'close') NOT NULL DEFAULT 'draft'"
            );

            return;
        }

        // SQLite membuat enum sebagai varchar + check constraint. Ubah ke
        // varchar biasa supaya `paused` bisa disimpan di database uji.
        Schema::table('campaign', function (Blueprint $table): void {
            $table->string('status', 20)->default('draft')->change();
        });
    }
};
