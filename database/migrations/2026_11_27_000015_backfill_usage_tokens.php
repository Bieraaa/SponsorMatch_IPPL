<?php

use App\Services\UsageTokenBackfillService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Backfill token untuk data lama (idempoten).
 *
 * Dipisah dari migration pembuatan tabel supaya bisa dijalankan ulang
 * dengan aman lewat service. Data soft-deleted IKUT dihitung karena token
 * tidak dikembalikan saat data dihapus.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('usage_tokens')) {
            return;
        }

        app(UsageTokenBackfillService::class)->backfill();
    }

    public function down(): void
    {
        // Tidak ada rollback data: token adalah ledger permanen. Menghapus
        // seluruh baris di sini berisiko menghapus token yang sudah dipakai
        // pengguna sungguhan.
    }
};
