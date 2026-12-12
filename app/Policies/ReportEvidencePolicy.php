<?php

namespace App\Policies;

use App\Models\ReportEvidence;
use App\Models\User;

/**
 * Akses bukti laporan: hanya pengunggah dan admin.
 */
class ReportEvidencePolicy
{
    public function view(User $user, ReportEvidence $evidence): bool
    {
        return $user->isAdmin()
            || (int) $evidence->uploaded_by === (int) $user->id;
    }
}
