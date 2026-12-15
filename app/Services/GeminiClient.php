<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Klien tipis untuk Google Gemini (generateContent).
 *
 * TANGGUNG JAWAB
 * --------------
 * Hanya mengirim prompt ekstraksi dan mengembalikan JSON yang sudah di-decode.
 * Seluruh validasi semantik dilakukan oleh pemanggil — AI tidak boleh
 * "mengarang" data atau menambah field di luar skema.
 *
 * Kegagalan jaringan/kredensial TIDAK melempar exception ke pengguna;
 * method mengembalikan null dan pemanggil memakai parser lokal / pengisian
 * manual sebagai fallback. Khusus konfigurasi SSL tidak aman, aplikasi
 * menolak keras di luar environment local.
 */
class GeminiClient
{
    /** @var array<int, string> */
    public const ALLOWED_THINKING_LEVELS = ['low', 'medium', 'high'];

    public const ERROR_INSUFFICIENT_TIME = 'WAKTU_TIDAK_CUKUP';

    /** Kode kegagalan terakhir, tanpa isi dokumen atau kredensial. */
    private ?string $lastError = null;

    /** Versi model aktual (`modelVersion`) dari respons Gemini terakhir. */
    private ?string $lastModelVersion = null;

    public function __construct(
        private readonly ?PhpExecutionBudget $budget = null,
    ) {}

    /**
     * Validasi nilai `thinkingLevel` untuk Gemini 3.x (`low`, `medium`, `high`,
     * atau kosong/null untuk default model). Nilai `minimal` ditolak keras
     * karena tidak didukung `gemini-3.8-flash`.
     */
    public static function validateThinkingLevel(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException(
                'AI_RECOMMENDATION_THINKING_LEVEL harus berupa string (low, medium, high) atau kosong.'
            );
        }

        $normalized = strtolower(trim($value));

        if ($normalized === '') {
            return null;
        }

        if (! in_array($normalized, self::ALLOWED_THINKING_LEVELS, true)) {
            throw new InvalidArgumentException(
                "AI_RECOMMENDATION_THINKING_LEVEL tidak valid: '{$normalized}'. "
                .'Gunakan low, medium, high, atau kosongkan untuk default model (minimal tidak didukung gemini-3.8-flash).'
            );
        }

        return $normalized;
    }

    /**
     * Kode kegagalan request terakhir: AUTH, MODEL_NOT_FOUND, QUOTA,
     * SERVER, REQUEST_REJECTED, INVALID_RESPONSE, INVALID_JSON, TIMEOUT,
     * UNEXPECTED, atau null bila tidak ada kegagalan.
     */
    public function lastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * Versi model aktual (`modelVersion`) yang dilaporkan respons Gemini terakhir,
     * atau null bila field tersebut tidak tersedia pada respons.
     */
    public function lastModelVersion(): ?string
    {
        return $this->lastModelVersion;
    }

    /**
     * Apakah transport Gemini aktif dan API key sudah dikonfigurasi.
     *
     * Flag fitur (`extraction.enabled`, `recommendation_ai.enabled`) diperiksa
     * oleh pemanggil masing-masing. Klien ini sengaja tidak mengikatkan diri
     * pada satu fitur agar ekstraksi dan rekomendasi bisa dinyalakan terpisah.
     */
    public function enabled(): bool
    {
        return (bool) config('services.gemini.enabled', true)
            && filled(config('services.gemini.key'));
    }

    /**
     * Nama model yang dipakai (untuk ditampilkan/di-log).
     */
    public function model(): string
    {
        return (string) config('services.gemini.model', 'gemini-3.8-flash');
    }

    /**
     * Kirim prompt teks dan harapkan balasan berupa objek JSON.
     *
     * @return array<string, mixed>|null
     */
    public function generateJson(
        string $prompt,
        ?string $systemInstruction = null,
        ?array $responseSchema = null,
    ): ?array {
        return $this->request(
            [['text' => $prompt]],
            $systemInstruction,
            (int) config('services.gemini.timeout', 45),
            $responseSchema,
            null,
            null,
            'gemini:text',
        );
    }

    /**
     * Kirim prompt analisis rekomendasi (teks bisnis tanpa dokumen).
     *
     * Timeout sengaja lebih pendek daripada ekstraksi PDF karena hasilnya
     * dihitung di latar belakang dan tidak boleh menahan satu batch cron.
     *
     * @param  array<string, mixed>|null  $responseSchema
     * @return array<string, mixed>|null
     */
    public function generateJsonForRecommendation(
        string $prompt,
        ?string $systemInstruction = null,
        ?array $responseSchema = null,
        ?string $model = null,
        ?string $thinkingLevel = null,
    ): ?array {
        $resolvedModel = filled($model)
            ? $model
            : (string) config('recommendation_ai.model', $this->model());

        $resolvedThinkingLevel = self::validateThinkingLevel(
            func_num_args() >= 5 ? $thinkingLevel : config('recommendation_ai.thinking_level'),
        );

        return $this->request(
            [['text' => $prompt]],
            $systemInstruction,
            (int) config('recommendation_ai.timeout_seconds', 20),
            $responseSchema,
            $resolvedModel,
            $resolvedThinkingLevel,
            'gemini:recommendation',
        );
    }

    /**
     * Kirim dokumen PDF (inline data) + prompt ke Gemini.
     *
     * Dipakai ekstraksi PDF agar Gemini bisa membaca tata letak dokumen,
     * termasuk PDF yang teksnya sulit diparsing. File hanya dibaca dari
     * disk sementara dan TIDAK pernah disimpan/diunggah ke storage publik.
     *
     * @return array<string, mixed>|null
     */
    public function generateJsonFromPdf(
        string $absolutePath,
        string $prompt,
        ?string $systemInstruction = null,
        ?array $responseSchema = null,
        string $mimeType = 'application/pdf',
    ): ?array {
        if (! $this->enabled() || ! is_file($absolutePath)) {
            return null;
        }

        $bytes = @file_get_contents($absolutePath);

        if ($bytes === false || $bytes === '') {
            return null;
        }

        return $this->request(
            [
                [
                    'inlineData' => [
                        'mimeType' => $mimeType,
                        'data' => base64_encode($bytes),
                    ],
                ],
                ['text' => $prompt],
            ],
            $systemInstruction,
            (int) config('services.gemini.pdf_timeout', 90),
            $responseSchema,
            null,
            null,
            'gemini:pdf_scanned',
            strlen($bytes),
        );
    }

    /**
     * Kirim request generateContent dan decode JSON hasilnya.
     *
     * API key dikirim lewat header `x-goog-api-key` (bukan query string)
     * supaya tidak muncul di URL, access log server, atau pesan error.
     *
     * @param  array<int, array<string, mixed>>  $parts
     * @return array<string, mixed>|null
     */
    private function request(
        array $parts,
        ?string $systemInstruction,
        int $timeout,
        ?array $responseSchema = null,
        ?string $model = null,
        ?string $thinkingLevel = null,
        string $path = 'gemini:text',
        ?int $fileSizeBytes = null,
    ): ?array {
        $this->lastError = null;
        $this->lastModelVersion = null;

        if (! $this->enabled()) {
            return null;
        }

        $this->assertSslVerification();

        $budget = $this->budget ?? app(PhpExecutionBudget::class);
        $effectiveTimeout = $budget->effectiveTimeout($timeout);

        if ($effectiveTimeout === null) {
            $this->lastError = self::ERROR_INSUFFICIENT_TIME;
            Log::warning('Panggilan Gemini dibatalkan karena anggaran waktu PHP tidak cukup.', [
                'error_code' => $this->lastError,
                'path' => $path,
                'file_size_bytes' => $fileSizeBytes,
                'duration_ms' => 0,
            ]);

            return null;
        }

        $configuredConnect = max(
            1,
            (int) config('services.gemini.connect_timeout', (int) config('services.http_budget.connect_timeout', 10)),
        );
        $connectTimeout = $budget->effectiveConnectTimeout($configuredConnect, $effectiveTimeout);

        $endpoint = rtrim((string) config('services.gemini.endpoint'), '/');
        $requestedModel = filled($model) ? $model : $this->model();
        $url = $endpoint.'/models/'.$requestedModel.':generateContent';

        $payload = [
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => $parts,
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.2,
                'responseMimeType' => 'application/json',
            ],
        ];

        if ($responseSchema !== null) {
            $payload['generationConfig']['responseSchema'] = $responseSchema;
        }

        if ($thinkingLevel !== null) {
            // Gemini 3.x memakai thinkingConfig.thinkingLevel (jangan kirim thinkingBudget bersamaan).
            $payload['generationConfig']['thinkingConfig'] = [
                'thinkingLevel' => $thinkingLevel,
            ];
        }

        if (filled($systemInstruction)) {
            $payload['systemInstruction'] = [
                'parts' => [['text' => $systemInstruction]],
            ];
        }

        $startedAt = microtime(true);

        try {
            $response = Http::withOptions([
                'verify' => true,
            ])
                ->withHeaders(['x-goog-api-key' => (string) config('services.gemini.key')])
                ->connectTimeout($connectTimeout)
                ->timeout($effectiveTimeout)
                ->acceptJson()
                ->asJson()
                ->post($url, $payload);

            if (! $response->successful()) {
                $this->lastError = $this->errorCodeForStatus($response->status());
                $errorBody = $response->json();
                $googleStatus = is_array($errorBody) && isset($errorBody['error']['status']) && is_string($errorBody['error']['status'])
                    ? trim($errorBody['error']['status'])
                    : null;
                $rawMessage = is_array($errorBody) && isset($errorBody['error']['message']) && is_string($errorBody['error']['message'])
                    ? trim($errorBody['error']['message'])
                    : null;
                $googleMessage = $rawMessage !== null && $rawMessage !== ''
                    ? mb_substr($this->redact($rawMessage), 0, 500)
                    : null;

                $logContext = [
                    'status' => $response->status(),
                    'error_code' => $this->lastError,
                    'path' => $path,
                    'file_size_bytes' => $fileSizeBytes,
                    'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                ];

                if ($googleStatus !== null && $googleStatus !== '') {
                    $logContext['google_status'] = $googleStatus;
                }

                if ($googleMessage !== null) {
                    $logContext['google_message'] = $googleMessage;
                }

                Log::warning('Gemini menolak permintaan.', $logContext);

                return null;
            }

            $body = $response->json();
            $text = $this->extractText(is_array($body) ? $body : null);

            if ($text === null) {
                $this->lastError = 'INVALID_RESPONSE';
                Log::warning('Gemini mengembalikan respons tanpa teks.', [
                    'error_code' => $this->lastError,
                    'path' => $path,
                    'file_size_bytes' => $fileSizeBytes,
                    'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                ]);

                return null;
            }

            $decoded = json_decode($this->stripCodeFence($text), true);

            if (! is_array($decoded)) {
                $this->lastError = 'INVALID_JSON';
                Log::warning('Balasan Gemini bukan JSON yang valid.', [
                    'error_code' => $this->lastError,
                    'path' => $path,
                    'file_size_bytes' => $fileSizeBytes,
                    'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                ]);

                return null;
            }

            $reportedVersion = is_array($body) && isset($body['modelVersion']) && is_string($body['modelVersion'])
                ? trim($body['modelVersion'])
                : '';
            $this->lastModelVersion = $reportedVersion !== '' ? $reportedVersion : null;

            return $decoded;
        } catch (ConnectionException $e) {
            $this->lastError = 'TIMEOUT';
            Log::warning('Koneksi ke Gemini gagal.', [
                'error_code' => $this->lastError,
                'path' => $path,
                'file_size_bytes' => $fileSizeBytes,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'detail' => $this->redact($e->getMessage()),
            ]);

            return null;
        } catch (Throwable $e) {
            $this->lastError = 'UNEXPECTED';
            Log::warning('Gemini error.', [
                'error_code' => $this->lastError,
                'path' => $path,
                'file_size_bytes' => $fileSizeBytes,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'detail' => $this->redact($e->getMessage()),
            ]);

            return null;
        }
    }

    /**
     * Bedakan kegagalan yang bisa ditindaklanjuti pengguna/admin.
     */
    private function errorCodeForStatus(int $status): string
    {
        return match (true) {
            in_array($status, [401, 403], true) => 'AUTH',
            $status === 404 => 'MODEL_NOT_FOUND',
            $status === 429 => 'QUOTA',
            $status >= 500 => 'SERVER',
            $status >= 400 => 'REQUEST_REJECTED',
            default => 'UNEXPECTED',
        };
    }

    /**
     * SSL tidak boleh dimatikan di luar local. Di lingkungan lain ini adalah
     * error keras: aplikasi menolak request dan menulis log error.
     */
    private function assertSslVerification(): void
    {
        if ((bool) config('services.gemini.verify_ssl', true)) {
            return;
        }

        if (App::environment('local')) {
            return;
        }

        $message = 'GEMINI_VERIFY_SSL=false hanya diizinkan di environment local.';
        Log::error($message);

        throw new RuntimeException($message);
    }

    /**
     * Pastikan kredensial tidak pernah masuk log, termasuk lewat pesan error.
     */
    private function redact(string $text): string
    {
        $key = (string) config('services.gemini.key');

        return $key === '' ? $text : str_replace($key, '[REDACTED]', $text);
    }

    /**
     * Ambil gabungan teks dari struktur response Gemini.
     *
     * @param  array<string, mixed>|null  $body
     */
    private function extractText(?array $body): ?string
    {
        $parts = $body['candidates'][0]['content']['parts'] ?? null;

        if (! is_array($parts)) {
            return null;
        }

        $text = '';

        foreach ($parts as $part) {
            if (isset($part['text']) && is_string($part['text'])) {
                $text .= $part['text'];
            }
        }

        $text = trim($text);

        return $text === '' ? null : $text;
    }

    /**
     * Gemini kadang membungkus JSON dengan ```json ... ```.
     */
    private function stripCodeFence(string $text): string
    {
        $text = trim($text);

        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $text, $matches) === 1) {
            return $matches[1];
        }

        return $text;
    }
}
