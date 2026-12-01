<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Konfigurasi Xendit tidak aman/didak lengkap.
 *
 * Dipakai oleh penjaga TUNGGAL yang sama untuk halaman Billing dan pembuatan
 * invoice. Tidak pernah menyimpan atau menampilkan nilai kunci.
 */
class XenditConfigurationException extends RuntimeException
{
    public static function sandboxOnly(): self
    {
        return new self(
            'Pembayaran belum dikonfigurasi. Xendit sandbox memerlukan kunci '
                .'XENDIT_SECRET_KEY berawalan xnd_development_, '
                .'XENDIT_CALLBACK_TOKEN, dan XENDIT_MODE=sandbox.',
        );
    }

    public static function callbackTokenMissing(): self
    {
        return new self('Webhook Xendit belum dikonfigurasi (callback token kosong).');
    }
}
