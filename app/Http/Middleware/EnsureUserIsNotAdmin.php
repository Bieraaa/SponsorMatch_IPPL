<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin TIDAK boleh memakai fitur milik Event Organizer/Perusahaan.
 */
class EnsureUserIsNotAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->isAdmin()) {
            if ($request->expectsJson()) {
                abort(403, 'Admin tidak memakai fitur Event Organizer/Perusahaan.');
            }

            return redirect()->route('admin.dashboard');
        }

        return $next($request);
    }
}
