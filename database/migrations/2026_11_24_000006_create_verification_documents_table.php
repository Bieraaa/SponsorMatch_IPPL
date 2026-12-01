<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('verification_documents')) {
            return;
        }

        Schema::create('verification_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('verification_submission_id')
                ->constrained('verification_submissions')
                ->cascadeOnDelete();
            $table->string('document_type', 50);
            $table->string('file_path')->nullable();
            $table->string('original_name')->nullable();
            $table->string('mime_type', 100)->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->string('review_status', 20)->default('pending'); // pending|approved|revision|rejected
            $table->text('review_note')->nullable();
            $table->timestamps();

            $table->index(['verification_submission_id', 'document_type'], 'verification_docs_submission_type_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('verification_documents');
    }
};
