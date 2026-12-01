<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('company_profiles') && ! Schema::hasColumn('company_profiles', 'business_form')) {
            Schema::table('company_profiles', function (Blueprint $table): void {
                $table->string('business_form', 30)->nullable()->after('industry');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('company_profiles') && Schema::hasColumn('company_profiles', 'business_form')) {
            Schema::table('company_profiles', function (Blueprint $table): void {
                $table->dropColumn('business_form');
            });
        }
    }
};
