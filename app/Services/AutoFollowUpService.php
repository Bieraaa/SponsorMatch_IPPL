<?php

namespace App\Services;

use App\Models\AutoFollowUpLog;
use App\Models\FollowUpMute;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Notifications\AutoFollowUpNotification;
use Illuminate\Support\Facades\DB;

/**
 * Pengiriman follow-up otomatis (KF-8.4) dari EO Premium ke perusahaan
 * mitra yang pernah menyelesaikan kerja sama (`trackingpipeline.stage = 'done'`).
 *
 * Pemisahan log manual vs otomatis:
 *  - `follow_up_logs`: khusus follow-up MANUAL oleh EO pada proposal aktif
 *    (`sent`/`viewed`), dibatasi cooldown 24 jam bergulir di `ProposalService`.
 *  - `auto_followup_logs`: khusus follow-up OTOMATIS ke mitra kolaborasi selesai
 *    (`stage = 'done'`), dibatasi interval `subscription.auto_followup.interval_days`
 *    (default 30 hari, jauh lebih longgar dari 24 jam) dan dicek dalam transaksi
 *    dengan `lockForUpdate()`.
 *  - Karena keduanya beroperasi pada tahap siklus hidup yang berbeda (`sent`/`viewed`
 *    vs `done`) dan tabel log terpisah, keduanya tidak saling menimpa.
 *
 * Aturan:
 *  - Hanya EO yang sedang Premium (dicek melalui SubscriptionService).
 *  - Perusahaan yang membisukan EO tersebut (`followup_mutes`) dilewati.
 *  - Frekuensi maksimal 1 per pasangan (EO, perusahaan) per `interval_days`
 *    (default 30 hari). Idempoten bila dijalankan berkali-kali.
 *  - Hanya notifikasi in-app (`database`), tanpa email.
 */
class AutoFollowUpService
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
    ) {}

    /**
     * @return array{sent: int, skipped_muted: int, skipped_recent: int, skipped_not_premium: int}
     */
    public function dispatchDue(): array
    {
        $intervalDays = max(1, (int) config('subscription.auto_followup.interval_days', 30));
        $now = now();
        $cutoff = $now->copy()->subDays($intervalDays);

        $completedTrackings = TrackingPipeline::query()
            ->where('stage', 'done')
            ->with(['proposal.user.eoProfile', 'company'])
            ->orderByDesc('updatedAt')
            ->get();

        // Kumpulkan pasangan unik (eo_user_id, company_user_id) memakai kolaborasi selesai terbaru.
        /** @var array<string, TrackingPipeline> $pairs */
        $pairs = [];

        foreach ($completedTrackings as $tracking) {
            $proposal = $tracking->proposal;
            $eo = $proposal?->user;
            $company = $tracking->company;

            if ($proposal === null || $eo === null || $company === null) {
                continue;
            }

            if (! $eo->isEventOrganizer() || ! $eo->isVisibleAccount()) {
                continue;
            }

            if (! $company->isCompany() || ! $company->isVisibleAccount()) {
                continue;
            }

            $key = $eo->id.':'.$company->id;
            if (! array_key_exists($key, $pairs)) {
                $pairs[$key] = $tracking;
            }
        }

        $stats = [
            'sent' => 0,
            'skipped_muted' => 0,
            'skipped_recent' => 0,
            'skipped_not_premium' => 0,
        ];

        foreach ($pairs as $tracking) {
            $proposal = $tracking->proposal;
            $eo = $proposal?->user;
            $company = $tracking->company;

            if ($proposal === null || ! $eo instanceof User || ! $company instanceof User) {
                continue;
            }

            if (! $this->subscriptions->isPremium($eo)) {
                $stats['skipped_not_premium']++;

                continue;
            }

            $isMuted = FollowUpMute::query()
                ->where('company_user_id', $company->id)
                ->where('eo_user_id', $eo->id)
                ->exists();

            if ($isMuted) {
                $stats['skipped_muted']++;

                continue;
            }

            $created = DB::transaction(function () use ($tracking, $eo, $company, $cutoff, $now): bool {
                TrackingPipeline::query()
                    ->whereKey($tracking->idTracking)
                    ->lockForUpdate()
                    ->first();

                $sentRecently = AutoFollowUpLog::query()
                    ->where('eo_user_id', $eo->id)
                    ->where('company_user_id', $company->id)
                    ->where('sent_at', '>', $cutoff)
                    ->exists();

                if ($sentRecently) {
                    return false;
                }

                AutoFollowUpLog::create([
                    'eo_user_id' => $eo->id,
                    'company_user_id' => $company->id,
                    'tracking_id' => $tracking->idTracking,
                    'sent_at' => $now,
                ]);

                return true;
            });

            if (! $created) {
                $stats['skipped_recent']++;

                continue;
            }

            $eoName = $eo->eoProfile?->eo_name ?: $eo->name;

            $company->notify(new AutoFollowUpNotification(
                eoUserId: (int) $eo->id,
                eoName: $eoName,
                lastProposalTitle: (string) $proposal->title,
            ));

            $stats['sent']++;
        }

        return $stats;
    }
}
