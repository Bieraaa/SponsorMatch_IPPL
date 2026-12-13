<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Seeder utama.
 *
 * Menjalankan seluruh seeder data contoh dengan URUTAN yang benar
 * (mengikuti ketergantungan FOREIGN KEY):
 *
 *   kategori → user (+profil peran) → proposal/campaign →
 *   matches → trackingpipeline → offer → riviews →
 *   subscription → transaksi → data pendukung
 *
 * Sebelum mengisi, tabel domain dikosongkan HANYA bila belum ada data
 * nyata (`data_origin=real`). Bila data nyata sudah ada, seeder menolak
 * berjalan kecuali `--force` diberikan; dengan `--force`, yang dibersihkan
 * hanya baris demo eksplisit (`data_origin=dummy`) dan data nyata tetap utuh.
 * Pengosongan dilakukan dengan urutan terbalik + FOREIGN_KEY_CHECKS
 * dimatikan selama proses, sehingga tidak terhalang aturan RESTRICT.
 * Environment yang diizinkan: local, testing, staging, dengan
 * ALLOW_DEMO_SEED=true. Production selalu ditolak.
 */
class DatabaseSeeder extends Seeder
{
    /**
     * Semua tabel domain (di luar tabel sistem Laravel) dalam urutan
     * yang aman untuk di-TRUNCATE (anak dulu, induk terakhir).
     *
     * @var array<int, string>
     */
    private array $tables = [
        // anak / turunan
        // Tabel langganan BARU (Tahap 2). Baris legacy `transaksi`,
        // `subscription`, `subscriptionplans` di bawah SUDAH ada sejak awal
        // dan sengaja TIDAK diubah atau ditambahkan; skema ERD lama tetap
        // utuh dan tidak dipakai aplikasi.
        'payment_webhook_events', 'usage_tokens', 'payments', 'subscriptions',
        'transaksi', 'subscription', 'subscriptionplans',
        'riviews', 'offer', 'trackingpipeline', 'matches',
        'event_reports', 'follow_up_logs',
        'proposalviewlogs', 'campaignviewlogs',
        'notification', 'bookmark', 'post',
        'loginattemp', 'otp_codes', 'usage_ai',
        'proposal', 'campaign', 'kategori',
        // profil & akun
        'company_profiles', 'eo_profiles', 'users',
    ];

    public function run(): void
    {
        $guard = new DemoSeedGuard;
        $guard->assertEnvironment();

        $force = $guard->forceRequested($this->command);

        if ($guard->hasRealData()) {
            $guard->assertSafeToSeed($force);
            $guard->purgeDemoData();
        } else {
            $this->clearDomainTables();
        }

        $this->call([
            KategoriSeeder::class,
            UserSeeder::class,
            BusinessDataSeeder::class,
            SupportingDataSeeder::class,
        ]);
    }

    /**
     * Kosongkan tabel domain sebelum seeding.
     */
    private function clearDomainTables(): void
    {
        Schema::disableForeignKeyConstraints();

        foreach ($this->tables as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->truncate();
            }
        }

        Schema::enableForeignKeyConstraints();
    }
}
