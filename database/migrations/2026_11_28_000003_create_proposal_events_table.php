<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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

        $unsignedProposal = $this->isParentColumnUnsigned('proposal', 'idProposal');

        Schema::create('proposal_events', function (Blueprint $table) use ($unsignedProposal): void {
            $table->increments('id');
            // Samakan signed/unsigned dengan `proposal.idProposal` aktual:
            // DB impor ERD memakai INT signed, sedangkan DB baru dari migrasi
            // 2026_10_22_000002 memakai INT UNSIGNED (`increments`).
            if ($unsignedProposal) {
                $table->unsignedInteger('proposal_id');
            } else {
                $table->integer('proposal_id');
            }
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

    private function isParentColumnUnsigned(string $table, string $column): bool
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return false;
        }

        $col = DB::selectOne("SHOW COLUMNS FROM `{$table}` LIKE '{$column}'");

        return $col !== null && str_contains(strtolower((string) $col->Type), 'unsigned');
    }
};
