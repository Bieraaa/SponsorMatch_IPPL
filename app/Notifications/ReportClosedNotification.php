<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Pemberitahuan ke pelapor bahwa laporan sudah ditutup.
 *
 * Sengaja netral dan TIDAK menyebut apakah ada sanksi, agar status pihak
 * terlapor tidak bocor lewat pelapor.
 */
class ReportClosedNotification extends Notification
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
            'kind' => 'report_closed',
            'title' => 'Laporan ditutup',
            'message' => 'Laporan Anda telah ditutup oleh admin. Terima kasih telah membantu menjaga platform.',
            'url' => route('dashboard', absolute: false),
        ];
    }
}
