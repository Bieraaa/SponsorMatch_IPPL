<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Google Gemini — ekstraksi teks dokumen (opsional, dengan persetujuan)
    |--------------------------------------------------------------------------
    |
    | API key dibuat di Google AI Studio. Model default `gemini-3.8-flash`
    | dipilih agar biaya rendah dan respons cepat; bisa diganti lewat .env
    | tanpa mengubah kode. Gemini TIDAK dipakai untuk skor rekomendasi;
    | rekomendasi memakai aturan deterministik di config/recommendation.php.
    |
    | `verify_ssl` dapat dimatikan SEMENTARA di lingkungan lokal yang
    | sertifikat CA-nya bermasalah. Jangan dimatikan di produksi.
    |
    */
    /*
    |--------------------------------------------------------------------------
    | Anggaran waktu panggilan HTTP keluar dalam request web
    |--------------------------------------------------------------------------
    |
    | Timeout klien HTTP dihitung dari min(timeout_config, sisa_batas_php - margin)
    | agar PHP tidak memutus proses secara fatal (500) sebelum klien sempat
    | menangkap timeout atau mengembalikan pesan ramah ke pengguna.
    |
    */
    'http_budget' => [
        'margin_seconds' => max(1, (int) env('HTTP_TIME_BUDGET_MARGIN', 5)),
        'min_seconds' => max(1, (int) env('HTTP_TIME_BUDGET_MIN_SECONDS', 5)),
        'connect_timeout' => max(1, (int) env('HTTP_CONNECT_TIMEOUT', 10)),
    ],

    'gemini' => [
        'enabled' => filter_var(env('GEMINI_ENABLED', true), FILTER_VALIDATE_BOOL),
        'key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-3.8-flash'),
        'endpoint' => env('GEMINI_ENDPOINT', 'https://generativelanguage.googleapis.com/v1beta'),
        'timeout' => (int) env('GEMINI_TIMEOUT', 45),
        'pdf_timeout' => (int) env('GEMINI_PDF_TIMEOUT', 90),
        'connect_timeout' => max(1, (int) env('GEMINI_CONNECT_TIMEOUT', 10)),
        'verify_ssl' => filter_var(env('GEMINI_VERIFY_SSL', true), FILTER_VALIDATE_BOOL),
    ],

];
