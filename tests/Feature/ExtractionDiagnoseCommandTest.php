<?php

namespace Tests\Feature;

use App\Services\GeminiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakePdf;
use Tests\Support\StubGeminiClient;
use Tests\TestCase;

/**
 * Regresi untuk `extraction:diagnose`.
 *
 * Tidak ada request keluar. Mode --live diuji dengan StubGeminiClient;
 * agent tidak pernah menjalankan Gemini sungguhan.
 */
class ExtractionDiagnoseCommandTest extends TestCase
{
    use RefreshDatabase;

    private const CONFIRM_LIVE = 'Kirim teks uji bawaan ke Gemini? (tanpa data pengguna)';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_diagnose_shows_configuration_without_secrets(): void
    {
        config([
            'services.gemini.key' => 'rahasia-diagnose-xyz',
            'services.gemini.model' => 'gemini-diagnose-test',
            'services.gemini.verify_ssl' => true,
            'extraction.enabled' => true,
            'extraction.prompt_version' => 'diag-1',
        ]);

        $this->assertSame(0, Artisan::call('extraction:diagnose'));

        $output = Artisan::output();

        $this->assertStringContainsString('Kunci Gemini', $output);
        $this->assertStringContainsString('terisi', $output);
        $this->assertStringContainsString('gemini-diagnose-test', $output);
        $this->assertStringContainsString('Mode --live tidak dijalankan', $output);
        $this->assertStringNotContainsString('rahasia-diagnose-xyz', $output);
        $this->assertStringContainsString('20480 KB', $output);
        $this->assertStringContainsString('diag-1', $output);
    }

    public function test_live_mode_requires_explicit_confirmation(): void
    {
        config(['services.gemini.key' => 'dummy-key']);

        $this->artisan('extraction:diagnose', ['--live' => true])
            ->expectsConfirmation(self::CONFIRM_LIVE, 'no')
            ->expectsOutputToContain('Dibatalkan. Tidak ada request yang dikirim.')
            ->assertSuccessful();
    }

    public function test_live_mode_sends_only_builtin_text_and_hides_the_response(): void
    {
        $stub = new StubGeminiClient;
        $stub->response = ['ok' => true, 'rahasia' => 'JANGAN_TAMPIL'];

        $this->app->instance(GeminiClient::class, $stub);

        config([
            'services.gemini.key' => 'dummy-key',
            'services.gemini.model' => 'gemini-diagnose-test',
        ]);

        $this->artisan('extraction:diagnose', ['--live' => true])
            ->expectsConfirmation(self::CONFIRM_LIVE, 'yes')
            ->expectsOutputToContain('Uji koneksi Gemini berhasil')
            ->doesntExpectOutputToContain('JANGAN_TAMPIL')
            ->assertSuccessful();

        $this->assertCount(1, $stub->calls);
        $this->assertSame('text', $stub->calls[0]['kind']);
        $this->assertStringContainsString(
            'SponsorMatch extraction connectivity test',
            (string) $stub->calls[0]['prompt'],
        );
    }

    public function test_local_pdf_mode_requires_both_options(): void
    {
        $this->artisan('extraction:diagnose', ['--pdf' => 'tidak-ada.pdf'])
            ->expectsOutputToContain('memerlukan kedua opsi')
            ->assertFailed();
    }

    public function test_local_pdf_mode_delegates_to_evaluate_without_network(): void
    {
        $pdf = FakePdf::withLines('manual.pdf', [
            'Judul: Panduan Manual',
            'Anggaran: Rp25.000.000',
        ]);

        $expected = tempnam(sys_get_temp_dir(), 'expected');
        file_put_contents($expected, '{"fields":{},"forbidden_titles":[]}');

        try {
            $this->artisan('extraction:diagnose', [
                '--pdf' => (string) $pdf->getRealPath(),
                '--expected' => (string) $expected,
            ])
                ->expectsOutputToContain('Mode PDF LOKAL')
                ->expectsOutputToContain('Snapshot baseline tidak diubah')
                ->assertSuccessful();
        } finally {
            @unlink($expected);
        }
    }
}
