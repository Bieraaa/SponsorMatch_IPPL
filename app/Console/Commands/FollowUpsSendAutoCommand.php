<?php

namespace App\Console\Commands;

use App\Services\AutoFollowUpService;
use Illuminate\Console\Command;

/**
 * Command terjadwal harian untuk follow-up otomatis EO Premium (KF-8.4).
 *
 * Idempoten: menjalankan dua kali di hari yang sama tidak mengirim duplikat
 * karena ledger `auto_followup_logs` membatasi frekuensi per pasangan.
 */
class FollowUpsSendAutoCommand extends Command
{
    protected $signature = 'followups:send-auto';

    protected $description = 'Kirim notifikasi follow-up otomatis in-app dari EO Premium ke perusahaan mitra selesai';

    public function handle(AutoFollowUpService $service): int
    {
        $stats = $service->dispatchDue();

        $this->info(sprintf(
            'Follow-up otomatis selesai: terkirim=%d, dibisukan=%d, jeda_aktif=%d, non_premium=%d',
            $stats['sent'],
            $stats['skipped_muted'],
            $stats['skipped_recent'],
            $stats['skipped_not_premium'],
        ));

        return self::SUCCESS;
    }
}
