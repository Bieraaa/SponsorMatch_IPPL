<?php

/*
 * FIXTURE SINTETIS BERSKALA BESAR UNTUK `recommendations:evaluate --fixture=large`.
 *
 * BUKAN data produksi. 36 proposal dan 36 perusahaan dibuat secara
 * deterministik dengan kategori, anggaran, wilayah, audiens, benefit, dan
 * campaign yang bervariasi. Beberapa perusahaan diberi `account_age_days = 1`
 * untuk menguji bahwa usia akun tidak memengaruhi skor; kolom itu sengaja
 * TIDAK dipakai evaluator saat menulis fixture ke database.
 */

$categories = [
    'Musik',
    'Olahraga',
    'Teknologi',
    'Pendidikan',
    'Seni dan Budaya',
    'Kuliner',
    'Komunitas',
    'Lingkungan',
    'Kesehatan',
    'E-sport',
    'Bisnis dan Kewirausahaan',
    'Fashion dan Gaya Hidup',
    'Sosial dan Kemanusiaan',
    'Otomotif',
    'Film dan Media',
];

$locations = [
    'Bandung', 'Jakarta', 'Surabaya', 'Yogyakarta', 'Malang', 'Semarang',
    'Medan', 'Palembang', 'Makassar', 'Depok', 'Bekasi', 'Papua',
];

$audiences = [
    'Mahasiswa 18-24', 'Masyarakat umum', 'Profesional teknologi', 'Siswa SMA',
    'Komunitas budaya', 'Pecinta kuliner', 'Warga kota', 'Gamer mahasiswa',
];

$benefitOptions = [
    'Logo di backdrop, booth sampling, sebutan MC',
    'Booth, logo kaos',
    'Naming rights, booth demo',
    'Logo sertifikat, booth edukasi',
    'Booth bazar, logo poster',
    'Sampling produk, logo banner',
    'Logo website, booth, konten media sosial',
    'Logo jersey, booth perangkat',
];

$proposals = [];

for ($i = 0; $i < 36; $i++) {
    $category = $categories[$i % count($categories)];
    $base = 80_000_000 + (($i * 37) % 90) * 10_000_000;
    $location = $locations[$i % count($locations)];
    $audience = $audiences[$i % count($audiences)];
    $benefits = $benefitOptions[$i % count($benefitOptions)];
    $month = ($i % 12) + 1;
    $year = 2027 + intdiv($i, 12);

    $events = [];
    if ($i % 3 !== 2) {
        $events = [
            ['title' => 'Pembukaan '.$category, 'type' => 'opening', 'budget' => intdiv($base, 5)],
            ['title' => 'Kegiatan Utama '.$category, 'type' => $i % 2 === 0 ? 'kompetisi' : 'workshop', 'budget' => intdiv($base * 2, 5)],
        ];
    }

    $proposals[] = [
        'title' => 'Proposal Skala '.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT).' — '.$category,
        'category' => $category,
        'budgetMin' => $base,
        'budgetMax' => $base + 50_000_000,
        'start_date' => sprintf('%04d-%02d-10', $year, $month),
        'end_date' => sprintf('%04d-%02d-12', $year, $month),
        'location' => $location,
        'target_audience' => $audience,
        'description' => 'Proposal sintetis skala besar untuk menguji cakupan dan paparan rekomendasi.',
        'benefits' => $benefits,
        'events' => $events,
    ];
}

$companies = [];

for ($i = 0; $i < 36; $i++) {
    $primary = $categories[($i * 2) % count($categories)];
    $secondary = $categories[($i * 2 + 1) % count($categories)];
    $tertiary = $categories[($i * 2 + 3) % count($categories)];
    $min = 50_000_000 + (($i * 13) % 12) * 25_000_000;
    $max = 300_000_000 + (($i * 17) % 18) * 50_000_000;
    $isNew = $i % 9 === 0;
    $name = $isNew
        ? 'Perusahaan Baru '.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT)
        : 'PT Sponsor Skala '.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT);

    $campaign = null;
    if ($i % 2 === 0) {
        $campaign = [
            'title' => 'Campaign Skala '.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT),
            'category' => $primary,
            'budgetMin' => $min,
            'budgetMax' => $max,
            'periodStart' => sprintf('%04d-%02d-01', 2027 + intdiv($i, 12), ($i % 12) + 1),
            'periodEnd' => sprintf('%04d-%02d-28', 2027 + intdiv($i, 12), ($i % 12) + 1),
            'status' => 'active',
        ];
    }

    $companies[] = [
        'companyName' => $name,
        'industry' => $primary,
        'sponsorship_min' => $min,
        'sponsorship_max' => $max,
        'categories' => array_values(array_unique([$primary, $secondary, $tertiary])),
        'campaign' => $campaign,
        'account_age_days' => $isNew ? 1 : 400 + $i,
    ];
}

return [
    'categories' => $categories,
    'proposals' => $proposals,
    'companies' => $companies,
];
