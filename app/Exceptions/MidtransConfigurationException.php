<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Konfigurasi Midtrans tidak aman atau tidak lengkap.
 *
 * Dipakai oleh penjaga TUNGGAL yang sama untuk halaman Billing dan pembuatan
 * transaksi. Tidak pernah menyimpan atau menampilkan nilai kunci.
 */
class MidtransConfigurationException extends RuntimeException
{
    public static function sandboxOnly(): self
    {
        return new self(
            'Pembayaran belum dikonfigurasi. Midtrans sandbox memerlukan '
                .'MIDTRANS_SERVER_KEY berawalan SB-Mid-server-, '
                .'MIDTRANS_SIGNATURE_SECRET_KEY, dan MIDTRANS_MODE=sandbox.',
        );
    }

    public static function signatureSecretMissing(): self
    {
        return new self('Webhook Midtrans belum dikonfigurasi (signature secret kosong).');
    }
}
