<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Backfill ledger token untuk data yang SUDAH ADA sebelum fitur kuota.
 *
 * Prinsip:
 *  - Token bersifat permanen, jadi data yang sudah dihapus (soft delete)
 *    tetap dihitung. Query memakai `DB::table()` agar global scope model
 *    (mis. `proposal.deleteAt IS NULL`) tidak menyaringnya.
 *  - Idempoten: `insertOrIgnore` + unique (feature, subject_type, subject_id)
 *    membuat pemanggilan berulang tidak menggandakan token.
 *  - Hanya role `eo` dan `sponsor`; admin tidak punya kuota.
 *  - Offer hasil konfirmasi bantuan (`interest_confirmation`) dan penerimaan
 *    proposal (`proposal_acceptance`) tidak dihitung. Offer lama tanpa
 *    `origin` tetap dihitung karena tidak ada penanda yang bisa diandalkan.
 */
class UsageTokenBackfillService
{
    /** @var array<int, string> */
    private const EXCLUDED_OFFER_ORIGINS = [
        'interest_confirmation',
        'proposal_acceptance',
    ];

    /**
     * @return array<string, int> jumlah kandidat token per fitur
     */
    public function backfill(): array
    {
        $counts = [
            'proposal_upload' => 0,
            'campaign_create' => 0,
            'offer_send' => 0,
        ];

        if (! Schema::hasTable('users') || ! Schema::hasTable('usage_tokens')) {
            return $counts;
        }

        DB::table('users')
            ->select('id', 'role')
            ->orderBy('id')
            ->chunkById(200, function ($users) use (&$counts): void {
                foreach ($users as $user) {
                    $userId = (int) $user->id;

                    if ($user->role === 'eo') {
                        $this->backfillProposals($userId, $counts);
                    } elseif ($user->role === 'sponsor') {
                        $this->backfillCampaigns($userId, $counts);
                        $this->backfillOffers($userId, $counts);
                    }
                }
            });

        return $counts;
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function backfillProposals(int $userId, array &$counts): void
    {
        if (! Schema::hasTable('proposal')) {
            return;
        }

        DB::table('proposal')
            ->select('idProposal', 'createdAt')
            ->where('idUser', $userId)
            ->orderBy('idProposal')
            ->chunkById(500, function ($proposals) use ($userId, &$counts): void {
                $rows = [];

                foreach ($proposals as $proposal) {
                    $rows[] = $this->row(
                        $userId,
                        'proposal_upload',
                        'proposal',
                        (int) $proposal->idProposal,
                        $proposal->createdAt,
                    );
                }

                $this->insert($rows);
                $counts['proposal_upload'] += count($rows);
            }, 'idProposal');
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function backfillCampaigns(int $userId, array &$counts): void
    {
        if (! Schema::hasTable('campaign')) {
            return;
        }

        DB::table('campaign')
            ->select('idCampaign', 'createdAt')
            ->where('idUser', $userId)
            ->orderBy('idCampaign')
            ->chunkById(500, function ($campaigns) use ($userId, &$counts): void {
                $rows = [];

                foreach ($campaigns as $campaign) {
                    $rows[] = $this->row(
                        $userId,
                        'campaign_create',
                        'campaign',
                        (int) $campaign->idCampaign,
                        $campaign->createdAt,
                    );
                }

                $this->insert($rows);
                $counts['campaign_create'] += count($rows);
            }, 'idCampaign');
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function backfillOffers(int $userId, array &$counts): void
    {
        if (! Schema::hasTable('offer')) {
            return;
        }

        $hasOrigin = Schema::hasColumn('offer', 'origin');

        $query = DB::table('offer')
            ->select($hasOrigin ? ['idOffer', 'createdAt', 'origin'] : ['idOffer', 'createdAt'])
            ->where('from_user_id', $userId)
            ->orderBy('idOffer');

        if ($hasOrigin) {
            $query->where(function ($builder): void {
                $builder
                    ->whereNull('origin')
                    ->orWhereNotIn('origin', self::EXCLUDED_OFFER_ORIGINS);
            });
        }

        $query->chunkById(500, function ($offers) use ($userId, &$counts): void {
            $rows = [];

            foreach ($offers as $offer) {
                $rows[] = $this->row(
                    $userId,
                    'offer_send',
                    'offer',
                    (int) $offer->idOffer,
                    $offer->createdAt,
                );
            }

            $this->insert($rows);
            $counts['offer_send'] += count($rows);
        }, 'idOffer');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $userId, string $feature, string $subjectType, int $subjectId, mixed $consumedAt): array
    {
        $now = now();

        return [
            'user_id' => $userId,
            'feature' => $feature,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'consumed_at' => $consumedAt ?: $now,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function insert(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        DB::table('usage_tokens')->insertOrIgnore($rows);
    }
}
