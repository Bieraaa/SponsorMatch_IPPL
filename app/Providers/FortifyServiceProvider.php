<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Contracts\RegisterResponse;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\LoginRateLimiter;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Response pendaftaran kustom.
        //
        // Response bawaan Fortify memakai redirect()->intended() yang bisa
        // mengarah ke URL lain. Kita selalu mau arahkan user ke halaman
        // OTP untuk verifikasi email, jadi kita ganti.
        $this->app->singleton(
            RegisterResponse::class,
            \App\Http\Responses\RegisterResponse::class,
        );

        // Tujuan setelah login ditentukan oleh status akun: admin → dashboard
        // admin, suspended/banned → halaman status, belum verifikasi →
        // halaman verifikasi.
        $this->app->singleton(
            LoginResponse::class,
            \App\Http\Responses\LoginResponse::class,
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::authenticateUsing($this->authenticateUser(...));
    }

    /**
     * Autentikasi kustom (Blok A).
     *
     * Pencocokan password memakai Hash::check (aman, constant-time).
     *
     * Suspended/banned SENGAJA tetap boleh login: mereka diarahkan ke
     * halaman status agar bisa membaca alasan sanksi dan menghubungi admin.
     * Pembatasan akses dilakukan middleware, bukan di sini.
     *
     * Saat email tidak ditemukan atau kata sandi tidak cocok, listener Failed
     * dan pembatas percobaan login tetap dijalankan sebelum melempar pesan
     * error spesifik ke field `email` atau `password`.
     *
     * @throws ValidationException
     */
    private function authenticateUser(Request $request): ?User
    {
        $email = (string) $request->input(Fortify::username());
        $password = (string) $request->input('password');

        $user = User::where('email', $email)->first();

        static $dummyHash = null;
        $dummyHash ??= Hash::make('password-palsu-untuk-pembanding-waktu');

        $passwordMatches = Hash::check($password, $user?->password ?? $dummyHash);

        if ($user === null || ! $passwordMatches) {
            event(new Failed(
                config('fortify.guard', 'web'),
                $user,
                [
                    Fortify::username() => $email,
                    'password' => $password,
                ],
            ));

            app(LoginRateLimiter::class)->increment($request);

            if ($user === null) {
                throw ValidationException::withMessages([
                    Fortify::username() => ['Email salah atau belum terdaftar.'],
                ]);
            }

            throw ValidationException::withMessages([
                'password' => ['Password salah.'],
            ]);
        }

        return $user;
    }

    /**
     * Configure Fortify views.
     *
     * Blok A — setiap halaman auth tinggal di foldernya masing-masing
     * (pages/auth/login/Index.vue, pages/auth/register/Index.vue, dst).
     * Komponen utamanya selalu bernama "Index.vue" supaya konvensinya seragam:
     * nama folder = nama fitur, isi folder = bagian-bagiannya.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login/Index', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password/Index', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password/Index', [
            'status' => $request->session()->get('status'),
        ]));

        // Halaman "verifikasi email" bawaan Fortify diarahkan ke halaman OTP.
        //
        // SponsorMatch hanya punya SATU alur verifikasi email: kode OTP 6
        // digit di /verify-otp (sesuai desain Figma). Email "verifikasi
        // email" berisi tautan sudah tidak lagi dikirim — makanya halaman
        // ini tidak boleh menampilkan tombol "kirim ulang tautan" yang
        // membingungkan user.
        Fortify::verifyEmailView(fn (Request $request) => redirect()->route('otp.show'));

        // Blok A — pendaftaran 2 langkah dengan URL terpisah per peran:
        //   GET /register               → layar "Role Pick" (pilih peran)
        //   GET /register/eo            → form Event Organizer
        //   GET /register/perusahaan    → form Perusahaan
        // Ketiganya POST ke /register (route Fortify yang sama), dengan
        // <input type="hidden" name="role"> menentukan cabang validasinya.
        Fortify::registerView(function (Request $request) {
            $passwordRules = Password::defaults()->toPasswordRulesString();

            return match ($request->route()?->getName()) {
                'register.eo' => Inertia::render('auth/register/eo/Index', [
                    'passwordRules' => $passwordRules,
                ]),
                'register.perusahaan' => Inertia::render('auth/register/perusahaan/Index', [
                    'passwordRules' => $passwordRules,
                ]),
                default => Inertia::render('auth/register/Index'),
            };
        });

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor/Index'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password/Index'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('passkeys', function (Request $request) {
            return Limit::perMinute(10)->by(
                ($request->input('credential.id') ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });
    }
}
