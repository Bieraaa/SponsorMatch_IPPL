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

        $this->assertStringContainsString("env('SUBSCRIPTION_PRICE_EO', 99_000)", $configSource);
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
            '7 token penawaran dan 2 token campaign per minggu (terisi ulang setiap Senin)',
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

    /**
     * Pekerjaan 2 — teks pembayaran harus menyebut Midtrans sandbox, bukan
     * Xendit, dan `.env.example` hanya berisi placeholder kosong.
     */
    public function test_teks_pembayaran_memakai_midtrans_sandbox_dan_env_placeholder_kosong(): void
    {
        $billing = $this->source('resources/js/pages/billing/Index.vue');
        $lower = strtolower($billing);

        $this->assertStringContainsString('midtrans', $lower);
        $this->assertStringNotContainsString('xendit', $lower);
        $this->assertStringContainsString('Pembayaran belum dikonfigurasi', $billing);

        $env = $this->source('.env.example');

        $this->assertStringContainsString('MIDTRANS_MODE=sandbox', $env);
        $this->assertStringNotContainsString('XENDIT_', $env);

        foreach ([
            'MIDTRANS_SERVER_KEY',
            'MIDTRANS_CLIENT_KEY',
            'MIDTRANS_SIGNATURE_SECRET_KEY',
        ] as $name) {
            $this->assertMatchesRegularExpression(
                '/^'.$name.'=$/m',
                $env,
                $name.' harus berupa placeholder kosong di .env.example.',
            );
        }

        $readme = $this->source('README.md');

        $this->assertStringContainsString('Midtrans Sandbox', $readme);
        $this->assertStringNotContainsString('XENDIT_SECRET_KEY', $readme);
    }

    /**
     * Pekerjaan 1 — teks moderasi harus sesuai Tahap A: kategori tetap,
     * batas kronologi/bukti, tindakan admin, dan halaman status sanksi.
     */
    public function test_teks_moderasi_laporan_sesuai_tahap_a(): void
    {
        $form = $this->normalizedSource('resources/js/components/reports/ReportForm.vue');

        foreach ([
            'Dugaan penipuan',
            'Mengingkari kesepakatan yang dibuat melalui platform',
            'Informasi atau dokumen palsu',
            'Penyalahgunaan platform',
            'Perilaku tidak pantas',
            'Lainnya',
            'Minimal 30 karakter, maksimal 3000 karakter.',
            'Maksimal 5 berkas PDF/JPG/PNG',
            'Saya menyatakan laporan ini benar',
            'tidak memfasilitasi pengembalian dana',
        ] as $phrase) {
            $this->assertStringContainsString($phrase, $form);
        }

        $admin = $this->normalizedSource('resources/js/pages/admin/reports/Show.vue');

        foreach ([
            'Tandai Sedang Diperiksa',
            'Tutup Tanpa Tindakan',
            'Buka Kembali',
            'Kirim Peringatan',
            'Tangguhkan Akun',
            'Blokir Permanen',
            'Cabut Sanksi',
            'Riwayat Sanksi Terlapor',
        ] as $phrase) {
            $this->assertStringContainsString($phrase, $admin);
        }

        $status = $this->normalizedSource('resources/js/pages/account/Status.vue');

        foreach ([
            'Jenis sanksi',
            'Sanksi berlaku sejak',
            'Penangguhan berakhir',
        ] as $phrase) {
            $this->assertStringContainsString($phrase, $status);
        }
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

    /**
     * Teks Vue sering terlipat baris; rapikan spasi agar frasa utuh terbaca.
     */
    private function normalizedSource(string $path): string
    {
        return (string) preg_replace('/\s+/', ' ', $this->source($path));
    }
}
