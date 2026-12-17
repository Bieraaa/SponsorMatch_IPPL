<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    AlertCircle,
    CheckCircle2,
    Crown,
    FileText,
    Loader2,
    RefreshCw,
    Send,
    Users,
    X,
} from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import UpgradeBanner from '@/components/layout/UpgradeBanner.vue';
import AdvancedFilterBar from '@/components/recommendations/AdvancedFilterBar.vue';
import SendProposalModal from '@/components/recommendations/SendProposalModal.vue';
import SponsorPagination from '@/components/recommendations/SponsorPagination.vue';
import SponsorRecommendationCard from '@/components/recommendations/SponsorRecommendationCard.vue';
import { index as recommendationsIndex } from '@/routes/recommendations';
import { refresh as refreshRecommendationsRoute } from '@/routes/recommendations';
import type {
    ProposalOption,
    RecommendationScope,
    RecommendationStatus,
    RecommendationItem,
    RecommendationPagination,
    SavedFilterEntry,
    SendableCompany,
} from '@/types/recommendation';

/**
 * Halaman "Rekomendasi Sponsor" (Event Organizer).
 *
 * - Hasil matching sudah dihitung & disimpan di server (tabel `matches`),
 *   halaman ini hanya menampilkan SATU halaman berisi maksimal 6 kartu.
 * - Pagination memakai query string `page`, jadi tidak ada infinite scroll
 *   maupun "load more". Setiap pindah halaman, daftar digulir ke atas.
 * - Konten memakai satu kolom penuh (konsisten dengan dashboard).
 * - Banner Upgrade ke Premium diletakkan PALING BAWAH, setelah rekomendasi.
 */
const props = defineProps<{
    proposals: ProposalOption[];
    selectedProposalId: number | null;
    recommendations: RecommendationPagination;
    recommendation_scope?: RecommendationScope;
    recommendation_status: RecommendationStatus;
    saved_filters?: SavedFilterEntry[];
    active_filters?: Record<string, string | number>;
    active_saved_filter_id?: number | null;
    advanced_filters_locked?: boolean;
    filter_categories?: Array<{ id: number; name: string }>;
}>();

const loading = ref(false);
const selectedProposal = ref<number | null>(props.selectedProposalId);
const listTop = ref<HTMLElement | null>(null);
const modalOpen = ref(false);
const activeRecommendation = ref<RecommendationItem | null>(null);
const modalTargets = ref<SendableCompany[]>([]);
const selectedCompanyIds = ref<number[]>([]);

const selectableItems = computed(() =>
    props.recommendations.data.filter((item) => !item.already_sent),
);

const selectedItems = computed(() =>
    selectableItems.value.filter((item) =>
        selectedCompanyIds.value.includes(item.company_id),
    ),
);

const allSelected = computed(
    () =>
        selectableItems.value.length > 0 &&
        selectableItems.value.every((item) =>
            selectedCompanyIds.value.includes(item.company_id),
        ),
);

// Buang pilihan yang tidak lagi ada di halaman / sudah terkirim.
watch(
    () => props.recommendations.data,
    (data) => {
        const available = new Set(
            data
                .filter((item) => !item.already_sent)
                .map((item) => item.company_id),
        );

        selectedCompanyIds.value = selectedCompanyIds.value.filter((id) =>
            available.has(id),
        );
    },
);

watch(
    () => props.selectedProposalId,
    (value) => {
        selectedProposal.value = value;
    },
);

const summary = computed(() =>
    props.recommendations.total === 0
        ? 'Belum ada rekomendasi'
        : `Menampilkan ${props.recommendations.from ?? 0}–${
              props.recommendations.to ?? 0
          } dari ${props.recommendations.total} perusahaan`,
);

/** Gulir ke awal daftar rekomendasi setelah halaman berubah. */
async function scrollToList(): Promise<void> {
    await nextTick();
    listTop.value?.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

/**
 * Pindah halaman. Server hanya mengirim 6 kartu untuk halaman tujuan.
 * `preserveScroll` sengaja false agar browser tidak melompat acak, lalu
 * kita gulir manual ke atas daftar rekomendasi.
 */
function changePage(page: number): void {
    if (page === props.recommendations.current_page) {
        return;
    }

    selectedCompanyIds.value = [];
    loading.value = true;

    router.get(
        recommendationsIndex().url,
        {
            proposal: props.selectedProposalId,
            ...(props.active_saved_filter_id
                ? { saved_filter: props.active_saved_filter_id }
                : (props.active_filters ?? {})),
            page,
        },
        {
            preserveState: true,
            preserveScroll: true,
            onSuccess: () => scrollToList(),
            onFinish: () => {
                loading.value = false;
            },
        },
    );
}

/** Ganti proposal acuan: hasil matching tiap proposal berbeda. */
function changeProposal(): void {
    if (selectedProposal.value === null) {
        return;
    }

    selectedCompanyIds.value = [];
    loading.value = true;

    router.get(
        recommendationsIndex().url,
        { proposal: selectedProposal.value },
        {
            preserveState: true,
            preserveScroll: true,
            onSuccess: () => scrollToList(),
            onFinish: () => {
                loading.value = false;
            },
        },
    );
}

/** Hitung ulang rekomendasi (mis. profil perusahaan baru diperbarui). */
function refreshRecommendations(): void {
    if (props.selectedProposalId === null) {
        return;
    }

    loading.value = true;

    router.post(
        refreshRecommendationsRoute.url(),
        { proposal: props.selectedProposalId },
        {
            preserveScroll: true,
            onFinish: () => {
                loading.value = false;
            },
        },
    );
}

function openSendModal(item: RecommendationItem): void {
    if (item.already_sent) {
        return;
    }

    modalTargets.value = [];
    activeRecommendation.value = item;
    modalOpen.value = true;
}

function toggleSelect(companyId: number): void {
    if (selectedCompanyIds.value.includes(companyId)) {
        selectedCompanyIds.value = selectedCompanyIds.value.filter(
            (id) => id !== companyId,
        );

        return;
    }

    selectedCompanyIds.value = [...selectedCompanyIds.value, companyId];
}

function toggleSelectAll(): void {
    selectedCompanyIds.value = allSelected.value
        ? []
        : selectableItems.value.map((item) => item.company_id);
}

function toSendable(item: RecommendationItem): SendableCompany {
    return {
        company_id: item.company_id,
        company_name: item.company_name,
        logo_url: item.logo_url,
        industry: item.industry,
        campaign_options: item.campaign_options,
    };
}

/** Kirim SATU proposal ke beberapa perusahaan terpilih sekaligus. */
function openBulkSend(): void {
    if (selectedItems.value.length === 0) {
        return;
    }

    activeRecommendation.value = null;
    modalTargets.value = selectedItems.value.map(toSendable);
    modalOpen.value = true;
}
</script>

<template>
    <Head title="Rekomendasi Sponsor" />

    <div class="min-h-full bg-[#F7F8FA] pb-10">
        <div class="mx-auto w-full max-w-[1180px] px-4 py-6 xl:px-0">
            <!-- ===================== Kolom utama ===================== -->
            <div class="min-w-0">
                <div ref="listTop" class="scroll-mt-24">
                    <div
                        class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between"
                    >
                        <div>
                            <h1
                                class="text-2xl font-semibold text-sm-navy lg:text-[30px]"
                            >
                                Rekomendasi Sponsor
                            </h1>
                            <p class="mt-2 text-sm text-sm-card/70">
                                Perusahaan yang paling sesuai dengan kebutuhan
                                event kamu.
                            </p>
                        </div>

                        <button
                            type="button"
                            class="inline-flex h-10 shrink-0 items-center justify-center gap-2 rounded-lg border border-gray-200 bg-white px-4 text-xs font-semibold text-sm-navy transition-colors hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-50"
                            :disabled="loading || selectedProposalId === null"
                            @click="refreshRecommendations"
                        >
                            <RefreshCw
                                class="h-4 w-4"
                                :class="{ 'animate-spin': loading }"
                            />
                            Perbarui Rekomendasi
                        </button>
                    </div>

                    <!-- Pemilih proposal -->
                    <div
                        v-if="proposals.length"
                        class="mt-5 rounded-xl border border-gray-200 bg-gray-50 p-4"
                    >
                        <label
                            for="recommendation-proposal"
                            class="text-[11px] font-semibold tracking-wide text-sm-card/60 uppercase"
                        >
                            Rekomendasi untuk proposal
                        </label>
                        <div
                            class="mt-1.5 flex flex-col gap-3 sm:flex-row sm:items-center"
                        >
                            <select
                                id="recommendation-proposal"
                                v-model="selectedProposal"
                                class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm font-medium text-sm-navy outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15 sm:max-w-md"
                                :disabled="loading"
                                @change="changeProposal"
                            >
                                <option
                                    v-for="proposal in proposals"
                                    :key="proposal.id"
                                    :value="proposal.id"
                                >
                                    {{ proposal.title }} ·
                                    {{ proposal.kategori ?? 'Tanpa kategori' }}
                                </option>
                            </select>
                            <p
                                class="text-[11px] leading-relaxed text-sm-card/60"
                            >
                                Setiap proposal memiliki hasil matching sendiri.
                            </p>
                        </div>
                    </div>

                    <!-- Status perhitungan rekomendasi -->
                    <div
                        v-if="recommendation_status.message"
                        class="mt-4 flex items-start gap-2 rounded-lg border px-3 py-2.5 text-[11px] leading-relaxed"
                        :class="
                            recommendation_status.generated
                                ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                                : 'border-amber-200 bg-amber-50 text-amber-800'
                        "
                    >
                        <component
                            :is="
                                recommendation_status.generated
                                    ? CheckCircle2
                                    : AlertCircle
                            "
                            class="mt-0.5 h-3.5 w-3.5 shrink-0"
                        />
                        <span>{{ recommendation_status.message }}</span>
                    </div>
                </div>

                <!-- Belum punya proposal -->
                <div
                    v-if="proposals.length === 0"
                    class="mt-8 rounded-2xl border border-dashed border-gray-300 bg-gray-50 p-10 text-center"
                >
                    <span
                        class="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-red-50 text-sm-red"
                    >
                        <FileText class="h-7 w-7" />
                    </span>
                    <h2 class="mt-4 text-lg font-semibold text-sm-navy">
                        Belum ada proposal
                    </h2>
                    <p
                        class="mx-auto mt-2 max-w-md text-sm leading-relaxed text-sm-card/70"
                    >
                        Buat proposal terlebih dahulu. Sistem akan mencocokkan
                        kebutuhan event kamu dengan profil dan campaign
                        perusahaan yang sesuai.
                    </p>
                    <Link
                        href="/proposals?buat=1"
                        class="mt-5 inline-flex h-10 items-center gap-2 rounded-lg bg-sm-red px-4 text-xs font-semibold text-white transition-colors hover:bg-sm-red-dark"
                    >
                        <FileText class="h-4 w-4" />
                        Buat Proposal
                    </Link>
                </div>

                <template v-else>
                    <AdvancedFilterBar
                        v-if="selectedProposalId !== null"
                        context="recommendations_eo"
                        :base-url="recommendationsIndex().url"
                        :extra-params="{ proposal: selectedProposalId }"
                        :categories="filter_categories ?? []"
                        :saved-filters="saved_filters ?? []"
                        :active-filters="active_filters ?? {}"
                        :active-saved-filter-id="active_saved_filter_id ?? null"
                        :locked="Boolean(advanced_filters_locked)"
                    />

                    <div class="mt-5 flex items-center justify-between gap-3">
                        <p class="text-[11px] font-medium text-sm-card/55">
                            {{ summary }}
                        </p>
                        <p
                            v-if="recommendations.last_page > 1"
                            class="text-[11px] font-medium text-sm-card/55"
                        >
                            Halaman {{ recommendations.current_page }} dari
                            {{ recommendations.last_page }}
                        </p>
                    </div>

                    <!-- Pilih beberapa perusahaan sekaligus -->
                    <div
                        v-if="selectableItems.length > 0"
                        class="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-gray-200 bg-gray-50 px-3 py-2"
                    >
                        <label
                            class="flex cursor-pointer items-center gap-2 text-[11px] font-medium text-sm-navy"
                        >
                            <input
                                type="checkbox"
                                class="h-4 w-4 rounded border-gray-300 text-sm-red focus:ring-sm-red"
                                :checked="allSelected"
                                @change="toggleSelectAll"
                            />
                            Pilih semua perusahaan di halaman ini ({{
                                selectableItems.length
                            }})
                        </label>

                        <div class="flex items-center gap-2">
                            <span
                                v-if="selectedItems.length > 0"
                                class="inline-flex items-center gap-1 text-[11px] font-semibold text-sm-red"
                            >
                                <Users class="h-3.5 w-3.5" />
                                {{ selectedItems.length }} dipilih
                            </span>
                            <button
                                type="button"
                                class="inline-flex h-8 items-center gap-1.5 rounded-lg px-3 text-[11px] font-semibold text-white transition-colors disabled:cursor-not-allowed disabled:opacity-50"
                                :class="
                                    selectedItems.length > 0
                                        ? 'bg-sm-red hover:bg-sm-red-dark'
                                        : 'bg-gray-400'
                                "
                                :disabled="selectedItems.length === 0"
                                @click="openBulkSend"
                            >
                                <Send class="h-3.5 w-3.5" />
                                Kirim ke {{ selectedItems.length }} Perusahaan
                            </button>
                            <button
                                v-if="selectedItems.length > 0"
                                type="button"
                                class="inline-flex h-8 items-center gap-1 rounded-lg border border-gray-200 bg-white px-2.5 text-[11px] font-semibold text-sm-card/70 transition-colors hover:bg-gray-50"
                                @click="selectedCompanyIds = []"
                            >
                                <X class="h-3.5 w-3.5" />
                                Reset
                            </button>
                        </div>
                    </div>

                    <div class="relative mt-3">
                        <div
                            v-if="loading"
                            class="absolute inset-0 z-10 flex items-start justify-center rounded-2xl bg-white/70 pt-24 backdrop-blur-[1px]"
                        >
                            <span
                                class="inline-flex items-center gap-2 rounded-full bg-white px-4 py-2 text-xs font-semibold text-sm-navy shadow"
                            >
                                <Loader2 class="h-4 w-4 animate-spin" />
                                Memuat rekomendasi...
                            </span>
                        </div>

                        <div
                            v-if="recommendations.data.length"
                            class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3"
                            :class="{
                                'pointer-events-none opacity-50': loading,
                            }"
                        >
                            <SponsorRecommendationCard
                                v-for="item in recommendations.data"
                                :key="item.company_id"
                                :recommendation="item"
                                selectable
                                :selected="
                                    selectedCompanyIds.includes(item.company_id)
                                "
                                @send="openSendModal"
                                @toggle="toggleSelect"
                            />
                        </div>

                        <div
                            v-else
                            class="rounded-2xl border border-dashed border-gray-300 bg-gray-50 p-10 text-center"
                        >
                            <span
                                class="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-red-50 text-sm-red"
                            >
                                <AlertCircle class="h-7 w-7" />
                            </span>
                            <h2 class="mt-4 text-lg font-semibold text-sm-navy">
                                Belum ada rekomendasi yang cocok
                            </h2>
                            <p
                                class="mx-auto mt-2 max-w-md text-sm leading-relaxed text-sm-card/70"
                            >
                                Belum ada perusahaan yang lolos penyaringan
                                untuk proposal ini. Lengkapi kebutuhan proposal
                                atau perbarui rekomendasi beberapa saat lagi.
                            </p>
                        </div>
                    </div>

                    <SponsorPagination
                        :current-page="recommendations.current_page"
                        :last-page="recommendations.last_page"
                        :total="recommendations.total"
                        :from="recommendations.from"
                        :to="recommendations.to"
                        @change="changePage"
                    />

                    <div
                        v-if="recommendation_scope?.has_more_for_premium"
                        class="mt-5 flex flex-col gap-3 rounded-2xl border border-amber-200 bg-amber-50/80 px-5 py-4 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <div class="min-w-0">
                            <p
                                class="flex items-center gap-1.5 text-sm font-semibold text-amber-950"
                            >
                                <Crown class="size-4 shrink-0 text-amber-600" />
                                Tampilkan lebih banyak dengan Premium
                            </p>
                            <p
                                class="mt-1 text-xs leading-relaxed text-amber-900/80"
                            >
                                Paket Reguler menampilkan
                                {{ recommendations.total }} rekomendasi teratas
                                dari
                                {{ recommendation_scope.total_available }}
                                perusahaan cocok yang tersedia. Upgrade ke
                                Premium untuk membuka seluruh rekomendasi.
                            </p>
                        </div>
                        <Link
                            href="/billing"
                            class="inline-flex shrink-0 items-center justify-center gap-1.5 rounded-lg bg-sm-navy px-4 py-2 text-xs font-semibold text-white transition-colors hover:bg-sm-card"
                        >
                            <Crown class="size-3.5 text-sm-amber" />
                            Upgrade ke Premium
                        </Link>
                    </div>
                </template>

                <!-- Banner premium: paling bawah, setelah rekomendasi -->
                <UpgradeBanner class="mt-6" />
            </div>
        </div>

        <SendProposalModal
            v-model:open="modalOpen"
            :recommendation="activeRecommendation"
            :targets="modalTargets"
            :proposals="proposals"
            :default-proposal-id="selectedProposalId"
        />
    </div>
</template>
