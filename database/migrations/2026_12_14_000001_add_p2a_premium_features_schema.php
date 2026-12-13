<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Migrasi aditif Fase P2a:
 * 1. Penanda gagal verifikasi Status API Midtrans pada `payments`
 *    (hanya timestamp + kode pendek, tanpa respons mentah).
 * 2. Tabel baru `partner_bookmarks` untuk bookmark mitra potensial Premium
 *    (tidak menyentuh tabel legacy `bookmark`).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payments')) {
            $addErrorAt = ! Schema::hasColumn('payments', 'verification_error_at');
            $addErrorCode = ! Schema::hasColumn('payments', 'verification_error_code');

            if ($addErrorAt || $addErrorCode) {
                Schema::table('payments', function (Blueprint $table) use ($addErrorAt, $addErrorCode): void {
                    if ($addErrorAt) {
                        $table->timestamp('verification_error_at')->nullable()->after('paid_at');
                    }

                    if ($addErrorCode) {
                        $table->string('verification_error_code', 40)->nullable()->after('verification_error_at');
                    }
                });
            }
        }

        if (! Schema::hasTable('partner_bookmarks')) {
            Schema::create('partner_bookmarks', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('target_user_id')->constrained('users')->cascadeOnDelete();
                $table->string('note', 500)->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'target_user_id'], 'partner_bookmarks_user_target_unique');
                $table->index(['user_id', 'created_at'], 'partner_bookmarks_user_created_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_bookmarks');

        if (Schema::hasTable('payments')) {
            $dropColumns = array_values(array_filter(
                ['verification_error_at', 'verification_error_code'],
                static fn (string $col): bool => Schema::hasColumn('payments', $col),
            ));

            if ($dropColumns !== []) {
                Schema::table('payments', function (Blueprint $table) use ($dropColumns): void {
                    $table->dropColumn($dropColumns);
                });
            }
        }
    }
};
