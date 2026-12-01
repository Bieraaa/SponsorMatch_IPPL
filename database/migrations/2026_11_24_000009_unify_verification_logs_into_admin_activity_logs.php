<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('admin_activity_logs')) {
            Schema::create('admin_activity_logs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('admin_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('target_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('verification_submission_id')->nullable()->constrained('verification_submissions')->nullOnDelete();
                $table->foreignId('verification_document_id')->nullable()->constrained('verification_documents')->nullOnDelete();
                $table->string('action', 100);
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->index(['target_user_id', 'created_at']);
                $table->index(['admin_user_id', 'created_at']);
                $table->index(['action', 'created_at']);
            });
        }

        if (Schema::hasTable('verification_access_logs')) {
            $rows = DB::table('verification_access_logs')->get();
            foreach ($rows as $row) {
                DB::table('admin_activity_logs')->insert([
                    'admin_user_id' => $row->admin_user_id,
                    'target_user_id' => $row->target_user_id,
                    'verification_submission_id' => $row->verification_submission_id,
                    'verification_document_id' => $row->verification_document_id,
                    'action' => $row->action,
                    'metadata' => $row->metadata,
                    'created_at' => $row->created_at,
                    'updated_at' => $row->updated_at,
                ]);
            }
            Schema::dropIfExists('verification_access_logs');
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('verification_access_logs')) {
            Schema::create('verification_access_logs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('admin_user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('target_user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('verification_submission_id')->nullable()->constrained('verification_submissions')->nullOnDelete();
                $table->foreignId('verification_document_id')->nullable()->constrained('verification_documents')->nullOnDelete();
                $table->string('action', 50);
                $table->json('metadata')->nullable();
                $table->timestamps();
                $table->index(['target_user_id', 'created_at']);
                $table->index(['admin_user_id', 'created_at']);
            });
        }

        if (Schema::hasTable('admin_activity_logs')) {
            $rows = DB::table('admin_activity_logs')
                ->whereIn('action', ['view_document', 'reveal_number'])
                ->get();
            foreach ($rows as $row) {
                DB::table('verification_access_logs')->insert([
                    'admin_user_id' => $row->admin_user_id,
                    'target_user_id' => $row->target_user_id,
                    'verification_submission_id' => $row->verification_submission_id,
                    'verification_document_id' => $row->verification_document_id,
                    'action' => $row->action,
                    'metadata' => $row->metadata,
                    'created_at' => $row->created_at,
                    'updated_at' => $row->updated_at,
                ]);
            }
            Schema::dropIfExists('admin_activity_logs');
        }
    }
};
