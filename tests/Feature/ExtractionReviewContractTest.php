<?php

namespace Tests\Feature;

use App\Models\Kategori;
use App\Models\User;
use App\Services\GeminiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakePdf;
use Tests\Support\StubGeminiClient;
use Tests\TestCase;

/**
 * Kontrak JSON yang dikonsumsi panel peninjauan ekstraksi.
 *
 * Fokus: kode/messages error, status bagian dokumen, dan kompatibilitas kunci
 * lama. Semua panggilan Gemini memakai stub; tidak ada jaringan atau DB asli.
 */
class ExtractionReviewContractTest extends TestCase
{
    use RefreshDatabase;

    private StubGeminiClient $gemini;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Kategori sintetis kontrak review.',
        ]);

        $this->gemini = new StubGeminiClient;
        $this->app->instance(GeminiClient::class, $this->gemini);

        config([
            'services.gemini.key' => 'test-key',
            'extraction.enabled' => true,
            'extraction.allow_scanned_upload' => false,
            'extraction.limits.max_pages' => 60,
            'extraction.limits.send_char_limit' => 0,
        ]);
    }

    public function test_success_response_keeps_legacy_keys_and_exposes_section_state(): void
    {
        $this->gemini->response = ['title' => 'Festival Kontrak'];

        $response = $this->actingAs(User::factory()->create())->post(
            route('proposals.ekstrak'),
            [
                'file' => FakePdf::withText('proposal.pdf', 'Judul: Festival Kontrak Anggaran: Rp50.000.000'),
                'ai_extraction_consent' => '1',
            ],
            ['Accept' => 'application/json'],
        )->assertOk();

        foreach ([
            'fields', 'field_results', 'filled', 'textLength', 'text_limit',
            'send_text_length', 'send_text_limit', 'truncated', 'source',
            'scanned', 'ai_error', 'prompt_version', 'warnings', 'unmapped',
            'read_sections', 'skipped_sections',
        ] as $key) {
            $response->assertJsonStructure([$key]);
        }

        $response->assertJsonPath('fields.title', 'Festival Kontrak')
            ->assertJsonPath('fields.desctiption', null)
            ->assertJsonPath('scanned', false)
            ->assertJsonPath('truncated', false)
            ->assertJsonPath('text_limit', 30000)
            ->assertJsonPath('send_text_limit', 30000);

        $this->assertSame(
            ['opening', 'rundown', 'rab', 'sponsorship_packages', 'participant_target', 'document_end'],
            $response->json('read_sections'),
        );
        $this->assertSame([], $response->json('skipped_sections'));
    }

    public function test_scanned_pdf_with_config_disabled_has_manual_fill_message_only(): void
    {
        foreach ([
            ['proposals.ekstrak', 'proposal'],
            ['company.campaigns.ekstrak', 'campaign'],
        ] as [$route, $form]) {
            $user = $route === 'proposals.ekstrak'
                ? User::factory()->create()
                : User::factory()->company()->create();

            $response = $this->actingAs($user)->post(
                route($route),
                [
                    'file' => FakePdf::scanned('pindai-'.$route.'.pdf'),
                    'ai_extraction_consent' => '1',
                    'scanned_pdf_consent' => '1',
                ],
                ['Accept' => 'application/json'],
            )->assertStatus(422)
                ->assertJsonPath('code', 'SCANNED_CONSENT_REQUIRED')
                ->assertJsonPath('allow_scanned_upload', false);

            $message = (string) $response->json('message');

            $this->assertStringContainsString('Isi form '.$form.' secara manual', $message);
            $this->assertStringNotContainsString('persetujuan khusus', $message);
        }

        $this->assertSame([], $this->gemini->calls);
    }

    public function test_scanned_pdf_with_config_enabled_keeps_special_consent_flow(): void
    {
        config(['extraction.allow_scanned_upload' => true]);

        $this->gemini->response = ['title' => 'Hasil Pindai'];

        $response = $this->actingAs(User::factory()->create())->post(
            route('proposals.ekstrak'),
            [
                'file' => FakePdf::scanned('pindai.pdf'),
                'ai_extraction_consent' => '1',
            ],
            ['Accept' => 'application/json'],
        )->assertStatus(422)
            ->assertJsonPath('code', 'SCANNED_CONSENT_REQUIRED')
            ->assertJsonPath('allow_scanned_upload', true);

        $this->assertStringContainsString(
            'persetujuan khusus',
            (string) $response->json('message'),
        );

        $this->actingAs(User::factory()->create())->post(
            route('proposals.ekstrak'),
            [
                'file' => FakePdf::scanned('pindai-izin.pdf'),
                'ai_extraction_consent' => '1',
                'scanned_pdf_consent' => '1',
            ],
            ['Accept' => 'application/json'],
        )->assertOk()
            ->assertJsonPath('fields.title', 'Hasil Pindai')
            ->assertJsonPath('scanned', true)
            ->assertJsonPath('read_sections.0', 'scanned_pdf')
            ->assertJsonPath('skipped_sections.0', 'opening');

        $this->assertCount(1, $this->gemini->calls);
        $this->assertSame('pdf', $this->gemini->calls[0]['kind']);
    }

    public function test_page_limit_error_is_explicit_for_both_endpoints(): void
    {
        $pages = array_fill(0, 61, 'Halaman contoh berisi teks yang cukup panjang untuk dibaca.');

        foreach (['proposals.ekstrak', 'company.campaigns.ekstrak'] as $route) {
            $user = $route === 'proposals.ekstrak'
                ? User::factory()->create()
                : User::factory()->company()->create();

            $this->actingAs($user)->post(
                route($route),
                [
                    'file' => FakePdf::withPages('61-halaman-'.$route.'.pdf', $pages),
                    'ai_extraction_consent' => '1',
                ],
                ['Accept' => 'application/json'],
            )->assertStatus(422)
                ->assertJsonPath('code', 'TOO_MANY_PAGES')
                ->assertJsonPath(
                    'message',
                    'Jumlah halaman dokumen melebihi batas ekstraksi. Silakan isi form manual.',
                );
        }

        $this->assertSame([], $this->gemini->calls);
    }

    public function test_ai_unavailable_error_has_code_and_form_specific_message(): void
    {
        config(['extraction.allow_scanned_upload' => true]);

        $this->gemini->available = false;

        foreach ([
            ['proposals.ekstrak', 'proposal'],
            ['company.campaigns.ekstrak', 'campaign'],
        ] as [$route, $form]) {
            $user = $route === 'proposals.ekstrak'
                ? User::factory()->create()
                : User::factory()->company()->create();

            $this->actingAs($user)->post(
                route($route),
                [
                    'file' => FakePdf::scanned('scan-ai-mati-'.$route.'.pdf'),
                    'ai_extraction_consent' => '1',
                    'scanned_pdf_consent' => '1',
                ],
                ['Accept' => 'application/json'],
            )->assertStatus(422)
                ->assertJsonPath('code', 'AI_UNAVAILABLE')
                ->assertJsonPath(
                    'message',
                    'Layanan Gemini tidak tersedia. Isi form '.$form.' secara manual.',
                );
        }

        $this->assertSame([], $this->gemini->calls);
    }

    public function test_no_fields_error_carries_section_state_for_empty_review(): void
    {
        $this->gemini->response = null;

        foreach (['proposals.ekstrak', 'company.campaigns.ekstrak'] as $route) {
            $user = $route === 'proposals.ekstrak'
                ? User::factory()->create()
                : User::factory()->company()->create();

            $response = $this->actingAs($user)->post(
                route($route),
                [
                    'file' => FakePdf::withText(
                        'tidak-dikenali-'.$route.'.pdf',
                        'Dokumen ini hanya berisi kalimat biasa tanpa label yang dikenali pembaca.',
                    ),
                    'ai_extraction_consent' => '1',
                ],
                ['Accept' => 'application/json'],
            )->assertStatus(422)
                ->assertJsonPath('code', 'NO_FIELDS_FOUND')
                ->assertJsonPath('allow_scanned_upload', false);

            $this->assertNotEmpty($response->json('read_sections'));
            $this->assertSame([], $response->json('skipped_sections'));
            $this->assertStringContainsString(
                'secara manual',
                (string) $response->json('message'),
            );
        }
    }

    public function test_long_section_selected_document_warns_when_rab_or_rundown_missing(): void
    {
        config(['extraction.limits.send_char_limit' => 1400]);

        $this->gemini->response = ['title' => 'Dokumen Panjang'];

        $response = $this->actingAs(User::factory()->create())->post(
            route('proposals.ekstrak'),
            [
                'file' => FakePdf::withFiller(
                    'tanpa-rab-rundown.pdf',
                    ['Judul: Dokumen Panjang'],
                    'narasi panjang tanpa heading anggaran atau jadwal yang dikenali',
                    140,
                    ['Penutup: Terima kasih.'],
                ),
                'ai_extraction_consent' => '1',
            ],
            ['Accept' => 'application/json'],
        )->assertOk();

        $this->assertNotContains('rab', (array) $response->json('read_sections'));
        $this->assertNotContains('rundown', (array) $response->json('read_sections'));
        $this->assertStringContainsString(
            'periksa manual',
            mb_strtolower(implode(' ', (array) $response->json('warnings'))),
        );
        $this->assertStringContainsString(
            'RAB/anggaran',
            implode(' ', (array) $response->json('warnings')),
        );
    }

    public function test_long_section_selected_document_does_not_warn_when_rab_and_rundown_read(): void
    {
        config(['extraction.limits.send_char_limit' => 1800]);

        $this->gemini->response = ['title' => 'Dokumen Lengkap'];

        $response = $this->actingAs(User::factory()->create())->post(
            route('proposals.ekstrak'),
            [
                'file' => FakePdf::withFiller(
                    'lengkap.pdf',
                    ['Judul: Dokumen Lengkap'],
                    'narasi pengisi panjang agar pemilihan bagian aktif',
                    120,
                    [
                        'Rundown Acara:',
                        '1. Pembukaan | 1 Januari 2027',
                        'Rincian Biaya:',
                        'Venue | Rp100.000.000',
                    ],
                ),
                'ai_extraction_consent' => '1',
            ],
            ['Accept' => 'application/json'],
        )->assertOk();

        $this->assertContains('rab', (array) $response->json('read_sections'));
        $this->assertContains('rundown', (array) $response->json('read_sections'));
        $this->assertStringNotContainsString(
            'tidak terdeteksi atau tidak ikut terbaca',
            implode(' ', (array) $response->json('warnings')),
        );
    }
}
