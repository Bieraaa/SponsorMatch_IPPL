<?php

/*
 |--------------------------------------------------------------------------
 | Ekstraksi dokumen — pengaman layanan eksternal
 |--------------------------------------------------------------------------
 |
 | Gemini HANYA dipakai bila pengguna memberikan persetujuan eksplisit dan
 | kredensial tersedia. Jika `enabled` false atau `services.gemini.key` kosong,
 | jalur ekstaksi AI mati total dan parser lokal dipakai.
 |
 */

return [
    'enabled' => filter_var(env('AI_EXTRACTION_ENABLED', true), FILTER_VALIDATE_BOOL),
    'consent_required' => true,

    // Versi prompt/skema yang dipakai. Dicatat di log dan hasil ekstraksi
    // supaya perubahan kualitas bisa ditelusuri tanpa mengubah dokumen.
    'prompt_version' => (string) env('AI_EXTRACTION_PROMPT_VERSION', '2.0'),

    /*
     | PDF hasil pindai TIDAK dikirim ke layanan eksternal secara default.
     | Bila diubah ke true, persetujuan khusus per aksi tetap wajib.
     */
    'allow_scanned_upload' => filter_var(
        env('AI_EXTRACTION_ALLOW_SCANNED_UPLOAD', false),
        FILTER_VALIDATE_BOOL,
    ),

    'limits' => [
        // Semua halaman dibaca lokal sampai batas ini. Di atas batas →
        // TOO_MANY_PAGES dan pengguna diarahkan mengisi manual.
        'max_pages' => (int) env('AI_EXTRACTION_MAX_PAGES', 60),
        'max_file_kb' => (int) env('AI_EXTRACTION_MAX_FILE_KB', 20480),

        // Batas lama dipertahankan sebagai fallback batas pengiriman. Isi
        // `send_char_limit` lewat env bila ingin memisahkan keduanya.
        'max_text_chars' => (int) env('AI_EXTRACTION_MAX_TEXT_CHARS', 30000),
        'send_char_limit' => (int) env('AI_EXTRACTION_SEND_CHAR_LIMIT', 0),
    ],

    'rate_limit' => [
        'per_user' => (int) env('AI_EXTRACTION_PER_USER_PER_HOUR', 10),
        // KF-2.1: akun Premium mendapat batas per pengguna lebih longgar
        // (default 3x batas Reguler), bukan tanpa batas karena kuota global
        // Gemini tetap terbatas dan berlaku untuk semua pengguna.
        'premium_per_user_multiplier' => max(1, (int) env('AI_EXTRACTION_PREMIUM_MULTIPLIER', 3)),
        'premium_per_user' => env('AI_EXTRACTION_PREMIUM_PER_USER_PER_HOUR'),
        'per_user_decay_seconds' => (int) env('AI_EXTRACTION_PER_USER_DECAY', 3600),
        'global_daily' => (int) env('AI_EXTRACTION_GLOBAL_DAILY', 200),
    ],

    /*
     | Pola yang dibuang dari teks sebelum dikirim. Teks yang sudah dibersihkan
     | tidak boleh dipakai untuk mengisi field kontak.
     */
    'redact' => [
        'email' => '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu',
        'phone' => '/(?:\+?62|0)\d[\d\s\-().]{7,}\d/u',
        'nik' => '/\b\d{16}\b/',
        'npwp' => '/\b\d{2}[.\-]?\d{3}[.\-]?\d{3}[.\-]?\d{1}[.\-]?\d{3}[.\-]?\d{2}\b/',
    ],

    /*
     | Kata kunci judul bagian dokumen untuk pemilihan potongan sebelum dikirim
     | ke Gemini. Service membacanya dari config ini dan jatuh ke bawaan lama
     | bila key tidak ada, supaya perilaku lama tetap kompatibel.
     */
    'sections' => [
        'rundown' => [
            'rundown', 'run down', 'rangkaian acara', 'susunan acara',
            'program acara', 'agenda', 'schedule', 'timeline', 'time line',
            'pelaksanaan kegiatan', 'susunan kegiatan', 'susunan panitia dan kegiatan',
            'bab iii pelaksanaan kegiatan', 'jadwal kegiatan', 'jadwal acara',
            'susunan panitia', 'rangkaian kegiatan',
            'jalannya acara', 'rancangan acara',
        ],
        'rab' => [
            'rencana anggaran biaya', 'rencana anggaran', 'anggaran biaya',
            'rab', 'budget', 'anggaran', 'rincian biaya', 'detail biaya',
            'cost breakdown', 'cost estimate', 'budget breakdown',
            'rincian anggaran', 'estimasi biaya', 'biaya kegiatan',
            'kebutuhan dana', 'kebutuhan dana operasional', 'anggaran dana',
            'rincian dana', 'proposed budget',
        ],
        'sponsorship_packages' => [
            'paket sponsorship', 'paket sponsor', 'sponsorship package',
            'sponsor benefit', 'benefit sponsor', 'benefit', 'skema sponsorship',
            'dukungan', 'sponsorship packages', 'paket kerjasama', 'paket kerja sama',
            'bentuk kerjasama', 'bentuk kerja sama',
        ],
        'participant_target' => [
            'target peserta', 'target audiens', 'target audience',
            'estimasi peserta', 'jumlah peserta', 'participant', 'audience',
            'peserta', 'sasaran peserta', 'sasaran audiens',
        ],
    ],
];
