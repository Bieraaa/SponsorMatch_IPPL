<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    AlertCircle,
    Building2,
    CheckCircle2,
    Crown,
    Loader2,
    Megaphone,
    RefreshCw,
    Sparkles,
} from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';
import UpgradeBanner from '@/components/layout/UpgradeBanner.vue';
import AdvancedFilterBar from '@/components/recommendations/AdvancedFilterBar.vue';
import ProposalRecommendationCard from '@/components/recommendations/ProposalRecommendationCard.vue';
import ProposalRecommendationDetailDialog from '@/components/recommendations/ProposalRecommendationDetailDialog.vue';
import SponsorPagination from '@/components/recommendations/SponsorPagination.vue';
import { edit as profileEdit } from '@/routes/profile';
import {
    index as companyRecommendationsIndex,
    refresh as companyRecommendationsRefresh,
} from '@/routes/company/recommendations';
import type {
    ProposalRecommendationItem,
    ProposalRecommendationPagination,
    RecommendationScope,
    RecommendationStatus,
    SavedFilterEntry,
} from '@/types/recommendation';

/**
 * Halaman "Rekomendasi Event" untuk perusahaan.
 *
 * - Hasil matching dihitung & disimpan di server (tabel `matches`,
 *   direction company_to_eo). Halaman hanya menerima maksimal 6 kartu per
 *   halaman lewat pagination server, bukan seluruh data.
 * - Tombol "Lihat Proposal" membuka isi proposal di dialog dan
 *   mengonfirmasi bentuk bantuan (dana/barang/jasa) tanpa unduh dokumen.
 */
const props = defineProps<{
    recommendations: ProposalRecommendationPagination;
    recommendation_scope?: RecommendationScope;
    recommendation_status: RecommendationStatus;
    saved_filters?: SavedFilterEntry[];
    active_filters?: Record<string, string | number>;
    active_saved_filter_id?: number | null;
    advanced_filters_locked?: boolean;
    filter_categories?: Array<{ id: number; name: string }>;
    excluded_notices?: Array<{
        proposal_id: number;
        title: string;
        reason: string;
    }>;
    profile: {
        has_profile: boolean;
        is_complete: boolean;
        has_categories: boolean;
        has_campaigns: boolean;
    };
}>();

const loading = ref(false);
const listTop = ref<HTMLElement | null>(null);

/** Dialog "Lihat Proposal" + konfirmasi bantuan. */
const detailOpen = ref(false);
const selected = ref<ProposalRecommendationItem | null>(null);

function openDetail(item: ProposalRecommendationItem): void {
    selected.value = item;
    detailOpen.value = true;
}

const summary = computed(() =>
    props.recommendations.total === 0
        ? 'Belum ada rekomendasi'
        : `Menampilkan ${props.recommendations.from ?? 0}–${
              props.recommendations.to ?? 0
          } dari ${props.recommendations.total} proposal`,
);

async function scrollToList(): Promise<void> {
    await nextTick();
    listTop.value?.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

function changePage(page: number): void {
    if (page === props.recommendations.current_page) {
        return;
    }

    loading.value = true;

    router.get(
        companyRecommendationsIndex().url,
        {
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

function refreshRecommendations(): void {
    loading.value = true;

    router.post(
        companyRecommendationsRefresh().url,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                loading.value = false;
            },
        },
    );
}
</script>

<template>
    <Head title="Rekomendasi Event" />

    <div class="min-h-full bg-[#F7F8FA] pb-10">
        <div class="mx-auto w-full max-w-[1180px] px-4 py-6 xl:px-0">
            <div class="min-w-0">
                <div ref="listTop" class="scroll-mt-24">
                    <div
                        class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between"
                    >
                        <div>
                            <h1
                                class="text-2xl font-semibold text-sm-navy lg:text-[30px]"
                            >
                                Rekomendasi Event
                            </h1>
                            <p class="mt-2 text-sm text-sm-card/70">
                                Proposal Event Organizer yang paling sesuai
                                dengan profil dan campaign perusahaan.
                            </p>
                        </div>

                        <button
                            type="button"
                            class="inline-flex h-10 shrink-0 items-center justify-center gap-2 rounded-lg border border-gray-200 bg-white px-4 text-xs font-semibold text-sm-navy transition-colors hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-50"
                            :disabled="loading || !profile.is_complete"
                            @click="refreshRecommendations"
                        >
                            <RefreshCw
                                class="h-4 w-4"
                                :class="{ 'animate-spin': loading }"
                            />
                            Perbarui Rekomendasi
                        </button>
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

                    <!-- Profil belum lengkap -->
                    <div
                        v-if="!profile.is_complete"
                        class="mt-4 flex flex-col gap-3 rounded-xl border border-amber-200 bg-amber-50/70 px-4 py-3 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <p class="text-[11px] leading-relaxed text-sm-card/80">
                            Lengkapi profil perusahaan (nama dan bidang
                            industri) agar sistem dapat mencocokkan proposal EO.
                        </p>
                        <Link
                            :href="profileEdit().url"
                            class="inline-flex shrink-0 items-center justify-center rounded-lg bg-sm-red px-3 py-2 text-[11px] font-semibold text-white transition-colors hover:bg-sm-red-dark"
                        >
                            Lengkapi Profil
                        </Link>
                    </div>

                    <div
                        v-else-if="!profile.has_categories"
                        class="mt-4 flex flex-col gap-3 rounded-xl border border-blue-100 bg-blue-50/70 px-4 py-3 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <p class="text-[11px] leading-relaxed text-sm-card/80">
                            Tambahkan minat kategori event pada profil agar
                            pre-filter rekomendasi lebih tepat. Campaign tetap
                            opsional.
                        </p>
                        <Link
                            :href="profileEdit().url"
                            class="inline-flex shrink-0 items-center justify-center rounded-lg border border-sm-navy/20 bg-white px-3 py-2 text-[11px] font-semibold text-sm-navy transition-colors hover:bg-gray-50"
                        >
                            Atur Minat Kategori
                        </Link>
                    </div>

                    <!-- Pengecualian campaign: proposal cocok tetap disembunyikan -->
                    <div
                        v-if="excluded_notices?.length"
                        class="mt-4 rounded-xl border border-gray-200 bg-white px-4 py-3"
                    >
                        <p class="text-[11px] font-semibold text-sm-navy">
                            Proposal yang disembunyikan karena pengecualian
                            campaign
                        </p>
                        <ul
                            class="mt-1.5 space-y-1 text-[11px] text-sm-card/70"
                        >
                            <li
                                v-for="notice in excluded_notices"
                                :key="notice.proposal_id"
                            >
                                {{ notice.title }} — {{ notice.reason }}
                            </li>
                        </ul>
                    </div>

                    <!-- Tips kini sejajar dengan konten utama (tanpa panel samping) -->
                    <div
                        class="mt-4 rounded-xl border border-gray-200 bg-white px-4 py-3"
                    >
                        <p class="text-[11px] font-semibold text-sm-navy">
                            Tips Rekomendasi
                        </p>
                        <p
                            class="mt-1 text-[11px] leading-relaxed text-sm-card/65"
                        >
                            Profil yang lengkap dan campaign aktif membuat skor
                            pencocokan lebih spesifik. Campaign tidak wajib —
                            perusahaan tanpa campaign tetap mendapat rekomendasi
                            dari data profil.
                        </p>
                    </div>
                </div>

                <AdvancedFilterBar
                    context="recommendations_company"
                    :base-url="companyRecommendationsIndex().url"
                    :categories="filter_categories ?? []"
                    :saved-filters="saved_filters ?? []"
                    :active-filters="active_filters ?? {}"
                    :active-saved-filter-id="active_saved_filter_id ?? null"
                    :locked="Boolean(advanced_filters_locked)"
                />

                <template v-if="recommendations.total > 0">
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
                            class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3"
                            :class="{
                                'pointer-events-none opacity-50': loading,
                            }"
                        >
                            <ProposalRecommendationCard
                                v-for="item in recommendations.data"
                                :key="item.proposal_id"
                                :recommendation="item"
                                @view="openDetail"
                            />
                        </div>
                    </div>

                    <SponsorPagination
                        :current-page="recommendations.current_page"
                        :last-page="recommendations.last_page"
                        :total="recommendations.total"
                        :from="recommendations.from"
                        :to="recommendations.to"
                        entity-label="proposal"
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
                                proposal cocok yang tersedia. Upgrade ke Premium
                                untuk membuka seluruh rekomendasi.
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

                <!-- Kondisi kosong -->
                <div
                    v-else
                    class="mt-8 rounded-2xl border border-dashed border-gray-300 bg-gray-50 p-10 text-center"
                >
                    <span
                        class="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-red-50 text-sm-red"
                    >
                        <Sparkles class="h-7 w-7" />
                    </span>
                    <h2 class="mt-4 text-lg font-semibold text-sm-navy">
                        {{
                            profile.is_complete
                                ? 'Belum ada proposal yang cocok'
                                : 'Profil perusahaan belum lengkap'
                        }}
                    </h2>
                    <p
                        class="mx-auto mt-2 max-w-md text-sm leading-relaxed text-sm-card/70"
                    >
                        {{
                            profile.is_complete
                                ? 'Belum ada proposal EO yang lolos penyaringan untuk profil dan campaign perusahaan ini. Lengkapi minat kategori/anggaran atau perbarui rekomendasi beberapa saat lagi.'
                                : 'Isi nama perusahaan dan bidang industri terlebih dahulu. Campaign bersifat opsional dan tidak wajib untuk mendapatkan rekomendasi.'
                        }}
                    </p>
                    <div
                        class="mt-5 flex flex-wrap items-center justify-center gap-2"
                    >
                        <Link
                            :href="profileEdit().url"
                            class="inline-flex h-10 items-center gap-2 rounded-lg border border-gray-200 bg-white px-4 text-xs font-semibold text-sm-navy transition-colors hover:bg-gray-50"
                        >
                            <Building2 class="h-4 w-4" />
                            Lengkapi Profil
                        </Link>
                        <Link
                            :href="'/company/campaigns'"
                            class="inline-flex h-10 items-center gap-2 rounded-lg bg-sm-red px-4 text-xs font-semibold text-white transition-colors hover:bg-sm-red-dark"
                        >
                            <Megaphone class="h-4 w-4" />
                            Kelola Campaign
                        </Link>
                    </div>
                </div>

                <!-- Banner premium: paling bawah, setelah rekomendasi -->
                <UpgradeBanner class="mt-6" />
            </div>
        </div>

        <ProposalRecommendationDetailDialog
            v-model:open="detailOpen"
            :recommendation="selected"
        />
    </div>
</template>
