<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fitur utama hanya untuk akun yang identitasnya sudah `verified`.
 *
 * Pengecualian: akun PERUSAHAAN yang belum terverifikasi tetap boleh
 * MEMBACA fitur utama (GET/HEAD) supaya bisa mengenal aplikasi setelah
 * mendaftar. Semua aksi tulis (POST/PUT/PATCH/DELETE) tetap diblokir
 * sampai admin menyetujui verifikasi. Akun EO tetap harus terverifikasi.
 */
class EnsureUserIsVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || $user->isAdmin()) {
            return $next($request);
        }

        if ($user->isVerifiedAccount()) {
            return $next($request);
        }

        // Perusahaan belum terverifikasi: mode lihat saja.
        if ($user->isCompany() && $request->isMethodSafe()) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            abort(403, 'Identitas akun belum terverifikasi.');
        }

        return redirect()->route('verification.pending');
    }
}
