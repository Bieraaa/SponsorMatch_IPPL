<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Pekerjaan 1 (moderasi Tahap A) — tabel laporan aditif.
 *
 * Tabel BARU dan TIDAK menggantikan `account_reports` legacy:
 *   - `reports`            : laporan akun (kategori tetap + kronologi)
 *   - `report_histories`   : jejak perubahan status laporan
 *   - `report_evidences`   : bukti unggahan pada disk privat
 *
 * Baris `account_reports` lama disalin ke `reports` (kategori "Lainnya",
 * teks lama di awal kronologi, penanda `migrated_from_legacy`) tanpa
 * menghapus tabel aslinya.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('reports')) {
            Schema::create('reports', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('reporter_user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('reported_user_id')->constrained('users')->cascadeOnDelete();
                $table->string('category', 100);
                $table->text('chronology');
                $table->string('status', 20)->default('submitted');
                $table->json('context')->nullable();
                $table->unsignedBigInteger('legacy_report_id')->nullable();
                $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->text('closure_note')->nullable();
                $table->boolean('migrated_from_legacy')->default(false);
                $table->timestamps();

                $table->index(['status', 'created_at'], 'reports_status_created_idx');
                $table->index(['reporter_user_id', 'reported_user_id'], 'reports_pair_idx');
                $table->unique('legacy_report_id', 'reports_legacy_unique');
            });
        }

        if (! Schema::hasTable('report_histories')) {
            Schema::create('report_histories', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('report_id')->constrained('reports')->cascadeOnDelete();
                $table->string('from_status', 20)->nullable();
                $table->string('to_status', 20);
                $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->text('note')->nullable();
                $table->timestamps();

                $table->index(['report_id', 'created_at'], 'report_histories_report_created_idx');
            });
        }

        if (! Schema::hasTable('report_evidences')) {
            Schema::create('report_evidences', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('report_id')->constrained('reports')->cascadeOnDelete();
                $table->foreignId('uploaded_by')->constrained('users')->cascadeOnDelete();
                $table->string('file_path');
                $table->string('original_name');
                $table->string('mime_type', 100);
                $table->unsignedBigInteger('file_size');
                $table->timestamps();

                $table->index('report_id', 'report_evidences_report_idx');
            });
        }

        $this->migrateLegacyReports();
    }

    /**
     * Salin laporan lama ke skema baru tanpa menghapus sumbernya.
     */
    private function migrateLegacyReports(): void
    {
        if (! Schema::hasTable('account_reports')) {
            return;
        }

        $migrated = 0;
        $skippedOrphanUsers = 0;
        $skippedAlreadyMigrated = 0;

        // chunkById membatasi memori pada database besar; ID legacy dipakai
        // sebagai kursor agar tidak bergantung pada offset yang bergeser.
        DB::table('account_reports')->chunkById(500, function ($legacyRows) use (
            &$migrated,
            &$skippedOrphanUsers,
            &$skippedAlreadyMigrated,
        ): void {
            foreach ($legacyRows as $row) {
                if (DB::table('reports')->where('legacy_report_id', $row->idReport)->exists()) {
                    $skippedAlreadyMigrated++;

                    continue;
                }

                // Lewati laporan yang pengguna sumbernya sudah tidak ada agar
                // FK baru tidak menggagalkan migrasi pada database hasil impor.
                $reporterExists = DB::table('users')->where('id', $row->reporter_user_id)->exists();
                $reportedExists = DB::table('users')->where('id', $row->reported_user_id)->exists();

                if (! $reporterExists || ! $reportedExists) {
                    $skippedOrphanUsers++;

                    continue;
                }

                $reason = trim((string) ($row->reason ?? ''));
                $description = trim((string) ($row->description ?? ''));

                $chronology = $reason;

                if ($description !== '') {
                    $chronology = $chronology === ''
                        ? $description
                        : $chronology."\n\n".$description;
                }

                if ($chronology === '') {
                    $chronology = 'Laporan lama tanpa kronologi.';
                }

                $createdAt = $row->createdAt ?? now();
                $updatedAt = $row->updateAt ?? $createdAt;

                DB::table('reports')->insert([
                    'reporter_user_id' => $row->reporter_user_id,
                    'reported_user_id' => $row->reported_user_id,
                    'category' => 'Lainnya',
                    'chronology' => $chronology,
                    'status' => $this->mapLegacyStatus((string) ($row->status ?? 'pending')),
                    'context' => json_encode([
                        'legacy_reason' => $reason === '' ? null : $reason,
                        'legacy_status' => $row->status,
                    ]),
                    'legacy_report_id' => $row->idReport,
                    'closed_by' => null,
                    'closure_note' => null,
                    'migrated_from_legacy' => true,
                    'created_at' => $createdAt,
                    'updated_at' => $updatedAt,
                ]);

                $migrated++;
            }
        }, 'idReport');

        Log::info('Migrasi laporan legacy account_reports selesai.', [
            'migrated' => $migrated,
            'skipped_orphan_users' => $skippedOrphanUsers,
            'skipped_already_migrated' => $skippedAlreadyMigrated,
        ]);
    }

    private function mapLegacyStatus(string $status): string
    {
        return match ($status) {
            'pending' => 'submitted',
            'reviewed' => 'under_review',
            'resolved' => 'resolved',
            'rejected' => 'rejected',
            default => 'submitted',
        };
    }

    public function down(): void
    {
        Schema::dropIfExists('report_evidences');
        Schema::dropIfExists('report_histories');
        Schema::dropIfExists('reports');
    }
};
