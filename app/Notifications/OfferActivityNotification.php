<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Notifikasi in-app (lonceng) untuk aktivitas penawaran sponsorship.
 *
 * Hanya menggunakan channel `database` (tanpa email), konsisten dengan
 * notifikasi aktivitas lainnya di SponsorMatch karena queue worker belum
 * tersedia di lingkungan hosting.
 *
 * Isi pesan sengaja hanya memuat judul proposal, nama pihak terkait, dan
 * tautan internal — TANPA email, nomor telepon, atau data pribadi lainnya.
 */
class OfferActivityNotification extends Notification
{
    public function __construct(
        public readonly string $kind,
        public readonly int $proposalId,
        public readonly string $proposalTitle,
        public readonly string $partyName,
        public readonly string $title,
        public readonly string $message,
        public readonly string $url,
        public readonly ?int $offerId = null,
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
            'kind' => $this->kind,
            'proposal_id' => $this->proposalId,
            'offer_id' => $this->offerId,
            'party_name' => $this->partyName,
            'title' => $this->title,
            'message' => $this->message,
            'url' => $this->url,
        ];
    }
}
