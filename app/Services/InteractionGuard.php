<?php

namespace App\Services;

use App\Models\TrackingPipeline;
use App\Models\User;

/**
 * Pembekuan kolaborasi/penawaran saat pihak lain disanksi (Pekerjaan 1).
 *
 * Audit menemukan belum ada mekanisme pembekuan. Perubahan minimal yang
 * dipakai: aksi yang mengubah keadaan (bukan riwayat baca) ditolak bila pihak
 * lawan sedang `suspended` atau `banned`. Riwayat tetap dapat dibaca.
 *
 * Catatan: pembekuan ini TIDAK menulis skema baru dan tidak mengubah status
 * tracking. Begitu sanksi dicabut, aksi kembali tersedia.
 */
class InteractionGuard
{
    /**
     * Tolak aksi bila akun pihak lain tidak aktif.
     */
    public function ensureCounterpartActive(?User $counterpart): void
    {
        if ($counterpart === null || $counterpart->isAdmin()) {
            return;
        }

        if ($counterpart->hasActiveAccount()) {
            return;
        }

        abort(
            403,
            'Aksi ini dibekukan karena akun pihak lain sedang ditangguhkan atau diblokir. Riwayat tetap dapat dibaca.',
        );
    }

    /**
     * Tentukan pihak lawan pada sebuah tracking lalu pastikan aktif.
     */
    public function ensureTrackingCounterpartActive(TrackingPipeline $tracking, User $actor): void
    {
        $tracking->loadMissing(['proposal.user', 'company']);

        $counterpart = (int) $tracking->company_user_id === (int) $actor->id
            ? $tracking->proposal?->user
            : $tracking->company;

        $this->ensureCounterpartActive($counterpart);
    }
}
