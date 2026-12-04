<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Foto profil pengguna
    |--------------------------------------------------------------------------
    |
    | Konfigurasi ini dipakai bersama oleh validasi backend
    | (ProfileUpdateRequest) dan tampilan frontend (halaman Profil) supaya
    | batas ukuran / format yang ditampilkan selalu sama dengan yang benar-
    | benar divalidasi server.
    |
    | `max_kb` mengikuti satuan aturan validasi `max` untuk file di Laravel
    | (kilobyte). Nilai bawaan 2048 KB = 2 MB, sesuai kebutuhan aplikasi.
    |
    */

    'profile_photo' => [
        'disk' => 'public',
        'max_kb' => (int) env('PROFILE_PHOTO_MAX_KB', 2048),
        'extensions' => ['jpg', 'jpeg', 'png'],
        'mimetypes' => ['image/jpeg', 'image/png'],
        'directory' => 'avatars',
    ],

    /*
    |--------------------------------------------------------------------------
    | Logo perusahaan & banner campaign
    |--------------------------------------------------------------------------
    | Dipakai bersama oleh validasi backend dan halaman Vue supaya batas
    | ukuran/format yang ditampilkan sama dengan yang divalidasi server.
    */
    'company_logo' => [
        'disk' => 'public',
        'max_kb' => (int) env('COMPANY_LOGO_MAX_KB', 2048),
        'extensions' => ['jpg', 'jpeg', 'png'],
        'mimetypes' => ['image/jpeg', 'image/png'],
        'directory' => 'company-logos',
    ],

    'campaign_banner' => [
        'disk' => 'public',
        'max_kb' => (int) env('CAMPAIGN_BANNER_MAX_KB', 2048),
        'extensions' => ['jpg', 'jpeg', 'png'],
        'mimetypes' => ['image/jpeg', 'image/png'],
        'directory' => 'campaign-banners',
    ],

    /*
    |--------------------------------------------------------------------------
    | Rekomendasi sponsor
    |--------------------------------------------------------------------------
    | `per_page` dikunci 6 sesuai desain (grid 3 kolom × 2 baris) dan
    | `max_candidates` membatasi jumlah kandidat yang dihitung
    | setelah pre-filter. Skor sepenuhnya deterministik, tanpa API eksternal.
    */
    'recommendations' => [
        'per_page' => 6,
        'max_candidates' => 24,
        'company_max_candidates' => 24,
        'max_active_campaigns' => 5,
    ],

    /*
    |--------------------------------------------------------------------------
    | Rangkaian acara proposal
    |--------------------------------------------------------------------------
    | Rangkaian bersifat opsional dan TIDAK memakai token. Batas ini mencegah
    | penyalahgunaan field berulang (keyword stuffing).
    */
    'proposal_events' => [
        'max' => (int) env('PROPOSAL_EVENTS_MAX', 20),
        'max_description_chars' => 500,

        /*
         * Kata kunci untuk menyimpulkan kategori dari seluruh rangkaian acara,
         * bukan dari satu kata yang kebetulan muncul di teks (mis. "teknologi"
         * pada pengantar). Skor dihitung per events; hasil seri dibiarkan kosong
         * supaya pengguna memilih sendiri.
         */
        'category_keywords' => [
            'Musik & Konser' => ['musik', 'music', 'konser', 'concert', 'lagu'],
            'Teknologi' => ['teknologi', 'technology', 'hackathon', 'devfest', 'inovasi', 'innovation', 'expo', 'teknnovex'],
            'Olahraga' => ['olahraga', 'sport', 'walk', 'run', 'futsal', 'badminton', 'volleyball', 'basketball', 'tennis'],
            'Pendidikan' => ['pendidikan', 'education', 'seminar', 'talkshow', 'workshop', 'award', 'penghargaan'],
            'Seni & Budaya' => ['seni', 'budaya', 'culture', 'wayang', 'kulit', 'pagelaran', 'prosesi'],
            'Kesehatan' => ['sehat', 'health', 'donor darah', 'medical', 'kesehatan'],
        ],

        /*
         * Nama lengkap institusi → singkatan yang lazim dipakai di cover.
         * Dipakai HANYA bila singkatan itu memang muncul di dokumen.
         */
        'title_acronyms' => [
            'Institut Teknologi Sepuluh Nopember' => 'ITS',
        ],

        /*
         | Judul bagian yang dikenali sebagai rangkaian acara. Harus berdiri
         | sendiri pada satu baris, diikuti baris-baris kegiatan.
         */
        'section_titles' => [
            'Rangkaian Acara', 'Susunan Acara', 'Rundown', 'Rangkaian Kegiatan',
            'Agenda', 'Jadwal Kegiatan', 'Rencana Kegiatan', 'Run Down',
            'Event Schedule', 'Program', 'Daftar Acara', 'Event Series',
            'Series of Events',
        ],

        /*
         | Judul tabel anggaran dan label baris biaya. Baris biaya TIDAK boleh
         | menjadi proposal_events, walaupun muncul di dekat rangkaian acara.
         */
        'budget_titles' => [
            'Rencana Anggaran Biaya', 'Rincian Anggaran Biaya',
            'Rencana Anggaran', 'Tabel Anggaran', 'Anggaran Biaya', 'RAB',
            'Budget Plan',
        ],
        'cost_labels' => [
            'venue', 'tempat', 'sewa tempat', 'konsumsi', 'catering', 'makan',
            'dekorasi', 'dekor', 'dekorasi stage', 'honor', 'honorarium',
            'perlengkapan', 'peralatan', 'equipment', 'sound system', 'audio',
            'lighting', 'lampu', 'transport', 'transportasi', 'akomodasi',
            'hotel', 'promosi', 'publikasi', 'media', 'dokumentasi',
            'souvenir', 'merchandise', 'keamanan', 'security', 'petugas',
            'panitia', 'fee', 'biaya', 'operasional', 'administrasi',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Ekstraksi PDF (proposal & campaign)
    |--------------------------------------------------------------------------
    | `max_kb` mengikuti satuan validasi `max` Laravel. Nilai ini dipakai
    | bersama oleh backend dan area upload di frontend.
    */
    'pdf' => [
        'max_kb' => (int) env('PDF_MAX_KB', 30720),
    ],

    /*
    |--------------------------------------------------------------------------
    | Bukti bantuan sponsor
    |--------------------------------------------------------------------------
    | Bukti transfer (dana), berita serah terima (barang), atau bukti
    | bantuan jasa. File disimpan privat (disk `local`) dan hanya bisa
    | diunduh oleh perusahaan penerima proposal.
    */
    'support_proof' => [
        'disk' => 'local',
        'max_kb' => (int) env('SUPPORT_PROOF_MAX_KB', 5120),
        'extensions' => ['pdf', 'jpg', 'jpeg', 'png'],
        'mimetypes' => ['application/pdf', 'image/jpeg', 'image/png'],
        'directory' => 'support-proofs',
    ],

    /*
    |--------------------------------------------------------------------------
    | Laporan pertanggungjawaban event (PDF)
    |--------------------------------------------------------------------------
    | Setelah event selesai, EO mengunggah laporan pertanggungjawaban dalam
    | bentuk PDF. File disimpan privat (disk `local`) dan hanya bisa diunduh
    | oleh EO pemilik proposal serta perusahaan yang ikut berkolaborasi.
    */
    'event_report' => [
        'disk' => 'local',
        'max_kb' => (int) env('EVENT_REPORT_MAX_KB', 30720),
        'extensions' => ['pdf'],
        'mimetypes' => ['application/pdf'],
        'directory' => 'event-reports',
    ],

];
