<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Pemberitahuan ke terlapor saat sanksi diberikan atau dicabut.
 *
 * Hanya memuat `reason_public` (dan tanggal berakhir bila ada). Tidak pernah
 * memuat identitas pelapor atau `internal_note`.
 */
class AccountSanctionNotification extends Notification
{
    use Queueable;

    /**
     * @param  'warning'|'suspension'|'ban'|'lift'  $type
     */
    public function __construct(
        public readonly string $type,
        public readonly string $reason,
        public readonly ?string $endsAt = null,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $title = match ($this->type) {
            'warning' => 'Peringatan akun',
            'suspension' => 'Akun ditangguhkan sementara',
            'ban' => 'Akun diblokir',
            'lift' => 'Sanksi dicabut',
            default => 'Pembaruan status akun',
        };

        $message = match ($this->type) {
            'warning' => "Admin memberi peringatan pada akun Anda: {$this->reason}",
            'suspension' => $this->endsAt !== null
                ? "Akun Anda ditangguhkan sementara sampai {$this->endsAt}. Alasan: {$this->reason}"
                : "Akun Anda ditangguhkan sementara. Alasan: {$this->reason}",
            'ban' => "Akun Anda diblokir. Alasan: {$this->reason}",
            'lift' => "Sanksi pada akun Anda telah dicabut. Alasan: {$this->reason}",
            default => $this->reason,
        };

        return [
            'kind' => 'account_sanction',
            'type' => $this->type,
            'title' => $title,
            'message' => $message,
            'url' => route('account.status', absolute: false),
        ];
    }
}
