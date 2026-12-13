<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Gagal memanggil Midtrans. Pesan sudah disanitasi (tanpa kunci rahasia).
 */
class MidtransRequestException extends RuntimeException
{
    public static function failed(int $status, string $sanitizedMessage): self
    {
        return new self("Midtrans menolak permintaan (HTTP {$status}). {$sanitizedMessage}", $status);
    }

    public static function connection(): self
    {
        return new self('Midtrans tidak dapat dihubungi. Silakan coba lagi.', 0);
    }

    /**
     * Kode pendek aman untuk disimpan di database (tanpa isi respons mentah).
     */
    public function verificationErrorCode(): string
    {
        $code = (int) $this->getCode();

        return $code > 0 ? 'HTTP_'.$code : 'CONNECTION_ERROR';
    }
}
