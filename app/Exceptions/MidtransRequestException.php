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
        return new self("Midtrans menolak permintaan (HTTP {$status}). {$sanitizedMessage}");
    }

    public static function connection(): self
    {
        return new self('Midtrans tidak dapat dihubungi. Silakan coba lagi.');
    }
}
