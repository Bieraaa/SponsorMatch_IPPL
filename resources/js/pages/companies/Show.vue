<script setup lang="ts">
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Flag,
    Globe,
    Mail,
    Megaphone,
    Send,
    Star,
    Target,
    Users,
    Wallet,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import CampaignCard from '@/components/company/CampaignCard.vue';
import CampaignEmptyState from '@/components/company/CampaignEmptyState.vue';
import CompanyProfileHeader from '@/components/company/CompanyProfileHeader.vue';
import CompanyProfileTabs from '@/components/company/CompanyProfileTabs.vue';
import InputError from '@/components/InputError.vue';
import RatingBreakdown from '@/components/RatingBreakdown.vue';
import SendProposalModal from '@/components/recommendations/SendProposalModal.vue';
import { getInitials } from '@/composables/useInitials';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import type {
    CompanyCampaign,
    CompanyDetail,
    CompanyTab,
} from '@/types/company';
import type { ProposalOption, SendableCompany } from '@/types/recommendation';

/**
 * Halaman detail perusahaan.
 *
 * Tab Profil selalu tersedia, termasuk saat perusahaan belum punya campaign
 * aktif. Tab Campaign hanya menampilkan campaign aktif, dan pada empty state
 * pengiriman proposal berbasis profil tetap bisa dilakukan.
 */
type ReviewItem = {
    id: number;
    rating: number;
    comment: string | null;
    created_at: string | null;
    reviewer_name: string;
    reviewer_avatar: string | null;
    reviewer_role: string | null;
    event_title: string | null;
};

type CompanyDetailWithActions = CompanyDetail & {
    is_self?: boolean;
    can_review?: boolean;
    review_tracking_id?: number | null;
    can_report?: boolean;
    rating_breakdown?: Record<number, number>;
};

const props = defineProps<{
    company: CompanyDetailWithActions;
    campaigns: CompanyCampaign[];
    proposals: ProposalOption[];
    reviews: ReviewItem[];
}>();

const page = usePage();
const activeTab = ref<CompanyTab>('profile');
const modalOpen = ref(false);
const reviewForm = useForm({ rating: 5, comment: '' });
const reportForm = useForm({ reason: '', description: '' });
const showReportForm = ref(false);

function submitReview(): void {
    reviewForm.post(`/companies/${props.company.id}/reviews`, {
        preserveScroll: true,
        onSuccess: () => reviewForm.reset('comment'),
    });
}

function submitReport(): void {
    reportForm.post(`/companies/${props.company.id}/report`, {
        preserveScroll: true,
        onSuccess: () => {
            reportForm.reset();
            showReportForm.value = false;
        },
    });
}

const isCompanyOwner = computed(
    () => page.props.auth.user?.id === props.company.id,
);

const canSendProposal = computed(
    () => !isCompanyOwner.value && props.proposals.length > 0,
);

const sendTarget = computed<SendableCompany>(() => ({
    company_id: props.company.id,
    company_name: props.company.name,
    logo_url: props.company.logo_url,
    industry: props.company.industry,
    campaign_options: props.campaigns.map((campaign) => ({
        id: campaign.id,
        title: campaign.title,
        budget_min: campaign.budget_min,
        budget_max: campaign.budget_max,
        period_end: campaign.period_end,
    })),
}));

const defaultProposalId = computed(() => props.proposals[0]?.id ?? null);

const funding = computed(() => {
    const min = props.company.funding_min;
    const max = props.company.funding_max;

    if (min === null && max === null) {
        return 'Belum diisi';
    }

    const money = (value: number) =>
        `Rp ${value.toLocaleString('id-ID', { maximumFractionDigits: 0 })}`;

    if (min !== null && max !== null) {
        return `${money(min)} – ${money(max)}`;
    }

    return min === null ? `Hingga ${money(max ?? 0)}` : `Mulai ${money(min)}`;
});

const rating = computed(() => Number(props.company.rating ?? 0).toFixed(1));

function formatDate(value: string | null): string {
    if (!value) {
        return '-';
    }

    return new Date(value).toLocaleDateString('id-ID', {
        day: '2-digit',
        month: 'long',
        year: 'numeric',
    });
}

function openSendModal(): void {
    if (!canSendProposal.value) {
        return;
    }

    modalOpen.value = true;
}
</script>

<template>
    <Head :title="company.name" />

    <div class="min-h-full bg-[#F7F8FA] pb-12">
        <div class="mx-auto w-full max-w-[1180px] px-4 py-6 xl:px-0">
            <Link
                href="/recommendations"
                class="inline-flex items-center gap-2 text-xs font-semibold text-sm-card/70 transition-colors hover:text-sm-red"
            >
                <ArrowLeft class="h-4 w-4" />
                Kembali ke Rekomendasi Sponsor
            </Link>

            <div class="mt-4">
                <CompanyProfileHeader :company="company" />
            </div>

            <div
                v-if="canSendProposal"
                class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-red-100 bg-red-50/60 px-4 py-3"
            >
                <p class="text-xs leading-relaxed text-sm-card/80">
                    Kirim proposal event kamu ke perusahaan ini. Campaign
                    bersifat opsional — proposal bisa dikirim langsung
                    berdasarkan profil perusahaan.
                </p>
                <button
                    type="button"
                    class="inline-flex h-10 shrink-0 items-center gap-2 rounded-lg bg-sm-red px-4 text-xs font-semibold text-white transition-colors hover:bg-sm-red-dark"
                    @click="openSendModal"
                >
                    <Send class="h-4 w-4" />
                    Kirim Proposal
                </button>
            </div>

            <div
                class="mt-6 rounded-2xl border border-gray-200 bg-white shadow-sm"
            >
                <CompanyProfileTabs
                    :active="activeTab"
                    :campaign-count="campaigns.length"
                    @update:active="activeTab = $event"
                />

                <!-- ===================== TAB PROFIL ===================== -->
                <div v-if="activeTab === 'profile'" class="p-5 sm:p-7">
                    <div class="grid gap-4 md:grid-cols-3">
                        <div
                            class="rounded-xl border border-gray-200 bg-gray-50 p-4"
                        >
                            <span
                                class="flex h-9 w-9 items-center justify-center rounded-lg bg-white text-sm-red shadow-sm"
                            >
                                <Wallet class="h-4 w-4" />
                            </span>
                            <p
                                class="mt-3 text-[10px] font-semibold tracking-wide text-sm-card/55 uppercase"
                            >
                                Rentang dukungan
                            </p>
                            <p class="mt-1 text-sm font-semibold text-sm-navy">
                                {{ funding }}
                            </p>
                        </div>

                        <div
                            class="rounded-xl border border-gray-200 bg-gray-50 p-4"
                        >
                            <span
                                class="flex h-9 w-9 items-center justify-center rounded-lg bg-white text-sm-red shadow-sm"
                            >
                                <Megaphone class="h-4 w-4" />
                            </span>
                            <p
                                class="mt-3 text-[10px] font-semibold tracking-wide text-sm-card/55 uppercase"
                            >
                                Kategori sponsorship
                            </p>
                            <p class="mt-1 text-sm font-semibold text-sm-navy">
                                {{ company.categories.length }} kategori
                            </p>
                        </div>

                        <div
                            class="rounded-xl border border-gray-200 bg-gray-50 p-4"
                        >
                            <span
                                class="flex h-9 w-9 items-center justify-center rounded-lg bg-white text-sm-red shadow-sm"
                            >
                                <Star class="h-4 w-4" />
                            </span>
                            <p
                                class="mt-3 text-[10px] font-semibold tracking-wide text-sm-card/55 uppercase"
                            >
                                Rating perusahaan
                            </p>
                            <p class="mt-1 text-sm font-semibold text-sm-navy">
                                {{ rating }} / 5.0
                            </p>
                        </div>
                    </div>

                    <div class="mt-7">
                        <h2 class="text-sm font-semibold text-sm-navy">
                            Deskripsi perusahaan
                        </h2>
                        <p class="mt-2 text-sm leading-relaxed text-sm-card/75">
                            {{
                                company.description ||
                                'Deskripsi perusahaan belum diisi.'
                            }}
                        </p>
                    </div>

                    <div class="mt-6">
                        <h2 class="text-sm font-semibold text-sm-navy">
                            Kategori sponsorship yang diminati
                        </h2>
                        <div
                            v-if="company.categories.length"
                            class="mt-2 flex flex-wrap gap-2"
                        >
                            <span
                                v-for="category in company.categories"
                                :key="category.id"
                                class="rounded-full bg-red-50 px-3 py-1.5 text-[11px] font-semibold text-sm-red"
                            >
                                {{ category.name }}
                            </span>
                        </div>
                        <p v-else class="mt-2 text-xs text-sm-card/60">
                            Belum ada kategori yang dipilih.
                        </p>
                    </div>

                    <div class="mt-6 grid gap-5 md:grid-cols-2">
                        <div>
                            <h2
                                class="flex items-center gap-2 text-sm font-semibold text-sm-navy"
                            >
                                <Users class="h-4 w-4 text-sm-red" />
                                Jenis event yang diminati
                            </h2>
                            <div
                                v-if="company.event_types.length"
                                class="mt-2 flex flex-wrap gap-2"
                            >
                                <span
                                    v-for="type in company.event_types"
                                    :key="type"
                                    class="rounded-full bg-gray-100 px-3 py-1.5 text-[11px] font-medium text-sm-card"
                                >
                                    {{ type }}
                                </span>
                            </div>
                            <p v-else class="mt-2 text-xs text-sm-card/60">
                                Belum diisi.
                            </p>
                        </div>

                        <div>
                            <h2
                                class="flex items-center gap-2 text-sm font-semibold text-sm-navy"
                            >
                                <Target class="h-4 w-4 text-sm-red" />
                                Target audiens
                            </h2>
                            <p
                                class="mt-2 text-xs leading-relaxed text-sm-card/70"
                            >
                                {{ company.target_audience || 'Belum diisi.' }}
                            </p>
                        </div>
                    </div>

                    <div class="mt-6 rounded-xl border border-gray-200 p-4">
                        <h2
                            class="flex items-center gap-2 text-sm font-semibold text-sm-navy"
                        >
                            <Mail class="h-4 w-4 text-sm-red" />
                            Informasi kontak
                        </h2>
                        <div
                            class="mt-2 flex flex-wrap gap-x-6 gap-y-1 text-xs text-sm-card/75"
                        >
                            <span>
                                Email: {{ company.contact_email ?? '-' }}
                            </span>
                            <span>
                                Telepon: {{ company.contact_phone ?? '-' }}
                            </span>
                            <span class="inline-flex items-center gap-1">
                                <Globe class="h-3 w-3" />
                                Website: {{ company.website || '-' }}
                            </span>
                        </div>
                    </div>

                    <div class="mt-6 rounded-xl border border-gray-200 p-4">
                        <div
                            class="flex flex-wrap items-center justify-between gap-2"
                        >
                            <h2 class="text-sm font-semibold text-sm-navy">
                                Ulasan & Rating
                            </h2>
                            <span class="text-xs text-sm-card/60"
                                >{{ company.review_count }} ulasan</span
                            >
                        </div>

                        <div
                            v-if="company.review_count > 0"
                            class="mt-4 rounded-xl border border-gray-100 bg-gray-50/60 p-3"
                        >
                            <p
                                class="mb-2 text-[11px] font-medium text-sm-card/60"
                            >
                                Sebaran rating
                            </p>
                            <RatingBreakdown
                                :breakdown="company.rating_breakdown ?? {}"
                                :total="company.review_count"
                            />
                        </div>

                        <div
                            v-if="company.can_review"
                            class="mt-4 rounded-xl border border-gray-100 bg-gray-50 p-4"
                        >
                            <p class="text-sm font-semibold text-sm-navy">
                                Beri ulasan
                            </p>
                            <form
                                class="mt-3 space-y-3"
                                @submit.prevent="submitReview"
                            >
                                <div class="flex items-center gap-1.5">
                                    <button
                                        v-for="value in 5"
                                        :key="value"
                                        type="button"
                                        class="rounded p-0.5"
                                        @click="reviewForm.rating = value"
                                    >
                                        <Star
                                            class="h-6 w-6"
                                            :class="
                                                value <= reviewForm.rating
                                                    ? 'fill-amber-400 text-amber-400'
                                                    : 'text-gray-300'
                                            "
                                        />
                                    </button>
                                    <span
                                        class="text-sm font-semibold text-sm-navy"
                                        >{{ reviewForm.rating }}/5</span
                                    >
                                </div>
                                <InputError
                                    :message="reviewForm.errors.rating"
                                />
                                <textarea
                                    v-model="reviewForm.comment"
                                    rows="3"
                                    maxlength="1000"
                                    class="w-full resize-y rounded-lg border border-gray-300 px-3 py-2 text-sm outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                                    placeholder="Tulis ulasan (opsional)"
                                ></textarea>
                                <InputError
                                    :message="reviewForm.errors.comment"
                                />
                                <button
                                    type="submit"
                                    :disabled="reviewForm.processing"
                                    class="inline-flex h-10 items-center justify-center rounded-lg bg-sm-red px-4 text-xs font-semibold text-white hover:bg-sm-red-dark disabled:opacity-60"
                                >
                                    Kirim Ulasan
                                </button>
                            </form>
                        </div>

                        <div v-if="company.can_report" class="mt-4">
                            <button
                                type="button"
                                class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-red-200 bg-red-50 px-3 text-xs font-semibold text-red-700 hover:bg-red-100"
                                @click="showReportForm = !showReportForm"
                            >
                                <Flag class="h-3.5 w-3.5" />
                                {{
                                    showReportForm
                                        ? 'Tutup Laporan'
                                        : 'Laporkan Akun'
                                }}
                            </button>
                            <form
                                v-if="showReportForm"
                                class="mt-3 space-y-3 rounded-xl border border-red-100 bg-red-50/40 p-4"
                                @submit.prevent="submitReport"
                            >
                                <div>
                                    <label
                                        class="mb-1 block text-xs font-semibold text-sm-navy"
                                        >Alasan
                                        <span class="text-sm-red"
                                            >*</span
                                        ></label
                                    >
                                    <select
                                        v-model="reportForm.reason"
                                        class="h-10 w-full rounded-lg border border-gray-300 bg-white px-3 text-sm outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                                    >
                                        <option value="">Pilih alasan</option>
                                        <option value="Penipuan">
                                            Penipuan
                                        </option>
                                        <option value="Spam">Spam</option>
                                        <option value="Informasi palsu">
                                            Informasi palsu
                                        </option>
                                        <option value="Perilaku tidak pantas">
                                            Perilaku tidak pantas
                                        </option>
                                        <option value="Lainnya">Lainnya</option>
                                    </select>
                                    <InputError
                                        :message="reportForm.errors.reason"
                                    />
                                </div>
                                <textarea
                                    v-model="reportForm.description"
                                    rows="3"
                                    maxlength="2000"
                                    class="w-full resize-y rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                                    placeholder="Detail laporan (opsional)"
                                ></textarea>
                                <InputError
                                    :message="reportForm.errors.description"
                                />
                                <button
                                    type="submit"
                                    :disabled="reportForm.processing"
                                    class="inline-flex h-10 items-center justify-center rounded-lg bg-red-600 px-4 text-xs font-semibold text-white hover:bg-red-700 disabled:opacity-60"
                                >
                                    Kirim Laporan
                                </button>
                            </form>
                        </div>

                        <div
                            v-if="reviews.length === 0"
                            class="mt-4 text-sm text-sm-card/60"
                        >
                            Belum ada ulasan.
                        </div>
                        <ul v-else class="mt-4 divide-y divide-gray-100">
                            <li
                                v-for="review in reviews"
                                :key="review.id"
                                class="flex gap-3 py-4"
                            >
                                <Avatar class="size-9 shrink-0">
                                    <AvatarImage
                                        v-if="review.reviewer_avatar"
                                        :src="review.reviewer_avatar"
                                        :alt="review.reviewer_name"
                                    />
                                    <AvatarFallback
                                        class="bg-sm-card text-xs font-semibold text-white"
                                        >{{
                                            getInitials(review.reviewer_name)
                                        }}</AvatarFallback
                                    >
                                </Avatar>
                                <div class="min-w-0 flex-1">
                                    <div
                                        class="flex flex-wrap items-center gap-x-2 gap-y-1"
                                    >
                                        <p
                                            class="text-sm font-semibold text-sm-navy"
                                        >
                                            {{ review.reviewer_name }}
                                        </p>
                                        <span
                                            v-if="review.reviewer_role"
                                            class="rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-medium text-gray-600"
                                            >{{ review.reviewer_role }}</span
                                        >
                                        <span
                                            class="text-[11px] text-gray-400"
                                            >{{
                                                formatDate(review.created_at)
                                            }}</span
                                        >
                                    </div>
                                    <p class="mt-1 flex items-center gap-0.5">
                                        <Star
                                            v-for="index in 5"
                                            :key="index"
                                            class="size-3.5"
                                            :class="
                                                index <= review.rating
                                                    ? 'fill-amber-400 text-amber-400'
                                                    : 'text-gray-300'
                                            "
                                        />
                                    </p>
                                    <p
                                        v-if="review.comment"
                                        class="mt-2 text-sm text-sm-card/80"
                                    >
                                        {{ review.comment }}
                                    </p>
                                    <p
                                        v-if="review.event_title"
                                        class="mt-1 text-[11px] text-gray-400"
                                    >
                                        Kerja sama: {{ review.event_title }}
                                    </p>
                                </div>
                            </li>
                        </ul>
                    </div>
                </div>

                <!-- ===================== TAB CAMPAIGN ===================== -->
                <div v-else class="p-5 sm:p-7">
                    <div
                        v-if="campaigns.length"
                        class="grid gap-5 md:grid-cols-2"
                    >
                        <CampaignCard
                            v-for="campaign in campaigns"
                            :key="campaign.id"
                            :campaign="campaign"
                        />
                    </div>

                    <div v-else>
                        <CampaignEmptyState />

                        <div v-if="canSendProposal" class="mt-5 text-center">
                            <button
                                type="button"
                                class="inline-flex h-10 items-center gap-2 rounded-lg bg-sm-red px-4 text-xs font-semibold text-white transition-colors hover:bg-sm-red-dark"
                                @click="openSendModal"
                            >
                                <Send class="h-4 w-4" />
                                Kirim Proposal Berdasarkan Profil
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <SendProposalModal
            v-model:open="modalOpen"
            :recommendation="sendTarget"
            :proposals="proposals"
            :default-proposal-id="defaultProposalId"
        />
    </div>
</template>
