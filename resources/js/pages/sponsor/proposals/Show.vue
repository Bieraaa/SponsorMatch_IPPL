<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    ArrowLeft,
    BadgeCheck,
    CalendarDays,
    Check,
    Download,
    ExternalLink,
    Eye,
    FileText,
    ListChecks,
    MapPin,
    Maximize2,
    MessageSquareText,
    Paperclip,
    Tag,
    Target,
    Upload,
    Users,
    Wallet,
    X,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import {
    formatRupiah,
    formatRupiahInput,
    formatRupiahRange,
    rupiahInputDigits,
} from '@/lib/utils';
import PageShell from '@/components/layout/PageShell.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    dokumen,
    index,
    offer as offerRoute,
    respond as respondRoute,
} from '@/routes/sponsor/proposals';

type EventOption = {
    id: number;
    title: string;
    type: string | null;
    budget_needed: number | null;
};

type Offer = {
    id: number;
    fromSponsor: boolean;
    senderName?: string;
    senderRole?: string;
    supportType: string;
    amount: number | null;
    status: string;
    statusLabel: string;
    message: string | null;
    eventIds: number[];
    events: EventOption[];
    createdAt: string | null;
};

type Tracking = {
    id: number;
    stage: string;
    stageLabel: string;
    initiatedBy: string;
    message?: string | null;
    sentAt: string | null;
};

type ProposalEventDetail = {
    id: number;
    title: string;
    type: string | null;
    description: string | null;
    target: string | null;
    location: string | null;
    startsAt: string | null;
    endsAt: string | null;
    expectedParticipants: number | null;
    budgetNeeded: number | null;
    sponsorBenefits: string | null;
};

type EventReportDetail = {
    description: string;
    goalAchieved: boolean | null;
    submittedAt: string | null;
    fileName: string | null;
    available: boolean;
    previewUrl: string | null;
    downloadUrl: string | null;
};

type Support = {
    supportType: string;
    summary: string;
    amount: number | null;
    itemName: string | null;
    serviceForm: string | null;
    notes: string | null;
    eventIds: number[];
    events: string[];
    confirmedAt: string | null;
    proof: {
        available: boolean;
        label: string | null;
        uploadedAt: string | null;
        url: string | null;
    };
};

type Proposal = {
    id: number;
    title: string;
    tema?: string | null;
    description: string;
    targetAudience: string;
    location: string;
    needType: string;
    budgetMin: number;
    budgetMax: number;
    benefits: string;
    startDate: string | null;
    endDate: string | null;
    kategori: string | null;
    eoName: string | null;
    eoAvatar?: string | null;
    eoProfileUrl?: string | null;
    documentAvailable: boolean;
    documentPreviewUrl?: string | null;
    documentDownloadUrl?: string | null;
    events?: ProposalEventDetail[];
    eventsSummary?: {
        count: number;
        totalBudget: number;
        generalBudget: number;
    };
};

/**
 * Halaman detail proposal di sisi sponsor.
 *
 * Tiga aksi yang tersedia (semuanya menulis ke database):
 *  1. Unduh dokumen  → sponsor.proposals.dokumen
 *  2. Ajukan penawaran → sponsor.proposals.offer (stage → negotiating)
 *  3. Terima / Tolak proposal → sponsor.proposals.respond (deal / rejected)
 */
const props = defineProps<{
    tracking: Tracking;
    proposal: Proposal;
    offers: Offer[];
    campaignTitle: string | null;
    eventReport?: EventReportDetail | null;
    support: Support | null;
    supportTypes: string[];
    eventOptions: EventOption[];
    proofConfig: {
        max_kb: number;
        extensions: string[];
    };
}>();

const page = usePage<{ errors: Record<string, string> }>();
const errors = computed(() => page.props.errors ?? {});

const supportType = ref('Dana');
const amount = ref('');
const supportDetail = ref('');
const message = ref('');
const selectedEventIds = ref<number[]>([]);
const submitting = ref(false);

/** Bukti bantuan (baru tersedia setelah konfirmasi). */
const proofInput = ref<HTMLInputElement | null>(null);
const proofFile = ref<File | null>(null);
const proofLabel = ref('');
const proofError = ref<string | null>(null);
const proofUploading = ref(false);

/** Tracking yang sudah final tidak bisa diubah lagi. */
const isFinal = computed(() =>
    ['deal', 'waiting_report', 'done', 'rejected'].includes(
        props.tracking.stage,
    ),
);

function formatDate(value: string | null): string {
    if (!value) {
        return '-';
    }

    return new Date(value).toLocaleDateString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    });
}

function sendOffer(): void {
    submitting.value = true;

    router.post(
        offerRoute(props.tracking.id),
        {
            support_type: supportType.value,
            amount: supportType.value === 'Dana' ? amount.value : null,
            detail:
                supportType.value === 'Dana'
                    ? null
                    : supportDetail.value || null,
            message: message.value || null,
            event_ids: selectedEventIds.value,
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                amount.value = '';
                supportDetail.value = '';
                message.value = '';
                selectedEventIds.value = [];
            },
            onFinish: () => {
                submitting.value = false;
            },
        },
    );
}

const proofAccept = computed(() =>
    props.proofConfig.extensions.map((ext) => `.${ext}`).join(','),
);

function pickProof(): void {
    proofInput.value?.click();
}

function onProofChange(event: Event): void {
    const input = event.target as HTMLInputElement;
    proofFile.value = input.files?.[0] ?? null;
    proofError.value = null;
}

function submitProof(): void {
    if (!proofFile.value) {
        proofError.value = 'Pilih file bukti terlebih dahulu.';
        return;
    }

    proofUploading.value = true;

    router.post(
        `/sponsor/proposals/${props.tracking.id}/bukti`,
        {
            proof: proofFile.value,
            proof_label:
                proofLabel.value ||
                (props.support?.supportType === 'Dana'
                    ? 'Bukti transfer'
                    : props.support?.supportType === 'Barang'
                      ? 'Berita serah terima'
                      : 'Bukti bantuan jasa'),
        },
        {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                proofFile.value = null;
                proofLabel.value = '';

                if (proofInput.value) {
                    proofInput.value.value = '';
                }
            },
            onFinish: () => {
                proofUploading.value = false;
            },
        },
    );
}

function openProof(): void {
    if (props.support?.proof.url) {
        window.location.href = props.support.proof.url;
    }
}

function respond(action: 'accept' | 'reject'): void {
    router.post(
        respondRoute(props.tracking.id),
        { action },
        { preserveScroll: true },
    );
}

function download(): void {
    window.location.href =
        props.proposal.documentDownloadUrl ?? dokumen(props.proposal.id).url;
}

const previewModalOpen = ref(false);
const reportModalOpen = ref(false);
const showInlinePdf = ref(true);

const pdfPreviewUrl = computed(() => {
    if (!props.proposal.documentAvailable) {
        return null;
    }

    return (
        props.proposal.documentPreviewUrl ??
        `${dokumen(props.proposal.id).url}?preview=1`
    );
});

const proposalEvents = computed<ProposalEventDetail[]>(
    () => props.proposal.events ?? [],
);

function formatNumber(value: number | null): string {
    if (value === null || value === undefined) {
        return '-';
    }

    return new Intl.NumberFormat('id-ID').format(value);
}

const benefits = computed(() =>
    props.proposal.benefits
        ? props.proposal.benefits
              .split(/[\n,;]/)
              .map((item) => item.trim())
              .filter(Boolean)
        : [],
);

const offerStatusStyle: Record<string, string> = {
    pending: 'bg-amber-50 text-amber-700 border-amber-200',
    accepted: 'bg-emerald-50 text-emerald-700 border-emerald-200',
    rejected: 'bg-red-50 text-red-700 border-red-200',
    counter: 'bg-violet-50 text-violet-700 border-violet-200',
};
</script>

<template>
    <Head :title="proposal.title" />

    <PageShell>
        <Link
            :href="index().url"
            class="inline-flex items-center gap-1.5 text-sm text-sm-card/70 transition-colors hover:text-sm-navy"
        >
            <ArrowLeft class="size-4" />
            Kembali ke Proposal Masuk
        </Link>

        <header class="mt-4 flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0 flex-1">
                <div class="flex flex-wrap items-center gap-2">
                    <p
                        v-if="proposal.kategori"
                        class="text-xs font-medium tracking-wide text-sm-red uppercase"
                    >
                        {{ proposal.kategori }}
                    </p>
                    <span
                        v-if="campaignTitle"
                        class="rounded-full bg-blue-50 px-2.5 py-0.5 text-[11px] font-medium text-blue-700"
                    >
                        Untuk campaign: {{ campaignTitle }}
                    </span>
                </div>
                <h1
                    class="mt-1 text-2xl leading-tight font-semibold text-sm-navy lg:text-[30px]"
                >
                    {{ proposal.title }}
                </h1>
                <p
                    v-if="proposal.tema"
                    class="mt-1 flex items-center gap-1.5 text-sm font-medium text-sm-card/80"
                >
                    <Tag class="size-3.5 shrink-0 text-sm-red" />
                    Tema: {{ proposal.tema }}
                </p>
                <div
                    class="mt-2 flex flex-wrap items-center gap-2 text-sm text-sm-card/70"
                >
                    <span>
                        Diajukan oleh
                        <Link
                            v-if="proposal.eoProfileUrl"
                            :href="proposal.eoProfileUrl"
                            class="font-semibold text-sm-navy underline-offset-4 hover:text-sm-red hover:underline"
                        >
                            {{ proposal.eoName ?? 'Event Organizer' }}
                        </Link>
                        <strong v-else class="font-semibold text-sm-navy">
                            {{ proposal.eoName ?? 'Event Organizer' }}
                        </strong>
                    </span>
                    <span v-if="tracking.sentAt" class="text-gray-400">·</span>
                    <span v-if="tracking.sentAt" class="text-xs text-gray-500">
                        Dikirim {{ formatDate(tracking.sentAt) }}
                    </span>
                </div>
            </div>

            <div
                v-if="proposal.documentAvailable && pdfPreviewUrl"
                class="flex flex-wrap items-center gap-2"
            >
                <button
                    type="button"
                    class="inline-flex h-10 items-center justify-center gap-2 rounded-lg bg-sm-navy px-4 text-xs font-semibold text-white transition-colors hover:bg-sm-card"
                    @click="previewModalOpen = true"
                >
                    <Eye class="size-4" />
                    Lihat Proposal
                </button>
                <a
                    :href="pdfPreviewUrl"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex h-10 items-center justify-center gap-1.5 rounded-lg border border-gray-200 bg-white px-3.5 text-xs font-semibold text-sm-navy transition-colors hover:bg-gray-50"
                >
                    <ExternalLink class="size-3.5" />
                    Tab Baru
                </a>
                <button
                    type="button"
                    class="inline-flex h-10 items-center justify-center gap-2 rounded-lg border border-gray-200 bg-white px-3.5 text-xs font-semibold text-sm-navy transition-colors hover:bg-gray-50"
                    @click="download"
                >
                    <Download class="size-4" />
                    Unduh PDF
                </button>
            </div>
            <p v-else class="text-[12px] text-sm-card/60">
                Dokumen belum tersedia
            </p>
        </header>

        <div
            class="mt-6 grid items-start gap-6 xl:grid-cols-[minmax(0,1fr)_340px]"
        >
            <div class="min-w-0 space-y-6">
                <!-- Pesan pengantar dari EO (bila ada) -->
                <section
                    v-if="tracking.message"
                    class="rounded-2xl border border-amber-200 bg-amber-50/60 p-5 shadow-sm"
                >
                    <h2
                        class="flex items-center gap-2 text-[14px] font-semibold text-amber-900"
                    >
                        <MessageSquareText class="size-4 shrink-0" />
                        Pesan Pengantar dari EO
                    </h2>
                    <p
                        class="mt-2 text-[13px] leading-relaxed whitespace-pre-line text-amber-950/85"
                    >
                        {{ tracking.message }}
                    </p>
                </section>

                <!-- Laporan pertanggungjawaban event dari EO (bila sudah dikirim) -->
                <section
                    v-if="eventReport"
                    class="rounded-2xl border border-emerald-200 bg-white p-5 shadow-sm"
                >
                    <div
                        class="flex flex-wrap items-start justify-between gap-3"
                    >
                        <div>
                            <h2
                                class="flex items-center gap-2 text-[15px] font-semibold text-sm-navy"
                            >
                                <BadgeCheck class="size-4 text-emerald-600" />
                                Laporan Pertanggungjawaban Event
                            </h2>
                            <p
                                v-if="eventReport.submittedAt"
                                class="mt-0.5 text-xs text-gray-500"
                            >
                                Dikirim
                                {{ formatDate(eventReport.submittedAt) }}
                                <template v-if="eventReport.fileName">
                                    · {{ eventReport.fileName }}
                                </template>
                            </p>
                        </div>

                        <div
                            v-if="eventReport.available"
                            class="flex flex-wrap items-center gap-2"
                        >
                            <button
                                v-if="eventReport.previewUrl"
                                type="button"
                                class="inline-flex h-9 items-center gap-1.5 rounded-lg bg-emerald-600 px-3.5 text-xs font-semibold text-white transition-colors hover:bg-emerald-700"
                                @click="reportModalOpen = true"
                            >
                                <Eye class="size-3.5" />
                                Lihat Laporan
                            </button>
                            <a
                                v-if="eventReport.downloadUrl"
                                :href="eventReport.downloadUrl"
                                class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-gray-200 bg-white px-3.5 text-xs font-semibold text-sm-navy transition-colors hover:bg-gray-50"
                            >
                                <Download class="size-3.5" />
                                Unduh Laporan
                            </a>
                        </div>
                    </div>

                    <p
                        v-if="eventReport.description"
                        class="mt-3 rounded-xl border border-emerald-100 bg-emerald-50/50 p-3.5 text-[13px] leading-relaxed whitespace-pre-line text-sm-navy"
                    >
                        {{ eventReport.description }}
                    </p>
                </section>

                <!-- Pratinjau dokumen PDF proposal langsung di halaman -->
                <section
                    v-if="proposal.documentAvailable && pdfPreviewUrl"
                    class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <div>
                            <h2
                                class="flex items-center gap-2 text-[15px] font-semibold text-sm-navy"
                            >
                                <FileText class="size-4 text-sm-red" />
                                Pratinjau Dokumen Proposal (PDF)
                            </h2>
                            <p class="mt-0.5 text-xs text-gray-500">
                                Baca langsung isi dokumen proposal tanpa harus
                                mengunduh.
                            </p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <button
                                type="button"
                                class="inline-flex h-8 items-center gap-1.5 rounded-lg border border-gray-200 bg-white px-2.5 text-xs font-medium text-sm-navy transition-colors hover:bg-gray-50"
                                @click="showInlinePdf = !showInlinePdf"
                            >
                                {{
                                    showInlinePdf
                                        ? 'Sembunyikan'
                                        : 'Tampilkan Pratinjau'
                                }}
                            </button>
                            <button
                                type="button"
                                class="inline-flex h-8 items-center gap-1.5 rounded-lg border border-gray-200 bg-white px-2.5 text-xs font-medium text-sm-navy transition-colors hover:bg-gray-50"
                                @click="previewModalOpen = true"
                            >
                                <Maximize2 class="size-3.5" />
                                Layar Penuh
                            </button>
                        </div>
                    </div>

                    <div
                        v-if="showInlinePdf"
                        class="mt-3 overflow-hidden rounded-xl border border-gray-200 bg-gray-100"
                    >
                        <iframe
                            :src="pdfPreviewUrl"
                            :title="`Pratinjau ${proposal.title}`"
                            class="h-[560px] w-full bg-white lg:h-[680px]"
                        />
                    </div>
                </section>

                <section
                    class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                >
                    <h2 class="text-[15px] font-semibold text-sm-navy">
                        Deskripsi Proposal
                    </h2>
                    <p
                        class="mt-2 text-[13px] leading-relaxed whitespace-pre-line text-sm-card/75"
                    >
                        {{ proposal.description || 'Tidak ada deskripsi.' }}
                    </p>
                </section>

                <section
                    class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                >
                    <h2 class="text-[15px] font-semibold text-sm-navy">
                        Informasi Lengkap Acara
                    </h2>
                    <dl
                        class="mt-3 grid gap-3 text-[13px] text-sm-card/80 sm:grid-cols-2"
                    >
                        <div
                            class="rounded-xl border border-gray-100 bg-gray-50/70 p-3"
                        >
                            <dt
                                class="flex items-center gap-1.5 text-[11px] font-semibold tracking-wide text-gray-500 uppercase"
                            >
                                <Tag class="size-3.5 text-gray-400" />
                                Tema Proposal
                            </dt>
                            <dd class="mt-1 font-medium text-sm-navy">
                                {{ proposal.tema || 'Tidak disebutkan' }}
                            </dd>
                        </div>
                        <div
                            class="rounded-xl border border-gray-100 bg-gray-50/70 p-3"
                        >
                            <dt
                                class="flex items-center gap-1.5 text-[11px] font-semibold tracking-wide text-gray-500 uppercase"
                            >
                                <FileText class="size-3.5 text-gray-400" />
                                Kategori &amp; Jenis Kebutuhan
                            </dt>
                            <dd class="mt-1 font-medium text-sm-navy">
                                {{ proposal.kategori || '-' }} ·
                                {{ proposal.needType || '-' }}
                            </dd>
                        </div>
                        <div
                            class="rounded-xl border border-gray-100 bg-gray-50/70 p-3"
                        >
                            <dt
                                class="flex items-center gap-1.5 text-[11px] font-semibold tracking-wide text-gray-500 uppercase"
                            >
                                <MapPin class="size-3.5 text-gray-400" />
                                Lokasi Event
                            </dt>
                            <dd class="mt-1 font-medium text-sm-navy">
                                {{ proposal.location || '-' }}
                            </dd>
                        </div>
                        <div
                            class="rounded-xl border border-gray-100 bg-gray-50/70 p-3"
                        >
                            <dt
                                class="flex items-center gap-1.5 text-[11px] font-semibold tracking-wide text-gray-500 uppercase"
                            >
                                <CalendarDays class="size-3.5 text-gray-400" />
                                Tanggal Pelaksanaan
                            </dt>
                            <dd class="mt-1 font-medium text-sm-navy">
                                {{ formatDate(proposal.startDate) }} –
                                {{ formatDate(proposal.endDate) }}
                            </dd>
                        </div>
                        <div
                            class="rounded-xl border border-gray-100 bg-gray-50/70 p-3 sm:col-span-2"
                        >
                            <dt
                                class="flex items-center gap-1.5 text-[11px] font-semibold tracking-wide text-gray-500 uppercase"
                            >
                                <Target class="size-3.5 text-gray-400" />
                                Target Audiens
                            </dt>
                            <dd
                                class="mt-1 leading-relaxed whitespace-pre-line text-sm-navy"
                            >
                                {{ proposal.targetAudience || '-' }}
                            </dd>
                        </div>
                    </dl>
                </section>

                <section
                    class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                >
                    <h2 class="text-[15px] font-semibold text-sm-navy">
                        Benefit untuk Sponsor
                    </h2>
                    <ul class="mt-3 space-y-1.5 text-[13px] text-sm-card/80">
                        <li
                            v-for="(benefit, i) in benefits"
                            :key="i"
                            class="flex items-start gap-2"
                        >
                            <span
                                class="mt-2 size-1.5 shrink-0 rounded-full bg-sm-red"
                            ></span>
                            <span class="leading-relaxed">{{ benefit }}</span>
                        </li>
                        <li v-if="benefits.length === 0" class="text-gray-400">
                            Tidak disebutkan
                        </li>
                    </ul>
                </section>

                <!-- Rangkaian Acara lengkap (semua isian EO) -->
                <section
                    class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <h2
                            class="flex items-center gap-2 text-[15px] font-semibold text-sm-navy"
                        >
                            <ListChecks class="size-4 text-sm-red" />
                            Rangkaian Acara
                            <span
                                v-if="proposalEvents.length > 0"
                                class="rounded-full bg-gray-100 px-2 py-0.5 text-[11px] font-semibold text-sm-navy"
                            >
                                {{ proposalEvents.length }} acara
                            </span>
                        </h2>
                        <p
                            v-if="
                                proposal.eventsSummary &&
                                proposal.eventsSummary.count > 0
                            "
                            class="text-xs text-gray-500"
                        >
                            Alokasi rangkaian:
                            <strong class="text-sm-navy">{{
                                formatRupiah(proposal.eventsSummary.totalBudget)
                            }}</strong>
                            · Dana umum:
                            <strong class="text-sm-navy">{{
                                formatRupiah(
                                    proposal.eventsSummary.generalBudget,
                                )
                            }}</strong>
                        </p>
                    </div>

                    <div
                        v-if="proposalEvents.length > 0"
                        class="mt-3 space-y-3"
                    >
                        <article
                            v-for="(item, idx) in proposalEvents"
                            :key="item.id"
                            class="rounded-xl border border-gray-200 bg-gray-50/60 p-4"
                        >
                            <div
                                class="flex flex-wrap items-start justify-between gap-2"
                            >
                                <div class="min-w-0">
                                    <div
                                        class="flex flex-wrap items-center gap-2"
                                    >
                                        <span
                                            class="inline-flex size-5 items-center justify-center rounded-full bg-sm-navy text-[10px] font-semibold text-white"
                                        >
                                            {{ idx + 1 }}
                                        </span>
                                        <h3
                                            class="text-sm font-semibold text-sm-navy"
                                        >
                                            {{ item.title }}
                                        </h3>
                                        <span
                                            v-if="item.type"
                                            class="rounded-full border border-gray-200 bg-white px-2 py-0.5 text-[10px] font-medium text-gray-600 capitalize"
                                        >
                                            {{ item.type }}
                                        </span>
                                    </div>
                                </div>
                                <p
                                    v-if="item.budgetNeeded !== null"
                                    class="text-xs font-semibold text-sm-navy"
                                >
                                    {{ formatRupiah(item.budgetNeeded) }}
                                </p>
                            </div>

                            <p
                                v-if="item.description"
                                class="mt-2 text-xs leading-relaxed whitespace-pre-line text-sm-card/80"
                            >
                                {{ item.description }}
                            </p>

                            <div
                                class="mt-2.5 flex flex-wrap gap-x-4 gap-y-1.5 text-[11px] text-gray-600"
                            >
                                <span
                                    v-if="item.startsAt || item.endsAt"
                                    class="inline-flex items-center gap-1"
                                >
                                    <CalendarDays
                                        class="size-3.5 text-gray-400"
                                    />
                                    {{ formatDate(item.startsAt) }}
                                    <template
                                        v-if="
                                            item.endsAt &&
                                            item.endsAt !== item.startsAt
                                        "
                                    >
                                        – {{ formatDate(item.endsAt) }}
                                    </template>
                                </span>
                                <span
                                    v-if="item.location"
                                    class="inline-flex items-center gap-1"
                                >
                                    <MapPin class="size-3.5 text-gray-400" />
                                    {{ item.location }}
                                </span>
                                <span
                                    v-if="item.expectedParticipants !== null"
                                    class="inline-flex items-center gap-1"
                                >
                                    <Users class="size-3.5 text-gray-400" />
                                    Perkiraan
                                    {{
                                        formatNumber(item.expectedParticipants)
                                    }}
                                    peserta
                                </span>
                            </div>

                            <p
                                v-if="item.target"
                                class="mt-2 text-[11px] text-gray-600"
                            >
                                <span class="font-semibold text-sm-navy"
                                    >Target rangkaian:</span
                                >
                                {{ item.target }}
                            </p>
                            <p
                                v-if="item.sponsorBenefits"
                                class="mt-1 text-[11px] text-gray-600"
                            >
                                <span class="font-semibold text-sm-navy"
                                    >Benefit rangkaian:</span
                                >
                                {{ item.sponsorBenefits }}
                            </p>
                        </article>
                    </div>
                    <p v-else class="mt-2 text-xs text-gray-500">
                        Proposal ini berupa satu acara tunggal (tidak dipecah ke
                        rangkaian acara terpisah).
                    </p>
                </section>

                <section
                    v-if="offers.length"
                    class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                >
                    <h2 class="text-[15px] font-semibold text-sm-navy">
                        Riwayat Penawaran
                    </h2>
                    <ul class="mt-3 space-y-2">
                        <li
                            v-for="item in offers"
                            :key="item.id"
                            class="rounded-xl border border-gray-100 p-3"
                        >
                            <div
                                class="flex flex-wrap items-center justify-between gap-2"
                            >
                                <p class="text-[13px] font-medium text-sm-navy">
                                    {{ item.supportType }}
                                    <span v-if="item.amount">
                                        – {{ formatRupiah(item.amount) }}
                                    </span>
                                </p>
                                <span
                                    class="rounded-full border px-2 py-0.5 text-[11px] font-medium"
                                    :class="
                                        offerStatusStyle[item.status] ??
                                        'border-gray-200 bg-gray-50 text-gray-600'
                                    "
                                >
                                    {{ item.statusLabel }}
                                </span>
                            </div>
                            <p
                                v-if="item.message"
                                class="mt-1 text-[11px] text-gray-500"
                            >
                                {{ item.message }}
                            </p>
                            <p
                                v-if="item.events.length > 0"
                                class="mt-1 text-[11px] text-gray-500"
                            >
                                Rangkaian:
                                {{
                                    item.events
                                        .map((event) => event.title)
                                        .join(', ')
                                }}
                            </p>
                            <div
                                class="mt-1 flex flex-wrap items-center gap-1.5 text-[11px] text-gray-500"
                            >
                                <span class="font-semibold text-sm-navy">{{
                                    item.senderName ??
                                    (item.fromSponsor
                                        ? 'Perusahaan Anda'
                                        : (proposal.eoName ??
                                          'Event Organizer'))
                                }}</span>
                                <span
                                    v-if="item.senderRole"
                                    class="text-gray-400"
                                    >({{ item.senderRole }})</span
                                >
                                <span
                                    v-if="item.fromSponsor"
                                    class="rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-medium text-gray-600"
                                    >Anda</span
                                >
                                <span>·</span>
                                <span>{{ formatDate(item.createdAt) }}</span>
                            </div>
                        </li>
                    </ul>
                </section>
            </div>

            <div class="min-w-0 space-y-5">
                <section
                    class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                >
                    <h2
                        class="flex items-center gap-2 text-[15px] font-semibold text-sm-navy"
                    >
                        <Wallet class="size-4" /> Anggaran
                    </h2>
                    <p class="mt-2 text-lg font-semibold text-sm-navy">
                        {{
                            formatRupiahRange(
                                proposal.budgetMin,
                                proposal.budgetMax,
                            )
                        }}
                    </p>
                </section>

                <section
                    class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                >
                    <div class="flex items-center justify-between gap-2">
                        <h2 class="text-[15px] font-semibold text-sm-navy">
                            Status
                        </h2>
                        <span
                            class="rounded-full bg-gray-100 px-2 py-0.5 text-[11px] font-medium text-gray-600"
                        >
                            {{ tracking.stageLabel }}
                        </span>
                    </div>

                    <div v-if="!isFinal" class="mt-3 flex gap-2">
                        <button
                            type="button"
                            class="inline-flex h-9 flex-1 items-center justify-center gap-1.5 rounded-lg bg-emerald-600 text-[13px] font-medium text-white transition-colors hover:bg-emerald-700"
                            @click="respond('accept')"
                        >
                            <Check class="size-4" />
                            Terima
                        </button>
                        <button
                            type="button"
                            class="inline-flex h-9 flex-1 items-center justify-center gap-1.5 rounded-lg border border-gray-200 text-[13px] font-medium text-gray-600 transition-colors hover:bg-gray-50"
                            @click="respond('reject')"
                        >
                            <X class="size-4" />
                            Tolak
                        </button>
                    </div>
                    <p v-else class="mt-2 text-[12px] text-gray-500">
                        Proposal ini sudah selesai diproses.
                    </p>
                </section>

                <!-- Konfirmasi bantuan + bukti penyaluran -->
                <section
                    v-if="support"
                    class="rounded-2xl border border-emerald-200 bg-white p-5 shadow-sm"
                >
                    <h2
                        class="flex items-center gap-2 text-[15px] font-semibold text-sm-navy"
                    >
                        <BadgeCheck class="size-4 text-emerald-600" />
                        Bantuan Dikonfirmasi
                    </h2>
                    <p
                        class="mt-2 rounded-lg bg-emerald-50 px-3 py-2 text-[12px] font-medium text-emerald-800"
                    >
                        {{ support.summary }}
                    </p>
                    <p
                        v-if="support.notes"
                        class="mt-2 text-[11px] leading-relaxed text-gray-500"
                    >
                        {{ support.notes }}
                    </p>
                    <p
                        v-if="support.events.length > 0"
                        class="mt-2 text-[11px] text-emerald-800"
                    >
                        Rangkaian kesepakatan: {{ support.events.join(', ') }}
                    </p>

                    <div
                        v-if="support.proof.available"
                        class="mt-3 rounded-xl border border-gray-200 p-3"
                    >
                        <p
                            class="flex items-center gap-1.5 text-[12px] font-medium text-sm-navy"
                        >
                            <Paperclip class="size-3.5 text-gray-400" />
                            {{ support.proof.label ?? 'Bukti bantuan' }}
                        </p>
                        <p class="mt-0.5 text-[11px] text-gray-500">
                            Diunggah
                            {{ formatDate(support.proof.uploadedAt) }}
                        </p>
                        <button
                            type="button"
                            class="mt-2 inline-flex h-8 items-center gap-1.5 rounded-lg border border-gray-200 px-2.5 text-[11px] font-medium text-sm-navy transition-colors hover:bg-gray-50"
                            @click="openProof"
                        >
                            <Download class="size-3.5" />
                            Lihat Bukti
                        </button>
                    </div>

                    <div class="mt-3 border-t border-gray-100 pt-3">
                        <h3 class="text-[12px] font-semibold text-sm-navy">
                            {{
                                support.proof.available
                                    ? 'Ganti Bukti Bantuan'
                                    : 'Unggah Bukti Bantuan'
                            }}
                        </h3>
                        <p
                            class="mt-0.5 text-[11px] leading-relaxed text-gray-500"
                        >
                            {{
                                support.supportType === 'Dana'
                                    ? 'Unggah bukti transfer dana.'
                                    : support.supportType === 'Barang'
                                      ? 'Unggah berita serah terima barang.'
                                      : 'Unggah bukti bantuan jasa.'
                            }}
                            PDF/JPG/PNG, maks.
                            {{ (proofConfig.max_kb / 1024).toFixed(0) }} MB.
                        </p>

                        <input
                            ref="proofInput"
                            type="file"
                            class="hidden"
                            :accept="proofAccept"
                            @change="onProofChange"
                        />

                        <div class="mt-2 space-y-2">
                            <input
                                v-model="proofLabel"
                                type="text"
                                maxlength="100"
                                class="h-9 w-full rounded-lg border border-gray-200 px-2.5 text-[12px] text-sm-navy"
                                :placeholder="
                                    support.supportType === 'Dana'
                                        ? 'Bukti transfer'
                                        : support.supportType === 'Barang'
                                          ? 'Berita serah terima'
                                          : 'Bukti bantuan jasa'
                                "
                            />
                            <button
                                type="button"
                                class="inline-flex h-9 w-full items-center justify-center gap-1.5 rounded-lg border border-gray-200 bg-white px-3 text-[12px] font-medium text-sm-navy transition-colors hover:bg-gray-50"
                                @click="pickProof"
                            >
                                <Upload class="size-3.5" />
                                {{
                                    proofFile
                                        ? proofFile.name
                                        : 'Pilih File Bukti'
                                }}
                            </button>
                            <p
                                v-if="proofError"
                                class="text-[11px] text-red-600"
                            >
                                {{ proofError }}
                            </p>
                            <button
                                type="button"
                                class="inline-flex h-9 w-full items-center justify-center gap-1.5 rounded-lg bg-emerald-600 text-[12px] font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
                                :disabled="proofUploading"
                                @click="submitProof"
                            >
                                <Upload class="size-3.5" />
                                {{
                                    proofUploading
                                        ? 'Mengunggah...'
                                        : 'Unggah Bukti'
                                }}
                            </button>
                        </div>
                    </div>
                </section>

                <section
                    v-if="!isFinal"
                    class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                >
                    <h2 class="text-[15px] font-semibold text-sm-navy">
                        Ajukan Penawaran
                    </h2>
                    <p
                        v-if="proposal.eoName"
                        class="mt-1 text-xs font-medium text-sm-navy"
                    >
                        Untuk akun: {{ proposal.eoName }}
                    </p>
                    <p class="mt-1 text-[11px] text-gray-500">
                        Ajukan nominal atau bentuk dukungan lain. Status berubah
                        menjadi negosiasi.
                    </p>
                    <div class="mt-3 space-y-2">
                        <label
                            class="block text-[11px] font-medium text-gray-600"
                        >
                            Bentuk dukungan
                            <select
                                v-model="supportType"
                                class="mt-1 h-9 w-full rounded-lg border border-gray-200 px-2 text-[13px] text-sm-navy"
                            >
                                <option
                                    v-for="type in supportTypes"
                                    :key="type"
                                    :value="type"
                                >
                                    {{ type }}
                                </option>
                            </select>
                        </label>
                        <label
                            v-if="supportType === 'Dana'"
                            class="block text-[11px] font-medium text-gray-600"
                        >
                            Nominal (Rp)
                            <input
                                :value="formatRupiahInput(amount)"
                                type="text"
                                inputmode="numeric"
                                class="mt-1 h-9 w-full rounded-lg border border-gray-200 px-2 text-[13px] text-sm-navy"
                                placeholder="Contoh: 25.000.000"
                                @input="
                                    amount = rupiahInputDigits(
                                        ($event.target as HTMLInputElement)
                                            .value,
                                    )
                                "
                            />
                        </label>
                        <label
                            v-else
                            class="block text-[11px] font-medium text-gray-600"
                        >
                            {{
                                supportType === 'Barang'
                                    ? 'Nama barang bantuan'
                                    : 'Bentuk bantuan jasa'
                            }}
                            <input
                                v-model="supportDetail"
                                type="text"
                                maxlength="255"
                                class="mt-1 h-9 w-full rounded-lg border border-gray-200 px-2 text-[13px] text-sm-navy"
                                :placeholder="
                                    supportType === 'Barang'
                                        ? 'Contoh: 50 unit hamper'
                                        : 'Contoh: diskon 20% untuk peserta'
                                "
                            />
                        </label>
                        <p
                            v-if="errors.amount"
                            class="text-[11px] text-red-600"
                        >
                            {{ errors.amount }}
                        </p>
                        <p
                            v-if="errors.detail"
                            class="text-[11px] text-red-600"
                        >
                            {{ errors.detail }}
                        </p>
                        <div v-if="eventOptions.length > 0">
                            <p
                                class="block text-[11px] font-medium text-gray-600"
                            >
                                Rangkaian yang didukung (opsional, bisa lebih
                                dari satu)
                            </p>
                            <div class="mt-2 space-y-1.5">
                                <label
                                    v-for="event in eventOptions"
                                    :key="event.id"
                                    class="flex cursor-pointer items-start gap-2 rounded-lg border px-2 py-1.5 text-[12px]"
                                    :class="
                                        selectedEventIds.includes(event.id)
                                            ? 'border-sm-red bg-red-50 text-sm-red'
                                            : 'border-gray-200 text-sm-card'
                                    "
                                >
                                    <input
                                        v-model="selectedEventIds"
                                        type="checkbox"
                                        :value="event.id"
                                        class="mt-0.5 size-3.5 accent-[#D0021B]"
                                    />
                                    <span>{{ event.title }}</span>
                                </label>
                            </div>
                            <p
                                v-if="errors['event_ids']"
                                class="mt-1 text-[11px] text-red-600"
                            >
                                {{ errors['event_ids'] }}
                            </p>
                        </div>
                        <label
                            class="block text-[11px] font-medium text-gray-600"
                        >
                            Pesan untuk EO (opsional)
                            <textarea
                                v-model="message"
                                rows="3"
                                class="mt-1 w-full rounded-lg border border-gray-200 px-2 py-1.5 text-[13px] text-sm-navy"
                                placeholder="Tulis catatan penawaran"
                            />
                        </label>
                        <p
                            v-if="errors.message"
                            class="text-[11px] text-red-600"
                        >
                            {{ errors.message }}
                        </p>
                        <button
                            type="button"
                            class="h-9 w-full rounded-lg bg-sm-red text-[13px] font-medium text-white transition-colors hover:bg-sm-red-dark disabled:cursor-not-allowed disabled:opacity-60"
                            :disabled="submitting"
                            @click="sendOffer"
                        >
                            {{ submitting ? 'Mengirim…' : 'Kirim Penawaran' }}
                        </button>
                    </div>
                </section>
            </div>
        </div>

        <!-- Modal Pratinjau PDF Layar Penuh -->
        <Dialog v-model:open="previewModalOpen">
            <DialogContent
                class="flex h-[90vh] w-[calc(100%-1.5rem)] max-w-5xl flex-col gap-3 overflow-hidden p-4 sm:max-w-5xl sm:p-5"
            >
                <DialogHeader class="shrink-0 pr-8">
                    <DialogTitle class="truncate text-base text-sm-navy">
                        {{ proposal.title }}
                    </DialogTitle>
                    <DialogDescription class="text-xs text-gray-500">
                        Pratinjau dokumen proposal dari
                        {{ proposal.eoName ?? 'Event Organizer' }}
                    </DialogDescription>
                </DialogHeader>

                <div
                    v-if="pdfPreviewUrl"
                    class="min-h-0 flex-1 overflow-hidden rounded-xl border border-gray-200 bg-gray-100"
                >
                    <iframe
                        :src="pdfPreviewUrl"
                        :title="`Pratinjau penuh ${proposal.title}`"
                        class="h-full w-full bg-white"
                    />
                </div>

                <div class="flex shrink-0 flex-wrap justify-end gap-2">
                    <a
                        v-if="pdfPreviewUrl"
                        :href="pdfPreviewUrl"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-gray-200 bg-white px-3 text-xs font-semibold text-sm-navy hover:bg-gray-50"
                    >
                        <ExternalLink class="size-3.5" />
                        Buka di Tab Baru
                    </a>
                    <button
                        type="button"
                        class="inline-flex h-9 items-center gap-1.5 rounded-lg bg-sm-red px-3.5 text-xs font-semibold text-white hover:bg-sm-red-dark"
                        @click="download"
                    >
                        <Download class="size-3.5" />
                        Unduh PDF
                    </button>
                </div>
            </DialogContent>
        </Dialog>

        <!-- Modal Pratinjau Laporan Pertanggungjawaban EO -->
        <Dialog v-model:open="reportModalOpen">
            <DialogContent
                class="flex h-[90vh] w-[calc(100%-1.5rem)] max-w-5xl flex-col gap-3 overflow-hidden p-4 sm:max-w-5xl sm:p-5"
            >
                <DialogHeader class="shrink-0 pr-8">
                    <DialogTitle class="truncate text-base text-sm-navy">
                        Laporan Pertanggungjawaban: {{ proposal.title }}
                    </DialogTitle>
                    <DialogDescription class="text-xs text-gray-500">
                        {{
                            eventReport?.fileName ??
                            'Dokumen laporan pertanggungjawaban event (PDF)'
                        }}
                    </DialogDescription>
                </DialogHeader>

                <div
                    v-if="eventReport?.description"
                    class="shrink-0 rounded-xl border border-emerald-100 bg-emerald-50/60 px-3.5 py-2.5 text-xs leading-relaxed text-emerald-950/85"
                >
                    {{ eventReport.description }}
                </div>

                <div
                    v-if="eventReport?.previewUrl"
                    class="min-h-0 flex-1 overflow-hidden rounded-xl border border-gray-200 bg-gray-100"
                >
                    <iframe
                        :src="eventReport.previewUrl"
                        :title="`Pratinjau laporan ${proposal.title}`"
                        class="h-full w-full bg-white"
                    />
                </div>

                <div class="flex shrink-0 flex-wrap justify-end gap-2">
                    <a
                        v-if="eventReport?.previewUrl"
                        :href="eventReport.previewUrl"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-gray-200 bg-white px-3 text-xs font-semibold text-sm-navy hover:bg-gray-50"
                    >
                        <ExternalLink class="size-3.5" />
                        Buka di Tab Baru
                    </a>
                    <a
                        v-if="eventReport?.downloadUrl"
                        :href="eventReport.downloadUrl"
                        class="inline-flex h-9 items-center gap-1.5 rounded-lg bg-sm-red px-3.5 text-xs font-semibold text-white hover:bg-sm-red-dark"
                    >
                        <Download class="size-3.5" />
                        Unduh Laporan PDF
                    </a>
                </div>
            </DialogContent>
        </Dialog>
    </PageShell>
</template>
