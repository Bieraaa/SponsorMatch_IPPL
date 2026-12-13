<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Kategori event/campaign. Dipakai sebagai acuan `idKategori` di
 * tabel `proposal` dan `campaign`.
 *
 * Seeder ini idempoten: kategori dicari berdasarkan nama, bukan ID.
 */
class KategoriSeeder extends Seeder
{
    public function run(): void
    {
        $kategori = [
            ['name' => 'Musik & Konser', 'deskripsiKategori' => 'Festival, konser, pertunjukan musik'],
            ['name' => 'Teknologi', 'deskripsiKategori' => 'Hackathon, seminar, konferensi teknologi'],
            ['name' => 'Olahraga', 'deskripsiKategori' => 'Turnamen, maraton, kompetisi olahraga'],
            ['name' => 'Pendidikan', 'deskripsiKategori' => 'Workshop, pelatihan, seminar edukasi'],
            ['name' => 'Seni & Budaya', 'deskripsiKategori' => 'Pameran, teater, festival budaya'],
            ['name' => 'Kesehatan', 'deskripsiKategori' => 'Bakti sosial, kampanye kesehatan'],
            ['name' => 'Lingkungan', 'deskripsiKategori' => 'Program penghijauan, daur ulang, dan kampanye lingkungan'],
        ];

        foreach ($kategori as $row) {
            DB::table('kategori')->updateOrInsert(
                ['name' => $row['name']],
                ['deskripsiKategori' => $row['deskripsiKategori']],
            );
        }
    }
}
