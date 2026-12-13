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
            'description' => 'Buka negosiasi balik, badge Premium di profil publik, dan unggah proposal tanpa batas kuota mingguan.',
            'price' => (int) env('SUBSCRIPTION_PRICE_EO', 99_000),
            'duration_days' => 30,
        ],
        'sponsor' => [
            'key' => 'premium_company',
            'name' => 'Premium Perusahaan',
            'description' => 'Kirim penawaran dan buat campaign tanpa batas kuota mingguan, dilengkapi badge Premium di profil publik.',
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
    ],

];
