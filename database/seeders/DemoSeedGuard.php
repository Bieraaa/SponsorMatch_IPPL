<?php

namespace Database\Seeders;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Penjaga pusat seluruh seeder data contoh.
 *
 * Aturan:
 * - hanya boleh berjalan bila APP_ENV = local, testing, atau staging;
 * - wajib opt-in eksplisit lewat `config('demo.allow_seed')` (berasal dari
 *   ALLOW_DEMO_SEED, dibaca di `config/demo.php` agar tetap tersedia
 *   setelah `config:cache`);
 * - production selalu ditolak, termasuk lewat `--class` atau `--force`;
 * - bila database sudah berisi data nyata (`data_origin=real`), seeder
 *   menolak menghapus apa pun kecuali pengguna memberi `--force`;
 * - saat `--force` dipakai, hanya baris demo eksplisit
 *   (`data_origin=dummy`) yang dibersihkan. Baris nyata tidak disentuh.
 */
final class DemoSeedGuard
{
    /** @var array<int, string> */
    public const ALLOWED_ENVIRONMENTS = ['local', 'testing', 'staging'];

    public function environment(): string
    {
        return (string) config('app.env');
    }

    public function allowDemoSeed(): bool
    {
        return (bool) config('demo.allow_seed', false);
    }

    public function forceRequested(?Command $command = null): bool
    {
        if ($command !== null && $command->hasOption('force') && $command->option('force')) {
            return true;
        }

        return (bool) config('demo.force_seed', false);
    }

    /**
     * Tolak environment yang tidak diizinkan atau tanpa opt-in.
     */
    public function assertEnvironment(): void
    {
        $environment = $this->environment();

        if (! in_array($environment, self::ALLOWED_ENVIRONMENTS, true)) {
            throw new RuntimeException(
                'Seeder data contoh menolak dijalankan. Hanya boleh pada APP_ENV=local, '
                .'testing, atau staging dengan ALLOW_DEMO_SEED=true. Environment saat ini: '
                .$environment.'. Production tidak pernah boleh menerima data contoh; '
                .'jangan menjalankan `php artisan db:seed` tanpa `--class` pada database nyata.'
            );
        }

        if (! $this->allowDemoSeed()) {
            throw new RuntimeException(
                'Seeder data contoh menolak dijalankan. Set ALLOW_DEMO_SEED=true secara '
                .'eksplisit untuk mengizinkan pengisian data contoh pada environment '
                .$environment.'.'
            );
        }
    }

    /**
     * Apakah database sudah berisi data nyata.
     */
    public function hasRealData(): bool
    {
        foreach (['users', 'proposal', 'campaign'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $query = DB::table($table);

            if (Schema::hasColumn($table, 'data_origin')) {
                $query->where(function ($query): void {
                    $query->where('data_origin', 'real')->orWhereNull('data_origin');
                });
            }

            if ($query->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tolak penghapusan data nyata tanpa `--force`.
     */
    public function assertSafeToSeed(bool $force): void
    {
        if (! $this->hasRealData()) {
            return;
        }

        if (! $force) {
            throw new RuntimeException(
                'Database sudah berisi data nyata (`data_origin=real`). Seeder data contoh '
                .'menolak menghapus atau menimpa data tersebut. Jalankan ulang dengan '
                .'`--force` bila Anda benar-benar ingin membersihkan HANYA baris demo '
                .'(`data_origin=dummy`) lalu mengisi ulang data contoh.'
            );
        }
    }

    /**
     * Bersihkan hanya baris demo eksplisit beserta turunannya.
     *
     * Baris dengan `data_origin=real` (atau tanpa penanda) tidak pernah
     * dihapus di sini.
     */
    public function purgeDemoData(): void
    {
        $userIds = $this->demoIds('users', 'id');
        $proposalIds = $this->demoIds('proposal', 'idProposal');
        $campaignIds = $this->demoIds('campaign', 'idCampaign');

        $trackingIds = [];
        if (Schema::hasTable('trackingpipeline') && ($userIds !== [] || $proposalIds !== [])) {
            $query = DB::table('trackingpipeline');
            $query->where(function ($query) use ($userIds, $proposalIds): void {
                if ($proposalIds !== []) {
                    $query->whereIn('idProposal', $proposalIds);
                }
                if ($userIds !== []) {
                    $query->orWhereIn('company_user_id', $userIds);
                }
            });

            $trackingIds = $query->pluck('idTracking')->all();
            $query->delete();
        }

        foreach (['offer', 'riviews', 'event_reports', 'follow_up_logs'] as $table) {
            $this->deleteWhereIn($table, 'idTracking', $trackingIds);
        }

        $this->deleteWhereIn('matches', 'idProposal', $proposalIds);
        $this->deleteWhereIn('matches', 'idCampaign', $campaignIds);
        $this->deleteWhereIn('matches', 'company_user_id', $userIds);

        $this->deleteWhereIn('proposalviewlogs', 'idProposal', $proposalIds);
        $this->deleteWhereIn('proposalviewlogs', 'idViewer', $userIds);
        $this->deleteWhereIn('campaignviewlogs', 'idCampaign', $campaignIds);
        $this->deleteWhereIn('campaignviewlogs', 'idViewer', $userIds);

        $legacySubscriptionIds = [];
        if (Schema::hasTable('subscription') && $userIds !== []) {
            $legacySubscriptionIds = DB::table('subscription')->whereIn('idUser', $userIds)->pluck('idSubscription')->all();
            DB::table('subscription')->whereIn('idUser', $userIds)->delete();
        }
        $this->deleteWhereIn('transaksi', 'idSubscription', $legacySubscriptionIds);

        foreach ([
            'notification' => ['idUser'],
            'bookmark' => ['idUser', 'saved_user_id'],
            'loginattemp' => ['idUser'],
            'otp_codes' => ['idUser'],
            'usage_ai' => ['idUser'],
            'post' => ['idUser'],
            'payments' => ['user_id'],
            'subscriptions' => ['user_id'],
            'usage_tokens' => ['user_id'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                $this->deleteWhereIn($table, $column, $userIds);
            }
        }

        $this->deleteWhereIn('proposal', 'idProposal', $proposalIds);
        $this->deleteWhereIn('campaign', 'idCampaign', $campaignIds);
        $this->deleteWhereIn('users', 'id', $userIds);
    }

    /**
     * @return array<int, int|string>
     */
    private function demoIds(string $table, string $column): array
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'data_origin')) {
            return [];
        }

        return DB::table($table)->where('data_origin', 'dummy')->pluck($column)->all();
    }

    /**
     * @param  array<int, int|string>  $ids
     */
    private function deleteWhereIn(string $table, string $column, array $ids): void
    {
        if ($ids === [] || ! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        DB::table($table)->whereIn($column, $ids)->delete();
    }
}
