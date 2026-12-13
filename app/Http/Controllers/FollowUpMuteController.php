<?php

namespace App\Http\Controllers;

use App\Models\FollowUpMute;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Kontrol bisu follow-up otomatis per EO (KF-8.5).
 *
 * Tersedia untuk SEMUA akun perusahaan (Reguler maupun Premium).
 */
class FollowUpMuteController extends Controller
{
    public function store(Request $request, User $eoUser): RedirectResponse
    {
        $company = $request->user();
        abort_unless($company !== null && $company->isCompany(), 403, 'Kontrol bisu follow-up hanya untuk akun perusahaan.');
        abort_unless($eoUser->isEventOrganizer(), 404);

        FollowUpMute::query()->firstOrCreate([
            'company_user_id' => $company->id,
            'eo_user_id' => $eoUser->id,
        ]);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Follow-up otomatis dari Event Organizer ini dibisukan.',
        ]);

        return back();
    }

    public function destroy(Request $request, User $eoUser): RedirectResponse
    {
        $company = $request->user();
        abort_unless($company !== null && $company->isCompany(), 403, 'Kontrol bisu follow-up hanya untuk akun perusahaan.');

        FollowUpMute::query()
            ->where('company_user_id', $company->id)
            ->where('eo_user_id', $eoUser->id)
            ->delete();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Follow-up otomatis dari Event Organizer ini diaktifkan kembali.',
        ]);

        return back();
    }
}
