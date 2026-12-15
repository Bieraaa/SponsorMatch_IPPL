<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Gagal memanggil Midtrans. Pesan sudah disanitasi (tanpa kunci rahasia).
 */
class MidtransRequestException extends RuntimeException
{
    private ?string $errorCode = null;

    public static function failed(int $status, string $sanitizedMessage): self
    {
        $exception = new self("Midtrans menolak permintaan (HTTP {$status}). {$sanitizedMessage}", $status);
        $exception->errorCode = 'HTTP_'.$status;

        return $exception;
    }

    public static function connection(): self
    {
        $exception = new self('Midtrans tidak dapat dihubungi. Silakan coba lagi.', 0);
        $exception->errorCode = 'CONNECTION_ERROR';

        return $exception;
    }

    public static function insufficientTime(): self
    {
        $exception = new self('Waktu proses tidak cukup untuk menghubungi layanan pembayaran. Silakan coba lagi sebentar lagi.', 0);
        $exception->errorCode = 'WAKTU_TIDAK_CUKUP';

        return $exception;
    }

    /**
     * Kode pendek aman untuk disimpan di database (tanpa isi respons mentah).
     */
    public function verificationErrorCode(): string
    {
        if ($this->errorCode !== null) {
            return $this->errorCode;
        }

        $code = (int) $this->getCode();

        return $code > 0 ? 'HTTP_'.$code : 'CONNECTION_ERROR';
    }
}
