<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Notifikasi in-app untuk pembayaran kedaluwarsa atau gagal.
 * Tidak memuat nominal/invoice id/kredensial.
 */
class PaymentProblemNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly bool $expired,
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
            'kind' => $this->expired ? 'payment_expired' : 'payment_failed',
            'title' => $this->expired ? 'Pembayaran kedaluwarsa' : 'Pembayaran gagal',
            'message' => $this->expired
                ? 'Tagihan langganan berakhir sebelum dibayar. Buat tagihan baru bila masih ingin berlangganan.'
                : 'Pembayaran tidak berhasil. Tidak ada langganan yang diaktifkan.',
            'url' => route('billing.index'),
        ];
    }
}
