<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Notifikasi in-app setelah pembayaran berhasil dan Premium aktif.
 *
 * Sengaja TIDAK memuat nominal, invoice id, kunci, atau token Xendit.
 */
class PaymentSuccessNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $planName,
        public readonly string $endsAt,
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
            'kind' => 'payment_success',
            'title' => 'Langganan Premium aktif',
            'message' => "Pembayaran {$this->planName} berhasil. Premium aktif sampai {$this->endsAt}.",
            'url' => route('billing.index'),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Langganan Premium aktif')
            ->line("Pembayaran {$this->planName} berhasil.")
            ->line("Premium aktif sampai {$this->endsAt}.")
            ->action('Lihat Langganan', route('billing.index'));
    }
}
