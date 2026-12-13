/**
 * Kontrak data halaman "Rekomendasi Sponsor".
 * Dipetakan dari SponsorRecommendationController::index.
 */

export type RecommendationCampaign = {
    id: number;
    title: string;
    description: string | null;
    banner_url: string | null;
    category_id: number;
    category: string | null;
    purpose: string | null;
    target_audience: string | null;
    budget_min: number;
    budget_max: number;
    support_type: string | null;
    benefits: string | null;
    estimated_participant: number | null;
    period_start: string | null;
    period_end: string | null;
    status: string;
    is_active: boolean;
};

export type CampaignOption = {
    id: number;
    title: string;
    budget_min: number;
    budget_max: number;
    period_end: string | null;
};

export type RecommendationEventScore = {
    id: number | null;
    title: string;
    type: string;
    category: string;
    score: number;
    level: string;
    budget_needed: number | null;
};

export type RecommendationExplanation = {
    pros: string[];
    cons: string[];
    data_less: string[];
    events: string[];
    partial: string | null;
};

export type RecommendationItem = {
    company_id: number;
    company_name: string;
    company_slug: string;
    company_url: string;
    logo_url: string | null;
    industry: string | null;
    description: string | null;
    rating: string | number | null;
    score: number;
    level: string;
    ai_used?: boolean;
    ai_label?: string | null;
    is_bookmarked?: boolean;
    data_less: string[];
    source: 'profile' | 'campaign';
    source_label: string;
    profile_fallback: boolean;
    legacy_explanation: boolean;
    funding_min: number | null;
    funding_max: number | null;
    reason: string | null;
    factors: string[];
    explanation: RecommendationExplanation;
    event_scores: RecommendationEventScore[];
    partial_sponsorship: string | null;
    slot_label: string | null;
    campaign: RecommendationCampaign | null;
    campaign_options: CampaignOption[];
    active_campaign_count: number;
    already_sent: boolean;
    proposal_id: number;
};

export type RecommendationPagination = {
    data: RecommendationItem[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
};

export type ProposalOption = {
    id: number;
    title: string;
    kategori: string | null;
    status: string;
    budget_min: number;
    budget_max: number;
};

export type RecommendationScope = {
    is_limited: boolean;
    limit: number;
    total_available: number;
    hidden_count: number;
    has_more_for_premium: boolean;
};

export type SavedFilterEntry = {
    id: number;
    name: string;
    context: 'recommendations_eo' | 'recommendations_company' | 'search';
    filters: Record<string, string | number>;
    created_at: string | null;
};

export type RecommendationStatus = {
    generated: boolean;
    message: string | null;
};

/** @deprecated Gunakan RecommendationStatus. */
export type RecommendationAiStatus = RecommendationStatus;

/**
 * Data minimal yang dibutuhkan modal "Kirim Proposal".
 * Dipakai halaman rekomendasi dan halaman detail perusahaan, sehingga
 * pengiriman berbasis profil tetap tersedia tanpa campaign aktif.
 */
export type SendableCompany = {
    company_id: number;
    company_name: string;
    logo_url: string | null;
    industry: string | null;
    campaign_options: CampaignOption[];
};

export type ProposalEventOption = {
    id: number;
    title: string;
    type: string | null;
    budget_needed: number | null;
};

/**
 * Satu kartu rekomendasi proposal EO untuk perusahaan.
 * Dipetakan dari CompanyRecommendationController::buildItems().
 */
export type ProposalRecommendationItem = {
    proposal_id: number;
    title: string;
    category: string | null;
    description: string | null;
    eo_user_id?: number;
    eo_url?: string;
    eo_name: string | null;
    is_bookmarked?: boolean;
    location: string | null;
    start_date: string | null;
    end_date: string | null;
    /** Tanda event sudah selesai (end_date lewat). */
    event_ended: boolean;
    target_audience: string | null;
    budget_min: number;
    budget_max: number;
    need_type: string | null;
    benefits: string | null;
    document_available: boolean;
    score: number;
    level: string;
    /** True hanya bila urutan hasil benar-benar memakai analisis AI. */
    ai_used: boolean;
    /** Label "analisis AI, belum diverifikasi"; null bila AI tidak dipakai. */
    ai_label: string | null;
    data_less: string[];
    source: 'profile' | 'campaign';
    source_label: string;
    profile_fallback: boolean;
    legacy_explanation: boolean;
    reason: string | null;
    factors: string[];
    explanation: RecommendationExplanation;
    event_scores: RecommendationEventScore[];
    partial_sponsorship: string | null;
    suggested_event_ids: number[];
    event_options: ProposalEventOption[];
    slot_label: string | null;
    campaign: {
        id: number;
        title: string;
        purpose: string | null;
        budget_min: number;
        budget_max: number;
    } | null;
    already_contacted: boolean;
    tracking_id: number | null;
    tracking_stage: string | null;
    can_confirm: boolean;
    support_confirmation: {
        support_type: string;
        summary: string;
        event_ids: number[];
        has_proof: boolean;
    } | null;
    support_types: string[];
};

/** Bentuk bantuan yang bisa dikonfirmasi perusahaan. */
export type SupportType = 'Dana' | 'Barang' | 'Jasa';

export type ProposalRecommendationPagination = {
    data: ProposalRecommendationItem[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
};
