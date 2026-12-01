<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kelengkapan riwayat kolaborasi:
 *  - `event_reports` menyimpan file PDF laporan pertanggungjawaban.
 *  - `collaboration_feedbacks` menyimpan masukan/kritik dua arah per
 *    tracking (perusahaan ↔ EO) dalam satu event.
 *  - `account_reports` menyimpan laporan akun dari profil publik. Status
 *    awal `pending` supaya nanti bisa ditindaklanjuti role admin.
 *
 * Sama seperti migration domain lain, kolom/tabel hanya dibuat bila belum
 * ada agar database MySQL hasil impor ERD tidak rusak.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('event_reports')) {
            Schema::table('event_reports', function (Blueprint $table) {
                if (! Schema::hasColumn('event_reports', 'file_path')) {
                    $table->string('file_path')->nullable()->after('goal_achieved');
                }

                if (! Schema::hasColumn('event_reports', 'file_name')) {
                    $table->string('file_name')->nullable()->after('file_path');
                }
            });
        }

        if (! Schema::hasTable('collaboration_feedbacks')) {
            Schema::create('collaboration_feedbacks', function (Blueprint $table) {
                $table->increments('idFeedback');
                $table->unsignedInteger('idTracking');
                $table->unsignedBigInteger('from_user_id');
                $table->text('message');
                $table->timestamp('createdAt')->useCurrent();

                $table->index(['idTracking', 'createdAt'], 'cf_tracking_created_idx');
            });
        }

        if (! Schema::hasTable('account_reports')) {
            Schema::create('account_reports', function (Blueprint $table) {
                $table->increments('idReport');
                $table->unsignedBigInteger('reporter_user_id');
                $table->unsignedBigInteger('reported_user_id');
                $table->string('reason', 100);
                $table->text('description')->nullable();
                $table->string('status', 20)->default('pending');
                $table->timestamp('createdAt')->useCurrent();
                $table->timestamp('updateAt')->useCurrent();

                $table->index(['status', 'createdAt'], 'ar_status_created_idx');
                $table->index(['reporter_user_id', 'reported_user_id'], 'ar_pair_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('account_reports');
        Schema::dropIfExists('collaboration_feedbacks');

        if (Schema::hasTable('event_reports')) {
            Schema::table('event_reports', function (Blueprint $table) {
                if (Schema::hasColumn('event_reports', 'file_name')) {
                    $table->dropColumn('file_name');
                }

                if (Schema::hasColumn('event_reports', 'file_path')) {
                    $table->dropColumn('file_path');
                }
            });
        }
    }
};
