<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tabel langganan Premium (ADITIF).
 *
 * PENTING — jangan tertukar dengan tabel legacy hasil import ERD:
 *   - `subscriptionplans`, `subscription` (singular), dan `transaksi`
 *     adalah skema lama (Midtrans) yang sengaja TIDAK diubah.
 *   - Tabel di bawah memakai nama baru: `subscriptions` (plural),
 *     `payments`, `usage_tokens`, dan `payment_webhook_events`.
 *
 * Tidak ada `drop`, `rename`, atau perubahan kolom legacy di sini.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---------------------------------------------------------------
        // subscriptions — satu baris = satu periode Premium aktif/berakhir
        // ---------------------------------------------------------------
        if (! Schema::hasTable('subscriptions')) {
            Schema::create('subscriptions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('plan_key');
                $table->string('role', 20);
                $table->string('status', 20)->default('active');
                $table->timestamp('starts_at')->nullable();
                $table->timestamp('ends_at')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'status', 'ends_at']);
            });
        }

        // ---------------------------------------------------------------
        // payments — invoice/tagihan yang dibuat sebelum checkout Xendit
        // ---------------------------------------------------------------
        if (! Schema::hasTable('payments')) {
            Schema::create('payments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('subscription_id')
                    ->nullable()
                    ->constrained('subscriptions')
                    ->nullOnDelete();
                // ID invoice dari gateway (Xendit). Null selama masih draft.
                $table->string('external_id')->nullable();
                $table->string('plan_key');
                $table->string('role', 20);
                $table->unsignedInteger('amount');
                $table->string('status', 20)->default('pending');
                $table->string('payment_method')->nullable();
                $table->string('payment_channel')->nullable();
                $table->text('checkout_url')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('paid_at')->nullable();
                $table->json('payload')->nullable();
                $table->timestamps();

                $table->unique('external_id');
                $table->index(['user_id', 'status']);
            });
        }

        // ---------------------------------------------------------------
        // usage_tokens — ledger pemakaian token akun Gratis
        // ---------------------------------------------------------------
        //
        // Tidak memakai foreign key ke subjek (proposal/campaign/offer)
        // supaya token tetap tercatat walau subjeknya dihapus. Unik per
        // (fitur, subjek) membuat backfill & retry idempoten.
        if (! Schema::hasTable('usage_tokens')) {
            Schema::create('usage_tokens', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('feature', 40);
                $table->string('subject_type', 40);
                $table->unsignedBigInteger('subject_id');
                $table->timestamp('consumed_at')->useCurrent();
                $table->timestamps();

                $table->unique(['feature', 'subject_type', 'subject_id'], 'usage_tokens_subject_unique');
                $table->index(['user_id', 'feature']);
            });
        }

        // ---------------------------------------------------------------
        // payment_webhook_events — jejak callback Xendit (Tahap 3)
        // ---------------------------------------------------------------
        if (! Schema::hasTable('payment_webhook_events')) {
            Schema::create('payment_webhook_events', function (Blueprint $table) {
                $table->id();
                $table->string('provider', 20)->default('xendit');
                $table->string('event_id')->nullable();
                $table->string('external_id')->nullable();
                $table->string('event_type');
                $table->json('payload')->nullable();
                $table->timestamp('processed_at')->nullable();
                $table->timestamps();

                $table->index(['external_id', 'event_type']);
                $table->unique(['provider', 'event_id']);
            });
        }
    }

    public function down(): void
    {
        // Urutan terbalik: anak dulu.
        Schema::dropIfExists('payment_webhook_events');
        Schema::dropIfExists('usage_tokens');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('subscriptions');
    }
};
