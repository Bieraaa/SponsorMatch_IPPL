<?php

namespace Tests\Support;

use App\Services\GeminiClient;

/**
 * Stub Gemini untuk test: tidak membuka koneksi jaringan sama sekali.
 */
class StubGeminiClient extends GeminiClient
{
    /** @var array<int, array<string, mixed>> */
    public array $calls = [];

    /** @var array<string, mixed>|null */
    public ?array $response = null;

    public bool $available = true;

    public ?string $modelVersion = null;

    public function enabled(): bool
    {
        return $this->available;
    }

    public function lastModelVersion(): ?string
    {
        return $this->modelVersion;
    }

    public function generateJson(
        string $prompt,
        ?string $systemInstruction = null,
        ?array $responseSchema = null,
    ): ?array {
        $this->calls[] = [
            'kind' => 'text',
            'prompt' => $prompt,
            'system' => $systemInstruction,
            'schema' => $responseSchema,
        ];

        return $this->response;
    }

    public function generateJsonFromPdf(
        string $absolutePath,
        string $prompt,
        ?string $systemInstruction = null,
        ?array $responseSchema = null,
        string $mimeType = 'application/pdf',
    ): ?array {
        $this->calls[] = [
            'kind' => 'pdf',
            'path' => $absolutePath,
            'prompt' => $prompt,
            'system' => $systemInstruction,
            'schema' => $responseSchema,
        ];

        return $this->response;
    }

    public function generateJsonForRecommendation(
        string $prompt,
        ?string $systemInstruction = null,
        ?array $responseSchema = null,
        ?string $model = null,
        ?string $thinkingLevel = null,
    ): ?array {
        $this->calls[] = [
            'kind' => 'recommendation',
            'prompt' => $prompt,
            'system' => $systemInstruction,
            'schema' => $responseSchema,
            'model' => $model,
            'thinking_level' => $thinkingLevel,
        ];

        return $this->response;
    }
}
