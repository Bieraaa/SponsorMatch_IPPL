<?php

namespace App\Support;

/**
 * Hasil ekstraksi SATU field, dipakai bersama oleh jalur Gemini dan parser lokal.
 *
 * Bentuk ini sengaja eksplisit supaya UI peninjuan bisa menampilkan:
 *   - status (found | not_found | ambiguous),
 *   - tingkat kepercayaan (tinggi | sedang | rendah),
 *   - kutipan sumber + nomor halaman.
 *
 * Field yang tidak ada di dokumen SELALU `null` dengan status `not_found`.
 * Nilai tanpa dasar di teks sumber ditandai `ambiguous`, bukan dihilangkan
 * diam-diam maupun dianggap pasti.
 */
final readonly class ExtractionField
{
    public const STATUS_FOUND = 'found';

    public const STATUS_NOT_FOUND = 'not_found';

    public const STATUS_AMBIGUOUS = 'ambiguous';

    public const CONFIDENCE_HIGH = 'tinggi';

    public const CONFIDENCE_MEDIUM = 'sedang';

    public const CONFIDENCE_LOW = 'rendah';

    /** Panjang maksimal kutipan sumber. */
    private const MAX_SNIPPET = 200;

    public function __construct(
        public mixed $value,
        public string $status,
        public string $confidence,
        public ?int $page,
        public string $snippet,
    ) {}

    public static function notFound(): self
    {
        return new self(null, self::STATUS_NOT_FOUND, self::CONFIDENCE_LOW, null, '');
    }

    public static function found(mixed $value, ?int $page, string $snippet, string $confidence = self::CONFIDENCE_HIGH): self
    {
        return new self(
            $value,
            self::STATUS_FOUND,
            $confidence,
            $page,
            self::clip($snippet),
        );
    }

    public static function ambiguous(mixed $value, ?int $page = null, string $snippet = ''): self
    {
        return new self(
            $value,
            self::STATUS_AMBIGUOUS,
            self::CONFIDENCE_LOW,
            $page,
            self::clip($snippet),
        );
    }

    /**
     * @return array{value: mixed, status: string, confidence: string, source: array{page: int|null, snippet: string}}
     */
    public function toArray(): array
    {
        return [
            'value' => $this->value,
            'status' => $this->status,
            'confidence' => $this->confidence,
            'source' => [
                'page' => $this->page,
                'snippet' => self::clip($this->snippet),
            ],
        ];
    }

    private static function clip(string $snippet): string
    {
        return mb_substr(preg_replace('/\s+/u', ' ', $snippet) ?? $snippet, 0, self::MAX_SNIPPET);
    }
}
