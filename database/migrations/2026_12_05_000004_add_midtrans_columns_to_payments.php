<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pekerjaan 2 — kolom aditif Midtrans pada `payments`.
 *
 * - `provider` default 'xendit' supaya baris lama tetap terbaca dan dapat
 *   dibedakan dari transaksi baru ('midtrans').
 * - `snap_token` menyimpan token SNAP; `midtrans_transaction_id` diisi dari
 *   Status API/notifikasi.
 *
 * Kolom Xendit lama (`xendit_invoice_id`, `invoice_url`, dan lainnya) TIDAK
 * dihapus atau diubah. Tidak ada perubahan pada migrasi lama.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payments')) {
            return;
        }

        Schema::table('payments', function (Blueprint $table): void {
            if (! Schema::hasColumn('payments', 'provider')) {
                $table->string('provider', 20)->default('xendit')->after('role');
            }

            if (! Schema::hasColumn('payments', 'snap_token')) {
                $table->string('snap_token')->nullable()->after('xendit_invoice_id');
            }

            if (! Schema::hasColumn('payments', 'midtrans_transaction_id')) {
                $table->string('midtrans_transaction_id')->nullable()->after('snap_token');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('payments')) {
            return;
        }

        Schema::table('payments', function (Blueprint $table): void {
            if (Schema::hasColumn('payments', 'midtrans_transaction_id')) {
                $table->dropColumn('midtrans_transaction_id');
            }

            if (Schema::hasColumn('payments', 'snap_token')) {
                $table->dropColumn('snap_token');
            }

            if (Schema::hasColumn('payments', 'provider')) {
                $table->dropColumn('provider');
            }
        });
    }
};
