<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fitur utama hanya untuk akun berstatus `active`.
 *
 * Suspended/banned diarahkan ke halaman status agar alasan sanksi terlihat.
 */
class EnsureAccountActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || $user->isAdmin()) {
            return $next($request);
        }

        if (! $user->hasActiveAccount()) {
            if ($request->expectsJson()) {
                abort(403, 'Akun kamu sedang tidak aktif.');
            }

            return redirect()->route('account.status');
        }

        return $next($request);
    }
}
