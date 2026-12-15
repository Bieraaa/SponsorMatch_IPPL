<?php

namespace App\Services;

use App\Exceptions\MidtransConfigurationException;
use App\Exceptions\MidtransRequestException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Client Midtrans Sandbox — SNAP create transaction dan Status API.
 *
 * Aplikasi secara sengaja menolak mode selain `sandbox` dan server key yang
 * tidak berawalan `SB-Mid-server-`. Signature secret juga wajib terisi karena
 * dipakai webhook; tanpa itu halaman Billing menyatakan pembayaran belum
 * dikonfigurasi.
 *
 * Server key hanya dipakai sebagai Basic Auth (username, password kosong).
 * Nilai kunci tidak pernah ditulis ke log, pesan error, atau payload.
 */
class MidtransClient
{
    private const SNAP_URL = 'https://app.sandbox.midtrans.com/snap/v1/transactions';

    private const STATUS_URL = 'https://api.sandbox.midtrans.com/v2/%s/status';

    private const SANDBOX_PREFIX = 'SB-Mid-server-';

    public function __construct(
        private readonly ?PhpExecutionBudget $budget = null,
    ) {}

    /**
     * Penjaga yang sama untuk UI, pembuatan transaksi, dan pengecekan status.
     */
    public function isConfigured(): bool
    {
        return $this->isSandboxMode()
            && $this->hasSalesServerKey()
            && filled($this->signatureSecret());
    }

    public function isSandboxMode(): bool
    {
        return strtolower(trim((string) config('subscription.midtrans.mode', ''))) === 'sandbox';
    }

    public function hasSalesServerKey(): bool
    {
        return str_starts_with((string) $this->serverKey(), self::SANDBOX_PREFIX);
    }

    /**
     * @throws MidtransConfigurationException
     */
    public function assertConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw MidtransConfigurationException::sandboxOnly();
        }
    }

    public function signatureSecret(): string
    {
        return (string) config('subscription.midtrans.signature_secret_key', '');
    }

    /**
     * Buat transaksi SNAP. Balasan memuat `token` dan `redirect_url`.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createTransaction(array $payload): array
    {
        $this->assertConfigured();

        $startedAt = microtime(true);

        try {
            $response = $this->request('midtrans:snap_create')->post(self::SNAP_URL, $payload);
        } catch (ConnectionException) {
            Log::warning('Koneksi ke Midtrans gagal.', [
                'error_code' => 'TIMEOUT',
                'path' => 'midtrans:snap_create',
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ]);

            throw MidtransRequestException::connection();
        }

        return $this->decode($response->status(), $response->json() ?? []);
    }

    /**
     * Cek status transaksi server-ke-server.
     *
     * @return array<string, mixed>
     */
    public function getStatus(string $orderId): array
    {
        $this->assertConfigured();

        $startedAt = microtime(true);

        try {
            $response = $this->request('midtrans:status')->get(sprintf(self::STATUS_URL, rawurlencode($orderId)));
        } catch (ConnectionException) {
            Log::warning('Koneksi ke Midtrans gagal.', [
                'error_code' => 'TIMEOUT',
                'path' => 'midtrans:status',
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ]);

            throw MidtransRequestException::connection();
        }

        return $this->decode($response->status(), $response->json() ?? []);
    }

    /**
     * Signature webhook: SHA512(order_id + status_code + gross_amount + secret).
     * Nilai dimasukkan apa adanya sebagai string, tanpa format ulang.
     */
    public function signature(string $orderId, string $statusCode, string $grossAmount): string
    {
        return hash('sha512', $orderId.$statusCode.$grossAmount.$this->signatureSecret());
    }

    /**
     * Server key sebagai username Basic Auth, password kosong.
     * Timeout selalu dibatasi anggaran waktu PHP agar tidak terjadi fatal 500.
     */
    private function request(string $path): PendingRequest
    {
        $budget = $this->budget ?? app(PhpExecutionBudget::class);
        $configuredTimeout = max(1, (int) config('subscription.midtrans.timeout', 15));
        $effectiveTimeout = $budget->effectiveTimeout($configuredTimeout);

        if ($effectiveTimeout === null) {
            Log::warning('Panggilan Midtrans dibatalkan karena anggaran waktu tidak cukup.', [
                'error_code' => 'WAKTU_TIDAK_CUKUP',
                'path' => $path,
                'duration_ms' => 0,
            ]);

            throw MidtransRequestException::insufficientTime();
        }

        $configuredConnect = max(
            1,
            (int) config('subscription.midtrans.connect_timeout', (int) config('services.http_budget.connect_timeout', 10)),
        );
        $connectTimeout = $budget->effectiveConnectTimeout($configuredConnect, $effectiveTimeout);

        return Http::asJson()
            ->withBasicAuth($this->serverKey(), '')
            ->connectTimeout($connectTimeout)
            ->timeout($effectiveTimeout)
            ->acceptJson();
    }

    private function serverKey(): string
    {
        return (string) config('subscription.midtrans.server_key', '');
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function decode(int $status, array $body): array
    {
        if ($status < 200 || $status >= 300) {
            $message = is_string($body['status_message'] ?? null)
                ? $body['status_message']
                : (is_string($body['message'] ?? null) ? $body['message'] : 'Permintaan gagal.');

            throw MidtransRequestException::failed($status, $this->redact($message));
        }

        return $body;
    }

    /**
     * Pastikan kunci tidak bocor lewat pesan Midtrans apa pun.
     */
    private function redact(string $message): string
    {
        foreach ([$this->serverKey(), $this->signatureSecret()] as $secret) {
            if ($secret !== '') {
                $message = str_replace($secret, '[REDACTED]', $message);
            }
        }

        return mb_strimwidth($message, 0, 240, '…');
    }
}
