<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Gagal memanggil Xendit. Pesan sudah disanitasi (tanpa secret key).
 */
class XenditRequestException extends RuntimeException
{
    public static function failed(int $status, string $sanitizedMessage): self
    {
        return new self("Xendit menolak permintaan (HTTP {$status}). {$sanitizedMessage}");
    }

    public static function connection(): self
    {
        return new self('Xendit tidak dapat dihubungi. Silakan coba lagi.');
    }
}
