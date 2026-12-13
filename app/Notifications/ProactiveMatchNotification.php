<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Notifikasi in-app proaktif (KF-8.2) untuk Perusahaan Premium saat ada
 * proposal baru/recompute dengan skor kecocokan >= ambang.
 *
 * Hanya memakai channel `database` (tanpa email).
 */
class ProactiveMatchNotification extends Notification
{
    public function __construct(
        public readonly int $proposalId,
        public readonly string $proposalTitle,
        public readonly int $score,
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
            'kind' => 'proactive_match',
            'proposal_id' => $this->proposalId,
            'score' => $this->score,
            'title' => 'Rekomendasi event baru cocok untuk Anda',
            'message' => "Proposal \"{$this->proposalTitle}\" cocok dengan profil perusahaan Anda (skor {$this->score}).",
            'url' => route('company.recommendations.index'),
        ];
    }
}
