<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Models\OtpCode;
use App\Models\User;
use App\Services\OtpService;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class AuthRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_eo_can_login_from_fresh_client_without_cookies(): void
    {
        $eo = User::factory()->create([
            'email' => 'eo-audit@sponsormatch.invalid',
            'password' => 'SandiAman#Eo2026!',
            'role' => UserRole::EventOrganizer,
            'verification_status' => VerificationStatus::Verified,
            'account_status' => AccountStatus::Active,
            'email_verified_at' => now(),
        ]);

        // Simulasi browser/profil Chrome baru: tanpa cookie, UA & IP berbeda.
        $this->flushSession();

        $response = $this
            ->withCookies([])
            ->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0.0.0 Profile-2')
            ->withServerVariables(['REMOTE_ADDR' => '192.168.10.55'])
            ->post(route('login.store'), [
                'email' => $eo->email,
                'password' => 'SandiAman#Eo2026!',
            ]);

        $this->assertAuthenticatedAs($eo);
        $response->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_company_can_login_from_fresh_client_without_cookies(): void
    {
        $company = User::factory()->create([
            'email' => 'perusahaan-audit@sponsormatch.invalid',
            'password' => 'SandiAman#Sponsor2026!',
            'role' => UserRole::Perusahaan,
            'verification_status' => VerificationStatus::Verified,
            'account_status' => AccountStatus::Active,
            'email_verified_at' => now(),
        ]);

        $this->flushSession();

        $response = $this
            ->withCookies([])
            ->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0.0.0 Profile-3')
            ->withServerVariables(['REMOTE_ADDR' => '192.168.10.56'])
            ->post(route('login.store'), [
                'email' => $company->email,
                'password' => 'SandiAman#Sponsor2026!',
            ]);

        $this->assertAuthenticatedAs($company);
        $response->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_admin_seeded_via_admin_seeder_can_login_from_fresh_client_without_cookies(): void
    {
        config([
            'admin.seed.name' => 'Admin Audit',
            'admin.seed.email' => 'admin-audit@sponsormatch.invalid',
            'admin.seed.password' => 'SandiAman#Admin2026!',
        ]);

        $this->seed(AdminSeeder::class);

        $admin = User::query()->where('email', 'admin-audit@sponsormatch.invalid')->firstOrFail();

        $this->flushSession();

        $response = $this
            ->withCookies([])
            ->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0.0.0 Profile-4')
            ->withServerVariables(['REMOTE_ADDR' => '192.168.10.57'])
            ->post(route('login.store'), [
                'email' => 'admin-audit@sponsormatch.invalid',
                'password' => 'SandiAman#Admin2026!',
            ]);

        $this->assertAuthenticatedAs($admin);
        $response->assertRedirect(route('admin.dashboard'));
        $this->get(route('admin.dashboard'))->assertOk();
    }

    public function test_wrong_credentials_are_rejected_and_record_single_failed_audit_row(): void
    {
        $eo = User::factory()->create([
            'email' => 'eo-wrong-pass@sponsormatch.invalid',
            'password' => 'SandiBenar#2026!',
            'role' => UserRole::EventOrganizer,
            'verification_status' => VerificationStatus::Verified,
            'account_status' => AccountStatus::Active,
            'email_verified_at' => now(),
        ]);

        $response = $this->from(route('login'))->post(route('login.store'), [
            'email' => $eo->email,
            'password' => 'SandiSalah#2026!',
        ]);

        $this->assertGuest();
        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors('password');
        $response->assertSessionDoesntHaveErrors('email');

        $this->assertSame(
            1,
            DB::table('loginattemp')->where('email', $eo->email)->where('succes', 0)->count(),
            'Satu percobaan login gagal harus menulis tepat 1 baris ke loginattemp.',
        );
    }

    public function test_login_shows_specific_error_for_wrong_email_and_wrong_password(): void
    {
        $eo = User::factory()->create([
            'email' => 'eo-spesifik@sponsormatch.invalid',
            'password' => 'SandiBenar#2026!',
            'role' => UserRole::EventOrganizer,
            'verification_status' => VerificationStatus::Verified,
            'account_status' => AccountStatus::Active,
            'email_verified_at' => now(),
        ]);

        $wrongEmailResponse = $this->from(route('login'))->post(route('login.store'), [
            'email' => 'tidak-ada@sponsormatch.invalid',
            'password' => 'SandiBenar#2026!',
        ]);

        $this->assertGuest();
        $wrongEmailResponse->assertRedirect(route('login'));
        $wrongEmailResponse->assertSessionHasErrors(['email' => 'Email salah atau belum terdaftar.']);
        $wrongEmailResponse->assertSessionDoesntHaveErrors('password');
        $this->assertDatabaseHas('loginattemp', [
            'email' => 'tidak-ada@sponsormatch.invalid',
            'succes' => 0,
        ]);

        $wrongPasswordResponse = $this->from(route('login'))->post(route('login.store'), [
            'email' => $eo->email,
            'password' => 'SandiKeliru#2026!',
        ]);

        $this->assertGuest();
        $wrongPasswordResponse->assertRedirect(route('login'));
        $wrongPasswordResponse->assertSessionHasErrors(['password' => 'Password salah.']);
        $wrongPasswordResponse->assertSessionDoesntHaveErrors('email');
    }

    public function test_login_records_single_audit_row_per_successful_attempt(): void
    {
        $eo = User::factory()->create([
            'email' => 'eo-single-log@sponsormatch.invalid',
            'password' => 'SandiAman#Eo2026!',
            'role' => UserRole::EventOrganizer,
            'verification_status' => VerificationStatus::Verified,
            'account_status' => AccountStatus::Active,
            'email_verified_at' => now(),
        ]);

        $this->post(route('login.store'), [
            'email' => $eo->email,
            'password' => 'SandiAman#Eo2026!',
        ])->assertRedirect(route('dashboard'));

        $this->assertSame(
            1,
            DB::table('loginattemp')->where('email', $eo->email)->where('succes', 1)->count(),
            'Satu percobaan login berhasil harus menulis tepat 1 baris ke loginattemp.',
        );
    }

    public function test_login_throttling_enforces_five_attempts_per_minute(): void
    {
        $email = 'throttle-audit@sponsormatch.invalid';
        RateLimiter::clear(Str::transliterate(Str::lower($email).'|127.0.0.1'));

        User::factory()->create([
            'email' => $email,
            'password' => 'SandiBenar#2026!',
            'role' => UserRole::EventOrganizer,
            'verification_status' => VerificationStatus::Verified,
            'account_status' => AccountStatus::Active,
            'email_verified_at' => now(),
        ]);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->post(route('login.store'), [
                'email' => $email,
                'password' => 'SandiSalah#'.$attempt,
            ])->assertSessionHasErrors('password');
        }

        // Percobaan ke-6 dalam menit yang sama ditolak oleh throttle (429),
        // bahkan bila kata sandi benar.
        $sixth = $this->post(route('login.store'), [
            'email' => $email,
            'password' => 'SandiBenar#2026!',
        ]);

        $this->assertGuest();
        $sixth->assertStatus(429);
    }

    public function test_unverified_email_account_is_redirected_to_otp_and_can_verify(): void
    {
        Notification::fake();

        $eo = User::factory()->unverified()->create([
            'email' => 'unverified-audit@sponsormatch.invalid',
            'password' => 'SandiAman#Otp2026!',
            'role' => UserRole::EventOrganizer,
            'verification_status' => VerificationStatus::Verified,
            'account_status' => AccountStatus::Active,
        ]);

        $this->flushSession();

        $this->withCookies([])
            ->post(route('login.store'), [
                'email' => $eo->email,
                'password' => 'SandiAman#Otp2026!',
            ])
            ->assertRedirect(route('dashboard'));

        // Middleware verified:otp.show harus mengarahkan ke halaman OTP.
        $this->get(route('dashboard'))->assertRedirect(route('otp.show'));

        [, $code] = app(OtpService::class)->issueForConsole($eo, OtpService::PURPOSE_REGISTER);

        $this->post(route('otp.verify'), ['code' => $code])
            ->assertRedirect(route('dashboard'));

        $this->assertTrue($eo->fresh()->hasVerifiedEmail());
    }

    public function test_admin_seeder_fails_closed_when_config_is_empty(): void
    {
        config([
            'admin.seed.name' => '',
            'admin.seed.email' => '',
            'admin.seed.password' => '',
        ]);

        $this->expectException(RuntimeException::class);

        $this->seed(AdminSeeder::class);
    }

    public function test_admin_seeder_upserts_only_matching_admin_email_and_rejects_non_admin_email(): void
    {
        config([
            'admin.seed.name' => 'Admin Pertama',
            'admin.seed.email' => 'admin-upsert@sponsormatch.invalid',
            'admin.seed.password' => 'SandiAwal#Admin2026!',
        ]);

        $this->seed(AdminSeeder::class);

        $otherAdmin = User::factory()->create([
            'email' => 'admin-lain@sponsormatch.invalid',
            'password' => 'SandiAdminLain#2026!',
            'role' => UserRole::Admin,
            'verification_status' => VerificationStatus::Verified,
            'account_status' => AccountStatus::Active,
            'email_verified_at' => now(),
        ]);

        config([
            'admin.seed.name' => 'Admin Diperbarui',
            'admin.seed.email' => 'admin-upsert@sponsormatch.invalid',
            'admin.seed.password' => 'SandiBaru#Admin2026!',
        ]);

        $this->seed(AdminSeeder::class);

        $updated = User::query()->where('email', 'admin-upsert@sponsormatch.invalid')->firstOrFail();
        $this->assertSame('Admin Diperbarui', $updated->name);
        $this->assertTrue(Hash::check('SandiBaru#Admin2026!', $updated->password));
        $this->assertSame(1, User::query()->where('email', 'admin-upsert@sponsormatch.invalid')->count());
        // Admin lain tidak tersentuh.
        $this->assertTrue(Hash::check('SandiAdminLain#2026!', $otherAdmin->fresh()->password));

        // Email milik akun non-admin wajib ditolak.
        $eo = User::factory()->create([
            'email' => 'eo-conflict@sponsormatch.invalid',
            'role' => UserRole::EventOrganizer,
        ]);

        config([
            'admin.seed.name' => 'Admin Konflik',
            'admin.seed.email' => $eo->email,
            'admin.seed.password' => 'SandiKonflik#2026!',
        ]);

        $this->expectException(RuntimeException::class);

        $this->seed(AdminSeeder::class);
    }

    public function test_account_without_known_password_can_recover_via_password_reset(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'email' => 'legacy-oauth@sponsormatch.invalid',
            'password' => Str::random(32),
            'role' => UserRole::EventOrganizer,
            'verification_status' => VerificationStatus::Verified,
            'account_status' => AccountStatus::Active,
            'email_verified_at' => now(),
        ]);

        $token = Password::broker()->createToken($user);

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'SandiBaru#Recovery2026!',
            'password_confirmation' => 'SandiBaru#Recovery2026!',
        ])->assertRedirect(route('login'));

        $this->flushSession();

        $this->withCookies([])
            ->post(route('login.store'), [
                'email' => $user->email,
                'password' => 'SandiBaru#Recovery2026!',
            ])
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_login_and_register_pages_do_not_expose_google_login_or_phone_login_placeholder(): void
    {
        $loginSource = file_get_contents(resource_path('js/pages/auth/login/Index.vue')) ?: '';
        $this->assertStringNotContainsString('Email atau nomor telepon', $loginSource);
        $this->assertStringContainsString('type="email"', $loginSource);
        $this->assertStringContainsString('placeholder="Email"', $loginSource);

        foreach ([
            resource_path('js/pages/auth/login/Index.vue'),
            resource_path('js/pages/auth/register/Index.vue'),
            resource_path('js/pages/auth/register/eo/Index.vue'),
            resource_path('js/pages/auth/register/perusahaan/Index.vue'),
        ] as $viewPath) {
            $source = file_get_contents($viewPath) ?: '';
            $this->assertStringNotContainsStringIgnoringCase('Login dengan Google', $source);
            $this->assertStringNotContainsStringIgnoringCase('Masuk dengan Google', $source);
            $this->assertStringNotContainsStringIgnoringCase('Daftar dengan Google', $source);
        }

        foreach ([route('login'), route('register'), route('register.eo'), route('register.perusahaan')] as $url) {
            $response = $this->get($url);
            $response->assertOk();
            $this->assertStringNotContainsStringIgnoringCase('Login dengan Google', $response->getContent());
            $this->assertStringNotContainsStringIgnoringCase('Masuk dengan Google', $response->getContent());
            $this->assertStringNotContainsStringIgnoringCase('Daftar dengan Google', $response->getContent());
        }
    }

    public function test_otp_code_command_refuses_to_run_in_production_and_staging(): void
    {
        $user = User::factory()->unverified()->create([
            'email' => 'otp-prod-guard@sponsormatch.invalid',
            'role' => UserRole::EventOrganizer,
        ]);

        foreach (['production', 'staging'] as $blockedEnv) {
            $this->app->detectEnvironment(fn () => $blockedEnv);

            $this->artisan('otp:code', ['email' => $user->email])
                ->assertFailed();

            $this->assertSame(
                0,
                OtpCode::query()->where('idUser', $user->id)->count(),
                "Perintah otp:code tidak boleh membuat kode OTP pada environment {$blockedEnv}.",
            );
        }

        // Kembalikan ke testing dan pastikan perintah tetap berjalan di environment uji.
        $this->app->detectEnvironment(fn () => 'testing');

        $this->artisan('otp:code', ['email' => $user->email])
            ->assertSuccessful();

        $this->assertSame(1, OtpCode::query()->where('idUser', $user->id)->count());
    }
}
