<?php

namespace App\Services;

use App\Exceptions\XenditConfigurationException;
use App\Exceptions\XenditRequestException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Client Xendit Invoice API — sandbox/test mode SAJA (D12).
 *
 * Base URL sandbox dan produksi sama; mode ditentukan oleh jenis kunci.
 * Aplikasi secara sengaja menolak kunci selain `xnd_development_...`.
 *
 * Ini satu-satunya penjaga konfigurasi: dipakai BillingController untuk
 * `payment_ready` dan PaymentService sebelum membuat invoice, supaya UI dan
 * aksi backend tidak bisa berbeda pendapat.
 */
class XenditClient
{
    private const BASE_URL = 'https://api.xendit.co';

    private const SANDBOX_PREFIX = 'xnd_development_';

    /**
     * Penjaga yang sama untuk UI dan pembuatan invoice (fail closed).
     */
    public function isConfigured(): bool
    {
        $mode = (string) config('subscription.xendit.mode', '');
        $secretKey = (string) config('subscription.xendit.secret_key', '');

        return in_array($mode, ['sandbox', 'test'], true)
            && str_starts_with($secretKey, self::SANDBOX_PREFIX)
            && filled(config('subscription.xendit.callback_token'));
    }

    /**
     * @throws XenditConfigurationException
     */
    public function assertConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw XenditConfigurationException::sandboxOnly();
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createInvoice(array $payload): array
    {
        $this->assertConfigured();

        try {
            $response = $this->request()->post(self::BASE_URL.'/v2/invoices', $payload);
        } catch (ConnectionException) {
            throw XenditRequestException::connection();
        }

        return $this->decode($response->status(), $response->json() ?? []);
    }

    /**
     * @return array<string, mixed>
     */
    public function getInvoice(string $invoiceId): array
    {
        $this->assertConfigured();

        try {
            $response = $this->request()->get(self::BASE_URL.'/v2/invoices/'.rawurlencode($invoiceId));
        } catch (ConnectionException) {
            throw XenditRequestException::connection();
        }

        return $this->decode($response->status(), $response->json() ?? []);
    }

    /**
     * Secret key dipakai sebagai username Basic Auth, password kosong.
     * Tidak pernah dimasukkan ke log atau pesan error.
     */
    private function request(): PendingRequest
    {
        return Http::asJson()
            ->withBasicAuth((string) config('subscription.xendit.secret_key'), '')
            ->timeout(15)
            ->acceptJson();
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function decode(int $status, array $body): array
    {
        if ($status < 200 || $status >= 300) {
            $message = is_string($body['message'] ?? null) ? $body['message'] : 'Permintaan gagal.';

            throw XenditRequestException::failed($status, $this->redact($message));
        }

        return $body;
    }

    /**
     * Pastikan kunci tidak bocor lewat pesan Xendit apa pun.
     */
    private function redact(string $message): string
    {
        $secretKey = (string) config('subscription.xendit.secret_key', '');

        if ($secretKey !== '') {
            $message = str_replace($secretKey, '[REDACTED]', $message);
        }

        return mb_strimwidth($message, 0, 240, '…');
    }
}
