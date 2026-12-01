<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('eo_profiles')) {
            Schema::table('eo_profiles', function (Blueprint $table): void {
                if (! Schema::hasColumn('eo_profiles', 'eo_type')) {
                    $table->string('eo_type', 30)->nullable()->after('eo_field'); // individu|organisasi|badan_usaha
                }
                if (! Schema::hasColumn('eo_profiles', 'business_form')) {
                    $table->string('business_form', 30)->nullable()->after('eo_type'); // PT/CV/Koperasi/Yayasan
                }
                if (! Schema::hasColumn('eo_profiles', 'is_authorized_representative')) {
                    $table->boolean('is_authorized_representative')->nullable()->after('business_form');
                }
            });
        }

        if (Schema::hasTable('company_profiles')) {
            Schema::table('company_profiles', function (Blueprint $table): void {
                if (! Schema::hasColumn('company_profiles', 'is_authorized_representative')) {
                    $table->boolean('is_authorized_representative')->nullable()->after('industry');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('eo_profiles')) {
            Schema::table('eo_profiles', function (Blueprint $table): void {
                foreach (['is_authorized_representative', 'business_form', 'eo_type'] as $col) {
                    if (Schema::hasColumn('eo_profiles', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('company_profiles')) {
            Schema::table('company_profiles', function (Blueprint $table): void {
                if (Schema::hasColumn('company_profiles', 'is_authorized_representative')) {
                    $table->dropColumn('is_authorized_representative');
                }
            });
        }
    }
};
