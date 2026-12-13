<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Penjaga teks terlihat (frontend & backend):
 *
 * Memastikan tidak ada kata penanda data uji/internal (`demo`, `dummy`,
 * `contoh`, `seed`, `test`, `data uji`, `data_origin`, `ai_is_dummy`) yang
 * muncul pada:
 *  1. Teks statis & ekspresi (`{{ ... }}`, `:attr="..."`, `v-bind:...`) di `<template>` seluruh `resources/js/**\/*.vue`
 *  2. String literal di `<script>` seluruh `resources/js/**\/*.vue` dan `resources/js/**\/*.ts`
 *  3. Teks backend yang terlihat pengguna: `app/Notifications`, `resources/views/mail`,
 *     `resources/views/emails` (bila ada), `lang` & `resources/lang` (bila ada),
 *     `app/Http/Requests`, `app/Actions`, `app/Http/Controllers`,
 *     `app/Http/Middleware/HandleInertiaRequests.php`, `app/Services`, dan `app/Exceptions`.
 *     `app/Console/**` sengaja TIDAK dipindai (output CLI tidak terlihat pengguna).
 *
 * Semua allowlist didefinisikan berbasis pola/berkas dengan alasan eksplisit,
 * BUKAN nomor baris, agar stabil terhadap perubahan kode.
 */
class ForbiddenVisibleTextTest extends TestCase
{
    private const FORBIDDEN_PATTERN = '/\b(demo|dummy|contoh|seed|test)\b|\bdata\s+uji\b|\bdata_origin\b|\bai_is_dummy\b/i';

    /**
     * Allowlist berbasis pola untuk `<template>` Vue.
     *
     * @var array<string, string> Pola regex => alasan pengecualian
     */
    private const VUE_TEMPLATE_ALLOWLIST = [
        // Komentar HTML tidak pernah dirender menjadi teks terlihat di browser.
        '/<!--.*?-->/s' => 'Komentar HTML non-terlihat.',
        // Atribut `data-test` adalah hook selector pengujian otomatis bawaan starter kit, bukan teks UI.
        '/\bdata-test\s*=\s*"[^"]*"/' => 'Atribut selector tes otomatis (kutip ganda).',
        '/\bdata-test\s*=\s*\'[^\']*\'/' => 'Atribut selector tes otomatis (kutip tunggal).',
        // Placeholder input form generik berawalan "Contoh:" adalah petunjuk format isian berbahasa Indonesia.
        '/\bplaceholder\s*=\s*"Contoh:[^"]*"/u' => 'Placeholder format isian form generik (kutip ganda).',
        '/\bplaceholder\s*=\s*\'Contoh:[^\']*\'/u' => 'Placeholder format isian form generik (kutip tunggal).',
    ];

    /**
     * Allowlist direktori generated pada `resources/js` untuk pemindaian `<script>` / `*.ts`.
     *
     * @var array<string, string> Prefix path relatif => alasan pengecualian
     */
    private const SCRIPT_DIRECTORY_ALLOWLIST = [
        // Berkas Wayfinder digenerate otomatis dari definisi route/controller Laravel, bukan teks UI buatan tangan.
        'resources/js/actions/' => 'Direktori generated Laravel Wayfinder (actions).',
        'resources/js/routes/' => 'Direktori generated Laravel Wayfinder (routes).',
        'resources/js/wayfinder/' => 'Direktori generated Laravel Wayfinder (runtime).',
    ];

    /**
     * Allowlist berbasis pola string literal untuk `<script>` Vue dan berkas `*.ts`.
     *
     * Catatan: komentar JS/TS (`// ...`, `/* ... *\/`) dan pemanggilan method JS
     * seperti `pattern.test(ua)` di `PasskeyRegister.vue` tidak ikut terpindai
     * karena pemindai hanya memeriksa string literal.
     *
     * @var array<string, string> Pola regex pada isi string literal => alasan pengecualian
     */
    private const SCRIPT_STRING_ALLOWLIST = [
        // Petunjuk format isian generik berawalan "Contoh:" (bila suatu waktu disimpan di konstanta/opsi script).
        '/^Contoh:\s+\S+/u' => 'Petunjuk format isian form generik berawalan "Contoh:".',
    ];

    /**
     * Allowlist berbasis berkas & pola untuk string literal validasi/notifikasi backend.
     *
     * @var array<string, array<int, string>> Path relatif => daftar pola regex yang diizinkan
     */
    private const BACKEND_FILE_STRING_ALLOWLIST = [
        // Pesan validasi format nomor telepon Indonesia bagi pengguna (bukan penanda data uji/demo).
        'app/Http/Requests/Settings/ProfileUpdateRequest.php' => [
            '/^Format nomor telepon tidak valid\. Contoh: \+62 812-3456-7890\.$/u',
        ],
        // Pesan validasi registrasi untuk format nomor telepon Indonesia yang sama.
        'app/Actions/Fortify/CreateNewUser.php' => [
            '/^Format nomor telepon tidak valid\. Contoh: \+62 812-3456-7890\.$/u',
        ],
    ];

    /**
     * Method query builder Eloquent/DB yang argumen stringnya merupakan nama kolom
     * atau nilai filter internal (bukan teks pesan yang dikirim ke UI).
     *
     * @var array<int, string>
     */
    private const INTERNAL_QUERY_METHODS = [
        'where',
        'orWhere',
        'whereNull',
        'orWhereNull',
        'whereNotNull',
        'orWhereNotNull',
        'whereIn',
        'whereNotIn',
        'select',
        'pluck',
        'value',
        'orderBy',
        'groupBy',
    ];

    /**
     * Nilai identifier internal (kolom DB / nilai enum `data_origin`) yang boleh
     * muncul HANYA dalam konteks query builder atau perbandingan strict (`===`/`!==`),
     * bukan sebagai pesan ke pengguna.
     *
     * @var array<int, string>
     */
    private const INTERNAL_IDENTIFIER_VALUES = [
        'data_origin',
        'dummy',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Http::preventStrayRequests();
    }

    public function test_vue_templates_have_no_forbidden_visible_text(): void
    {
        $files = $this->collectFiles(resource_path('js'), ['vue']);
        $hits = [];

        foreach ($files as $filePath) {
            $contents = (string) file_get_contents($filePath);
            $relative = $this->relativePath($filePath);

            foreach ($this->scanVueTemplateContent($contents) as $match) {
                $hits[] = $relative.' → '.$match;
            }
        }

        $this->assertNotSame([], $files, 'Tidak ada berkas Vue yang dipindai.');
        $this->assertSame(
            [],
            $hits,
            'Template Vue memuat kata terlarang pada teks terlihat: '.implode(', ', $hits),
        );
    }

    /**
     * Bukti C0.3: pemindai `<template>` Vue juga menangkap string literal di dalam
     * ekspresi mustache (`{{ ... }}`) dan atribut binding (`:attr="..."`, `v-bind:...`),
     * sekaligus tetap menghormati allowlist (`data-test`, `placeholder="Contoh:..."`, komentar HTML).
     */
    public function test_vue_template_scanner_catches_mustache_and_binding_expressions(): void
    {
        $fixturePath = base_path('tests/Fixtures/forbidden-text/vue-expressions-sample.vue');
        $this->assertFileExists($fixturePath);

        $matches = $this->scanVueTemplateContent((string) file_get_contents($fixturePath));
        $lowered = array_map(static fn (string $m): string => mb_strtolower($m), $matches);

        $this->assertContains('demo', $lowered, 'Harus menangkap :title="\'Demo\'".');
        $this->assertContains('dummy', $lowered, 'Harus menangkap v-bind:label="\'Dummy\'".');
        $this->assertContains('data uji', $lowered, 'Harus menangkap {{ \'Data uji\' }}.');
        $this->assertContains('contoh', $lowered, 'Harus menangkap :aria-label="\'Contoh tombol\'".');
        $this->assertCount(4, $matches, 'Allowlist (komentar HTML, data-test, placeholder Contoh:) tidak boleh ikut terhitung.');
    }

    public function test_vue_scripts_and_typescript_string_literals_have_no_forbidden_visible_text(): void
    {
        $files = $this->collectFiles(resource_path('js'), ['vue', 'ts']);
        $scannedCount = 0;
        $hits = [];

        foreach ($files as $filePath) {
            $relative = $this->relativePath($filePath);

            if ($this->isInAllowlistedDirectory($relative, array_keys(self::SCRIPT_DIRECTORY_ALLOWLIST))) {
                continue;
            }

            $scannedCount++;
            $contents = (string) file_get_contents($filePath);
            $scriptSource = str_ends_with($relative, '.vue')
                ? $this->extractVueScripts($contents)
                : $contents;

            if ($scriptSource === '') {
                continue;
            }

            foreach ($this->extractJsStringLiterals($scriptSource) as $literal) {
                $normalized = trim((string) preg_replace('/\s+/', ' ', $literal));

                if ($normalized === '' || $this->matchesAnyPattern($normalized, array_keys(self::SCRIPT_STRING_ALLOWLIST))) {
                    continue;
                }

                if (preg_match(self::FORBIDDEN_PATTERN, $normalized, $match) === 1) {
                    $hits[] = $relative.' → '.$match[0].' ('.$this->truncate($normalized).')';
                }
            }
        }

        $this->assertGreaterThan(0, $scannedCount, 'Tidak ada berkas script/TS yang dipindai.');
        $this->assertSame(
            [],
            $hits,
            'String literal pada <script> Vue atau berkas TypeScript memuat kata terlarang: '.implode('; ', $hits),
        );
    }

    public function test_backend_notifications_mail_views_lang_and_validation_messages_have_no_forbidden_visible_text(): void
    {
        $hits = [];

        // 1. Notifikasi, validasi, controller, shared middleware, service, dan exception PHP.
        //    `app/Console/**` sengaja tidak dimasukkan karena output CLI tidak terlihat pengguna.
        $phpTargets = [
            app_path('Notifications'),
            app_path('Http/Requests'),
            app_path('Actions'),
            app_path('Http/Controllers'),
            app_path('Http/Middleware/HandleInertiaRequests.php'),
            app_path('Services'),
            app_path('Exceptions'),
        ];

        $phpFiles = [];
        foreach ($phpTargets as $target) {
            if (is_file($target)) {
                $phpFiles[] = $target;
            } elseif (is_dir($target)) {
                array_push($phpFiles, ...$this->collectFiles($target, ['php']));
            }
        }

        foreach ($phpFiles as $filePath) {
            $relative = $this->relativePath($filePath);
            $fileAllowlist = self::BACKEND_FILE_STRING_ALLOWLIST[$relative] ?? [];
            $contents = (string) file_get_contents($filePath);

            foreach ($this->scanPhpVisibleStringLiterals($contents, $fileAllowlist) as $finding) {
                $hits[] = $relative.' → '.$finding['match'].' ('.$this->truncate($finding['text']).')';
            }
        }

        // 2. Template email Blade (`resources/views/mail` dan `resources/views/emails` bila ada).
        $viewDirectories = [
            resource_path('views/mail'),
            resource_path('views/emails'),
        ];

        $viewFiles = [];
        foreach ($viewDirectories as $directory) {
            if (is_dir($directory)) {
                array_push($viewFiles, ...$this->collectFiles($directory, ['php']));
            }
        }

        foreach ($viewFiles as $filePath) {
            $relative = $this->relativePath($filePath);
            $contents = (string) file_get_contents($filePath);
            // Hapus komentar Blade (`{{-- ... --}}`) dan komentar HTML (`<!-- ... -->`).
            $sanitized = (string) preg_replace(['/\{\{--.*?--\}\}/s', '/<!--.*?-->/s'], '', $contents);
            $normalized = (string) preg_replace('/\s+/', ' ', $sanitized);

            if (preg_match(self::FORBIDDEN_PATTERN, $normalized, $match) === 1) {
                $hits[] = $relative.' → '.$match[0];
            }
        }

        // 3. Berkas bahasa (`lang` dan `resources/lang` bila ada).
        foreach ([base_path('lang'), resource_path('lang')] as $langDir) {
            if (! is_dir($langDir)) {
                continue;
            }

            foreach ($this->collectFiles($langDir, ['php', 'json']) as $filePath) {
                $relative = $this->relativePath($filePath);
                $contents = (string) file_get_contents($filePath);
                $normalized = (string) preg_replace('/\s+/', ' ', $contents);

                if (preg_match(self::FORBIDDEN_PATTERN, $normalized, $match) === 1) {
                    $hits[] = $relative.' → '.$match[0];
                }
            }
        }

        $this->assertNotSame([], $phpFiles, 'Tidak ada berkas PHP backend yang dipindai.');
        $this->assertNotSame([], $viewFiles, 'Tidak ada berkas template email Blade yang dipindai.');
        $this->assertSame(
            [],
            $hits,
            'Teks notifikasi/email/bahasa/validasi/controller/service backend memuat kata terlarang: '.implode('; ', $hits),
        );
    }

    /**
     * Bukti C0.4: pemindai backend menangkap teks pesan (flash, validasi, Inertia,
     * abort, exception) sambil mengabaikan identifier kolom/enum internal pada query
     * dan perbandingan strict (`where('data_origin', '!=', 'dummy')`, `=== 'dummy'`).
     */
    public function test_backend_scanner_catches_visible_messages_and_ignores_internal_identifiers(): void
    {
        $fixturePath = base_path('tests/Fixtures/forbidden-text/backend-messages-sample.php');
        $this->assertFileExists($fixturePath);

        $findings = $this->scanPhpVisibleStringLiterals((string) file_get_contents($fixturePath), []);
        $matches = array_map(static fn (array $item): string => mb_strtolower($item['match']), $findings);

        $this->assertContains('demo', $matches);
        $this->assertContains('data uji', $matches);
        $this->assertContains('contoh', $matches);
        $this->assertContains('test', $matches);
        $this->assertContains('seed', $matches);
        $this->assertNotContains('data_origin', $matches, 'Kolom query data_origin tidak boleh dianggap teks UI.');
        $this->assertNotContains('dummy', $matches, 'Nilai enum dummy di query/perbandingan strict tidak boleh dianggap teks UI.');
        $this->assertCount(5, $findings);
    }

    /**
     * Pindai blok `<template>` dari isi berkas `.vue`, mengembalikan semua kecocokan
     * kata terlarang setelah allowlist diterapkan.
     *
     * @return array<int, string>
     */
    private function scanVueTemplateContent(string $contents): array
    {
        if (preg_match('/<template\b[^>]*>/i', $contents, $openMatch, PREG_OFFSET_CAPTURE) !== 1) {
            return [];
        }

        $contentStart = $openMatch[0][1] + strlen($openMatch[0][0]);
        $closePos = strrpos($contents, '</template>');

        if ($closePos === false || $closePos <= $contentStart) {
            return [];
        }

        $template = substr($contents, $contentStart, $closePos - $contentStart);
        $sanitized = (string) preg_replace(array_keys(self::VUE_TEMPLATE_ALLOWLIST), '', $template);

        // Allowlist dinamis: literal `'Contoh: ...'` / `"Contoh: ..."` di dalam atribut
        // `:placeholder="..."` atau `v-bind:placeholder="..."` (mis. `sponsor/proposals/Show.vue`).
        $sanitized = (string) preg_replace_callback(
            '/(?:v-bind)?:placeholder\s*=\s*"([^"]*)"/s',
            static function (array $matches): string {
                $cleanedExpr = (string) preg_replace("/'Contoh:[^']*'/u", "''", $matches[1]);

                return ':placeholder="'.$cleanedExpr.'"';
            },
            $sanitized,
        );
        $sanitized = (string) preg_replace_callback(
            "/(?:v-bind)?:placeholder\\s*=\\s*'([^']*)'/s",
            static function (array $matches): string {
                $cleanedExpr = (string) preg_replace('/"Contoh:[^"]*"/u', '""', $matches[1]);

                return ":placeholder='".$cleanedExpr."'";
            },
            $sanitized,
        );

        $normalized = (string) preg_replace('/\s+/', ' ', $sanitized);

        if (preg_match_all(self::FORBIDDEN_PATTERN, $normalized, $allMatches) < 1) {
            return [];
        }

        return $allMatches[0];
    }

    /**
     * Pindai string literal PHP yang berpotensi terlihat pengguna, dengan melewati:
     *  - komentar PHP (otomatis oleh `token_get_all()`),
     *  - identifier internal (`data_origin`, `dummy`) pada konteks argumen query builder
     *    (`where`, `orWhere`, `whereNull`, dll.) atau perbandingan strict (`===`, `!==`, `==`, `!=`),
     *  - pola allowlist eksplisit per berkas (`BACKEND_FILE_STRING_ALLOWLIST`).
     *
     * @param  array<int, string>  $fileAllowlist
     * @return array<int, array{match: string, text: string}>
     */
    private function scanPhpVisibleStringLiterals(string $source, array $fileAllowlist): array
    {
        $tokens = token_get_all($source);
        $count = count($tokens);
        $findings = [];

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (! is_array($token)) {
                continue;
            }

            if ($token[0] !== T_CONSTANT_ENCAPSED_STRING && $token[0] !== T_ENCAPSED_AND_WHITESPACE) {
                continue;
            }

            $raw = $token[0] === T_CONSTANT_ENCAPSED_STRING
                ? substr($token[1], 1, -1)
                : $token[1];

            $normalized = trim((string) preg_replace('/\s+/', ' ', $raw));

            if ($normalized === '' || $this->matchesAnyPattern($normalized, $fileAllowlist)) {
                continue;
            }

            if (
                in_array($normalized, self::INTERNAL_IDENTIFIER_VALUES, true)
                && $this->isInternalIdentifierContext($tokens, $i)
            ) {
                continue;
            }

            if (preg_match(self::FORBIDDEN_PATTERN, $normalized, $match) === 1) {
                $findings[] = [
                    'match' => $match[0],
                    'text' => $normalized,
                ];
            }
        }

        return $findings;
    }

    /**
     * Cek apakah token string pada indeks `$index` berada dalam konteks kode internal
     * (perbandingan strict `===`/`!==`/`==`/`!=` atau argumen method query builder),
     * bukan teks pesan UI.
     *
     * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
     */
    private function isInternalIdentifierContext(array $tokens, int $index): bool
    {
        $prev = $this->adjacentSignificantToken($tokens, $index, -1);
        $next = $this->adjacentSignificantToken($tokens, $index, 1);

        $comparisonTokens = [T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_EQUAL, T_IS_NOT_EQUAL];

        if (
            (is_array($prev) && in_array($prev[0], $comparisonTokens, true))
            || (is_array($next) && in_array($next[0], $comparisonTokens, true))
        ) {
            return true;
        }

        // Telusuri mundur hingga pembuka `(` terdekat pada level kurung yang sama
        // untuk melihat apakah string ini adalah argumen method query builder.
        $depth = 0;

        for ($j = $index - 1; $j >= 0; $j--) {
            $t = $tokens[$j];

            if ($t === ')') {
                $depth++;

                continue;
            }

            if ($t === '(') {
                if ($depth > 0) {
                    $depth--;

                    continue;
                }

                $callee = $this->adjacentSignificantToken($tokens, $j, -1);

                return is_array($callee)
                    && $callee[0] === T_STRING
                    && in_array($callee[1], self::INTERNAL_QUERY_METHODS, true);
            }

            if ($t === ';' || $t === '{' || $t === '}') {
                break;
            }
        }

        return false;
    }

    /**
     * Ambil token non-whitespace/non-komentar terdekat pada arah `$step` (`-1` atau `1`).
     *
     * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
     * @return array{0: int, 1: string, 2: int}|string|null
     */
    private function adjacentSignificantToken(array $tokens, int $index, int $step): array|string|null
    {
        $count = count($tokens);

        for ($i = $index + $step; $i >= 0 && $i < $count; $i += $step) {
            $token = $tokens[$i];

            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $token;
        }

        return null;
    }

    /**
     * @param  array<int, string>  $extensions
     * @return array<int, string>
     */
    private function collectFiles(string $directory, array $extensions): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile() && in_array($file->getExtension(), $extensions, true)) {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    private function extractVueScripts(string $contents): string
    {
        if (preg_match_all('/<script\b[^>]*>(.*?)<\/script>/is', $contents, $matches) < 1) {
            return '';
        }

        return implode("\n", $matches[1]);
    }

    /**
     * Ekstrak seluruh string literal (`'...'`, `"..."`, `` `...` ``) dari kode JS/TS
     * secara linear O(n) sambil melewati komentar baris (`// ...`) dan komentar blok (`/* ... *\/`).
     *
     * @return array<int, string>
     */
    private function extractJsStringLiterals(string $source): array
    {
        $literals = [];
        $length = strlen($source);
        $i = 0;

        while ($i < $length) {
            $ch = $source[$i];
            $next = $i + 1 < $length ? $source[$i + 1] : '';

            // Lewati komentar baris (`// ...`).
            if ($ch === '/' && $next === '/') {
                $newline = strpos($source, "\n", $i + 2);
                $i = $newline === false ? $length : $newline + 1;

                continue;
            }

            // Lewati komentar blok (`/* ... */`).
            if ($ch === '/' && $next === '*') {
                $end = strpos($source, '*/', $i + 2);
                $i = $end === false ? $length : $end + 2;

                continue;
            }

            // Tangkap string literal kutip tunggal, kutip ganda, atau template literal.
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
                $i++;
                $buffer = '';

                while ($i < $length) {
                    $curr = $source[$i];

                    if ($curr === '\\' && $i + 1 < $length) {
                        $buffer .= $curr.$source[$i + 1];
                        $i += 2;

                        continue;
                    }

                    if ($curr === $quote) {
                        $i++;

                        break;
                    }

                    $buffer .= $curr;
                    $i++;
                }

                if ($buffer !== '') {
                    $literals[] = $buffer;
                }

                continue;
            }

            $i++;
        }

        return $literals;
    }

    /**
     * @param  array<int, string>  $prefixes
     */
    private function isInAllowlistedDirectory(string $relativePath, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($relativePath, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $patterns
     */
    private function matchesAnyPattern(string $value, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $value) === 1) {
                return true;
            }
        }

        return false;
    }

    private function relativePath(string $absolutePath): string
    {
        return str_replace('\\', '/', str_replace(base_path().DIRECTORY_SEPARATOR, '', $absolutePath));
    }

    private function truncate(string $value, int $max = 90): string
    {
        return mb_strlen($value) > $max
            ? mb_substr($value, 0, $max).'...'
            : $value;
    }
}
