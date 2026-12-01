<?php

/*
 |--------------------------------------------------------------------------
 | Rekomendasi SponsorMatch — aturan transparan
 |--------------------------------------------------------------------------
 |
 | Semua bobot, ambang, dan batas pencocokan ada di sini. Tidak ada LLM,
 | embedding, atau penentu skor eksternal. Skor adalah rata-rata tertimbang
 | dari komponen yang datanya tersedia; komponen tanpa data dikeluarkan dan
 | dilaporkan sebagai "data kurang".
 |
 */

return [
    'weights' => [
        'category' => 0.28,
        'budget' => 0.24,
        'audience' => 0.16,
        'timing' => 0.12,
        'location' => 0.08,
        'benefits' => 0.12,
    ],

    'levels' => [
        'Sangat cocok' => 78,
        'Cocok' => 58,
        'Cukup' => 0,
    ],

    'limits' => [
        'max_candidates' => 24,
        'max_active_campaigns' => 5,
        'max_reasons' => 3,
        'max_factor_chars' => 140,
    ],

    /*
     | Skor dua tingkat: proposal + tiap rangkaian acara. Bonus dihitung dari
     | KATEGORI kegiatan yang berbeda, bukan dari banyaknya baris. Menambah
     | rangkaian dengan jenis yang sama tidak menaikkan skor.
     */
    'event_scoring' => [
        'enabled' => true,
        'per_distinct_category' => 2,
        'max_bonus' => 6,
        'max_distinct' => 3,
        'min_event_score' => 50,
        'type_categories' => [
            'opening' => 'lainnya',
            'kompetisi' => 'olahraga',
            'seminar/talkshow' => 'pendidikan',
            'pameran/bazar' => 'kuliner',
            'hiburan' => 'musik',
            'workshop' => 'pendidikan',
            'penutupan' => 'lainnya',
            'lainnya' => 'lainnya',
        ],
    ],

    /*
     | Pita seri: selisih skor <= delta dianggap seimbang dan urutannya
     | diputus oleh benih stabil hash(id akun + tanggal), bukan preferensi
     | akun tetap. Refresh hanya menghitung ulang dengan benih yang sama.
     */
    'series_band' => [
        'delta' => 2,
        'seed_salt' => 'sponsormatch-series',
    ],

    /*
     | Satu slot di antara N rekomendasi teratas dipesan untuk akun yang
     | jarang tampil. Akun harus tetap memenuhi syarat mutlak (verified,
     | active, bukan admin, profil lengkap).
     */
    'cold_start' => [
        'slots' => 1,
        'top_n' => 5,
        'max_impressions' => 2,
        'label' => 'Slot eksposur akun jarang tampil',
    ],

    'evaluation' => [
        'label_directory' => 'tests/Fixtures/labels',
        'precision_at' => [3, 5],
    ],

    /*
     | Kategori resmi beserta sinonim Bahasa Indonesia dan Inggris.
     | `sensitive` = tidak pernah disimpulkan dari teks bebas; hanya dipakai
     | bila perusahaan memilih atau mengecualikannya sendiri.
     */
    'taxonomy' => [
        'musik' => [
            'label' => 'Musik',
            'synonyms' => ['musik', 'music', 'konser', 'concert', 'festival musik', 'live music', 'band'],
        ],
        'olahraga' => [
            'label' => 'Olahraga',
            'synonyms' => ['olahraga', 'sport', 'sports', 'fun run', 'lari', 'sepak bola', 'football', 'marathon', 'turnamen olahraga'],
        ],
        'teknologi' => [
            'label' => 'Teknologi',
            'synonyms' => ['teknologi', 'technology', 'tech', 'digital', 'it', 'software', 'startup', 'hackathon', 'ai'],
        ],
        'pendidikan' => [
            'label' => 'Pendidikan',
            'synonyms' => ['pendidikan', 'education', 'akademik', 'academic', 'seminar', 'workshop', 'kampus', 'campus', 'olimpiade sains'],
        ],
        'seni_budaya' => [
            'label' => 'Seni dan Budaya',
            'synonyms' => ['seni', 'budaya', 'art', 'culture', 'batik', 'tenun', 'pameran seni', 'pertunjukan'],
        ],
        'kuliner' => [
            'label' => 'Kuliner',
            'synonyms' => ['kuliner', 'culinary', 'food', 'makanan', 'bazar kuliner', 'food festival', 'sampling'],
        ],
        'komunitas' => [
            'label' => 'Komunitas',
            'synonyms' => ['komunitas', 'community', 'warga', 'car free day', 'aktivasi komunitas'],
        ],
        'lingkungan' => [
            'label' => 'Lingkungan',
            'synonyms' => ['lingkungan', 'environment', 'green', 'hijau', 'ramah lingkungan', 'keberlanjutan', 'sustainability'],
        ],
        'kesehatan' => [
            'label' => 'Kesehatan',
            'synonyms' => ['kesehatan', 'health', 'seminar kesehatan', 'skrining', 'wellness'],
        ],
        'esport' => [
            'label' => 'E-sport',
            'synonyms' => ['e-sport', 'esport', 'e sport', 'gaming', 'game', 'turnamen game', 'mlbb', 'valorant'],
        ],
        'bisnis' => [
            'label' => 'Bisnis dan Kewirausahaan',
            'synonyms' => ['bisnis', 'business', 'kewirausahaan', 'entrepreneurship', 'umkm', 'startup bisnis', 'investasi'],
        ],
        'fashion' => [
            'label' => 'Fashion dan Gaya Hidup',
            'synonyms' => ['fashion', 'gaya hidup', 'lifestyle', 'mode', 'busana', 'fashion show'],
        ],
        'sosial' => [
            'label' => 'Sosial dan Kemanusiaan',
            'synonyms' => ['sosial', 'social', 'kemanusiaan', 'humanitarian', 'donasi', 'charity', 'csr'],
        ],
        'otomotif' => [
            'label' => 'Otomotif',
            'synonyms' => ['otomotif', 'automotive', 'mobil', 'motor', 'car show', 'balapan'],
        ],
        'film_media' => [
            'label' => 'Film dan Media',
            'synonyms' => ['film', 'media', 'sinema', 'cinema', 'pemutaran film', 'film festival', 'podcast'],
        ],
        'keagamaan' => [
            'label' => 'Keagamaan',
            'synonyms' => ['keagamaan', 'agama', 'religious', 'religion', 'islam', 'kristen', 'hindu', 'buddha'],
            'sensitive' => true,
        ],
        'politik' => [
            'label' => 'Politik dan Pemerintahan',
            'synonyms' => ['politik', 'political', 'politics', 'pemerintahan', 'government', 'pemilu', 'election'],
            'sensitive' => true,
        ],
        'lainnya' => [
            'label' => 'Lainnya',
            'synonyms' => ['lainnya', 'other', 'umum', 'general'],
        ],
    ],

    'stop_words' => [
        'dan', 'yang', 'untuk', 'dengan', 'dari', 'pada', 'di', 'ke', 'atau', 'para', 'the', 'and', 'for', 'with',
    ],

    /*
     |--------------------------------------------------------------------------
     | Hierarki wilayah (lunak)
     |--------------------------------------------------------------------------
     | Normalisasi: kota -> provinsi -> pulau -> nasional. "Nasional" cocok
     | dengan semua wilayah. Wilayah hanya berpengaruh bila campaign
     | benar-benar menyebut preferensi; tanpa preferensi komponen ini
     | dikeluarkan dari skor ("data kurang"), bukan dianggap nol.
     */
    'regions' => [
        'national' => ['nasional', 'indonesia', 'seluruh indonesia', 'nationwide', 'national'],
        'aliases' => [
            'bdg' => 'bandung',
            'kota bandung' => 'bandung',
            'bandung kota' => 'bandung',
            'jabar' => 'jawa barat',
            'provinsi jawa barat' => 'jawa barat',
            'jakarta' => 'jakarta',
            'dki jakarta' => 'jakarta',
            'dkijakarta' => 'jakarta',
            'jkt' => 'jakarta',
            'sby' => 'surabaya',
            'kota surabaya' => 'surabaya',
            'jatim' => 'jawa timur',
            'provinsi jawa timur' => 'jawa timur',
            'jateng' => 'jawa tengah',
            'yogya' => 'yogyakarta',
            'diy' => 'yogyakarta',
            'smg' => 'semarang',
            'mdn' => 'medan',
            'sumut' => 'sumatera utara',
            'makassar' => 'makassar',
            'sulsel' => 'sulawesi selatan',
            'papua barat' => 'papua barat',
            'papua' => 'papua',
        ],
        'cities' => [
            'bandung' => ['province' => 'jawa barat', 'island' => 'jawa'],
            'jakarta' => ['province' => 'jakarta', 'island' => 'jawa'],
            'depok' => ['province' => 'jawa barat', 'island' => 'jawa'],
            'bekasi' => ['province' => 'jawa barat', 'island' => 'jawa'],
            'semarang' => ['province' => 'jawa tengah', 'island' => 'jawa'],
            'surabaya' => ['province' => 'jawa timur', 'island' => 'jawa'],
            'malang' => ['province' => 'jawa timur', 'island' => 'jawa'],
            'yogyakarta' => ['province' => 'yogyakarta', 'island' => 'jawa'],
            'medan' => ['province' => 'sumatera utara', 'island' => 'sumatera'],
            'palembang' => ['province' => 'sumatera selatan', 'island' => 'sumatera'],
            'makassar' => ['province' => 'sulawesi selatan', 'island' => 'sulawesi'],
            'manado' => ['province' => 'sulawesi utara', 'island' => 'sulawesi'],
            'denpasar' => ['province' => 'bali', 'island' => 'bali'],
            'jayapura' => ['province' => 'papua', 'island' => 'papua'],
            'samarinda' => ['province' => 'kalimantan timur', 'island' => 'kalimantan'],
            'pontianak' => ['province' => 'kalimantan barat', 'island' => 'kalimantan'],
            'ambon' => ['province' => 'maluku', 'island' => 'maluku'],
            'kupang' => ['province' => 'nusa tenggara timur', 'island' => 'nusa tenggara'],
        ],
        'provinces' => [
            'jawa barat' => 'jawa',
            'jakarta' => 'jawa',
            'jawa tengah' => 'jawa',
            'jawa timur' => 'jawa',
            'yogyakarta' => 'jawa',
            'banten' => 'jawa',
            'sumatera utara' => 'sumatera',
            'sumatera selatan' => 'sumatera',
            'riau' => 'sumatera',
            'kalimantan timur' => 'kalimantan',
            'kalimantan barat' => 'kalimantan',
            'kalimantan selatan' => 'kalimantan',
            'sulawesi selatan' => 'sulawesi',
            'sulawesi utara' => 'sulawesi',
            'bali' => 'bali',
            'nusa tenggara timur' => 'nusa tenggara',
            'nusa tenggara barat' => 'nusa tenggara',
            'papua' => 'papua',
            'papua barat' => 'papua',
            'maluku' => 'maluku',
        ],
    ],
];
