<?php

/*
|--------------------------------------------------------------------------
| Langganan & kuota fitur
|--------------------------------------------------------------------------
|
| Sumber tunggal untuk paket Premium, batas token akun Gratis, dan kesiapan
| gateway Midtrans. Penjaga `midtrans` dipakai bersama oleh halaman Billing
| (`payment_ready`) dan pembuatan transaksi supaya gagal tertutup.
|
| Catatan istilah:
| - `eo`      = Event Organizer
| - `sponsor` = Perusahaan
|
| Semua durasi memakai hari dan dihitung dalam zona waktu aplikasi (UTC).
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Paket Premium per peran
    |--------------------------------------------------------------------------
    |
    | Harga sesuai kesepakatan produk: EO Rp 99.000 dan Perusahaan
    | Rp 99.000 untuk 30 hari. Nilai dapat ditimpa lewat env tanpa
    | mengubah kode.
    |
    */
    'plans' => [
        'eo' => [
            'key' => 'premium_eo',
            'name' => 'Premium Event Organizer',
            'description' => 'Unggah proposal tanpa batas mingguan, cakupan rekomendasi lebih luas, filter lanjutan tersimpan, daftar & notifikasi pembuka proposal, negosiasi balik, follow-up otomatis, ekstraksi PDF lebih longgar, dan badge Premium.',
            'price' => (int) env('SUBSCRIPTION_PRICE_EO', 99_000),
            'duration_days' => 30,
        ],
        'sponsor' => [
            'key' => 'premium_company',
            'name' => 'Premium Perusahaan',
            'description' => 'Penawaran dan campaign tanpa batas mingguan, cakupan rekomendasi lebih luas, filter lanjutan tersimpan, insight pembuka campaign & pengirim proposal, notifikasi proaktif match baru, ekstraksi PDF lebih longgar, dan badge Premium.',
            'price' => (int) env('SUBSCRIPTION_PRICE_COMPANY', 99_000),
            'duration_days' => 30,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Batas token mingguan akun Reguler
    |--------------------------------------------------------------------------
    |
    | Satu token dipakai setiap kali data baru berhasil dibuat:
    |   proposal_upload → proposal.store
    |   offer_send      → penawaran perusahaan (termasuk counter)
    |   campaign_create → campaign.store
    |
    | Kuota terisi ulang setiap minggu kalender (Senin 00:00 pada zona waktu
    | `token_period.timezone`, dihitung dalam UTC tanpa scheduler). Ledger
    | `usage_tokens` tetap permanen dan tidak dihapus.
    |
    */
    'token_period' => [
        'type' => 'weekly',
        'timezone' => (string) env('SUBSCRIPTION_TOKEN_TIMEZONE', 'Asia/Jakarta'),
    ],

    'free_limits' => [
        'eo' => [
            'proposal_upload' => (int) env('FREE_EO_PROPOSAL_TOKENS', 5),
        ],
        'sponsor' => [
            'offer_send' => (int) env('FREE_COMPANY_OFFER_TOKENS', 3),
            'campaign_create' => (int) env('FREE_COMPANY_CAMPAIGN_TOKENS', 3),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Cakupan rekomendasi per paket (KF-3.3)
    |--------------------------------------------------------------------------
    |
    | Pemotongan dilakukan di backend setelah skor & posisi slot eksplorasi AI
    | (posisi 4-5) disusun, sehingga slot eksplorasi tetap tampil untuk Reguler.
    |
    */
    'recommendation_limits' => [
        'regular' => max(1, (int) env('SUBSCRIPTION_REGULAR_RECOMMENDATION_LIMIT', 5)),
        'premium' => max(
            1,
            (int) env(
                'SUBSCRIPTION_PREMIUM_RECOMMENDATION_LIMIT',
                (int) env('RECOMMENDATION_MAX_CANDIDATES', 24),
            ),
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Notifikasi proaktif match baru (KF-8.2, Perusahaan Premium)
    |--------------------------------------------------------------------------
    */
    'proactive_match' => [
        'min_score' => (int) env('SUBSCRIPTION_PROACTIVE_MATCH_MIN_SCORE', 80),
        'max_per_day' => max(1, (int) env('SUBSCRIPTION_PROACTIVE_MATCH_MAX_PER_DAY', 5)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Follow-up otomatis (KF-8.4, EO Premium)
    |--------------------------------------------------------------------------
    */
    'auto_followup' => [
        'interval_days' => max(1, (int) env('SUBSCRIPTION_AUTO_FOLLOWUP_INTERVAL_DAYS', 30)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Fitur khusus Premium
    |--------------------------------------------------------------------------
    |
    | `offer_counter` = EO mengirim penawaran balik (counter) atas penawaran
    | perusahaan. Accept/reject tetap gratis untuk semua akun.
    |
    */
    'premium_features' => [
        'eo' => ['offer_counter'],
        'sponsor' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Label fitur untuk pesan pengguna
    |--------------------------------------------------------------------------
    */
    'feature_labels' => [
        'proposal_upload' => 'unggah proposal',
        'offer_send' => 'kirim penawaran',
        'campaign_create' => 'buat campaign',
        'offer_counter' => 'negosiasi balik (counter offer)',
    ],

    /*
    |--------------------------------------------------------------------------
    | Invoice
    |--------------------------------------------------------------------------
    */
    'invoice' => [
        'expires_hours' => (int) env('SUBSCRIPTION_INVOICE_HOURS', 24),
    ],

    /*
    |--------------------------------------------------------------------------
    | Midtrans (sandbox)
    |--------------------------------------------------------------------------
    |
    | `payment_ready` hanya bernilai true bila mode sandbox, server key
    | berawalan `SB-Mid-server-`, DAN signature secret terisi. Signature
    | secret disalin dari dashboard Midtrans (Access Keys) dan boleh bernilai
    | sama dengan server key untuk akun lama; nilai itu hanya dipakai untuk
    | memverifikasi notifikasi webhook. Penjaga yang sama dipakai ulang
    | sebelum membuat transaksi, supaya gagal tertutup.
    |
    */
    'midtrans' => [
        'mode' => (string) env('MIDTRANS_MODE', 'sandbox'),
        'server_key' => env('MIDTRANS_SERVER_KEY'),
        'client_key' => env('MIDTRANS_CLIENT_KEY'),
        'signature_secret_key' => env('MIDTRANS_SIGNATURE_SECRET_KEY'),
        'verify_with_status_api' => (bool) env('MIDTRANS_VERIFY_WITH_STATUS_API', true),
        'expiry_hours' => (int) env('MIDTRANS_EXPIRY_HOURS', 24),
        'timeout' => max(1, (int) env('MIDTRANS_TIMEOUT', 15)),
        'connect_timeout' => max(1, (int) env('MIDTRANS_CONNECT_TIMEOUT', 10)),
    ],

];
