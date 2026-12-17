<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\CompanyProfile;

/**
 * Pemetaan model perusahaan/campaign ke bentuk props Inertia.
 *
 * Dikumpulkan di satu tempat supaya halaman rekomendasi, detail perusahaan,
 * dan pengelolaan campaign memakai kontrak data yang sama.
 */
class CompanyPresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function profile(?CompanyProfile $profile): array
    {
        return [
            'company_name' => $profile?->companyName,
            'logo_url' => $profile?->logoUrl(),
            'industry' => $profile?->industry,
            'description' => $profile?->description,
            'website' => $profile?->website,
            'sponsorship_min' => $profile?->sponsorship_min,
            'sponsorship_max' => $profile?->sponsorship_max,
            'event_types' => $profile?->event_types,
            'target_audience' => $profile?->target_audience,
            'categories' => $profile
                ? $profile->categories->pluck('idKategori')->map(fn ($id) => (int) $id)->values()->all()
                : [],
        ];
    }

    /**
     * @param  bool  $forOwner  Sertakan informasi internal (mis. jumlah proposal).
     * @return array<string, mixed>
     */
    public static function campaign(
        Campaign $campaign,
        bool $forOwner = false,
        ?int $proposalCount = null,
        ?bool $hasCollaboration = null,
    ): array {
        $lockedByCollaboration = $forOwner
            ? ($hasCollaboration ?? $campaign->hasCollaboration())
            : false;

        return [
            'id' => (int) $campaign->idCampaign,
            'title' => $campaign->title,
            'description' => $campaign->description,
            'banner_url' => $campaign->bannerUrl(),
            'category_id' => (int) $campaign->idKategori,
            'category' => $campaign->kategori?->name,
            'purpose' => $campaign->purpose,
            'objectives' => array_values($campaign->objectives ?? []),
            'target_audience' => $campaign->target_audience,
            'event_categories' => array_values($campaign->event_categories ?? []),
            'budget_min' => (int) $campaign->budgetMin,
            'budget_max' => (int) $campaign->budgetMax,
            'total_budget' => $campaign->total_budget === null ? null : (int) $campaign->total_budget,
            'support_type' => $campaign->supportType,
            'benefits' => $campaign->benefits,
            'desired_benefits' => $campaign->desired_benefits,
            'exclusions' => $campaign->exclusions,
            'regions' => array_values($campaign->regions ?? []),
            'estimated_participant' => $campaign->estimatedParticipant,
            'period_start' => $campaign->periodStart?->toDateString(),
            'period_end' => $campaign->periodEnd?->toDateString(),
            // `close` dan campaign kedaluwarsa dibaca sebagai `ended`.
            'status' => $campaign->status,
            'effective_status' => $campaign->effectiveStatus(),
            'status_label' => $campaign->statusLabel(),
            'is_active' => $campaign->isActive(),
            'brief_document' => $campaign->briefDocumentName(),
            'proposal_count' => $forOwner ? (int) ($proposalCount ?? 0) : null,
            'can_delete' => $forOwner ? ! $lockedByCollaboration : null,
            'delete_blocked_reason' => $forOwner && $lockedByCollaboration
                ? 'Campaign tidak dapat dihapus karena masih ada kolaborasi yang berjalan atau sudah memiliki kerja sama.'
                : null,
        ];
    }
}
