<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    BadgeCheck,
    Building2,
    CalendarDays,
    CheckCircle2,
    CircleAlert,
    ClipboardCheck,
    Download,
    ExternalLink,
    Eye,
    FileText,
    Handshake,
    MapPin,
    MessageSquareMore,
    Send,
    Star,
    Users,
} from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/layout/PageHeader.vue';
import PageShell from '@/components/layout/PageShell.vue';
import StatSummaryCards, {
    type StatSummaryCardItem,
} from '@/components/layout/StatSummaryCards.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

type CollaborationReport = {
    description: string | null;
    goal_achieved: boolean | null;
    submitted_at: string | null;
    file_name: string | null;
    preview_url: string | null;
    download_url: string | null;
};

type FeedbackItem = {
    id: number;
    message: string;
    created_at: string | null;
    author_name: string;
    author_role: string;
    is_self: boolean;
};

type CollaborationItem = {
    id: number;
    proposal_id: number;
    title: string;
    category: string | null;
    location: string | null;
    period: string;
    owner_name: string;
    stage: string;
    stage_label: string;
    counterpart_id: number;
    counterpart_name: string;
    counterpart_avatar: string | null;
    counterpart_url: string;
    campaign_title: string | null;
    amount: number | null;
    amount_label: string;
    support_type: string | null;
    agreed_at: string | null;
    report: CollaborationReport | null;
    feedbacks: FeedbackItem[];
    can_submit_report: boolean;
    can_feedback: boolean;
    can_review: boolean;
    reviewed: boolean;
    detail_url: string;
};

type CollaborationGroup = {
    proposal_id: number;
    title: string;
    category: string | null;
    location: string | null;
    period: string;
    owner_name: string;
    stage: string;
    report: CollaborationReport | null;
    can_submit_report: boolean;
    report_tracking_id: number;
    collaborations: CollaborationItem[];
    partner_count: number;
    completed_count: number;
};

type Stats = {
    total: number;
    active: number;
    completed: number;
    partners: number;
    total_value_label: string;
};

const props = defineProps<{
    role: 'eo' | 'company';
    groups: CollaborationGroup[];
    stats: Stats;
    reportConfig: { max_kb: number; max_mb: number; extensions: string[] };
    /** Proposal yang dialog laporannya harus langsung dibuka. */
    openReport: number | null;
}>();

type Filter = 'all' | 'active' | 'completed';
const activeFilter = ref<Filter>('all');
const reportOpen = ref(false);
const reportPreviewOpen = ref(false);
const previewGroup = ref<CollaborationGroup | null>(null);
const reviewOpen = ref(false);
const activeItem = ref<CollaborationItem | null>(null);
const activeGroup = ref<CollaborationGroup | null>(null);
const feedbackDrafts = ref<Record<number, string>>({});
const feedbackProcessing = ref<Record<number, boolean>>({});

const reportForm = useForm({
    description: '',
    report_file: null as File | null,
});

const reviewForm = useForm({
    rating: 5,
    comment: '',
});

const isCompany = computed(() => props.role === 'company');

const tabs = computed(() => [
    { key: 'all' as Filter, label: 'Semua', count: props.stats.total },
    { key: 'active' as Filter, label: 'Berjalan', count: props.stats.active },
    {
        key: 'completed' as Filter,
        label: 'Selesai',
        count: props.stats.completed,
    },
]);

const filteredGroups = computed(() => {
    if (activeFilter.value === 'active') {
        return props.groups.filter((g) =>
            g.collaborations.some((c) =>
                ['deal', 'waiting_report'].includes(c.stage),
            ),
        );
    }
    if (activeFilter.value === 'completed') {
        return props.groups.filter((g) =>
            g.collaborations.every((c) => c.stage === 'done'),
        );
    }
    return props.groups;
});

const statCards = computed<StatSummaryCardItem[]>(() => [
    {
        key: 'active',
        label: 'Kolaborasi berjalan',
        value: props.stats.active,
        icon: 'handshake',
        tone: 'blue',
        hint: 'Kesepakatan yang masih diproses',
        windowLabel: 'Total keseluruhan',
    },
    {
        key: 'completed',
        label: 'Kolaborasi selesai',
        value: props.stats.completed,
        icon: 'check',
        tone: 'emerald',
        hint: 'Sudah memiliki laporan event',
        windowLabel: 'Total keseluruhan',
    },
    {
        key: 'partners',
        label: 'Mitra',
        value: props.stats.partners,
        icon: 'users',
        tone: 'purple',
        hint: isCompany.value ? 'Event Organizer' : 'Perusahaan sponsor',
        windowLabel: 'Total keseluruhan',
    },
]);

const stageTone: Record<string, string> = {
    deal: 'border-blue-200 bg-blue-50 text-blue-700',
    waiting_report: 'border-amber-200 bg-amber-50 text-amber-700',
    done: 'border-emerald-200 bg-emerald-50 text-emerald-700',
};

function formatDate(value: string | null): string {
    if (!value) return '-';
    return new Date(value).toLocaleDateString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    });
}

function openReport(group: CollaborationGroup): void {
    activeGroup.value = group;
    reportForm.reset();
    reportForm.clearErrors();
    reportOpen.value = true;
}

function openReportPreview(group: CollaborationGroup): void {
    if (!group.report?.preview_url) {
        return;
    }

    previewGroup.value = group;
    reportPreviewOpen.value = true;
}

function closeReportPreview(open: boolean): void {
    reportPreviewOpen.value = open;

    if (!open) {
        previewGroup.value = null;
    }
}

// Diarahkan dari halaman Proposal Saya saat event sudah selesai: langsung
// buka dialog laporan untuk proposal tersebut bila masih bisa dilaporkan.
onMounted(() => {
    if (!props.openReport) {
        return;
    }

    const group = props.groups.find(
        (item) =>
            item.proposal_id === props.openReport && item.can_submit_report,
    );

    if (group) {
        openReport(group);
    }
});

function closeReport(open: boolean): void {
    reportOpen.value = open;
    if (!open) {
        activeGroup.value = null;
        reportForm.reset();
    }
}

function onReportFileChange(event: Event): void {
    const file = (event.target as HTMLInputElement).files?.[0] ?? null;
    reportForm.report_file = file;
}

function submitReport(): void {
    if (!activeGroup.value) return;
    reportForm.post(
        `/collaborations/${activeGroup.value.report_tracking_id}/report`,
        {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => closeReport(false),
        },
    );
}

function openReview(item: CollaborationItem): void {
    activeItem.value = item;
    reviewForm.reset();
    reviewForm.clearErrors();
    reviewForm.rating = 5;
    reviewOpen.value = true;
}

function closeReview(open: boolean): void {
    reviewOpen.value = open;
    if (!open) {
        activeItem.value = null;
        reviewForm.reset();
    }
}

function submitReview(): void {
    if (!activeItem.value) return;
    reviewForm.post(`/collaborations/${activeItem.value.id}/review`, {
        preserveScroll: true,
        onSuccess: () => closeReview(false),
    });
}

function submitFeedback(item: CollaborationItem): void {
    const message = (feedbackDrafts.value[item.id] ?? '').trim();
    if (!message || feedbackProcessing.value[item.id]) return;
    feedbackProcessing.value[item.id] = true;
    router.post(
        `/collaborations/${item.id}/feedback`,
        { message },
        {
            preserveScroll: true,
            onFinish: () => {
                feedbackProcessing.value[item.id] = false;
            },
            onSuccess: () => {
                feedbackDrafts.value[item.id] = '';
            },
        },
    );
}
</script>

<template>
    <Head title="Riwayat Kolaborasi" />

    <PageShell>
        <PageHeader
            title="Riwayat Kolaborasi"
            :description="
                isCompany
                    ? 'Kerja sama yang sudah disepakati, dikelompokkan per event. Kirim masukan, pantau laporan, dan beri ulasan.'
                    : 'Kerja sama per event/proposal. Unggah laporan pertanggungjawaban PDF, terima masukan, dan beri ulasan.'
            "
        >
            <template #actions>
                <Link
                    :href="isCompany ? '/sponsor/proposals' : '/proposals'"
                    class="inline-flex h-10 items-center justify-center gap-2 rounded-lg bg-sm-red px-4 text-xs font-semibold text-white transition-colors hover:bg-sm-red-dark"
                >
                    <FileText class="h-4 w-4" />
                    {{ isCompany ? 'Proposal Masuk' : 'Proposal Saya' }}
                </Link>
            </template>
        </PageHeader>

        <div class="mt-6">
            <StatSummaryCards
                :cards="statCards"
                aria-label="Statistik riwayat kolaborasi"
            />
        </div>

        <div class="mt-6 flex flex-wrap gap-2">
            <button
                v-for="tab in tabs"
                :key="tab.key"
                type="button"
                class="inline-flex items-center gap-2 rounded-full border px-4 py-2 text-xs font-semibold transition-colors"
                :class="
                    activeFilter === tab.key
                        ? 'border-sm-red bg-sm-red text-white'
                        : 'border-gray-200 bg-white text-sm-navy hover:border-gray-300'
                "
                @click="activeFilter = tab.key"
            >
                {{ tab.label }}
                <span
                    class="rounded-full px-1.5 py-0.5 text-[10px]"
                    :class="
                        activeFilter === tab.key
                            ? 'bg-white/20 text-white'
                            : 'bg-gray-100 text-sm-card/70'
                    "
                    >{{ tab.count }}</span
                >
            </button>
        </div>

        <div
            v-if="filteredGroups.length === 0"
            class="mt-5 rounded-2xl border border-dashed border-gray-300 bg-gray-50 p-10 text-center"
        >
            <span
                class="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-red-50 text-sm-red"
                ><Handshake class="h-7 w-7"
            /></span>
            <h2 class="mt-4 text-lg font-semibold text-sm-navy">
                Belum ada kolaborasi
            </h2>
            <p
                class="mx-auto mt-2 max-w-md text-sm leading-relaxed text-sm-card/70"
            >
                Kolaborasi muncul di sini setelah penawaran disetujui.
            </p>
        </div>

        <div v-else class="mt-5 space-y-5">
            <article
                v-for="group in filteredGroups"
                :key="group.proposal_id"
                class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
            >
                <div
                    class="flex flex-col gap-4 border-b border-gray-100 pb-4 lg:flex-row lg:items-start lg:justify-between"
                >
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 class="text-lg font-semibold text-sm-navy">
                                {{ group.title }}
                            </h2>
                            <span
                                class="rounded-full border px-2.5 py-0.5 text-[10px] font-semibold"
                                :class="
                                    stageTone[group.stage] ??
                                    'border-gray-200 bg-gray-50 text-gray-600'
                                "
                            >
                                {{
                                    group.stage === 'done'
                                        ? 'Selesai'
                                        : group.stage === 'waiting_report'
                                          ? 'Menunggu laporan'
                                          : 'Berjalan'
                                }}
                            </span>
                        </div>
                        <p class="mt-1 text-xs text-sm-card/65">
                            Event berdasarkan proposal · {{ group.owner_name }}
                        </p>
                        <div
                            class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-[11px] text-sm-card/65"
                        >
                            <span
                                v-if="group.category"
                                class="flex items-center gap-1"
                                ><Building2 class="h-3.5 w-3.5" />{{
                                    group.category
                                }}</span
                            >
                            <span class="flex items-center gap-1"
                                ><CalendarDays class="h-3.5 w-3.5" />{{
                                    group.period
                                }}</span
                            >
                            <span
                                v-if="group.location"
                                class="flex items-center gap-1"
                                ><MapPin class="h-3.5 w-3.5" />{{
                                    group.location
                                }}</span
                            >
                            <span class="flex items-center gap-1"
                                ><Users class="h-3.5 w-3.5" />{{
                                    group.partner_count
                                }}
                                mitra</span
                            >
                        </div>
                    </div>

                    <div class="flex flex-wrap gap-2">
                        <button
                            v-if="!isCompany && group.can_submit_report"
                            type="button"
                            class="inline-flex h-10 items-center justify-center gap-2 rounded-lg bg-sm-navy px-4 text-xs font-semibold text-white transition-colors hover:bg-sm-card"
                            @click="openReport(group)"
                        >
                            <ClipboardCheck class="h-4 w-4" />
                            Unggah Laporan PDF
                        </button>
                        <button
                            v-if="group.report?.preview_url"
                            type="button"
                            class="inline-flex h-10 items-center justify-center gap-2 rounded-lg bg-emerald-600 px-4 text-xs font-semibold text-white transition-colors hover:bg-emerald-700"
                            @click="openReportPreview(group)"
                        >
                            <Eye class="h-4 w-4" />
                            Lihat Laporan
                        </button>
                        <a
                            v-if="group.report?.download_url"
                            :href="group.report.download_url"
                            class="inline-flex h-10 items-center justify-center gap-2 rounded-lg border border-gray-200 bg-white px-4 text-xs font-semibold text-sm-navy transition-colors hover:bg-gray-50"
                        >
                            <Download class="h-4 w-4" />
                            Unduh Laporan
                        </a>
                    </div>
                </div>

                <div
                    v-if="group.report"
                    class="mt-4 rounded-xl border border-emerald-100 bg-emerald-50/60 p-4"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <p
                            class="flex items-center gap-1.5 text-[11px] font-semibold text-emerald-800"
                        >
                            <BadgeCheck class="h-4 w-4" /> Laporan
                            pertanggungjawaban event
                        </p>
                        <p class="text-[10px] text-emerald-700/70">
                            {{ formatDate(group.report.submitted_at) }}
                        </p>
                    </div>
                    <p class="mt-2 text-xs leading-relaxed text-emerald-900/80">
                        {{ group.report.description }}
                    </p>
                    <p
                        v-if="group.report.file_name"
                        class="mt-2 text-[11px] text-emerald-700"
                    >
                        File: {{ group.report.file_name }}
                    </p>
                </div>

                <div class="mt-4 space-y-4">
                    <div
                        v-for="item in group.collaborations"
                        :key="item.id"
                        class="rounded-xl border border-gray-200 p-4"
                    >
                        <div
                            class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"
                        >
                            <div class="flex min-w-0 items-start gap-3">
                                <span
                                    class="flex h-10 w-10 shrink-0 items-center justify-center overflow-hidden rounded-full bg-sm-navy text-sm font-semibold text-white"
                                >
                                    <img
                                        v-if="item.counterpart_avatar"
                                        :src="item.counterpart_avatar"
                                        :alt="item.counterpart_name"
                                        class="h-full w-full object-cover"
                                    />
                                    <template v-else>{{
                                        item.counterpart_name
                                            .charAt(0)
                                            .toUpperCase()
                                    }}</template>
                                </span>
                                <div class="min-w-0">
                                    <div
                                        class="flex flex-wrap items-center gap-2"
                                    >
                                        <Link
                                            :href="item.counterpart_url"
                                            class="truncate text-sm font-semibold text-sm-navy hover:underline"
                                            >{{ item.counterpart_name }}</Link
                                        >
                                        <span
                                            class="rounded-full border px-2.5 py-0.5 text-[10px] font-semibold"
                                            :class="
                                                stageTone[item.stage] ??
                                                'border-gray-200 bg-gray-50 text-gray-600'
                                            "
                                            >{{ item.stage_label }}</span
                                        >
                                    </div>
                                    <p class="mt-1 text-[11px] text-sm-card/60">
                                        {{
                                            item.support_type ??
                                            'Dukungan sponsorship'
                                        }}
                                        · {{ item.amount_label }}
                                    </p>
                                </div>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <Link
                                    :href="item.detail_url"
                                    class="inline-flex h-9 items-center justify-center rounded-lg border border-gray-200 bg-white px-3 text-xs font-semibold text-sm-navy hover:bg-gray-50"
                                    >Detail</Link
                                >
                                <button
                                    v-if="item.can_review"
                                    type="button"
                                    class="inline-flex h-9 items-center justify-center gap-1.5 rounded-lg bg-sm-red px-3 text-xs font-semibold text-white hover:bg-sm-red-dark"
                                    @click="openReview(item)"
                                >
                                    <Star class="h-3.5 w-3.5" /> Beri Ulasan
                                </button>
                                <span
                                    v-else-if="item.reviewed"
                                    class="inline-flex items-center gap-1.5 text-[11px] font-medium text-emerald-600"
                                    ><CheckCircle2 class="h-3.5 w-3.5" />Ulasan
                                    dikirim</span
                                >
                            </div>
                        </div>

                        <div class="mt-4 rounded-xl bg-gray-50 p-3">
                            <p
                                class="flex items-center gap-1.5 text-[11px] font-semibold text-sm-navy"
                            >
                                <MessageSquareMore class="h-4 w-4" /> Masukan &
                                kritik
                            </p>
                            <div class="mt-3 space-y-2">
                                <div
                                    v-for="fb in item.feedbacks"
                                    :key="fb.id"
                                    class="rounded-lg border border-gray-200 bg-white px-3 py-2"
                                >
                                    <div
                                        class="flex flex-wrap items-center gap-2 text-[10px] text-gray-500"
                                    >
                                        <span
                                            class="font-semibold text-sm-navy"
                                            >{{ fb.author_name }}</span
                                        >
                                        <span>{{ fb.author_role }}</span>
                                        <span>{{
                                            formatDate(fb.created_at)
                                        }}</span>
                                        <span
                                            v-if="fb.is_self"
                                            class="rounded bg-gray-100 px-1.5 py-0.5 text-gray-600"
                                            >Anda</span
                                        >
                                    </div>
                                    <p
                                        class="mt-1 text-xs leading-relaxed text-sm-card/80"
                                    >
                                        {{ fb.message }}
                                    </p>
                                </div>
                                <p
                                    v-if="item.feedbacks.length === 0"
                                    class="text-[11px] text-gray-500"
                                >
                                    Belum ada masukan. Gunakan kolom ini untuk
                                    komunikasi pertanggungjawaban kerja sama.
                                </p>
                            </div>

                            <div
                                v-if="item.can_feedback"
                                class="mt-3 flex flex-col gap-2 sm:flex-row"
                            >
                                <textarea
                                    v-model="feedbackDrafts[item.id]"
                                    rows="2"
                                    maxlength="2000"
                                    class="min-h-[44px] flex-1 resize-y rounded-lg border border-gray-300 bg-white px-3 py-2 text-xs text-sm-navy outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                                    :placeholder="
                                        isCompany
                                            ? 'Tulis masukan/kritik untuk Event Organizer...'
                                            : 'Tulis masukan/kritik untuk perusahaan...'
                                    "
                                ></textarea>
                                <button
                                    type="button"
                                    class="inline-flex h-10 shrink-0 items-center justify-center gap-1.5 rounded-lg bg-sm-navy px-3 text-xs font-semibold text-white hover:bg-sm-card disabled:opacity-60"
                                    :disabled="
                                        feedbackProcessing[item.id] ||
                                        !(feedbackDrafts[item.id] ?? '').trim()
                                    "
                                    @click="submitFeedback(item)"
                                >
                                    <Send class="h-3.5 w-3.5" /> Kirim
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </article>
        </div>

        <Dialog :open="reportOpen" @update:open="closeReport">
            <DialogContent
                class="max-h-[90vh] w-[calc(100%-1.5rem)] overflow-y-auto p-5 sm:max-w-lg sm:p-6"
            >
                <DialogHeader>
                    <DialogTitle class="text-lg font-semibold text-sm-navy"
                        >Laporan Pertanggungjawaban Event</DialogTitle
                    >
                    <DialogDescription class="text-xs text-sm-card/70"
                        >{{ activeGroup?.title }} · laporan PDF akan diterapkan
                        ke semua kolaborasi pada event ini.</DialogDescription
                    >
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="submitReport">
                    <div
                        v-if="Object.keys(reportForm.errors).length > 0"
                        class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-[12px] text-red-700"
                    >
                        <p class="flex items-center gap-1.5 font-semibold">
                            <CircleAlert class="h-4 w-4 shrink-0" />Laporan
                            belum bisa dikirim
                        </p>
                        <ul class="mt-1 list-disc space-y-0.5 pl-5">
                            <li
                                v-for="(message, field) in reportForm.errors"
                                :key="field"
                            >
                                {{ message }}
                            </li>
                        </ul>
                    </div>
                    <div>
                        <label
                            for="report-description"
                            class="mb-1 block text-xs font-semibold text-sm-navy"
                            >Ringkasan realisasi event
                            <span class="text-sm-red">*</span></label
                        >
                        <textarea
                            id="report-description"
                            v-model="reportForm.description"
                            rows="5"
                            maxlength="5000"
                            class="w-full resize-y rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-sm-navy outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                            placeholder="Jelaskan pelaksanaan event, jumlah peserta, dan manfaat yang diterima sponsor."
                        ></textarea>
                        <InputError
                            :message="reportForm.errors.description"
                            class="mt-1"
                        />
                    </div>
                    <div>
                        <label
                            for="report-file"
                            class="mb-1 block text-xs font-semibold text-sm-navy"
                            >File laporan (PDF)
                            <span class="text-sm-red">*</span></label
                        >
                        <input
                            id="report-file"
                            type="file"
                            accept="application/pdf,.pdf"
                            class="block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-sm-navy file:mr-3 file:rounded-md file:border-0 file:bg-sm-navy file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-white"
                            @change="onReportFileChange"
                        />
                        <p class="mt-1 text-[11px] text-gray-500">
                            Maksimal {{ reportConfig.max_mb }} MB, format PDF.
                        </p>
                        <InputError
                            :message="reportForm.errors.report_file"
                            class="mt-1"
                        />
                    </div>
                    <DialogFooter class="gap-2">
                        <button
                            type="button"
                            class="inline-flex h-10 items-center justify-center rounded-lg border border-gray-200 bg-white px-4 text-xs font-semibold text-sm-navy hover:bg-gray-50"
                            @click="closeReport(false)"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            :disabled="reportForm.processing"
                            class="inline-flex h-10 items-center justify-center gap-2 rounded-lg bg-sm-red px-4 text-xs font-semibold text-white hover:bg-sm-red-dark disabled:opacity-60"
                        >
                            <ClipboardCheck class="h-4 w-4" />
                            {{
                                reportForm.processing
                                    ? 'Mengirim...'
                                    : 'Kirim Laporan'
                            }}
                        </button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog :open="reviewOpen" @update:open="closeReview">
            <DialogContent
                class="max-h-[90vh] w-[calc(100%-1.5rem)] overflow-y-auto p-5 sm:max-w-lg sm:p-6"
            >
                <DialogHeader>
                    <DialogTitle class="text-lg font-semibold text-sm-navy"
                        >Beri Ulasan</DialogTitle
                    >
                    <DialogDescription class="text-xs text-sm-card/70"
                        >Bagaimana pengalaman bekerja sama dengan
                        {{ activeItem?.counterpart_name }}?</DialogDescription
                    >
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="submitReview">
                    <div>
                        <p class="mb-2 text-xs font-semibold text-sm-navy">
                            Rating <span class="text-sm-red">*</span>
                        </p>
                        <div class="flex items-center gap-1.5">
                            <button
                                v-for="value in 5"
                                :key="value"
                                type="button"
                                class="rounded-lg p-1 transition-transform hover:scale-110"
                                :aria-label="`Beri ${value} bintang`"
                                @click="reviewForm.rating = value"
                            >
                                <Star
                                    class="h-7 w-7"
                                    :class="
                                        value <= reviewForm.rating
                                            ? 'fill-amber-400 text-amber-400'
                                            : 'text-gray-300'
                                    "
                                />
                            </button>
                            <span
                                class="ml-1 text-sm font-semibold text-sm-navy"
                                >{{ reviewForm.rating }}/5</span
                            >
                        </div>
                        <InputError
                            :message="reviewForm.errors.rating"
                            class="mt-1"
                        />
                    </div>
                    <div>
                        <label
                            for="review-comment"
                            class="mb-1 block text-xs font-semibold text-sm-navy"
                            >Ulasan (opsional)</label
                        >
                        <textarea
                            id="review-comment"
                            v-model="reviewForm.comment"
                            rows="4"
                            maxlength="1000"
                            class="w-full resize-y rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-sm-navy outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                            placeholder="Ceritakan pengalaman kolaborasi."
                        ></textarea>
                        <InputError
                            :message="reviewForm.errors.comment"
                            class="mt-1"
                        />
                    </div>
                    <DialogFooter class="gap-2">
                        <button
                            type="button"
                            class="inline-flex h-10 items-center justify-center rounded-lg border border-gray-200 bg-white px-4 text-xs font-semibold text-sm-navy hover:bg-gray-50"
                            @click="closeReview(false)"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            :disabled="reviewForm.processing"
                            class="inline-flex h-10 items-center justify-center gap-2 rounded-lg bg-sm-red px-4 text-xs font-semibold text-white hover:bg-sm-red-dark disabled:opacity-60"
                        >
                            <Star class="h-4 w-4" />
                            {{
                                reviewForm.processing
                                    ? 'Mengirim...'
                                    : 'Kirim Ulasan'
                            }}
                        </button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <!-- Modal Pratinjau Laporan Pertanggungjawaban (PDF) -->
        <Dialog :open="reportPreviewOpen" @update:open="closeReportPreview">
            <DialogContent
                class="flex h-[90vh] w-[calc(100%-1.5rem)] max-w-5xl flex-col gap-3 overflow-hidden p-4 sm:max-w-5xl sm:p-5"
            >
                <DialogHeader class="shrink-0 pr-8">
                    <DialogTitle class="truncate text-base text-sm-navy">
                        Laporan Pertanggungjawaban:
                        {{ previewGroup?.title ?? 'Event' }}
                    </DialogTitle>
                    <DialogDescription class="text-xs text-gray-500">
                        {{
                            previewGroup?.report?.file_name ??
                            'Dokumen laporan pertanggungjawaban event (PDF)'
                        }}
                    </DialogDescription>
                </DialogHeader>

                <div
                    v-if="previewGroup?.report?.description"
                    class="shrink-0 rounded-xl border border-emerald-100 bg-emerald-50/60 px-3.5 py-2.5 text-xs leading-relaxed text-emerald-950/85"
                >
                    {{ previewGroup.report.description }}
                </div>

                <div
                    v-if="previewGroup?.report?.preview_url"
                    class="min-h-0 flex-1 overflow-hidden rounded-xl border border-gray-200 bg-gray-100"
                >
                    <iframe
                        :src="previewGroup.report.preview_url"
                        :title="`Pratinjau laporan ${previewGroup.title}`"
                        class="h-full w-full bg-white"
                    />
                </div>

                <div class="flex shrink-0 flex-wrap justify-end gap-2">
                    <a
                        v-if="previewGroup?.report?.preview_url"
                        :href="previewGroup.report.preview_url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-gray-200 bg-white px-3 text-xs font-semibold text-sm-navy hover:bg-gray-50"
                    >
                        <ExternalLink class="size-3.5" />
                        Buka di Tab Baru
                    </a>
                    <a
                        v-if="previewGroup?.report?.download_url"
                        :href="previewGroup.report.download_url"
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
