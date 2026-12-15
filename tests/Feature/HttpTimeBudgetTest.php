<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Exceptions\MidtransRequestException;
use App\Models\Kategori;
use App\Models\Payment;
use App\Models\User;
use App\Services\GeminiClient;
use App\Services\MidtransClient;
use App\Services\PhpExecutionBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpClientFactory;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\FakePdf;
use Tests\TestCase;

class HttpTimeBudgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Cache::flush();

        config([
            'services.gemini.enabled' => true,
            'services.gemini.key' => 'test-gemini-key-only',
            'services.gemini.timeout' => 45,
            'services.gemini.pdf_timeout' => 90,
            'services.gemini.connect_timeout' => 10,
            'services.http_budget.margin_seconds' => 5,
            'services.http_budget.min_seconds' => 5,
            'services.http_budget.connect_timeout' => 10,
            'extraction.enabled' => true,
            'extraction.rate_limit.per_user' => 1,
            'extraction.rate_limit.global_daily' => 5,
            'subscription.midtrans.mode' => 'sandbox',
            'subscription.midtrans.server_key' => 'SB-Mid-server-TestOnlyKey',
            'subscription.midtrans.signature_secret_key' => 'test-signature-secret',
            'subscription.midtrans.timeout' => 15,
            'subscription.midtrans.connect_timeout' => 10,
        ]);
    }

    public function test_effective_timeout_never_exceeds_remaining_php_budget_minus_margin(): void
    {
        // PHP limit 30s, elapsed 8s, margin 5s → sisa efektif = 17s (< config 45s).
        $budget = new PhpExecutionBudget(fn () => 30, fn () => 8.0);
        $this->app->instance(PhpExecutionBudget::class, $budget);

        $this->assertSame(17, $budget->effectiveTimeout(45));
        $this->assertSame(10, $budget->effectiveConnectTimeout(10, 17));
        $this->assertSame(7, $budget->effectiveConnectTimeout(10, 7));

        $capturedTimeout = null;
        $capturedConnectTimeout = null;

        Http::fake([
            'generativelanguage.googleapis.com/*' => function (HttpClientRequest $request, array $options) use (&$capturedTimeout, &$capturedConnectTimeout) {
                $capturedTimeout = $options['timeout'] ?? null;
                $capturedConnectTimeout = $options['connect_timeout'] ?? null;

                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => '{"title":"Summit 2026"}']]],
                    ]],
                ], 200);
            },
        ]);

        $client = new GeminiClient($budget);
        $result = $client->generateJson('Ekstrak judul singkat.');

        $this->assertSame(['title' => 'Summit 2026'], $result);
        $this->assertSame(17, $capturedTimeout);
        $this->assertSame(10, $capturedConnectTimeout);
    }

    public function test_php_limit_zero_uses_full_configured_timeout(): void
    {
        $budget = new PhpExecutionBudget(fn () => 0, fn () => 120.0);
        $this->app->instance(PhpExecutionBudget::class, $budget);

        $this->assertSame(45, $budget->effectiveTimeout(45));
        $this->assertSame(90, $budget->effectiveTimeout(90));
        $this->assertSame(15, $budget->effectiveTimeout(15));

        $timeouts = [];

        Http::fake([
            'generativelanguage.googleapis.com/*' => function (HttpClientRequest $request, array $options) use (&$timeouts) {
                $timeouts['gemini'] = $options['timeout'] ?? null;

                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => '{"ok":true}']]],
                    ]],
                ], 200);
            },
            'api.sandbox.midtrans.com/*' => function (HttpClientRequest $request, array $options) use (&$timeouts) {
                $timeouts['midtrans'] = $options['timeout'] ?? null;

                return Http::response(['transaction_status' => 'pending', 'status_code' => '201'], 200);
            },
        ]);

        (new GeminiClient($budget))->generateJson('Prompt uji CLI.');
        (new MidtransClient($budget))->getStatus('SM-1-TEST');

        $this->assertSame(45, $timeouts['gemini']);
        $this->assertSame(15, $timeouts['midtrans']);
    }

    public function test_insufficient_budget_aborts_before_http_and_preserves_rate_limit_on_text_and_scanned_pdf(): void
    {
        // PHP limit 30s, elapsed 22s, margin 5s → sisa = 3s (< min 5s).
        $budget = new PhpExecutionBudget(fn () => 30, fn () => 22.0);
        $this->app->instance(PhpExecutionBudget::class, $budget);

        Http::fake();

        Kategori::create(['name' => 'Teknologi', 'deskripsiKategori' => 'Acara teknologi.']);
        $eo = User::factory()->create([
            'role' => UserRole::EventOrganizer,
            'verification_status' => VerificationStatus::Verified,
            'account_status' => AccountStatus::Active,
            'email_verified_at' => now(),
        ]);

        // 1. Jalur PDF teks: tidak memanggil HTTP, fallback ke parser lokal,
        //    ai_error = WAKTU_TIDAK_CUKUP, dan kuota rate limit tidak terpotong.
        $textPdf = FakePdf::withText(
            'proposal.pdf',
            "PROPOSAL SPONSORSHIP\nFestival Teknologi Nusantara 2026\nTanggal: 12 November 2026\nLokasi: Jakarta\nTotal Anggaran: Rp 50.000.000",
        );

        $textResponse = $this->actingAs($eo)->post(
            route('proposals.ekstrak'),
            ['file' => $textPdf, 'ai_extraction_consent' => '1'],
            ['Accept' => 'application/json'],
        );

        $textResponse->assertOk()
            ->assertJsonPath('source', 'regex')
            ->assertJsonPath('ai_error', 'WAKTU_TIDAK_CUKUP');
        Http::assertNothingSent();

        // 2. Jalur PDF pindai: tidak memanggil HTTP, respons JSON 422 ramah (bukan 500).
        config(['extraction.allow_scanned_upload' => true]);
        $scannedPdf = FakePdf::withText('scan.pdf', '');

        $scanResponse = $this->actingAs($eo)->post(
            route('proposals.ekstrak'),
            [
                'file' => $scannedPdf,
                'ai_extraction_consent' => '1',
                'scanned_pdf_consent' => '1',
            ],
            ['Accept' => 'application/json'],
        );

        $scanResponse->assertStatus(422)
            ->assertJsonPath('code', 'WAKTU_TIDAK_CUKUP');
        $this->assertStringContainsString('PDF pindaian', (string) $scanResponse->json('message'));
        Http::assertNothingSent();

        // Pastikan kuota per_user (batas 1) tidak terpotong oleh dua percobaan gagal waktu di atas.
        $healthyBudget = new PhpExecutionBudget(fn () => 0, fn () => 0.0);
        $this->app->instance(PhpExecutionBudget::class, $healthyBudget);

        Http::swap(new HttpClientFactory);
        Http::preventStrayRequests();
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => '{"title":"Festival Teknologi Nusantara 2026"}']]],
                ]],
            ], 200),
        ]);

        $retryResponse = $this->actingAs($eo)->post(
            route('proposals.ekstrak'),
            ['file' => $textPdf, 'ai_extraction_consent' => '1'],
            ['Accept' => 'application/json'],
        );

        $retryResponse->assertOk()
            ->assertJsonPath('source', 'gemini')
            ->assertJsonPath('fields.title', 'Festival Teknologi Nusantara 2026');
    }

    public function test_insufficient_budget_aborts_midtrans_without_sending_http(): void
    {
        $budget = new PhpExecutionBudget(fn () => 30, fn () => 23.0);
        $this->app->instance(PhpExecutionBudget::class, $budget);

        Http::fake();

        $client = new MidtransClient($budget);

        try {
            $client->getStatus('SM-99-TEST');
            $this->fail('Seharusnya melempar MidtransRequestException saat anggaran waktu habis.');
        } catch (MidtransRequestException $exception) {
            $this->assertSame('WAKTU_TIDAK_CUKUP', $exception->verificationErrorCode());
        }

        Http::assertNothingSent();
    }

    public function test_connection_exception_falls_back_on_text_returns_friendly_422_on_scan_and_refunds_quota(): void
    {
        $budget = new PhpExecutionBudget(fn () => 30, fn () => 1.0);
        $this->app->instance(PhpExecutionBudget::class, $budget);

        Http::fake([
            'generativelanguage.googleapis.com/*' => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
        ]);

        $secretMarker = 'RAHASIA-ISI-DOKUMEN-JANGAN-MASUK-LOG-9981';
        $capturedLogs = [];
        Log::listen(function ($entry) use (&$capturedLogs): void {
            $capturedLogs[] = $entry->message.' '.json_encode($entry->context);
        });

        Kategori::create(['name' => 'Teknologi', 'deskripsiKategori' => 'Acara teknologi.']);
        $eo = User::factory()->create([
            'role' => UserRole::EventOrganizer,
            'verification_status' => VerificationStatus::Verified,
            'account_status' => AccountStatus::Active,
            'email_verified_at' => now(),
        ]);

        $textPdf = FakePdf::withText(
            'proposal.pdf',
            "PROPOSAL SPONSORSHIP\nFestival Teknologi 2026\n{$secretMarker}\nLokasi: Bandung\nTotal Anggaran: Rp 25.000.000",
        );

        $textResponse = $this->actingAs($eo)->post(
            route('proposals.ekstrak'),
            ['file' => $textPdf, 'ai_extraction_consent' => '1'],
            ['Accept' => 'application/json'],
        );

        $textResponse->assertOk()
            ->assertJsonPath('source', 'regex')
            ->assertJsonPath('ai_error', 'TIMEOUT');

        // PDF pindai saat timeout -> JSON 422 ramah (bukan 500) dan kuota tidak hangus.
        config(['extraction.allow_scanned_upload' => true]);
        $scanResponse = $this->actingAs($eo)->post(
            route('proposals.ekstrak'),
            [
                'file' => FakePdf::withText('scan.pdf', ''),
                'ai_extraction_consent' => '1',
                'scanned_pdf_consent' => '1',
            ],
            ['Accept' => 'application/json'],
        );

        $scanResponse->assertStatus(422)
            ->assertJsonPath('code', 'TIMEOUT');

        // Pastikan tidak ada isi dokumen yang bocor ke log.
        foreach ($capturedLogs as $line) {
            $this->assertStringNotContainsString($secretMarker, $line);
        }

        // Pastikan kuota (batas 1) dikembalikan sehingga panggilan berikutnya masih diizinkan.
        Http::swap(new HttpClientFactory);
        Http::preventStrayRequests();
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => '{"title":"Festival Teknologi 2026"}']]],
                ]],
            ], 200),
        ]);

        $nextResponse = $this->actingAs($eo)->post(
            route('proposals.ekstrak'),
            ['file' => $textPdf, 'ai_extraction_consent' => '1'],
            ['Accept' => 'application/json'],
        );

        $nextResponse->assertOk()->assertJsonPath('source', 'gemini');
    }

    public function test_midtrans_connection_exception_returns_friendly_redirect_not_500(): void
    {
        $budget = new PhpExecutionBudget(fn () => 30, fn () => 2.0);
        $this->app->instance(PhpExecutionBudget::class, $budget);

        Http::fake([
            'api.sandbox.midtrans.com/*' => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
        ]);

        $eo = User::factory()->create([
            'role' => UserRole::EventOrganizer,
            'verification_status' => VerificationStatus::Verified,
            'account_status' => AccountStatus::Active,
            'email_verified_at' => now(),
        ]);

        $payment = Payment::create([
            'user_id' => $eo->id,
            'provider' => 'midtrans',
            'plan_key' => 'premium_eo',
            'role' => 'eo',
            'amount' => 99_000,
            'currency' => 'IDR',
            'status' => 'pending',
            'external_id' => 'SM-1-TIMEOUT',
        ]);

        $response = $this->actingAs($eo)
            ->from(route('billing.index'))
            ->post(route('billing.payments.check', $payment));

        $response->assertRedirect(route('billing.index'))
            ->assertSessionHasErrors('billing');
    }
}
