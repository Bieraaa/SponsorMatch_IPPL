<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fitur utama hanya untuk akun yang identitasnya sudah `verified`.
 *
 * Pengecualian untuk akun PERUSAHAAN dan EVENT ORGANIZER yang belum terverifikasi:
 * - Boleh MEMBACA fitur utama (GET/HEAD) supaya bisa mengenal aplikasi.
 * - Boleh membuat, mengekstrak PDF, mengubah, dan menghapus DRAFT miliknya
 *   (EO: draft proposal & rangkaian acara; Perusahaan: draft campaign).
 * - Semua aksi penerbitan/pengiriman/aktivasi/menerima atau menawar proposal
 *   tetap diblokir sampai admin menyetujui verifikasi, dan diarahkan ke bagian
 *   verifikasi di halaman Profil user.
 */
class EnsureUserIsVerified
{
    /**
     * Route tulis khusus pengelolaan draft yang tetap diizinkan sebelum verified.
     *
     * @var array<int, string>
     */
    private const EO_DRAFT_ROUTES = [
        'proposals.store',
        'proposals.update',
        'proposals.ekstrak',
        'proposals.events.store',
        'proposals.events.update',
        'proposals.events.reorder',
        'proposals.events.destroy',
        'proposals.destroy',
    ];

    /**
     * @var array<int, string>
     */
    private const COMPANY_DRAFT_ROUTES = [
        'company.campaigns.store',
        'company.campaigns.update',
        'company.campaigns.ekstrak',
        'company.campaigns.destroy',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || $user->isAdmin()) {
            return $next($request);
        }

        if ($user->isVerifiedAccount()) {
            return $next($request);
        }

        // Perusahaan dan EO belum terverifikasi: mode lihat saja.
        if (($user->isCompany() || $user->isEventOrganizer()) && $request->isMethodSafe()) {
            return $next($request);
        }

        // Izinkan aksi buat/edit/ekstrak/hapus DRAFT sebelum verifikasi selesai.
        $routeName = $request->route()?->getName();
        if (is_string($routeName)) {
            if ($user->isEventOrganizer() && in_array($routeName, self::EO_DRAFT_ROUTES, true)) {
                return $next($request);
            }

            if ($user->isCompany() && in_array($routeName, self::COMPANY_DRAFT_ROUTES, true)) {
                $isPublishingCampaign = in_array($routeName, ['company.campaigns.store', 'company.campaigns.update'], true)
                    && (string) $request->input('status', 'draft') === 'active';

                if (! $isPublishingCampaign) {
                    return $next($request);
                }
            }
        }

        if ($request->expectsJson()) {
            abort(403, 'Identitas akun belum terverifikasi.');
        }

        Inertia::flash('toast', [
            'type' => 'warning',
            'message' => 'Lengkapi verifikasi identitas di halaman Profil terlebih dahulu untuk menerbitkan atau menggunakan fitur ini.',
        ]);

        return redirect()->to(route('profile.edit').'#verifikasi-akun');
    }
}
