<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Catatan persetujuan eksplisit sebelum teks dokumen dikirim ke Gemini.
     * Kolom baru nullable dan aditif; data lama dianggap belum consent.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'ai_extraction_consent_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->timestamp('ai_extraction_consent_at')->nullable()->after('anonymized_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'ai_extraction_consent_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('ai_extraction_consent_at');
            });
        }
    }
};
