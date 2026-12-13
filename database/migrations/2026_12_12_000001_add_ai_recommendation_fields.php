<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Kolom AI rekomendasi bersifat ADITIF.
     *
     * - `matches.score` tetap skor rule-based.
     * - `matches.ai_final_score` adalah skor rule-based + bonus AI (0..100).
     * - `data_origin` hanya penanda internal; nilainya tidak boleh dikirim ke UI.
     * - Tidak ada `ai_is_dummy`: status dummy dihitung saat pemrosesan dari
     *   `data_origin` kedua sisi, lalu yang disimpan hanya `ai_data_policy`.
     */
    public function up(): void
    {
        if (Schema::hasTable('matches')) {
            $columns = [
                'ai_relevance' => fn (Blueprint $table) => $table->unsignedTinyInteger('ai_relevance')->nullable(),
                'ai_confidence' => fn (Blueprint $table) => $table->decimal('ai_confidence', 4, 3)->nullable(),
                'ai_bonus' => fn (Blueprint $table) => $table->tinyInteger('ai_bonus')->nullable(),
                'ai_final_score' => fn (Blueprint $table) => $table->unsignedTinyInteger('ai_final_score')->nullable(),
                'ai_reason' => fn (Blueprint $table) => $table->text('ai_reason')->nullable(),
                'ai_opportunities' => fn (Blueprint $table) => $table->json('ai_opportunities')->nullable(),
                'ai_model' => fn (Blueprint $table) => $table->string('ai_model', 64)->nullable(),
                'ai_prompt_version' => fn (Blueprint $table) => $table->string('ai_prompt_version', 32)->nullable(),
                'ai_input_hash' => fn (Blueprint $table) => $table->string('ai_input_hash', 64)->nullable(),
                'ai_status' => fn (Blueprint $table) => $table->string('ai_status', 24)->default('pending'),
                'ai_error' => fn (Blueprint $table) => $table->string('ai_error', 64)->nullable(),
                'ai_generated_at' => fn (Blueprint $table) => $table->timestamp('ai_generated_at')->nullable(),
                'ai_next_retry_at' => fn (Blueprint $table) => $table->timestamp('ai_next_retry_at')->nullable(),
                'ai_data_policy' => fn (Blueprint $table) => $table->string('ai_data_policy', 16)->nullable(),
                'ai_cross_category' => fn (Blueprint $table) => $table->boolean('ai_cross_category')->default(false),
                'ai_exploration' => fn (Blueprint $table) => $table->boolean('ai_exploration')->default(false),
                'ai_list_position' => fn (Blueprint $table) => $table->unsignedSmallInteger('ai_list_position')->nullable(),
            ];

            foreach ($columns as $name => $definition) {
                if (! Schema::hasColumn('matches', $name)) {
                    Schema::table('matches', function (Blueprint $table) use ($definition): void {
                        $definition($table);
                    });
                }
            }

            $this->ensureIndex('matches', ['ai_status', 'ai_next_retry_at'], 'matches_ai_status_retry_index');
            $this->ensureIndex('matches', ['direction', 'ai_generated_at'], 'matches_direction_ai_generated_index');
            $this->ensureIndex('matches', ['ai_exploration'], 'matches_ai_exploration_index');
        }

        $this->addOriginColumn('users', 'users_data_origin_index');
        $this->addOriginColumn('proposal', 'proposal_data_origin_index');
        $this->addOriginColumn('campaign', 'campaign_data_origin_index');
    }

    public function down(): void
    {
        if (Schema::hasTable('matches')) {
            $columns = [
                'ai_relevance',
                'ai_confidence',
                'ai_bonus',
                'ai_final_score',
                'ai_reason',
                'ai_opportunities',
                'ai_model',
                'ai_prompt_version',
                'ai_input_hash',
                'ai_status',
                'ai_error',
                'ai_generated_at',
                'ai_next_retry_at',
                'ai_data_policy',
                'ai_cross_category',
                'ai_exploration',
                'ai_list_position',
            ];

            foreach ($columns as $column) {
                if (Schema::hasColumn('matches', $column)) {
                    Schema::table('matches', function (Blueprint $table) use ($column): void {
                        $table->dropColumn($column);
                    });
                }
            }
        }

        foreach (['users', 'proposal', 'campaign'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'data_origin')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropColumn('data_origin');
                });
            }
        }
    }

    private function addOriginColumn(string $tableName, string $indexName): void
    {
        if (! Schema::hasTable($tableName) || Schema::hasColumn($tableName, 'data_origin')) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($indexName): void {
            $table->string('data_origin', 16)->default('real');
            $table->index('data_origin', $indexName);
        });
    }

    /**
     * @param  array<int, string>  $columns
     */
    private function ensureIndex(string $tableName, array $columns, string $indexName): void
    {
        try {
            Schema::table($tableName, function (Blueprint $table) use ($columns, $indexName): void {
                $table->index($columns, $indexName);
            });
        } catch (Throwable) {
            // Indeks sudah ada (mis. migrasi dijalankan ulang di lingkungan
            // yang pernah menerapkannya). Kolom tetap aman.
        }
    }
};
