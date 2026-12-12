<?php

namespace App\Support;

use App\Models\User;
use App\Services\AccountStatusService;

/**
 * Menentukan halaman tujuan setelah login berhasil.
 *
 * Suspended/banned tetap boleh login, tetapi hanya diarahkan ke halaman
 * status. Akun EO yang belum terverifikasi identitasnya diarahkan ke halaman
 * verifikasi. Akun perusahaan yang belum terverifikasi tetap masuk dashboard
 * dalam mode lihat saja dan diminta melengkapi verifikasi di sana.
 * Admin selalu masuk ke dashboard admin.
 */
class AccountRedirect
{
    public static function routeFor(User $user): string
    {
        if ($user->isAdmin()) {
            return route('admin.dashboard');
        }

        if (! $user->hasActiveAccount()) {
            return route('account.status');
        }

        if (! $user->isVerifiedAccount() && ! $user->isCompany()) {
            return route('verification.pending');
        }

        return route('dashboard');
    }

    /**
     * Pulihkan suspensi yang sudah kedaluwarsa sebelum menentukan tujuan.
     */
    public static function recoverThenRouteFor(User $user): string
    {
        app(AccountStatusService::class)->recoverExpiredSuspension($user);

        return self::routeFor($user->refresh());
    }
}
