<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class VerificationResultNotification extends Notification
{
    use Queueable;

    /**
     * @param  'approved'|'revision'|'rejected'  $result
     */
    public function __construct(
        public string $result,
        public ?string $message = null,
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
        $title = match ($this->result) {
            'approved' => 'Verifikasi disetujui',
            'revision' => 'Verifikasi perlu revisi',
            'rejected' => 'Verifikasi ditolak',
            default => 'Pembaruan verifikasi',
        };

        $body = $this->message ?? match ($this->result) {
            'approved' => 'Pengajuan verifikasi akun Anda telah disetujui.',
            'revision' => 'Pengajuan verifikasi Anda memerlukan revisi. Silakan periksa detail dan kirim ulang.',
            'rejected' => 'Pengajuan verifikasi Anda ditolak. Silakan periksa detail pengajuan.',
            default => 'Status verifikasi akun Anda diperbarui.',
        };

        return [
            'kind' => 'verification_result',
            'result' => $this->result,
            'title' => $title,
            'message' => $body,
            'url' => route('profile.edit', absolute: false).'#verifikasi-akun',
        ];
    }
}
