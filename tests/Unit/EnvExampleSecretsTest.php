<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * Penjaga `.env.example` agar tidak ada kunci rahasia yang terisi di repo publik.
 *
 * Kunci yang dianggap rahasia:
 *  - nama berakhiran `_KEY`, `_SECRET`, `_PASSWORD`, `_TOKEN`
 *  - `MAIL_USERNAME`
 *
 * Pesan kegagalan HANYA menyebut nama kunci, tidak pernah mencetak nilainya.
 */
class EnvExampleSecretsTest extends TestCase
{
    /**
     * Allowlist eksplisit untuk nilai default lokal Laravel yang bukan rahasia.
     *
     * @var array<string, array{values: array<int, string>, reason: string}>
     */
    private const NON_SECRET_ALLOWLIST = [
        'DB_PASSWORD' => [
            'values' => ['null'],
            'reason' => 'Nilai literal "null" adalah default koneksi DB lokal bawaan Laravel, bukan kredensial.',
        ],
        'REDIS_PASSWORD' => [
            'values' => ['null'],
            'reason' => 'Nilai literal "null" adalah default Redis lokal tanpa autentikasi bawaan Laravel, bukan kredensial.',
        ],
    ];

    public function test_env_example_has_no_filled_secret_keys(): void
    {
        $path = base_path('.env.example');
        $this->assertFileExists($path);

        $lines = file($path, FILE_IGNORE_NEW_LINES);
        $this->assertIsArray($lines);

        $filledSecretKeys = [];

        foreach ($lines as $rawLine) {
            $line = trim($rawLine);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $separatorPos = strpos($line, '=');

            if ($separatorPos === false || $separatorPos < 1) {
                continue;
            }

            $key = trim(substr($line, 0, $separatorPos));

            if (! $this->isSecretKey($key)) {
                continue;
            }

            $value = $this->unquote(trim(substr($line, $separatorPos + 1)));

            if ($value === '') {
                continue;
            }

            if ($this->isAllowlistedNonSecret($key, $value)) {
                continue;
            }

            // Hanya catat nama kunci; JANGAN pernah menyertakan nilai rahasia di pesan tes.
            $filledSecretKeys[] = $key;
        }

        $this->assertSame(
            [],
            $filledSecretKeys,
            'Kunci rahasia berikut masih terisi di .env.example dan harus dikosongkan: '
            .implode(', ', $filledSecretKeys),
        );
    }

    private function isSecretKey(string $key): bool
    {
        return $key === 'MAIL_USERNAME'
            || preg_match('/_(KEY|SECRET|PASSWORD|TOKEN)$/', $key) === 1;
    }

    private function isAllowlistedNonSecret(string $key, string $value): bool
    {
        if (! array_key_exists($key, self::NON_SECRET_ALLOWLIST)) {
            return false;
        }

        return in_array(strtolower($value), self::NON_SECRET_ALLOWLIST[$key]['values'], true);
    }

    private function unquote(string $value): string
    {
        $length = strlen($value);

        if ($length >= 2) {
            $first = $value[0];
            $last = $value[$length - 1];

            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                return substr($value, 1, -1);
            }
        }

        return $value;
    }
}
