<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Notifikasi in-app (KF-8.3) saat perusahaan membuka proposal milik EO Premium.
 *
 * Sengaja hanya memakai channel `database` (tanpa email), karena antrean/queue
 * worker belum tersedia di hosting target.
 */
class ProposalViewedNotification extends Notification
{
    public function __construct(
        public readonly int $proposalId,
        public readonly int $viewerId,
        public readonly string $companyName,
        public readonly string $proposalTitle,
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
            'kind' => 'proposal_viewed',
            'proposal_id' => $this->proposalId,
            'viewer_id' => $this->viewerId,
            'title' => 'Proposal Anda dibuka',
            'message' => "{$this->companyName} membuka proposal \"{$this->proposalTitle}\".",
            'url' => route('proposals.index', ['selected' => $this->proposalId]),
        ];
    }
}
