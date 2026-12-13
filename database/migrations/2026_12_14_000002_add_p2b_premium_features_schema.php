<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Migrasi aditif Fase P2b (fitur Premium tahap 2):
 * 1. `campaign_view_logs`            — pencatatan tampilan campaign oleh EO (KF-5.4;
 *                                      terpisah dari tabel legacy `campaignviewlogs`).
 * 2. `proactive_match_notifications` — ledger anti-spam notifikasi match proaktif (KF-8.2;
 *                                      1x per pasangan proposal-perusahaan selamanya).
 * 3. `saved_filters`                 — filter lanjutan tersimpan untuk Premium (KF-3.4).
 * 4. `followup_mutes`                — kontrol bisu follow-up per EO oleh perusahaan (KF-8.5).
 * 5. `auto_followup_logs`            — pencatatan frekuensi follow-up otomatis 30 hari (KF-8.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        $campaignUnsigned = $this->isColumnUnsigned('campaign', 'idCampaign');
        $proposalUnsigned = $this->isColumnUnsigned('proposal', 'idProposal');

        if (! Schema::hasTable('campaign_view_logs')) {
            Schema::create('campaign_view_logs', function (Blueprint $table) use ($campaignUnsigned): void {
                $table->id();
                if ($campaignUnsigned) {
                    $table->unsignedInteger('campaign_id');
                } else {
                    $table->integer('campaign_id');
                }
                $table->foreignId('viewer_user_id')->constrained('users')->cascadeOnDelete();
                $table->timestamp('first_viewed_at');
                $table->timestamp('last_viewed_at');
                $table->unsignedInteger('view_count')->default(1);

                $table->unique(['campaign_id', 'viewer_user_id'], 'campaign_view_logs_campaign_viewer_unique');
                $table->index(['campaign_id', 'last_viewed_at'], 'campaign_view_logs_campaign_last_idx');
                $table->foreign('campaign_id', 'campaign_view_logs_campaign_fk')
                    ->references('idCampaign')
                    ->on('campaign')
                    ->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('proactive_match_notifications')) {
            Schema::create('proactive_match_notifications', function (Blueprint $table) use ($proposalUnsigned): void {
                $table->id();
                if ($proposalUnsigned) {
                    $table->unsignedInteger('proposal_id');
                } else {
                    $table->integer('proposal_id');
                }
                $table->foreignId('company_user_id')->constrained('users')->cascadeOnDelete();
                $table->unsignedTinyInteger('score');
                $table->timestamp('notified_at');

                $table->unique(['proposal_id', 'company_user_id'], 'proactive_match_proposal_company_unique');
                $table->index(['company_user_id', 'notified_at'], 'proactive_match_company_date_idx');
                $table->foreign('proposal_id', 'proactive_match_proposal_fk')
                    ->references('idProposal')
                    ->on('proposal')
                    ->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('saved_filters')) {
            Schema::create('saved_filters', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('name', 80);
                $table->string('context', 40);
                $table->json('filters');
                $table->timestamps();

                $table->index(['user_id', 'context'], 'saved_filters_user_context_idx');
            });
        }

        if (! Schema::hasTable('followup_mutes')) {
            Schema::create('followup_mutes', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('company_user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('eo_user_id')->constrained('users')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['company_user_id', 'eo_user_id'], 'followup_mutes_company_eo_unique');
            });
        }

        if (! Schema::hasTable('auto_followup_logs')) {
            Schema::create('auto_followup_logs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('eo_user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('company_user_id')->constrained('users')->cascadeOnDelete();
                $table->unsignedInteger('tracking_id')->nullable();
                $table->timestamp('sent_at');

                $table->index(['eo_user_id', 'company_user_id', 'sent_at'], 'auto_followup_pair_sent_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('auto_followup_logs');
        Schema::dropIfExists('followup_mutes');
        Schema::dropIfExists('saved_filters');
        Schema::dropIfExists('proactive_match_notifications');
        Schema::dropIfExists('campaign_view_logs');
    }

    /**
     * Cocokkan tipe signed/unsigned terhadap kolom induk MySQL (ERD legacy vs DB baru).
     */
    private function isColumnUnsigned(string $table, string $column): bool
    {
        $driver = DB::connection()->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return true;
        }

        $row = DB::selectOne(
            'SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column],
        );

        if ($row === null || ! isset($row->COLUMN_TYPE)) {
            return true;
        }

        return str_contains(strtolower((string) $row->COLUMN_TYPE), 'unsigned');
    }
};
