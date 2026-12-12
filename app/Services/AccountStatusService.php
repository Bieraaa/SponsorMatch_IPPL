<?php

namespace App\Services;

use App\Enums\AccountStatus;
use App\Models\AccountSanction;
use App\Models\IdentityNumber;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pintu perubahan `users.account_status`.
 *
 * `users.account_status` adalah sumber kebenaran. Kolom lama `users.isActive`
 * HANYA turunan dan selalu disinkronkan di sini. Jangan pernah mengubah
 * `account_status` atau `isActive` langsung dari controller/factory tanpa
 * melewati service ini (factory data uji boleh menulis keduanya sekaligus
 * selama nilainya konsisten).
 */
class AccountStatusService
{
    /**
     * Ubah status akun dan sinkronkan `isActive` dalam satu transaksi.
     */
    public function transition(User $user, AccountStatus $status): User
    {
        return DB::transaction(function () use ($user, $status): User {
            $previous = $user->account_status;

            $user->forceFill([
                'account_status' => $status,
                'isActive' => $status === AccountStatus::Active,
            ])->save();

            $this->syncIdentityUniqueHashes($user->refresh(), $previous, $status);

            return $user->refresh();
        });
    }

    /**
     * 6c/3: unique_hash hanya untuk NIB/NPWP milik akun tidak banned.
     * Saat banned: dikosongkan. Saat ban dicabut: dipulihkan; tabrakan ditangani jelas.
     */
    private function syncIdentityUniqueHashes(User $user, ?AccountStatus $previous, AccountStatus $next): void
    {
        if ($next === AccountStatus::Banned) {
            $user->identityNumbers()
                ->whereIn('type', [IdentityNumber::TYPE_NIB, IdentityNumber::TYPE_NPWP])
                ->update(['unique_hash' => null]);

            return;
        }

        if ($previous !== AccountStatus::Banned) {
            return;
        }

        $numbers = $user->identityNumbers()
            ->whereIn('type', [IdentityNumber::TYPE_NIB, IdentityNumber::TYPE_NPWP])
            ->lockForUpdate()
            ->get();

        foreach ($numbers as $number) {
            $conflict = IdentityNumber::query()
                ->where('type', $number->type)
                ->where('unique_hash', $number->number_hash)
                ->where('user_id', '!=', $user->id)
                ->exists();

            if ($conflict) {
                throw ValidationException::withMessages([
                    'account_status' => "Tidak dapat mencabut ban: {$number->type} milik akun ini sudah digunakan oleh akun aktif lain. Selesaikan konflik identitas terlebih dahulu.",
                ]);
            }

            $number->forceFill(['unique_hash' => $number->number_hash])->save();
        }
    }

    /**
     * Kembalikan akun ke status aktif dan cabut sanksi yang masih terbuka.
     */
    public function reinstate(User $user, ?User $actor = null, ?string $note = null): User
    {
        return DB::transaction(function () use ($user): User {
            $user->accountSanctions()
                ->whereNull('lifted_at')
                ->update([
                    'lifted_at' => now(),
                    'updated_at' => now(),
                ]);

            return $this->transition($user, AccountStatus::Active);
        });
    }

    /**
     * Tangguhkan akun. `ends_at` opsional; hanya suspensi yang punya
     * `ends_at` yang boleh dipulihkan otomatis.
     */
    public function suspend(
        User $user,
        string $reasonPublic,
        ?CarbonInterface $endsAt = null,
        ?string $internalNote = null,
        ?User $actor = null,
    ): AccountSanction {
        return DB::transaction(function () use ($user, $reasonPublic, $endsAt, $internalNote, $actor): AccountSanction {
            $this->liftOpenSanctions($user);

            $sanction = $user->accountSanctions()->create([
                'type' => AccountSanction::TYPE_SUSPENSION,
                'reason_public' => $reasonPublic,
                'internal_note' => $internalNote,
                'starts_at' => now(),
                'ends_at' => $endsAt,
                'imposed_by' => $actor?->id,
                'source' => $actor !== null ? AccountSanction::SOURCE_ADMIN : AccountSanction::SOURCE_SYSTEM,
            ]);

            $this->transition($user, AccountStatus::Suspended);

            return $sanction;
        });
    }

    /**
     * Blokir akun permanen dan hapus seluruh sesi aktifnya.
     */
    public function ban(
        User $user,
        string $reasonPublic,
        ?string $internalNote = null,
        ?User $actor = null,
    ): AccountSanction {
        return DB::transaction(function () use ($user, $reasonPublic, $internalNote, $actor): AccountSanction {
            $this->liftOpenSanctions($user);

            $sanction = $user->accountSanctions()->create([
                'type' => AccountSanction::TYPE_BAN,
                'reason_public' => $reasonPublic,
                'internal_note' => $internalNote,
                'starts_at' => now(),
                'ends_at' => null,
                'imposed_by' => $actor?->id,
                'source' => $actor !== null ? AccountSanction::SOURCE_ADMIN : AccountSanction::SOURCE_SYSTEM,
            ]);

            $this->transition($user, AccountStatus::Banned);

            // `remember_token` dibuang agar "remember me" lama tidak bisa
            // memulihkan sesi setelah akun diblokir.
            $user->forceFill(['remember_token' => null])->save();
            $this->revokeSessions($user);

            return $sanction;
        });
    }

    /**
     * Catat peringatan tanpa mengubah akses akun.
     */
    public function warn(
        User $user,
        string $reasonPublic,
        ?string $internalNote = null,
        ?User $actor = null,
    ): AccountSanction {
        return $user->accountSanctions()->create([
            'type' => AccountSanction::TYPE_WARNING,
            'reason_public' => $reasonPublic,
            'internal_note' => $internalNote,
            'starts_at' => now(),
            'ends_at' => null,
            'imposed_by' => $actor?->id,
            'source' => $actor !== null ? AccountSanction::SOURCE_ADMIN : AccountSanction::SOURCE_SYSTEM,
        ]);
    }

    /**
     * Cabut sanksi suspensi/blokir yang masih terbuka dan aktifkan akun.
     *
     * Alasan wajib dari admin dicatat pada `internal_note` sanksi. Bila tidak
     * ada sanksi suspensi/blokir yang terbuka, tidak ada yang diubah.
     */
    public function liftSanction(User $user, string $reason, ?User $actor = null): ?AccountSanction
    {
        return DB::transaction(function () use ($user, $reason, $actor): ?AccountSanction {
            $sanction = $user->accountSanctions()
                ->whereNull('lifted_at')
                ->whereIn('type', [AccountSanction::TYPE_SUSPENSION, AccountSanction::TYPE_BAN])
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($sanction === null) {
                return null;
            }

            $existingNote = trim((string) $sanction->internal_note);
            $appended = 'Dicabut oleh admin: '.trim($reason);
            if ($actor !== null) {
                $appended .= ' ('.$actor->name.')';
            }

            $sanction->forceFill([
                'lifted_at' => now(),
                'internal_note' => $existingNote === '' ? $appended : $existingNote."\n\n".$appended,
            ])->save();

            $this->liftOpenSanctions($user);
            $this->transition($user, AccountStatus::Active);

            return $sanction;
        });
    }

    /**
     * Pulihkan suspensi yang `ends_at`-nya sudah lewat.
     *
     * Suspensi tanpa `ends_at` TIDAK pernah dipulihkan otomatis.
     * Jika masih ada sanksi aktif lain (suspensi/ban), akun tidak dipulihkan.
     */
    public function recoverExpiredSuspension(User $user): bool
    {
        if ($user->account_status !== AccountStatus::Suspended) {
            return false;
        }

        $sanction = $user->accountSanctions()
            ->where('type', AccountSanction::TYPE_SUSPENSION)
            ->whereNull('lifted_at')
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', now())
            ->orderByDesc('id')
            ->first();

        if ($sanction === null) {
            return false;
        }

        $hasOtherActiveSanction = $user->accountSanctions()
            ->whereNull('lifted_at')
            ->whereIn('type', [AccountSanction::TYPE_SUSPENSION, AccountSanction::TYPE_BAN])
            ->where('id', '!=', $sanction->id)
            ->where(function ($query): void {
                $query->whereNull('ends_at')
                    ->orWhere('ends_at', '>', now());
            })
            ->exists();

        if ($hasOtherActiveSanction) {
            return false;
        }

        DB::transaction(function () use ($user, $sanction): void {
            $sanction->forceFill(['lifted_at' => now()])->save();

            $this->transition($user, AccountStatus::Active);
        });

        return true;
    }

    /**
     * Pastikan `isActive` selalu sama dengan status akun.
     */
    public function syncDerivedFlag(User $user): void
    {
        $expected = $user->account_status === AccountStatus::Active;

        if ((bool) $user->isActive !== $expected) {
            $user->forceFill(['isActive' => $expected])->save();
        }
    }

    /**
     * Cabut seluruh sanksi yang masih terbuka (sebelum sanksi baru dibuat).
     */
    private function liftOpenSanctions(User $user): void
    {
        $user->accountSanctions()
            ->whereNull('lifted_at')
            ->update([
                'lifted_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function revokeSessions(User $user): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        DB::table(config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->delete();
    }
}
