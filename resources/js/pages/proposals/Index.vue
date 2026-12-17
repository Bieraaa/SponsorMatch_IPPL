<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import ProposalCreateDialog from '@/components/proposals/ProposalCreateDialog.vue';
import ProposalDetailPanel from '@/components/proposals/ProposalDetailPanel.vue';
import ProposalFollowUpPanel from '@/components/proposals/ProposalFollowUpPanel.vue';
import ProposalStatsCards from '@/components/proposals/ProposalStatsCards.vue';
import ProposalTable from '@/components/proposals/ProposalTable.vue';
import ProposalTrendChart from '@/components/proposals/ProposalTrendChart.vue';
import { formatTokenReset, type TokenUsage } from '@/lib/subscription';
import { index as proposalsIndex } from '@/routes/proposals';
import type {
    ProposalChartOption,
    ProposalDetail,
    ProposalFilters,
    ProposalKategori,
    ProposalPagination,
    ProposalPeriod,
    ProposalStat,
    ProposalStatusCounts,
    ProposalTrend,
    FollowUpPayload,
} from '@/types/proposal';

/**
 * Halaman "Proposal Saya" (Event Organizer).
 *
 * Semua angka di halaman ini berasal dari database melalui
 * ProposalController + ProposalService — tidak ada data dummy di sini.
 *
 * Interaksi memakai partial reload Inertia supaya:
 *  - memilih baris  → hanya `selectedProposal` yang diambil ulang,
 *  - ganti periode  → hanya `chart`, `stats`, dan `filters`,
 *  - cari/filter/tab/pagination → full visit dengan query string.
 */
const props = defineProps<{
    stats: ProposalStat[];
    chart: ProposalTrend;
    chartProposals: ProposalChartOption[];
    followUps: FollowUpPayload;
    proposals: ProposalPagination;
    selectedProposal: ProposalDetail | null;
    statusCounts: ProposalStatusCounts;
    kategori: ProposalKategori[];
    filters: ProposalFilters;
    pdfConfig: {
        max_kb: number;
        max_mb: number;
    };
    usage: TokenUsage;
}>();

const resetLabel = computed(() => formatTokenReset(props.usage.resets_at));

/** Dialog tambah / edit draft proposal. */
const createOpen = ref(false);
const editingProposal = ref<ProposalDetail | null>(null);
const pendingEditId = ref<number | null>(null);

function openCreateDialog(): void {
    editingProposal.value = null;
    createOpen.value = true;
}

function openEditFromDetail(detail: ProposalDetail): void {
    if (!detail.actions.canEdit) {
        return;
    }

    detailOpen.value = false;
    editingProposal.value = detail;
    createOpen.value = true;
}

function editFromTable(id: number): void {
    if (
        props.selectedProposal?.id === id &&
        props.selectedProposal.actions.canEdit
    ) {
        editingProposal.value = props.selectedProposal;
        createOpen.value = true;
        return;
    }

    pendingEditId.value = id;

    router.get(
        proposalsIndex().url,
        { ...query.value, selected: id },
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['selectedProposal'],
            onSuccess: () => {
                if (
                    props.selectedProposal?.id === id &&
                    props.selectedProposal.actions.canEdit
                ) {
                    editingProposal.value = props.selectedProposal;
                    createOpen.value = true;
                }
            },
            onFinish: () => {
                pendingEditId.value = null;
            },
        },
    );
}

onMounted(() => {
    if (new URLSearchParams(window.location.search).has('buat')) {
        createOpen.value = true;

        // Bersihkan ?buat=1 dari URL tanpa merusak state Inertia.
        window.history.replaceState(
            window.history.state,
            '',
            window.location.pathname,
        );
    }
});

/** Indikator loading untuk partial reload (bukan full page visit). */
const loading = ref(false);

const removeStart = router.on('start', () => {
    loading.value = true;
});

const removeFinish = router.on('finish', () => {
    loading.value = false;
});

onBeforeUnmount(() => {
    removeStart();
    removeFinish();
});

/** Buang parameter kosong supaya URL tetap bersih (?selected=4 saja). */
function cleanParams(
    params: Record<string, string | number | null | undefined>,
): Record<string, string | number> {
    return Object.fromEntries(
        Object.entries(params).filter(
            ([, value]) =>
                value !== null && value !== undefined && value !== '',
        ),
    ) as Record<string, string | number>;
}

/** Query string aktif — dipakai ulang di semua navigasi halaman ini. */
const query = computed(() =>
    cleanParams({
        search: props.filters.search,
        status:
            props.filters.status === 'all' ? undefined : props.filters.status,
        periode: props.filters.periode,
        per_page: props.filters.perPage,
        kategori: props.filters.kategori ?? undefined,
        chart_proposal: props.filters.chartProposal ?? undefined,
    }),
);

/** Status popup detail proposal + loading skeleton + pengembalian fokus. */
const detailOpen = ref(props.selectedProposal !== null);
const detailLoading = ref(false);
const lastSelectedId = ref<number | null>(props.selectedProposal?.id ?? null);
let lastTriggerElement: HTMLElement | null = null;

watch(
    () => props.selectedProposal,
    (value) => {
        if (pendingEditId.value !== null) {
            return;
        }

        if (value !== null) {
            detailOpen.value = true;
            lastSelectedId.value = value.id;
        } else if (!detailLoading.value) {
            detailOpen.value = false;
        }
    },
);

/** Buka popup detail satu proposal (partial reload dengan skeleton). */
function select(id: number): void {
    const active = document.activeElement;
    lastTriggerElement =
        active instanceof HTMLElement &&
        active !== document.body &&
        active !== document.documentElement
            ? active
            : null;
    lastSelectedId.value = id;
    detailOpen.value = true;
    detailLoading.value = true;

    router.get(
        proposalsIndex().url,
        { ...query.value, selected: id },
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['selectedProposal'],
            onFinish: () => {
                detailLoading.value = false;
            },
        },
    );
}

/** Tutup popup detail tanpa menghapus filter yang aktif. */
function closeDetail(): void {
    detailOpen.value = false;
    detailLoading.value = false;

    const hasSelectedParam = new URLSearchParams(window.location.search).has(
        'selected',
    );

    if (props.selectedProposal === null && !hasSelectedParam) {
        return;
    }

    router.get(
        proposalsIndex().url,
        { ...query.value },
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['selectedProposal'],
        },
    );
}

/** Kembalikan fokus ke baris/tombol asal setelah dialog ditutup. */
function restoreDetailFocus(event: Event): void {
    event.preventDefault();

    if (
        lastTriggerElement &&
        document.contains(lastTriggerElement) &&
        lastTriggerElement.offsetParent !== null
    ) {
        lastTriggerElement.focus();
        lastTriggerElement = null;
        return;
    }

    if (lastSelectedId.value !== null) {
        const candidates = document.querySelectorAll<HTMLElement>(
            `[data-proposal-row-id="${lastSelectedId.value}"]`,
        );
        const visibleRow = Array.from(candidates).find(
            (el) => el.offsetParent !== null,
        );
        visibleRow?.focus();
    }

    lastTriggerElement = null;
}

/** Ganti periode grafik (7 / 30 / 90 hari). */
function changePeriode(periode: ProposalPeriod): void {
    router.get(
        proposalsIndex().url,
        {
            ...query.value,
            periode,
            selected: props.selectedProposal?.id,
        },
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['chart', 'stats', 'filters'],
        },
    );
}

/** Filter grafik ke satu jenis proposal (null = agregat semua proposal). */
function changeChartProposal(proposalId: number | null): void {
    router.get(
        proposalsIndex().url,
        {
            ...query.value,
            chart_proposal: proposalId ?? undefined,
            selected: props.selectedProposal?.id,
        },
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['chart', 'filters'],
        },
    );
}
</script>

<template>
    <Head title="Proposal Saya" />

    <div class="min-h-full bg-[#F7F8FA] pb-10">
        <div class="mx-auto w-full max-w-[1180px] space-y-6 px-4 py-6 xl:px-0">
            <!-- ===================== Judul halaman ===================== -->
            <header>
                <div class="min-w-0">
                    <h1
                        class="text-2xl leading-tight font-semibold text-sm-navy lg:text-[30px]"
                    >
                        Proposal Saya
                    </h1>
                    <p
                        class="mt-2 max-w-2xl text-sm leading-relaxed text-sm-card/70"
                    >
                        Kelola, pantau, dan lakukan follow up proposal
                        sponsorship event kamu.
                    </p>
                    <p
                        v-if="!usage.is_premium && !usage.unlimited"
                        class="mt-2 inline-flex flex-wrap items-center gap-x-2 gap-y-1 rounded-xl border border-amber-200 bg-amber-50/80 px-3 py-1.5 text-xs text-amber-900"
                    >
                        <span class="font-semibold">
                            Sisa token minggu ini: {{ usage.remaining ?? 0 }}/{{
                                usage.limit ?? 0
                            }}
                        </span>
                        <span v-if="resetLabel" class="text-amber-800/80">
                            · Terisi ulang {{ resetLabel }}
                        </span>
                    </p>
                </div>
            </header>

            <!-- Indikator loading partial reload -->
            <div
                v-if="loading"
                class="h-0.5 w-full overflow-hidden rounded-full bg-gray-200"
                role="status"
                aria-label="Memuat data"
            >
                <div
                    class="h-full w-1/3 animate-pulse rounded-full bg-sm-red"
                ></div>
            </div>

            <!-- ===================== 4 kartu statistik ===================== -->
            <ProposalStatsCards :stats="stats" />

            <!-- ===================== Grafik + tindak lanjut ===================== -->
            <div class="grid gap-4 lg:grid-cols-[minmax(0,1fr)_320px]">
                <ProposalTrendChart
                    :trend="chart"
                    :periode="filters.periode"
                    :chart-proposals="chartProposals"
                    @update:periode="changePeriode"
                    @update:proposal="changeChartProposal"
                />
                <ProposalFollowUpPanel :follow-ups="followUps" />
            </div>

            <!-- ===================== Daftar proposal (lebar penuh) ===================== -->
            <ProposalTable
                :rows="proposals.data"
                :pagination="proposals"
                :counts="statusCounts"
                :filters="filters"
                :kategori="kategori"
                :selected-id="
                    detailOpen ? (selectedProposal?.id ?? lastSelectedId) : null
                "
                :loading="loading"
                @select="select"
                @create="openCreateDialog"
                @edit="editFromTable"
            />
        </div>

        <ProposalDetailPanel
            :open="detailOpen"
            :detail="selectedProposal"
            :loading="detailLoading"
            @close="closeDetail"
            @close-auto-focus="restoreDetailFocus"
            @edit="openEditFromDetail"
        />

        <ProposalCreateDialog
            v-model:open="createOpen"
            :proposal="editingProposal"
            :kategori="kategori"
            :pdf-max-kb="pdfConfig.max_kb"
            :usage="usage"
        />
    </div>
</template>
