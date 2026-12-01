<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Notifikasi in-app saat Premium berakhir. Dikirim sekali per langganan
 * oleh SubscriptionService ketika status dibaca (lazy, tanpa scheduler).
 */
class PremiumExpiredNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $planName,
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
            'kind' => 'premium_expired',
            'title' => 'Langganan Premium berakhir',
            'message' => "Masa aktif {$this->planName} telah berakhir. Data kamu tetap tersimpan; kuota Gratis berlaku untuk aksi baru.",
            'url' => route('billing.index'),
        ];
    }
}
