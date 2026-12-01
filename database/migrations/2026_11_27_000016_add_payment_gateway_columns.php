<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tahap 3 — kolom aditif untuk Xendit Invoice API.
 *
 * - subscriptions.payment_id UNIQUE: satu pembayaran = satu langganan,
 *   dijamin oleh database (bukan hanya oleh service).
 * - subscriptions.expiry_notified_at: penanda notifikasi berakhir "sekali".
 * - payments.currency / xendit_invoice_id / invoice_url: data invoice.
 *
 * Semua perubahan bersifat aditif dan dijaga hasColumn/hasTable agar aman
 * di SQLite (:memory:) maupun MySQL yang sudah punya data.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table): void {
                if (! Schema::hasColumn('payments', 'currency')) {
                    $table->string('currency', 3)->default('IDR')->after('amount');
                }

                if (! Schema::hasColumn('payments', 'xendit_invoice_id')) {
                    $table->string('xendit_invoice_id')->nullable()->unique()->after('external_id');
                }

                if (! Schema::hasColumn('payments', 'invoice_url')) {
                    $table->text('invoice_url')->nullable()->after('checkout_url');
                }
            });
        }

        if (Schema::hasTable('subscriptions')) {
            Schema::table('subscriptions', function (Blueprint $table): void {
                if (! Schema::hasColumn('subscriptions', 'payment_id')) {
                    $table->unsignedBigInteger('payment_id')->nullable()->unique()->after('role');
                }

                if (! Schema::hasColumn('subscriptions', 'expiry_notified_at')) {
                    $table->timestamp('expiry_notified_at')->nullable()->after('ends_at');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('subscriptions')) {
            Schema::table('subscriptions', function (Blueprint $table): void {
                if (Schema::hasColumn('subscriptions', 'expiry_notified_at')) {
                    $table->dropColumn('expiry_notified_at');
                }

                if (Schema::hasColumn('subscriptions', 'payment_id')) {
                    $table->dropUnique(['payment_id']);
                    $table->dropColumn('payment_id');
                }
            });
        }

        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table): void {
                if (Schema::hasColumn('payments', 'invoice_url')) {
                    $table->dropColumn('invoice_url');
                }

                if (Schema::hasColumn('payments', 'xendit_invoice_id')) {
                    $table->dropUnique(['xendit_invoice_id']);
                    $table->dropColumn('xendit_invoice_id');
                }

                if (Schema::hasColumn('payments', 'currency')) {
                    $table->dropColumn('currency');
                }
            });
        }
    }
};
