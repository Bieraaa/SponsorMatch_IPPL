<?php

namespace App\Services;

use App\Models\ProactiveMatchNotificationLog;
use App\Models\Proposal;
use App\Models\SponsorMatch;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\ProactiveMatchNotification;
use Illuminate\Support\Facades\DB;

/**
 * Notifikasi proaktif match baru untuk Perusahaan Premium (KF-8.2).
 *
 * Aturan keras:
 *  - TIDAK pernah memanggil Gemini; hanya memakai skor yang sudah tersedia
 *    (ai_final_score bila ranking AI aktif dan valid, selain itu skor rule-based).
 *  - Hanya untuk perusahaan aktif + visible + berlangganan Premium.
 *  - Anti-spam:
 *      1. Maksimal 1 notifikasi per pasangan (proposal, perusahaan) SELAMANYA.
 *      2. Maksimal `config('subscription.proactive_match.max_per_day', 5)` per
 *         perusahaan per hari; kelebihannya tidak dikirim dan tidak ditunda.
 */
class ProactiveMatchNotificationService
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
    ) {}

    /**
     * Evaluasi satu baris match (direction company_to_eo) dan kirim notifikasi
     * bila memenuhi syarat ambang, Premium, dan anti-spam.
     */
    public function notifyForMatch(SponsorMatch $match, ?User $company = null, ?Proposal $proposal = null): bool
    {
        if ($match->direction !== SponsorMatch::DIRECTION_COMPANY_TO_EO) {
            return false;
        }

        $score = $this->effectiveScore($match);
        $minScore = (int) config('subscription.proactive_match.min_score', 80);

        if ($score < $minScore) {
            return false;
        }

        $company ??= User::query()
            ->visible()
            ->where('role', 'sponsor')
            ->find($match->company_user_id);

        if ($company === null || ! $company->isCompany() || ! $company->isVisibleAccount()) {
            return false;
        }

        if (! $this->subscriptions->isPremium($company)) {
            return false;
        }

        $proposal ??= Proposal::query()
            ->whereNull('deleteAt')
            ->where('status', 'published')
            ->notEnded()
            ->find($match->idProposal);

        if ($proposal === null || $proposal->status !== 'published' || $proposal->deleteAt !== null || $proposal->hasEnded()) {
            return false;
        }

        return $this->dispatchIfAllowed($company, $proposal, $score, $match);
    }

    /**
     * Dipanggil saat proposal baru diterbitkan: hitung ulang kecocokan rule-based
     * untuk perusahaan Premium yang aktif, lalu kirim notifikasi sesuai batas.
     * TIDAK memanggil Gemini.
     */
    public function notifyForPublishedProposal(Proposal $proposal): int
    {
        if ($proposal->status !== 'published' || $proposal->deleteAt !== null || $proposal->hasEnded()) {
            return 0;
        }

        $premiumCompanyIds = Subscription::query()
            ->where('status', 'active')
            ->where('role', 'sponsor')
            ->whereNotNull('ends_at')
            ->where('ends_at', '>', now())
            ->pluck('user_id')
            ->unique()
            ->values()
            ->all();

        if ($premiumCompanyIds === []) {
            return 0;
        }

        $companies = User::query()
            ->visible()
            ->where('role', 'sponsor')
            ->whereIn('id', $premiumCompanyIds)
            ->with(['companyProfile.categories', 'campaigns.kategori'])
            ->get();

        $matching = app(CompanyMatchingService::class);
        $sent = 0;

        foreach ($companies as $company) {
            if (! $this->subscriptions->isPremium($company)) {
                continue;
            }

            // ensure() menghitung skor rule-based (tanpa Gemini) dan
            // memanggil notifyForMatch() lewat persist() saat ada perubahan.
            $matching->ensure($company);

            $match = SponsorMatch::query()
                ->where('direction', SponsorMatch::DIRECTION_COMPANY_TO_EO)
                ->where('company_user_id', $company->id)
                ->where('idProposal', $proposal->idProposal)
                ->first();

            if ($match !== null && $this->notifyForMatch($match, $company, $proposal)) {
                $sent++;
            }
        }

        return $sent;
    }

    private function effectiveScore(SponsorMatch $match): int
    {
        if ((bool) config('recommendation_ai.ranking.enabled', false) && $match->hasUsableAiResult()) {
            return (int) $match->ai_final_score;
        }

        return (int) $match->score;
    }

    private function dispatchIfAllowed(User $company, Proposal $proposal, int $score, ?SponsorMatch $match = null): bool
    {
        $maxPerDay = max(1, (int) config('subscription.proactive_match.max_per_day', 5));
        $now = now();
        $dayStart = $now->copy()->startOfDay();

        $shouldNotify = DB::transaction(function () use ($company, $proposal, $score, $maxPerDay, $now, $dayStart): bool {
            // Kunci akun perusahaan supaya batas harian aman dari race condition.
            User::query()->whereKey($company->id)->lockForUpdate()->first();

            $alreadySentEver = ProactiveMatchNotificationLog::query()
                ->where('proposal_id', $proposal->idProposal)
                ->where('company_user_id', $company->id)
                ->exists();

            if ($alreadySentEver) {
                return false;
            }

            $sentToday = ProactiveMatchNotificationLog::query()
                ->where('company_user_id', $company->id)
                ->where('notified_at', '>=', $dayStart)
                ->count();

            if ($sentToday >= $maxPerDay) {
                return false;
            }

            $inserted = ProactiveMatchNotificationLog::query()->insertOrIgnore([
                'proposal_id' => $proposal->idProposal,
                'company_user_id' => $company->id,
                'score' => $score,
                'notified_at' => $now,
            ]);

            return $inserted > 0;
        });

        if (! $shouldNotify) {
            return false;
        }

        if ($match !== null && $match->notifiedAt === null) {
            SponsorMatch::query()
                ->whereKey($match->idMatches)
                ->update(['notifiedAt' => $now]);
        }

        $company->notify(new ProactiveMatchNotification(
            proposalId: (int) $proposal->idProposal,
            proposalTitle: (string) $proposal->title,
            score: $score,
        ));

        return true;
    }
}
