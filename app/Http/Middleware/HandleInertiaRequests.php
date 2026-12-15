<?php

namespace App\Http\Middleware;

use App\Services\SubscriptionService;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        // Nama badan usaha hanya perlu dikirim untuk topbar/dashboard
        // perusahaan. Append dilakukan di sini (bukan global di model)
        // supaya serialisasi User lain tidak ikut memuat relasi profil.
        $user?->append('company_name');

        $isPremium = false;
        $planEndsAt = null;
        $onboarding = null;
        if ($user !== null) {
            $subscriptions = app(SubscriptionService::class);
            $isPremium = $subscriptions->isPremium($user);
            $planEndsAt = $isPremium
                ? $subscriptions->endsAt($user)?->toIso8601String()
                : null;

            if ($user->isCompany() || $user->isEventOrganizer()) {
                $missingProfile = [];
                if ($user->isCompany()) {
                    $user->loadMissing('companyProfile');
                    $cp = $user->companyProfile;
                    if (blank($cp?->companyName)) {
                        $missingProfile[] = 'nama perusahaan';
                    }
                    if (blank($cp?->industry)) {
                        $missingProfile[] = 'industri';
                    }
                    if (blank($cp?->description)) {
                        $missingProfile[] = 'deskripsi perusahaan';
                    }
                    if (blank($user->nomor_telepon)) {
                        $missingProfile[] = 'nomor telepon';
                    }
                } else {
                    $user->loadMissing('eoProfile');
                    $eo = $user->eoProfile;
                    if (blank($eo?->eo_name)) {
                        $missingProfile[] = 'nama EO';
                    }
                    if (blank($eo?->eo_field)) {
                        $missingProfile[] = 'bidang EO';
                    }
                    if (blank($user->nomor_telepon)) {
                        $missingProfile[] = 'nomor telepon';
                    }
                }

                $onboarding = [
                    'is_verified' => $user->isVerifiedAccount(),
                    'profile_incomplete' => $missingProfile !== [],
                    'missing_profile_fields' => $missingProfile,
                    'profile_url' => route('profile.edit', absolute: false),
                    'verification_url' => route('profile.edit', absolute: false).'#verifikasi-akun',
                ];
            }
        }

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user,
                'unreadNotificationsCount' => $user
                    ? $user->unreadNotifications()->count()
                    : 0,
            ],
            'onboarding' => $onboarding,
            // Label paket mengikuti sumber kebenaran di SubscriptionService,
            // bukan kolom status_subscription yang bisa tertinggal.
            'plan' => [
                'is_premium' => $isPremium,
                'label' => $isPremium ? 'Premium' : 'Reguler',
                'ends_at' => $planEndsAt,
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
