<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Akun banned tidak boleh membuka apa pun selain halaman status dan logout.
 * Suspended tetap boleh membuka halaman non-banned (verifikasi, notifikasi,
 * ganti password, klarifikasi).
 */
class EnsureAccountNotBanned
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->isBanned()) {
            if ($request->expectsJson()) {
                abort(403, 'Akun kamu diblokir.');
            }

            return redirect()->route('account.status');
        }

        return $next($request);
    }
}
