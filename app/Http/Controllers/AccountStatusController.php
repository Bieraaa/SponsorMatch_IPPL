<?php

namespace App\Http\Controllers;

use App\Models\AccountSanction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Halaman status akun.
 *
 * Satu-satunya halaman yang boleh dibuka oleh akun `suspended` dan `banned`
 * (selain logout). Menampilkan alasan publik sanksi yang sedang berlaku dan
 * kontak admin.
 */
class AccountStatusController extends Controller
{
    public function show(Request $request): Response|RedirectResponse
    {
        $user = $request->user();

        if ($user->isAdmin()) {
            return to_route('admin.dashboard');
        }

        if ($user->hasActiveAccount()) {
            return to_route('dashboard');
        }

        $sanction = $user->accountSanctions()
            ->whereNull('lifted_at')
            ->whereIn('type', ['suspension', 'ban'])
            ->orderByDesc('id')
            ->first();

        $sanctionTypeLabel = match ($sanction?->type) {
            AccountSanction::TYPE_SUSPENSION => 'Penangguhan sementara',
            AccountSanction::TYPE_BAN => 'Blokir permanen',
            default => null,
        };

        return Inertia::render('account/Status', [
            'account' => [
                'name' => $user->name,
                'email' => $user->email,
                'status' => $user->account_status?->value,
                'status_label' => $user->account_status?->label(),
                'is_banned' => $user->isBanned(),
                'is_suspended' => $user->isSuspended(),
                'sanction_type' => $sanction?->type,
                'sanction_type_label' => $sanctionTypeLabel,
                'reason' => $sanction?->reason_public,
                'starts_at' => $sanction?->starts_at?->toIso8601String(),
                'ends_at' => $sanction?->ends_at?->toIso8601String(),
            ],
            'contact' => [
                'email' => config('moderation.contact.email'),
                'hours' => config('moderation.contact.hours'),
            ],
        ]);
    }
}
