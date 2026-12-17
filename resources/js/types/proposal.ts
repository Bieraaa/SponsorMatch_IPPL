/**
 * Tipe data untuk halaman "Proposal Saya".
 *
 * Seluruh bentuk data ini berasal dari backend (App\Http\Controllers\ProposalController
 * + App\Services\ProposalService) — tidak ada data dummy di frontend.
 */

/** Status turunan proposal (lihat App\Enums\ProposalStatus). */
export type ProposalStatusKey =
    | 'draft'
    | 'ready'
    | 'sent'
    | 'waiting'
    | 'approved'
    | 'rejected';

/** Key kartu statistik. */
export type ProposalStatKey =
    | 'sent'
    | 'approved'
    | 'waiting'
    | 'rejected'
    | 'completed';

/** Satu kartu statistik. */
export type ProposalStat = {
    key: ProposalStatKey;
    label: string;
    value: number;
    previous: number;
    /** Persen perubahan vs periode sebelumnya; null = tidak ada pembanding. */
    change: number | null;
    /** Label jendela waktu periode statistik. */
    windowLabel?: string | null;
};

/** Perusahaan tujuan pengiriman pada grafik yang difilter per proposal. */
export type ProposalTrendCompany = {
    trackingId: number;
    companyName: string;
    stage: string;
    sentAt: string | null;
};

/** Data grafik tren (dua seri + detail bila difilter per proposal). */
export type ProposalTrend = {
    labels: string[];
    sent: number[];
    approved: number[];
    totalSent: number;
    proposal: {
        id: number;
        title: string;
        endDate: string | null;
        ended: boolean;
    } | null;
    companies: ProposalTrendCompany[];
};

/** Opsi dropdown filter grafik per proposal. */
export type ProposalChartOption = {
    id: number;
    title: string;
    endDate: string | null;
    ended: boolean;
    sentCount: number;
};

/** Periode grafik yang tersedia. */
export type ProposalPeriod = 7 | 30 | 90;

/** Jenis aksi tindak lanjut. */
export type FollowUpAction = 'follow-up' | 'revisi' | 'konfirmasi';

/** Satu item pada panel "Perlu Tindak Lanjut". */
export type FollowUpItem = {
    id: number;
    proposalId: number;
    proposalTitle: string;
    companyName: string;
    action: FollowUpAction;
    actionLabel: string;
    description: string;
    sentAt: string | null;
    lastFollowUpAt: string | null;
};

/** Payload panel tindak lanjut. */
export type FollowUpPayload = {
    total: number;
    items: FollowUpItem[];
};

/** Satu baris pada tabel proposal. */
export type ProposalRow = {
    id: number;
    nomor: string;
    title: string;
    status: ProposalStatusKey;
    statusLabel: string;
    kategori: string | null;
    eventName: string;
    eventDate: string | null;
    /** Tanggal selesai event (proposal.end_date). */
    eventEndDate: string | null;
    /** Event sudah lewat → tidak bisa kirim ke sponsor baru. */
    eventEnded: boolean;
    canSendMore: boolean;
    canEdit: boolean;
    /** Masih ada kolaborasi berjalan yang bisa dibuatkan laporan. */
    canSubmitReport: boolean;
    canDelete: boolean;
    deleteBlockedReason: string | null;
    sponsorName: string | null;
    sponsorIndustry: string | null;
    sponsorInitials: string;
    sentAt: string | null;
    budgetMin: number;
    budgetMax: number;
    trackingId: number | null;
    canFollowUp: boolean;
    followUpBlockedReason?: string | null;
    documentAvailable: boolean;
};

/** Satu rangkaian acara dalam proposal. */
export type ProposalEvent = {
    id: number;
    title: string;
    type: string | null;
    description: string | null;
    starts_at: string | null;
    ends_at: string | null;
    location: string | null;
    expected_participants: number | null;
    budget_needed: number | null;
    sponsor_benefits: string | null;
    sort_order: number;
};

/** Ringkasan alokasi dana dan peringatan rangkaian acara. */
export type ProposalEventSummary = {
    events: ProposalEvent[];
    budget_total: number;
    budget_used: number;
    budget_remaining: number;
    locked: boolean;
    warnings: string[];
};

/** Satu entri kronologi status. */
export type ProposalTimelineEntry = {
    label: string;
    description: string;
    at: string;
};

/** Satu entri perusahaan yang membuka proposal (khusus EO Premium, KF-5.3). */
export type ProposalViewerItem = {
    company_id: number;
    name: string;
    profile_url: string | null;
    viewed_at: string | null;
};

/** Ringkasan perusahaan pembuka proposal. */
export type ProposalViewersSummary = {
    count: number;
    locked: boolean;
    items: ProposalViewerItem[];
};

/** Detail proposal lengkap untuk panel kanan. */
export type ProposalDetail = {
    id: number;
    /** Nomor urut proposal milik user ini (1, 2, 3, ...), bukan id database. */
    nomor: string;
    title: string;
    tema?: string | null;
    idKategori: number;
    status: ProposalStatusKey;
    statusLabel: string;
    kategori: string | null;
    description: string;
    needType: string;
    startDate: string | null;
    endDate: string | null;
    benefitsText: string;
    event: {
        name: string;
        kategori: string | null;
        date: string | null;
        endDate: string | null;
        /** Tanda "Event selesai" setelah tanggal event lewat. */
        ended: boolean;
        location: string;
        targetAudience: string;
        estimatedParticipant: number | null;
        thumbnail: string | null;
    };
    sponsor: {
        name: string | null;
        industry: string | null;
        initials: string;
    };
    offer: {
        budgetMin: number;
        budgetMax: number;
        amount: number | null;
        supportType: string | null;
        status: string | null;
        benefits: string[];
    };
    events: ProposalEventSummary;
    document: {
        fileName: string;
        path: string;
        size: number | null;
        uploadedAt: string | null;
        available: boolean;
    };
    timeline: ProposalTimelineEntry[];
    viewers?: ProposalViewersSummary;
    /** Laporan realisation event sponsor (kalau sudah ada). */
    report: {
        description: string;
        goalAchieved: boolean;
        submittedAt: string | null;
    } | null;
    actions: {
        hasReport: boolean;
        canFollowUp: boolean;
        followUpBlockedReason?: string | null;
        canSendMore: boolean;
        canEdit: boolean;
        /** Masih ada kolaborasi berjalan yang bisa dibuatkan laporan. */
        canSubmitReport: boolean;
        canDelete: boolean;
        deleteBlockedReason: string | null;
        trackingId: number | null;
    };
};

/** Tautan pagination (format Laravel paginator). */
export type ProposalPaginationLink = {
    url: string | null;
    label: string;
    active: boolean;
};

/** Hasil pagination tabel proposal. */
export type ProposalPagination = {
    data: ProposalRow[];
    currentPage: number;
    lastPage: number;
    total: number;
    perPage: number;
    from: number | null;
    to: number | null;
    links: ProposalPaginationLink[];
};

/** Filter aktif halaman. */
export type ProposalFilters = {
    search: string;
    status: ProposalStatusKey | 'all';
    periode: ProposalPeriod;
    perPage: number;
    kategori: number | null;
    chartProposal: number | null;
};

/** Opsi kategori event (untuk form & filter). */
export type ProposalKategori = {
    id: number;
    name: string;
};

/** Jumlah proposal per tab status. */
export type ProposalStatusCounts = Record<ProposalStatusKey | 'all', number>;
