<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Laporan akun
    |--------------------------------------------------------------------------
    | Pembatasan jumlah laporan per pelapor dan jeda sebelum laporan baru
    | untuk akun yang sama.
    */
    'reports' => [
        'rate_limit' => (int) env('REPORT_RATE_LIMIT', 5),
        'rate_window_hours' => (int) env('REPORT_RATE_WINDOW_HOURS', 24),
        'cooldown_days' => (int) env('REPORT_COOLDOWN_DAYS', 7),
        'max_evidence_files' => (int) env('REPORT_MAX_EVIDENCE_FILES', 5),
        'max_evidence_kb' => (int) env('REPORT_MAX_EVIDENCE_KB', 5120),
    ],

    /*
    |--------------------------------------------------------------------------
    | Kontak admin
    |--------------------------------------------------------------------------
    | Ditampilkan di halaman status/verifikasi. Nilai cadangan dipakai bila
    | env tidak diisi.
    */
    'contact' => [
        'email' => env('ADMIN_CONTACT_EMAIL', 'halo@sponsormatch.id'),
        'hours' => env('ADMIN_CONTACT_HOURS', 'Senin–Jumat, 09.00–17.00 WIB'),
    ],

];
