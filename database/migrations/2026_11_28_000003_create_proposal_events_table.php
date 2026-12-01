<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rangkaian acara di dalam proposal (D1–D3).
 *
 * Tabel baru; tidak mengubah tabel `proposal` maupun kolom bertypo yang
 * sudah dipakai produksi (`desctiption`, `riviews`, dst.). Baris yang ikut
 * terhapus memakai `deleteAt` mengikuti pola soft delete proposal.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('proposal_events')) {
            return;
        }

        Schema::create('proposal_events', function (Blueprint $table): void {
            $table->increments('id');
            // `proposal.idProposal` adalah INT signed di skema ERD lama.
            $table->integer('proposal_id');
            $table->string('title');
            $table->string('type', 40)->nullable();
            $table->text('description')->nullable();
            $table->date('starts_at')->nullable();
            $table->date('ends_at')->nullable();
            $table->string('location')->nullable();
            $table->unsignedInteger('expected_participants')->nullable();
            $table->bigInteger('budget_needed')->nullable();
            $table->text('sponsor_benefits')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamp('deleteAt')->nullable();
            $table->timestamp('createdAt')->useCurrent();
            $table->timestamp('updateAt')->useCurrent();

            $table->index(['proposal_id', 'sort_order'], 'proposal_events_proposal_sort_index');
            $table->foreign('proposal_id')->references('idProposal')->on('proposal')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('proposal_events')) {
            Schema::dropIfExists('proposal_events');
        }
    }
};
