/**
 * Kontrak data profil dan campaign perusahaan.
 * Dipetakan dari CompanyProfileController & CompanyCampaignController.
 */

export type CompanyCategory = {
    id: number;
    name: string;
};

export type CompanyDetail = {
    id: number;
    name: string;
    company_name: string | null;
    is_premium?: boolean;
    logo_url: string | null;
    industry: string | null;
    description: string | null;
    website: string | null;
    funding_min: number | null;
    funding_max: number | null;
    sponsorship_min: number | null;
    sponsorship_max: number | null;
    event_types: string[];
    target_audience: string | null;
    categories: CompanyCategory[];
    rating: number;
    review_count: number;
    rating_breakdown?: Record<number, number>;
    contact_email: string | null;
    contact_phone: string | null;
    email: string | null;
};

export type CompanyProfileForm = {
    company_name: string | null;
    logo_url: string | null;
    industry: string | null;
    description: string | null;
    website: string | null;
    sponsorship_min: number | null;
    sponsorship_max: number | null;
    event_types: string | null;
    target_audience: string | null;
    categories: number[];
};

/** Status tersimpan plus `ended` yang dihitung saat dibaca. */
export type CampaignStatus = 'draft' | 'active' | 'paused' | 'close' | 'ended';

export type CompanyCampaign = {
    id: number;
    title: string;
    description: string;
    banner_url: string | null;
    category_id: number;
    category: string | null;
    purpose: string | null;
    objectives: string[];
    target_audience: string | null;
    event_categories: string[];
    budget_min: number;
    budget_max: number;
    total_budget: number | null;
    support_type: string | null;
    benefits: string | null;
    desired_benefits: string | null;
    exclusions: string | null;
    regions: string[];
    estimated_participant: number | null;
    period_start: string | null;
    period_end: string | null;
    status: CampaignStatus;
    /** Status yang dibaca UI: `close`/kedaluwarsa menjadi `ended`. */
    effective_status: CampaignStatus;
    status_label: string;
    is_active: boolean;
    /** Nama berkas brief campaign (kolom `file_path`). */
    brief_document: string | null;
    proposal_count: number | null;
    can_delete?: boolean | null;
    delete_blocked_reason?: string | null;
};

export type CompanyTab = 'profile' | 'campaign';

export type CampaignCategoryOption = {
    id: number;
    name: string;
    description: string | null;
};

export type CampaignStats = {
    total: number;
    active: number;
    draft: number;
    paused: number;
    /** Gabungan `draft` + `paused` yang belum berakhir. */
    inactive: number;
    ended: number;
    /** Alias lama untuk `ended`. */
    closed: number;
    proposals: number;
};

/** Opsi taksonomi kategori campaign (dari config/recommendation.php). */
export type CampaignTaxonomyOption = {
    key: string;
    label: string;
};

/** Opsi tujuan campaign. */
export type CampaignObjectiveOption = CampaignTaxonomyOption;

export type UploadConfig = {
    max_kb: number;
    extensions: string[];
};
