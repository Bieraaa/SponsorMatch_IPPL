<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    ClipboardList,
    Crown,
    Eye,
    FileText,
    Lock,
    Megaphone,
    Plus,
    Send,
} from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';
import { toast } from 'vue-sonner';
import CampaignCard from '@/components/company/CampaignCard.vue';
import CampaignEmptyState from '@/components/company/CampaignEmptyState.vue';
import CampaignFormModal from '@/components/company/CampaignFormModal.vue';
import { formatTokenReset, type TokenUsage } from '@/lib/subscription';
import { destroy, status as updateStatus } from '@/routes/company/campaigns';
import type {
    CampaignCategoryOption,
    CampaignObjectiveOption,
    CampaignStats,
    CampaignTaxonomyOption,
    CompanyCampaign,
    UploadConfig,
} from '@/types/company';

/**
 * Halaman "Campaign Saya" milik perusahaan.
 *
 * Campaign bersifat OPSIONAL: perusahaan tetap menerima proposal meski
 * belum membuat campaign. Setiap aksi (edit, aktifkan, nonaktifkan,
 * akhiri) divalidasi ulang di server dengan memeriksa kepemilikan.
 */
type CampaignViewerInsight = {
    eo_user_id: number;
    name: string;
    field: string | null;
    profile_url: string | null;
    view_count: number;
    first_viewed_at: string;
    last_viewed_at: string;
};

type CampaignSenderInsight = {
    eo_user_id: number;
    name: string;
    field: string | null;
    profile_url: string | null;
    proposal_id: number;
    proposal_title: string;
    campaign_title?: string | null;
    stage: string;
    sent_at: string | null;
};

type CampaignInsightEntry = {
    campaign_id: number;
    campaign_title: string;
    viewer_count: number;
    total_views: number;
    sender_count: number;
    locked: boolean;
    viewers: CampaignViewerInsight[];
    senders: CampaignSenderInsight[];
};

type CompanyInsightsPayload = {
    locked: boolean;
    summary: {
        unique_campaign_viewers: number;
        total_campaign_views: number;
        total_proposal_senders: number;
        total_incoming_proposals: number;
    };
    by_campaign: CampaignInsightEntry[];
    incoming_senders: {
        count: number;
        locked: boolean;
        items: CampaignSenderInsight[];
    };
};

const props = defineProps<{
    campaigns: CompanyCampaign[];
    categories: CampaignCategoryOption[];
    objectiveOptions: CampaignObjectiveOption[];
    taxonomyOptions: CampaignTaxonomyOption[];
    stats: CampaignStats;
    bannerConfig: UploadConfig;
    pdfMaxKb: number;
    usage?: TokenUsage;
    insights?: CompanyInsightsPayload;
}>();

function formatInsightTime(value: string | null): string {
    if (!value) {
        return '-';
    }

    return new Date(value).toLocaleString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

const campaignResetLabel = computed(() =>
    formatTokenReset(props.usage?.resets_at),
);

const modalOpen = ref(false);
const editing = ref<CompanyCampaign | null>(null);
const busyId = ref<number | null>(null);

const activeCount = computed(
    () => props.campaigns.filter((campaign) => campaign.is_active).length,
);

const statCards = computed(() => [
    {
        key: 'total',
        label: 'Total campaign',
        value: props.stats.total,
        icon: ClipboardList,
        circle: 'bg-sm-navy',
        hint: 'Seluruh campaign yang pernah dibuat',
    },
    {
        key: 'active',
        label: 'Campaign aktif',
        value: props.stats.active,
        icon: Megaphone,
        circle: 'bg-[#46B450]',
        hint: 'Tayang sebagai peluang sponsor',
    },
    {
        key: 'draft',
        label: 'Draft / nonaktif',
        value: props.stats.draft,
        icon: FileText,
        circle: 'bg-[#F3B300]',
        hint: 'Belum ditayangkan ke Event Organizer',
    },
    {
        key: 'paused',
        label: 'Campaign dijeda',
        value: props.stats.paused,
        icon: FileText,
        circle: 'bg-[#8B7BB8]',
        hint: 'Ditunda sementara, bisa diaktifkan lagi',
    },
    {
        key: 'proposals',
        label: 'Proposal masuk',
        value: props.stats.proposals,
        icon: Send,
        circle: 'bg-[#5B7DBE]',
        hint: 'Proposal yang masuk ke campaign kamu',
    },
]);

function openCreate(): void {
    editing.value = null;
    modalOpen.value = true;
}

function openEdit(campaign: CompanyCampaign): void {
    editing.value = campaign;
    modalOpen.value = true;
}

function changeStatus(
    campaign: CompanyCampaign,
    status: 'active' | 'draft' | 'paused' | 'close',
): void {
    busyId.value = campaign.id;

    router.post(
        updateStatus(campaign.id).url,
        { status },
        {
            preserveScroll: true,
            onFinish: () => {
                busyId.value = null;
            },
            onError: (errors) => {
                toast.error(
                    Object.values(errors)[0] ??
                        'Campaign gagal diubah. Coba lagi.',
                );
            },
        },
    );
}

function endCampaign(campaign: CompanyCampaign): void {
    if (
        !window.confirm(
            `Akhiri campaign "${campaign.title}"? Campaign tidak lagi tampil sebagai peluang aktif, tetapi data historis tetap tersimpan.`,
        )
    ) {
        return;
    }

    busyId.value = campaign.id;

    router.delete(destroy(campaign.id).url, {
        preserveScroll: true,
        onFinish: () => {
            busyId.value = null;
        },
        onError: (errors) => {
            toast.error(
                Object.values(errors)[0] ??
                    'Campaign gagal diakhiri. Coba lagi.',
            );
        },
    });
}

onMounted(() => {
    const url = new URL(window.location.href);

    if (url.searchParams.get('create') === '1') {
        openCreate();
        url.searchParams.delete('create');
        window.history.replaceState({}, '', url.toString());
    }
});
</script>

<template>
    <Head title="Campaign Saya" />

    <div class="min-h-full bg-[#F7F8FA] pb-12">
        <div class="mx-auto w-full max-w-[1180px] px-4 py-6 xl:px-0">
            <div
                class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between"
            >
                <div>
                    <h1
                        class="text-2xl font-semibold text-sm-navy lg:text-[30px]"
                    >
                        Campaign Saya
                    </h1>
                    <p class="mt-2 max-w-2xl text-sm text-sm-card/70">
                        Campaign adalah peluang sponsorship yang kamu buka untuk
                        event organizer. Campaign bersifat opsional.
                    </p>
                    <p
                        v-if="usage && !usage.is_premium && !usage.unlimited"
                        class="mt-2 inline-flex flex-wrap items-center gap-x-2 gap-y-1 rounded-xl border border-amber-200 bg-amber-50/80 px-3 py-1.5 text-xs text-amber-900"
                    >
                        <span class="font-semibold">
                            Sisa token campaign minggu ini:
                            {{ usage.remaining ?? 0 }}/{{ usage.limit ?? 0 }}
                        </span>
                        <span
                            v-if="campaignResetLabel"
                            class="text-amber-800/80"
                        >
                            · Terisi ulang {{ campaignResetLabel }}
                        </span>
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <Link
                        href="/settings/profile"
                        class="inline-flex h-10 shrink-0 items-center justify-center gap-2 rounded-lg border border-gray-200 bg-white px-4 text-xs font-semibold text-sm-navy transition-colors hover:bg-gray-50"
                    >
                        Profil Perusahaan
                    </Link>
                    <button
                        type="button"
                        class="inline-flex h-10 shrink-0 items-center justify-center gap-2 rounded-lg bg-sm-red px-4 text-xs font-semibold text-white transition-colors hover:bg-sm-red-dark"
                        @click="openCreate"
                    >
                        <Plus class="h-4 w-4" />
                        Buat Campaign
                    </button>
                </div>
            </div>

            <!-- Ringkasan -->
            <div class="mt-6 grid grid-cols-2 gap-4 lg:grid-cols-4">
                <article
                    v-for="card in statCards"
                    :key="card.key"
                    class="flex h-full min-h-[116px] items-start gap-3 rounded-2xl border border-gray-200 bg-white p-4 shadow-sm"
                >
                    <span
                        class="flex h-12 w-12 shrink-0 items-center justify-center rounded-full text-white"
                        :class="card.circle"
                    >
                        <component :is="card.icon" class="h-6 w-6" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-semibold text-sm-navy">
                            {{ card.label }}
                        </p>
                        <p
                            class="mt-0.5 text-[30px] leading-tight font-bold text-sm-navy xl:text-[32px]"
                        >
                            {{ card.value }}
                        </p>
                        <p
                            class="mt-1 line-clamp-2 min-h-[2.4em] text-[11px] leading-snug text-sm-card/60"
                        >
                            {{ card.hint }}
                        </p>
                    </div>
                </article>
            </div>

            <!-- Catatan opsional -->
            <div
                class="mt-4 flex items-start gap-2 rounded-xl border border-blue-100 bg-blue-50/60 px-4 py-3 text-[11px] leading-relaxed text-sm-card/80"
            >
                <Megaphone class="mt-0.5 h-4 w-4 shrink-0 text-blue-600" />
                <p>
                    Campaign tidak wajib. Perusahaan tetap dapat menerima
                    proposal dari EO meski belum membuat campaign — profil
                    perusahaan sudah cukup untuk mengikuti rekomendasi sponsor.
                </p>
            </div>

            <!-- Daftar campaign -->
            <div v-if="campaigns.length === 0" class="mt-6">
                <CampaignEmptyState owner @create="openCreate" />
            </div>

            <div v-else class="mt-6 space-y-4">
                <div class="flex items-center justify-between gap-3">
                    <h2 class="text-sm font-semibold text-sm-navy">
                        Semua Campaign
                    </h2>
                    <p class="text-[11px] text-sm-card/55">
                        {{ activeCount }} campaign aktif
                    </p>
                </div>

                <div class="grid gap-4 md:grid-cols-2">
                    <CampaignCard
                        v-for="campaign in campaigns"
                        :key="campaign.id"
                        :campaign="campaign"
                        owner
                        :busy="busyId === campaign.id"
                        @edit="openEdit"
                        @status="changeStatus"
                        @end="endCampaign"
                    />
                </div>

                <div
                    v-if="stats.proposals > 0"
                    class="rounded-2xl border border-gray-200 bg-white p-4 shadow-sm"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-3"
                    >
                        <p
                            class="flex items-center gap-2 text-xs font-semibold text-sm-navy"
                        >
                            <ClipboardList class="h-4 w-4 text-sm-red" />
                            {{ stats.proposals }} proposal masuk ke campaign
                            kamu
                        </p>
                        <Link
                            href="/sponsor/proposals"
                            class="inline-flex items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 py-2 text-[11px] font-semibold text-sm-navy transition-colors hover:bg-gray-50"
                        >
                            <Send class="h-3.5 w-3.5" />
                            Lihat Proposal Masuk
                        </Link>
                    </div>
                </div>
            </div>

            <!-- Insight Pembuka Campaign & Pengirim Proposal (KF-5.4) -->
            <section
                v-if="insights"
                class="mt-8 rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
            >
                <div
                    class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between"
                >
                    <div>
                        <h2
                            class="flex items-center gap-2 text-base font-semibold text-sm-navy"
                        >
                            <Eye class="size-4 text-sm-red" />
                            Insight Pembuka Campaign &amp; Pengirim Proposal
                        </h2>
                        <p class="mt-0.5 text-xs text-sm-card/65">
                            Ringkasan Event Organizer yang membuka campaign dan
                            mengirimkan proposal ke perusahaan kamu.
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 text-xs">
                        <span
                            class="rounded-full bg-gray-100 px-3 py-1 font-semibold text-sm-navy"
                        >
                            {{ insights.summary.unique_campaign_viewers }} EO
                            membuka campaign ({{
                                insights.summary.total_campaign_views
                            }}
                            kunjungan)
                        </span>
                        <span
                            class="rounded-full bg-red-50 px-3 py-1 font-semibold text-sm-red"
                        >
                            {{ insights.summary.total_proposal_senders }} EO
                            mengirim proposal
                        </span>
                    </div>
                </div>

                <!-- Reguler: hanya angka total + ajakan upgrade -->
                <div
                    v-if="insights.locked"
                    class="mt-4 flex flex-col gap-3 rounded-xl border border-amber-200 bg-amber-50/80 p-4 sm:flex-row sm:items-center sm:justify-between"
                >
                    <div class="min-w-0">
                        <p
                            class="flex items-center gap-1.5 text-xs font-semibold text-amber-950"
                        >
                            <Lock class="size-3.5 shrink-0 text-amber-700" />
                            Daftar detail Event Organizer khusus Perusahaan
                            Premium
                        </p>
                        <p
                            class="mt-1 text-xs leading-relaxed text-amber-900/80"
                        >
                            Upgrade ke Premium untuk melihat daftar nama EO yang
                            membuka setiap campaign, jumlah kunjungan, dan
                            riwayat EO pengirim proposal.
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

                <!-- Premium: daftar detail per campaign + pengirim proposal -->
                <div v-else class="mt-4 space-y-4">
                    <div
                        v-for="entry in insights.by_campaign"
                        :key="entry.campaign_id"
                        class="rounded-xl border border-gray-100 bg-gray-50/70 p-4"
                    >
                        <div
                            class="flex flex-wrap items-center justify-between gap-2"
                        >
                            <p class="text-xs font-semibold text-sm-navy">
                                {{ entry.campaign_title }}
                            </p>
                            <p class="text-[11px] text-sm-card/65">
                                {{ entry.viewer_count }} EO membuka ({{
                                    entry.total_views
                                }}x) · {{ entry.sender_count }} EO pengirim
                            </p>
                        </div>

                        <div
                            v-if="entry.viewers.length > 0"
                            class="mt-3 space-y-1.5"
                        >
                            <p
                                class="text-[10px] font-semibold tracking-wide text-gray-500 uppercase"
                            >
                                EO yang membuka campaign
                            </p>
                            <ul class="space-y-1.5">
                                <li
                                    v-for="viewer in entry.viewers"
                                    :key="viewer.eo_user_id"
                                    class="flex items-center justify-between gap-2 rounded-lg border border-gray-200/80 bg-white px-3 py-2 text-xs"
                                >
                                    <div class="min-w-0">
                                        <Link
                                            v-if="viewer.profile_url"
                                            :href="viewer.profile_url"
                                            class="font-semibold text-sm-navy hover:text-sm-red"
                                        >
                                            {{ viewer.name }}
                                        </Link>
                                        <span
                                            v-else
                                            class="font-semibold text-sm-navy"
                                        >
                                            {{ viewer.name }}
                                        </span>
                                        <span
                                            v-if="viewer.field"
                                            class="ml-1.5 text-[11px] text-gray-500"
                                        >
                                            · {{ viewer.field }}
                                        </span>
                                    </div>
                                    <span
                                        class="shrink-0 text-[11px] text-gray-500"
                                    >
                                        {{ viewer.view_count }}x · terakhir
                                        {{
                                            formatInsightTime(
                                                viewer.last_viewed_at,
                                            )
                                        }}
                                    </span>
                                </li>
                            </ul>
                        </div>
                        <p v-else class="mt-2 text-[11px] text-gray-400">
                            Belum ada EO yang membuka campaign ini.
                        </p>
                    </div>

                    <div
                        class="rounded-xl border border-gray-100 bg-gray-50/70 p-4"
                    >
                        <p class="text-xs font-semibold text-sm-navy">
                            EO Pengirim Proposal ({{
                                insights.incoming_senders.count
                            }})
                        </p>
                        <ul
                            v-if="insights.incoming_senders.items.length > 0"
                            class="mt-2.5 space-y-1.5"
                        >
                            <li
                                v-for="sender in insights.incoming_senders
                                    .items"
                                :key="`${sender.eo_user_id}-${sender.proposal_id}`"
                                class="flex items-center justify-between gap-2 rounded-lg border border-gray-200/80 bg-white px-3 py-2 text-xs"
                            >
                                <div class="min-w-0">
                                    <Link
                                        v-if="sender.profile_url"
                                        :href="sender.profile_url"
                                        class="font-semibold text-sm-navy hover:text-sm-red"
                                    >
                                        {{ sender.name }}
                                    </Link>
                                    <span
                                        v-else
                                        class="font-semibold text-sm-navy"
                                    >
                                        {{ sender.name }}
                                    </span>
                                    <p
                                        class="truncate text-[11px] text-gray-500"
                                    >
                                        {{ sender.proposal_title }}
                                        <template v-if="sender.campaign_title">
                                            · {{ sender.campaign_title }}
                                        </template>
                                    </p>
                                </div>
                                <span
                                    class="shrink-0 text-[11px] text-gray-500"
                                >
                                    {{ formatInsightTime(sender.sent_at) }}
                                </span>
                            </li>
                        </ul>
                        <p v-else class="mt-2 text-[11px] text-gray-400">
                            Belum ada EO yang mengirimkan proposal.
                        </p>
                    </div>
                </div>
            </section>
        </div>

        <CampaignFormModal
            v-model:open="modalOpen"
            :campaign="editing"
            :categories="categories"
            :objective-options="objectiveOptions"
            :taxonomy-options="taxonomyOptions"
            :banner-config="bannerConfig"
            :pdf-max-kb="pdfMaxKb"
        />
    </div>
</template>
