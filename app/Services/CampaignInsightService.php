<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\CampaignViewLog;
use App\Models\TrackingPipeline;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Pencatatan tampilan campaign oleh EO & penyusunan insight Perusahaan Premium (KF-5.4).
 *
 * Aturan:
 *  - Pemilik campaign yang membuka sendiri tidak dicatat.
 *  - Hanya kunjungan Event Organizer yang dicatat pada `campaign_view_logs`.
 *  - Penguncian dilakukan di backend: untuk perusahaan Reguler, daftar nama/ID
 *    EO TIDAK pernah dikirim ke props Inertia (hanya angka total).
 */
class CampaignInsightService
{
    public function recordView(Campaign $campaign, User $viewer): void
    {
        if ((int) $viewer->id === (int) $campaign->idUser) {
            return;
        }

        if (! $viewer->isEventOrganizer()) {
            return;
        }

        $now = now();

        DB::transaction(function () use ($campaign, $viewer, $now): void {
            $existing = CampaignViewLog::query()
                ->where('campaign_id', $campaign->idCampaign)
                ->where('viewer_user_id', $viewer->id)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                $existing->update([
                    'last_viewed_at' => $now,
                    'view_count' => $existing->view_count + 1,
                ]);

                return;
            }

            CampaignViewLog::create([
                'campaign_id' => $campaign->idCampaign,
                'viewer_user_id' => $viewer->id,
                'first_viewed_at' => $now,
                'last_viewed_at' => $now,
                'view_count' => 1,
            ]);
        });
    }

    /**
     * Susun ringkasan insight per campaign & pengirim proposal masuk.
     *
     * @return array<string, mixed>
     */
    public function insightsForCompany(User $company, bool $isPremium): array
    {
        $campaigns = Campaign::query()
            ->where('idUser', $company->id)
            ->visible()
            ->orderByDesc('createdAt')
            ->get(['idCampaign', 'title']);

        $campaignIds = $campaigns->pluck('idCampaign')->all();

        $viewLogs = $campaignIds === []
            ? collect()
            : CampaignViewLog::query()
                ->whereIn('campaign_id', $campaignIds)
                ->where('viewer_user_id', '!=', $company->id)
                ->with(['viewer.eoProfile'])
                ->orderByDesc('last_viewed_at')
                ->get();

        $trackings = TrackingPipeline::query()
            ->where('company_user_id', $company->id)
            ->with(['proposal.user.eoProfile', 'campaign'])
            ->orderByDesc('createdAt')
            ->get();

        $viewsByCampaign = $viewLogs->groupBy('campaign_id');
        $trackingsByCampaign = $trackings
            ->filter(fn (TrackingPipeline $t): bool => $t->idCampaign !== null)
            ->groupBy('idCampaign');

        $byCampaign = [];

        foreach ($campaigns as $campaign) {
            $cViews = $viewsByCampaign->get($campaign->idCampaign, collect());
            $cTrackings = $trackingsByCampaign->get($campaign->idCampaign, collect());

            $viewerItems = [];
            $senderItems = [];

            if ($isPremium) {
                foreach ($cViews as $log) {
                    if (! $log instanceof CampaignViewLog) {
                        continue;
                    }

                    $viewer = $log->viewer;
                    $viewerName = $viewer !== null
                        ? ($viewer->eoProfile?->eo_name ?: $viewer->name)
                        : 'Event Organizer';

                    $viewerItems[] = [
                        'eo_user_id' => (int) $log->viewer_user_id,
                        'name' => $viewerName,
                        'field' => $viewer?->eoProfile?->eo_field,
                        'profile_url' => $viewer !== null && ! $viewer->trashed()
                            ? route('accounts.show', $viewer->id)
                            : null,
                        'view_count' => (int) $log->view_count,
                        'first_viewed_at' => $log->first_viewed_at->toIso8601String(),
                        'last_viewed_at' => $log->last_viewed_at->toIso8601String(),
                    ];
                }

                foreach ($cTrackings as $tracking) {
                    if (! $tracking instanceof TrackingPipeline) {
                        continue;
                    }

                    $proposal = $tracking->proposal;
                    $eo = $proposal?->user;

                    if ($proposal === null || $eo === null) {
                        continue;
                    }

                    $senderItems[] = [
                        'eo_user_id' => (int) $eo->id,
                        'name' => $eo->eoProfile?->eo_name ?: $eo->name,
                        'field' => $eo->eoProfile?->eo_field,
                        'profile_url' => ! $eo->trashed() ? route('accounts.show', $eo->id) : null,
                        'proposal_id' => (int) $proposal->idProposal,
                        'proposal_title' => $proposal->title,
                        'stage' => $tracking->stage,
                        'sent_at' => $tracking->createdAt->toIso8601String(),
                    ];
                }
            }

            $byCampaign[] = [
                'campaign_id' => (int) $campaign->idCampaign,
                'campaign_title' => $campaign->title,
                'viewer_count' => $cViews->count(),
                'total_views' => (int) $cViews->sum('view_count'),
                'sender_count' => $cTrackings
                    ->map(fn (TrackingPipeline $t): int => $t->proposal !== null ? (int) $t->proposal->idUser : 0)
                    ->filter(fn (int $id): bool => $id > 0)
                    ->unique()
                    ->count(),
                'locked' => ! $isPremium,
                'viewers' => $viewerItems,
                'senders' => $senderItems,
            ];
        }

        $incomingSenderItems = [];
        $uniqueSenderIds = [];

        foreach ($trackings as $tracking) {
            $proposal = $tracking->proposal;
            $eo = $proposal?->user;

            if ($proposal === null || $eo === null) {
                continue;
            }

            $uniqueSenderIds[(int) $eo->id] = true;

            if ($isPremium) {
                $incomingSenderItems[] = [
                    'eo_user_id' => (int) $eo->id,
                    'name' => $eo->eoProfile?->eo_name ?: $eo->name,
                    'field' => $eo->eoProfile?->eo_field,
                    'profile_url' => ! $eo->trashed() ? route('accounts.show', $eo->id) : null,
                    'proposal_id' => (int) $proposal->idProposal,
                    'proposal_title' => $proposal->title,
                    'campaign_title' => $tracking->campaign?->title,
                    'stage' => $tracking->stage,
                    'sent_at' => $tracking->createdAt->toIso8601String(),
                ];
            }
        }

        return [
            'locked' => ! $isPremium,
            'summary' => [
                'unique_campaign_viewers' => $viewLogs->pluck('viewer_user_id')->unique()->count(),
                'total_campaign_views' => (int) $viewLogs->sum('view_count'),
                'total_proposal_senders' => count($uniqueSenderIds),
                'total_incoming_proposals' => $trackings->count(),
            ],
            'by_campaign' => $byCampaign,
            'incoming_senders' => [
                'count' => count($uniqueSenderIds),
                'locked' => ! $isPremium,
                'items' => $incomingSenderItems,
            ],
        ];
    }
}
