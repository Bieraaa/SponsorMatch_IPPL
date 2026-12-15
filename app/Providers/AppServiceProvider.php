<?php

namespace App\Providers;

use App\Listeners\SendOtpOnRegistration;
use App\Services\SubscriptionService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // SATU instance per request: cache status Premium/kuota dipakai ulang
        // oleh middleware Inertia, controller, dan service tanpa query ganda.
        $this->app->singleton(SubscriptionService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureEventListeners();
    }

    /**
     * Konfigurasi pendengar event autentikasi (Blok A — keamanan).
     *
     * Catatan Laravel 11+: listener di `app/Listeners` (termasuk
     * `RecordSuccessfulLogin` untuk `Login` dan `RecordFailedLogin` untuk
     * `Failed`) sudah otomatis ditemukan lewat event auto-discovery.
     * Jangan mendaftarkannya lagi secara manual dengan `Event::listen()`
     * karena akan menggandakan eksekusi dan menulis dua baris `loginattemp`.
     */
    protected function configureEventListeners(): void
    {
        // ---------------------------------------------------------------
        // PENDAFTARAN → KIRIM KODE OTP (bukan link verifikasi email).
        //
        // Kenapa dipasang di dalam callback `booted`?
        //
        // Framework Laravel memasang listener bawaan
        // `SendEmailVerificationNotification` ke event `Registered` DI
        // DALAM callback `booted` milik EventServiceProvider-nya.
        // Callback `booted` dijalankan berurutan sesuai urutan registrasi
        // provider, dan provider framework didaftarkan lebih dulu — jadi
        // listener bawaan sudah terpasang ketika callback kita berjalan.
        //
        // Efeknya: user yang daftar hanya menerima SATU email, yaitu
        // email berisi kode OTP. Tidak ada lagi email "verifikasi email"
        // berisi tautan yang membuat user salah pilih alur.
        // ---------------------------------------------------------------
        $this->app->booted(function (): void {
            // Buang listener bawaan Laravel.
            Event::forget(Registered::class);

            // Ganti dengan listener kita: kirim kode OTP.
            Event::listen(Registered::class, SendOtpOnRegistration::class);
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
