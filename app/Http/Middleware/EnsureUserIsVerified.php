<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fitur utama hanya untuk akun yang identitasnya sudah `verified`.
 */
class EnsureUserIsVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || $user->isAdmin()) {
            return $next($request);
        }

        if (! $user->isVerifiedAccount()) {
            if ($request->expectsJson()) {
                abort(403, 'Identitas akun belum terverifikasi.');
            }

            return redirect()->route('verification.pending');
        }

        return $next($request);
    }
}
