<?php

/*
 |--------------------------------------------------------------------------
 | Rekomendasi hybrid AI — pengaturan eksplisit
 |--------------------------------------------------------------------------
 |
 | Rule-based di `config/recommendation.php` tetap menjadi gerbang dan
 | otoritas utama. Gemini hanya memberi bonus relevansi semantik yang
 | dibatasi, tidak boleh menambah kandidat yang belum lolos aturan wajib.
 |
 | Semua nilai dapat diubah lewat environment tanpa mengubah kode. Jalur AI
 | mati secara default; jangan menyalakannya tanpa persetujuan eksplisit.
 |
 */

$policy = strtolower(trim((string) env('GEMINI_DATA_POLICY', 'dummy_only')));
$allowedPolicies = ['off', 'dummy_only', 'all_minimal'];

$rawThinkingLevel = env('AI_RECOMMENDATION_THINKING_LEVEL', 'low');
$thinkingLevel = is_string($rawThinkingLevel) ? strtolower(trim($rawThinkingLevel)) : '';
$allowedThinkingLevels = ['low', 'medium', 'high'];

if ($thinkingLevel !== '' && ! in_array($thinkingLevel, $allowedThinkingLevels, true)) {
    throw new InvalidArgumentException(
        "AI_RECOMMENDATION_THINKING_LEVEL tidak valid: '{$thinkingLevel}'. "
        .'Gunakan low, medium, high, atau kosongkan untuk default model (minimal tidak didukung gemini-3.8-flash).'
    );
}

// Posisi 1-based, dipisah koma. Nilai kosong/nol dibuang oleh service.
$explorationPositions = array_values(array_filter(
    array_map(
        static fn (string $position): int => (int) trim($position),
        explode(',', (string) env('AI_RECOMMENDATION_EXPLORATION_POSITIONS', '4,5')),
    ),
    static fn (int $position): bool => $position > 0,
));

return [
    'enabled' => filter_var(env('AI_RECOMMENDATION_ENABLED', false), FILTER_VALIDATE_BOOL),

    /*
     | off          : tidak ada panggilan; hasil AI lama tetap dipakai sampai TTL.
     | dummy_only   : hanya pasangan yang kedua sisinya `data_origin=dummy`.
     | all_minimal  : field whitelist untuk semua pasangan; hanya dengan
     |                keputusan eksplisit pemilik produk.
     |
     | Nilai yang tidak dikenal diperlakukan sebagai `off` (fail closed).
     */
    'data_policy' => in_array($policy, $allowedPolicies, true) ? $policy : 'off',

    'model' => (string) env('GEMINI_RECOMMENDATION_MODEL', env('GEMINI_MODEL', 'gemini-3.8-flash')),

    // Kontrol thinking Gemini 3.x (`thinkingConfig.thinkingLevel`).
    // Nilai valid: low | medium | high, atau null (kosong = default model).
    // `minimal` tidak didukung gemini-3.8-flash dan ditolak sejak config/command.
    'thinking_level' => $thinkingLevel === '' ? null : $thinkingLevel,

    // Skor semantik tidak boleh menggantung halaman/cron terlalu lama.
    // Disesuaikan dari data latensi C4 (thinkingLevel=low): 35s memberi margin
    // di atas ekor > 20s dengan batas aman floor(600 * 0.8 / 35) = 13.
    'timeout_seconds' => max(5, (int) env('GEMINI_RECOMMENDATION_TIMEOUT', 35)),

    // Bonus dihitung dari (relevance - 50) / 50 * max_bonus.
    // Nilai 15 berarti rentang -15..+15, bukan bobot 50:50.
    'max_bonus_points' => max(0, (int) env('AI_RECOMMENDATION_MAX_BONUS', 15)),

    // Di bawah ambang ini bonus dianggap 0, tetapi hasil tetap disimpan
    // sebagai analisis yang belum diverifikasi.
    'min_confidence' => min(1.0, max(0.0, (float) env('AI_RECOMMENDATION_MIN_CONFIDENCE', 0.4))),

    'ttl_days' => max(1, (int) env('AI_RECOMMENDATION_TTL_DAYS', 14)),

    'prompt_version' => (string) env('AI_RECOMMENDATION_PROMPT_VERSION', '1.0'),

    'limits' => [
        'batch' => max(1, (int) env('AI_RECOMMENDATION_BATCH', 10)),
        'max_input_chars' => max(500, (int) env('AI_RECOMMENDATION_MAX_INPUT_CHARS', 6000)),
        'max_reasons' => 3,
        'max_opportunities' => 3,
        'max_reason_chars' => 200,
        'max_opportunity_chars' => 160,
    ],

    /*
     | Batas kuota. Akun yang dihitung adalah akun perusahaan
     | (`company_user_id`) pada kedua arah.
     */
    'rate_limit' => [
        'per_account_daily' => max(1, (int) env('AI_RECOMMENDATION_PER_ACCOUNT_DAILY', 50)),
        'global_daily' => max(1, (int) env('AI_RECOMMENDATION_GLOBAL_DAILY', 500)),
    ],

    /*
     | Retry tidak boleh menjadi badai request. Nilai dalam menit.
     */
    'retry_backoff_minutes' => [10, 30, 120, 360],

    /*
     | B2: pemakaian skor AI di peringkat UI. Default mati sehingga UI tetap
     | memakai `score` rule-based. Saat mati, label "analisis AI, belum
     | diverifikasi" juga tidak pernah dikirim.
     */
    'ranking' => [
        'enabled' => filter_var(env('AI_RECOMMENDATION_RANKING', false), FILTER_VALIDATE_BOOL),
    ],

    /*
     | Slot eksplorasi cadangan. Kandidat lintas kategori yang lolos syarat
     | wajib (akun visible/verified/active, anggaran, penerimaan sponsorship)
     | dipilih berdasarkan ai_relevance tertinggi.
     |
     | Posisi memakai indeks 1-based. Default dua posisi: 4 dan 5.
     | Fitur ini hanya aktif bila jalur AI aktif; tanpa AI, urutan rule-based
     | tidak berubah.
     */
    'exploration' => [
        'enabled' => filter_var(env('AI_RECOMMENDATION_EXPLORATION', true), FILTER_VALIDATE_BOOL),
        'positions' => $explorationPositions,
        'require_budget_fit' => true,
    ],

    /*
     | Jeda minimum antar invokasi scheduler. Dipakai untuk perhitungan
     | cron: batch * timeout harus di bawah interval ini.
     */
    'schedule' => [
        'interval_minutes' => max(5, (int) env('AI_RECOMMENDATION_SCHEDULE_MINUTES', 10)),
        'overlap_expires_minutes' => max(5, (int) env('AI_RECOMMENDATION_OVERLAP_MINUTES', 15)),
    ],
];
