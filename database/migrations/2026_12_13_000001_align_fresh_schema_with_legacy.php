<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase C2 — Menyamakan skema DB MySQL baru (hasil `php artisan migrate` dari nol)
 * dengan DB utama hasil impor ERD (`SponsorMatch`), secara aditif & idempoten.
 *
 * Latar belakang:
 *   DB utama berasal dari impor DDL ERD sehingga sudah memiliki FK `matches`,
 *   UNIQUE `riviews(idTracking, from_user_id)`, 5 indeks performa, kolom
 *   `matches.factors` bertipe `json`, dan `matches.generateAt NOT NULL DEFAULT
 *   CURRENT_TIMESTAMP`. Pada DB baru yang dibuat dari migrasi Laravel, hal-hal
 *   tersebut belum ada.
 *
 * Pengaman:
 *   - Hanya berjalan pada MySQL/MariaDB (SQLite dilewati).
 *   - Setiap langkah mengecek keberadaan struktur lebih dulu; pada DB hasil
 *     impor ERD seluruh langkah menjadi no-op.
 *   - Bila ditemukan data pelanggar (baris yatim, JSON tidak valid, generateAt
 *     NULL, atau ulasan ganda), migrasi TIDAK menghapus/mengubah data — langkah
 *     tersebut dilewati dengan peringatan jumlah baris pelanggar.
 *   - `down()` HANYA menghapus constraint/indeks bernama `*_align_*` milik
 *     migrasi ini, tidak pernah menyentuh constraint bawaan DB utama.
 */
return new class extends Migration
{
    private const FK_MATCHES_PROPOSAL = 'matches_idproposal_align_foreign';

    private const FK_MATCHES_CAMPAIGN = 'matches_idcampaign_align_foreign';

    private const UQ_RIVIEWS_ONCE = 'riviews_tracking_from_user_align_unique';

    /**
     * Daftar 5 indeks performa dari DB utama: [tabel, nama_indeks_align, kolom[]].
     *
     * @var array<int, array{0: string, 1: string, 2: array<int, string>}>
     */
    private const ALIGN_INDEXES = [
        ['loginattemp', 'loginattemp_attempted_at_align_index', ['attemptedAt']],
        ['loginattemp', 'loginattemp_email_attempted_at_align_index', ['email', 'attemptedAt']],
        ['loginattemp', 'loginattemp_ip_attempted_at_align_index', ['ip_adrress', 'attemptedAt']],
        ['proposalviewlogs', 'proposalviewlogs_proposal_viewer_align_index', ['idProposal', 'idViewer']],
        ['trackingpipeline', 'trackingpipeline_stage_align_index', ['stage']],
    ];

    public function up(): void
    {
        if (! $this->isMySql()) {
            return;
        }

        // 1. FK `matches.idProposal -> proposal(idProposal) ON DELETE CASCADE`
        $this->alignMatchesProposalForeignKey();

        // 2. FK `matches.idCampaign -> campaign(idCampaign) ON DELETE CASCADE`
        $this->alignMatchesCampaignForeignKey();

        // 3. `matches.factors`: text -> json (hanya bila seluruh nilai non-null valid JSON)
        $this->alignMatchesFactorsToJson();

        // 4. `matches.generateAt`: NOT NULL DEFAULT CURRENT_TIMESTAMP (hanya bila 0 baris NULL)
        $this->alignMatchesGenerateAtNotNull();

        // 5. `riviews`: UNIQUE(idTracking, from_user_id) (hanya bila 0 duplikat)
        $this->alignRiviewsUnique();

        // 6. 5 indeks performa pada loginattemp, proposalviewlogs, trackingpipeline
        foreach (self::ALIGN_INDEXES as [$table, $indexName, $columns]) {
            $this->alignIndex($table, $indexName, $columns);
        }
    }

    public function down(): void
    {
        if (! $this->isMySql()) {
            return;
        }

        // Hapus HANYA constraint/indeks bernama `*_align_*` milik migrasi ini.
        $this->dropForeignKeyByName('matches', self::FK_MATCHES_CAMPAIGN);
        $this->dropIndexByName('matches', self::FK_MATCHES_CAMPAIGN);
        $this->dropForeignKeyByName('matches', self::FK_MATCHES_PROPOSAL);
        $this->dropIndexByName('matches', self::FK_MATCHES_PROPOSAL);
        $this->dropIndexByName('riviews', self::UQ_RIVIEWS_ONCE);

        foreach (self::ALIGN_INDEXES as [$table, $indexName]) {
            $this->dropIndexByName($table, $indexName);
        }
    }

    private function alignMatchesProposalForeignKey(): void
    {
        if (! Schema::hasTable('matches') || ! Schema::hasTable('proposal')) {
            return;
        }

        if ($this->hasForeignKey('matches', 'idProposal', 'proposal')) {
            return;
        }

        $orphans = (int) DB::table('matches as m')
            ->leftJoin('proposal as p', 'p.idProposal', '=', 'm.idProposal')
            ->whereNotNull('m.idProposal')
            ->whereNull('p.idProposal')
            ->count();

        if ($orphans > 0) {
            $this->warn("Melewati FK matches.idProposal -> proposal: ditemukan {$orphans} baris matches yatim (tanpa proposal induk).");

            return;
        }

        DB::statement(
            'ALTER TABLE `matches` ADD CONSTRAINT `'.self::FK_MATCHES_PROPOSAL.'` '.
            'FOREIGN KEY (`idProposal`) REFERENCES `proposal`(`idProposal`) ON DELETE CASCADE'
        );
    }

    private function alignMatchesCampaignForeignKey(): void
    {
        if (! Schema::hasTable('matches') || ! Schema::hasTable('campaign')) {
            return;
        }

        if ($this->hasForeignKey('matches', 'idCampaign', 'campaign')) {
            return;
        }

        $orphans = (int) DB::table('matches as m')
            ->leftJoin('campaign as c', 'c.idCampaign', '=', 'm.idCampaign')
            ->whereNotNull('m.idCampaign')
            ->whereNull('c.idCampaign')
            ->count();

        if ($orphans > 0) {
            $this->warn("Melewati FK matches.idCampaign -> campaign: ditemukan {$orphans} baris matches yatim (tanpa campaign induk).");

            return;
        }

        DB::statement(
            'ALTER TABLE `matches` ADD CONSTRAINT `'.self::FK_MATCHES_CAMPAIGN.'` '.
            'FOREIGN KEY (`idCampaign`) REFERENCES `campaign`(`idCampaign`) ON DELETE CASCADE'
        );
    }

    private function alignMatchesFactorsToJson(): void
    {
        if (! Schema::hasTable('matches') || ! Schema::hasColumn('matches', 'factors')) {
            return;
        }

        $column = $this->columnInfo('matches', 'factors');

        if ($column === null || strtolower($column['data_type']) === 'json') {
            return;
        }

        $invalidRows = (int) DB::table('matches')
            ->whereNotNull('factors')
            ->whereRaw('NOT JSON_VALID(`factors`)')
            ->count();

        if ($invalidRows > 0) {
            $this->warn("Melewati konversi matches.factors ke JSON: ditemukan {$invalidRows} baris dengan JSON tidak valid.");

            return;
        }

        DB::statement('ALTER TABLE `matches` MODIFY `factors` JSON NULL');
    }

    private function alignMatchesGenerateAtNotNull(): void
    {
        if (! Schema::hasTable('matches') || ! Schema::hasColumn('matches', 'generateAt')) {
            return;
        }

        $column = $this->columnInfo('matches', 'generateAt');

        if ($column === null) {
            return;
        }

        $isNotNull = strtoupper($column['is_nullable']) === 'NO';
        $hasCurrentDefault = str_contains(strtoupper((string) ($column['column_default'] ?? '')), 'CURRENT_TIMESTAMP');

        if ($isNotNull && $hasCurrentDefault) {
            return;
        }

        $nullRows = (int) DB::table('matches')->whereNull('generateAt')->count();

        if ($nullRows > 0) {
            $this->warn("Melewati pengubahan matches.generateAt ke NOT NULL DEFAULT CURRENT_TIMESTAMP: ditemukan {$nullRows} baris bernilai NULL.");

            return;
        }

        DB::statement('ALTER TABLE `matches` MODIFY `generateAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
    }

    private function alignRiviewsUnique(): void
    {
        if (! Schema::hasTable('riviews')) {
            return;
        }

        if ($this->hasIndexWithColumns('riviews', ['idTracking', 'from_user_id'], uniqueOnly: true)) {
            return;
        }

        $dupRow = DB::selectOne(
            'SELECT COUNT(*) AS cnt FROM ('.
            'SELECT 1 FROM `riviews` GROUP BY `idTracking`, `from_user_id` HAVING COUNT(*) > 1'.
            ') AS dup'
        );
        $dupArr = $dupRow !== null ? (array) $dupRow : [];
        $duplicates = (int) ($dupArr['cnt'] ?? 0);

        if ($duplicates > 0) {
            $this->warn("Melewati UNIQUE riviews(idTracking, from_user_id): ditemukan {$duplicates} pasangan duplikat.");

            return;
        }

        DB::statement(
            'ALTER TABLE `riviews` ADD CONSTRAINT `'.self::UQ_RIVIEWS_ONCE.'` UNIQUE (`idTracking`, `from_user_id`)'
        );
    }

    /**
     * @param  array<int, string>  $columns
     */
    private function alignIndex(string $table, string $indexName, array $columns): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        foreach ($columns as $column) {
            if (! Schema::hasColumn($table, $column)) {
                return;
            }
        }

        if ($this->hasIndexWithColumns($table, $columns, uniqueOnly: false)) {
            return;
        }

        $quotedCols = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $columns));
        DB::statement("ALTER TABLE `{$table}` ADD INDEX `{$indexName}` ({$quotedCols})");
    }

    private function hasForeignKey(string $table, string $column, string $referencedTable): bool
    {
        $db = DB::connection()->getDatabaseName();

        return DB::select(
            'SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE '.
            'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ? '.
            'AND REFERENCED_TABLE_NAME = ?',
            [$db, $table, $column, $referencedTable]
        ) !== [];
    }

    /**
     * @param  array<int, string>  $columns
     */
    private function hasIndexWithColumns(string $table, array $columns, bool $uniqueOnly): bool
    {
        $db = DB::connection()->getDatabaseName();
        $target = implode(',', $columns);

        $rows = DB::select(
            'SELECT INDEX_NAME, NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ",") AS cols '.
            'FROM information_schema.STATISTICS '.
            'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? '.
            'GROUP BY INDEX_NAME, NON_UNIQUE',
            [$db, $table]
        );

        foreach ($rows as $row) {
            $arr = (array) $row;
            if ($uniqueOnly && (int) ($arr['NON_UNIQUE'] ?? 1) !== 0) {
                continue;
            }

            if (strtolower((string) ($arr['cols'] ?? '')) === strtolower($target)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{data_type: string, is_nullable: string, column_default: ?string}|null
     */
    private function columnInfo(string $table, string $column): ?array
    {
        $db = DB::connection()->getDatabaseName();

        $row = DB::selectOne(
            'SELECT DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT '.
            'FROM information_schema.COLUMNS '.
            'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$db, $table, $column]
        );

        if ($row === null) {
            return null;
        }

        $arr = (array) $row;

        return [
            'data_type' => (string) ($arr['DATA_TYPE'] ?? ''),
            'is_nullable' => (string) ($arr['IS_NULLABLE'] ?? ''),
            'column_default' => isset($arr['COLUMN_DEFAULT']) ? (string) $arr['COLUMN_DEFAULT'] : null,
        ];
    }

    private function dropForeignKeyByName(string $table, string $constraintName): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        $db = DB::connection()->getDatabaseName();

        $exists = DB::select(
            'SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS '.
            'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = ?',
            [$db, $table, $constraintName, 'FOREIGN KEY']
        );

        if ($exists !== []) {
            DB::statement("ALTER TABLE `{$table}` DROP FOREIGN KEY `{$constraintName}`");
        }
    }

    private function dropIndexByName(string $table, string $indexName): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        $db = DB::connection()->getDatabaseName();

        $leadingColRow = DB::selectOne(
            'SELECT COLUMN_NAME FROM information_schema.STATISTICS '.
            'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ? AND SEQ_IN_INDEX = 1',
            [$db, $table, $indexName]
        );

        if ($leadingColRow === null) {
            return;
        }

        $leadingArr = (array) $leadingColRow;
        $leadingCol = (string) ($leadingArr['COLUMN_NAME'] ?? '');

        if ($leadingCol === '') {
            return;
        }

        // MySQL InnoDB otomatis menghapus indeks implisit FK saat indeks komposit
        // baru berawalan kolom FK yang sama ditambahkan. Jika kolom awal indeks ini
        // dipakai oleh FK dan tidak ada indeks lain berawalan kolom itu, pulihkan
        // indeks pendamping FK dalam satu ALTER TABLE agar tidak memicu error 1553.
        $usedByFk = DB::select(
            'SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE '.
            'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ? '.
            'AND REFERENCED_TABLE_NAME IS NOT NULL',
            [$db, $table, $leadingCol]
        ) !== [];

        if ($usedByFk) {
            $otherBackingIndex = DB::select(
                'SELECT INDEX_NAME FROM information_schema.STATISTICS '.
                'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ? '.
                'AND SEQ_IN_INDEX = 1 AND INDEX_NAME <> ?',
                [$db, $table, $leadingCol, $indexName]
            );

            if ($otherBackingIndex === []) {
                $fallbackName = strtolower("{$table}_{$leadingCol}_foreign");
                DB::statement(
                    "ALTER TABLE `{$table}` ADD INDEX `{$fallbackName}` (`{$leadingCol}`), DROP INDEX `{$indexName}`"
                );

                return;
            }
        }

        DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$indexName}`");
    }

    private function warn(string $message): void
    {
        fwrite(STDERR, "[PERINGATAN MIGRASI C2] {$message}\n");
    }

    private function isMySql(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }
};
