<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Konfirmasi ke pelapor bahwa laporan sudah diterima.
 *
 * Netral: tidak menyebut sanksi apa pun dan tidak pernah memuat identitas
 * pihak lain.
 */
class ReportReceivedNotification extends Notification
{
    use Queueable;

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
            'kind' => 'report_received',
            'title' => 'Laporan diterima',
            'message' => 'Laporan Anda telah diterima dan akan ditinjau oleh admin.',
            'url' => route('dashboard', absolute: false),
        ];
    }
}
