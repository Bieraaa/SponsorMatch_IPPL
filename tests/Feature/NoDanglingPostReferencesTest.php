<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Regresi untuk penghapusan fitur Postingan yang disengaja.
 *
 * Yang diuji: tidak ada lagi teks/menu/konfigurasi aktif yang masih
 * menjanjikan fitur yang sudah dihapus. Migrasi lama, kolom lama, dan
 * artefak log devtools sengaja TIDAK ikut dipindai — itu catatan skema/data,
 * bukan rujukan UI yang menyesatkan.
 */
class NoDanglingPostReferencesTest extends TestCase
{
    public function test_active_sources_have_no_dangling_post_references(): void
    {
        $patterns = [
            'postingan',
            'memposting',
            'posts/Index',
            '/posts',
            'POST_IMAGE_MAX_KB',
            'post_image',
        ];

        foreach ($this->activeFiles() as $file) {
            $contents = (string) file_get_contents($file);
            $hits = [];

            foreach ($patterns as $pattern) {
                if (stripos($contents, $pattern) !== false) {
                    $hits[] = $pattern;
                }
            }

            $this->assertSame(
                [],
                $hits,
                'Rujukan postingan masih aktif di '.str_replace(base_path().DIRECTORY_SEPARATOR, '', $file),
            );
        }
    }

    /**
     * @return array<int, string>
     */
    private function activeFiles(): array
    {
        $files = [base_path('README.md')];

        foreach (['app', 'config', 'database/seeders', 'resources/js'] as $directory) {
            $root = base_path($directory);

            if (! is_dir($root)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            );

            foreach ($iterator as $file) {
                if (! $file->isFile() || ! in_array($file->getExtension(), ['php', 'vue', 'ts', 'js'], true)) {
                    continue;
                }

                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
