<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Notifikasi in-app follow-up otomatis dari EO Premium ke perusahaan yang
 * pernah menyelesaikan kerja sama (KF-8.4).
 *
 * Hanya memakai channel `database` (tanpa email).
 */
class AutoFollowUpNotification extends Notification
{
    public function __construct(
        public readonly int $eoUserId,
        public readonly string $eoName,
        public readonly string $lastProposalTitle,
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
        return [
            'kind' => 'auto_followup',
            'eo_user_id' => $this->eoUserId,
            'title' => 'Tindak lanjut kolaborasi dari '.$this->eoName,
            'message' => "{$this->eoName} (mitra pada \"{$this->lastProposalTitle}\") menyapa kembali untuk peluang kolaborasi event berikutnya.",
            'url' => route('accounts.show', $this->eoUserId),
        ];
    }
}
