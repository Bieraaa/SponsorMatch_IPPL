<?php

namespace App\Support;

use App\Models\User;
use App\Services\AccountStatusService;

/**
 * Menentukan halaman tujuan setelah login berhasil.
 *
 * Suspended/banned tetap boleh login, tetapi hanya diarahkan ke halaman
 * status. Akun yang belum terverifikasi identitasnya diarahkan ke halaman
 * verifikasi. Admin selalu masuk ke dashboard admin.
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

        if (! $user->isVerifiedAccount()) {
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
