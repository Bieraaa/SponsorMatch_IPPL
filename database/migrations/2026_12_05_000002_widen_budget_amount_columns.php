<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nominal anggaran sponsorship bisa melewati batas INT (2.147.483.647).
 *
 * Contoh nyata: proposal Dies Natalis ITS dengan total Rp3.850.000.000
 * gagal disimpan karena `proposal.budgetMin`/`budgetMax` masih `INT`.
 * Kolom nominal lama dilebarkan ke `BIGINT` agar nilai rupiah besar
 * (miliaran) tetap aman. Kolom baru lain di aplikasi ini sudah memakai
 * `bigInteger`/`unsignedBigInteger`.
 */
return new class extends Migration
{
    /**
     * Kolom nominal lama yang perlu dilebarkan.
     *
     * @var array<string, array<string, bool>> tabel => [kolom => nullable]
     */
    private array $columns = [
        'proposal' => ['budgetMin' => false, 'budgetMax' => false],
        'campaign' => ['budgetMin' => false, 'budgetMax' => false],
        'offer' => ['amount' => true],
    ];

    public function up(): void
    {
        foreach ($this->columns as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $existing = array_filter(
                array_keys($columns),
                fn (string $column): bool => Schema::hasColumn($table, $column),
            );

            if ($existing === []) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($columns, $existing): void {
                foreach ($existing as $column) {
                    $definition = $blueprint->bigInteger($column);

                    if ($columns[$column]) {
                        $definition->nullable();
                    }

                    $definition->change();
                }
            });
        }
    }

    public function down(): void
    {
        // Tidak dipersempit kembali: data bernilai miliaran akan terpotong.
    }
};
