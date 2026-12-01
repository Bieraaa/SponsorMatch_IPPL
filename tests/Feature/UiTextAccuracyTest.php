<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Teks UI/config harus mengikuti fitur yang benar-benar tersedia.
 *
 * Pengujian ini TIDAK memakai jaringan: hanya membaca sumber teks dan
 * memanggil halaman Billing dengan Http::preventStrayRequests().
 */
class UiTextAccuracyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Http::preventStrayRequests();
    }

    public function test_klaim_premium_hanya_memakai_fitur_yang_tersedia(): void
    {
        $paths = [
            'app/Http/Controllers/BillingController.php',
            'resources/js/components/landing/Pricing.vue',
            'resources/js/components/landing/Faq.vue',
            'resources/js/components/layout/UpgradeBanner.vue',
        ];

        foreach ($paths as $path) {
            $source = strtolower($this->source($path));

            foreach (['prioritas rekomendasi', 'laporan lengkap'] as $phrase) {
                $this->assertStringNotContainsString($phrase, $source, $path.' masih mengandung klaim: '.$phrase);
            }
        }
    }

    public function test_landing_tidak_menduplikasi_harga_dan_mengarah_ke_halaman_langganan(): void
    {
        foreach ([
            'app/Http/Controllers/BillingController.php',
            'resources/js/components/landing/Pricing.vue',
            'resources/js/components/landing/Faq.vue',
        ] as $path) {
            $source = $this->source($path);

            foreach (['49.000', '99.000', 'Rp 49', 'Rp 99', '30 hari'] as $phrase) {
                $this->assertStringNotContainsString($phrase, $source, $path.' meng-hardcode harga/durasi: '.$phrase);
            }
        }

        $this->assertStringContainsString(
            'Lihat di halaman Langganan',
            $this->source('resources/js/components/landing/Pricing.vue'),
        );
        $this->assertStringContainsString(
            'halaman Langganan',
            $this->source('resources/js/components/landing/Faq.vue'),
        );
    }

    public function test_harga_default_config_tetap_benar_dan_props_billing_mengikuti_config(): void
    {
        $configSource = $this->source('config/subscription.php');

        $this->assertStringContainsString("env('SUBSCRIPTION_PRICE_EO', 49_000)", $configSource);
        $this->assertStringContainsString("env('SUBSCRIPTION_PRICE_COMPANY', 99_000)", $configSource);
        $this->assertStringContainsString("'duration_days' => 30", $configSource);

        $eo = User::factory()->create();
        $eoProps = $this->actingAs($eo)
            ->get(route('billing.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame((int) config('subscription.plans.eo.price'), $eoProps['plans'][1]['price']);
        $this->assertSame((int) config('subscription.plans.eo.duration_days'), $eoProps['plans'][1]['duration_days']);
        $this->assertStringContainsString(
            config('subscription.free_limits.eo.proposal_upload').' token unggah proposal',
            implode(' ', $eoProps['plans'][0]['features']),
        );

        config([
            'subscription.free_limits.sponsor.offer_send' => 7,
            'subscription.free_limits.sponsor.campaign_create' => 2,
        ]);

        $company = User::factory()->company()->create();
        $companyProps = $this->actingAs($company)
            ->get(route('billing.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame((int) config('subscription.plans.sponsor.price'), $companyProps['plans'][1]['price']);
        $this->assertSame((int) config('subscription.plans.sponsor.duration_days'), $companyProps['plans'][1]['duration_days']);
        $this->assertContains(
            '7 token penawaran dan 2 token campaign',
            $companyProps['plans'][0]['features'],
        );
    }

    public function test_teks_otp_memakai_ttl_300_detik_dan_cooldown_60_detik(): void
    {
        $service = $this->source('app/Services/OtpService.php');
        $vue = $this->source('resources/js/pages/auth/otp/Index.vue');

        $this->assertStringContainsString('Masa berlaku 300 detik', $service);
        $this->assertStringContainsString('public const TTL_SECONDS = 300;', $service);
        $this->assertStringContainsString('public const RESEND_COOLDOWN = 60;', $service);
        $this->assertStringNotContainsString('TTL_SECONDS = 60', $service);

        $this->assertStringContainsString('const OTP_TTL_SECONDS = 300;', $vue);
        $this->assertStringContainsString('05:00', $vue);
        $this->assertStringNotContainsString('01:00', $vue);
    }

    public function test_teks_pembayaran_tidak_menyatakan_gateway_terputus(): void
    {
        $help = strtolower($this->source('app/Http/Controllers/HelpController.php'));
        $services = $this->source('config/services.php');

        $this->assertStringContainsString('gateway yang dikonfigurasi aplikasi', $help);
        $this->assertStringContainsString('setelah gateway mengonfirmasi pembayaran', $help);

        foreach (['gateway belum terhubung', 'gateway terputus', 'tidak terhubung'] as $phrase) {
            $this->assertStringNotContainsString($phrase, $help);
        }

        $this->assertStringContainsString('Gemini TIDAK dipakai untuk skor rekomendasi', $services);
    }

    public function test_teks_registrasi_dan_faq_tidak_menjanjikan_ekstraksi_ai_wajib(): void
    {
        $register = $this->source('resources/js/pages/auth/register/Index.vue');
        $faq = $this->source('resources/js/components/landing/Faq.vue');

        $this->assertStringContainsString('Unggah proposal PDF (ekstraksi opsional)', $register);
        $this->assertStringNotContainsString('Unggah proposal dan ekstraksi dengan AI', $register);

        $this->assertStringContainsString('tanpa kecerdasan buatan', $faq);
        $this->assertStringContainsString('Gemini (AI) hanya dipakai untuk ekstraksi otomatis', $faq);
    }

    private function source(string $path): string
    {
        return File::get(base_path($path));
    }
}
