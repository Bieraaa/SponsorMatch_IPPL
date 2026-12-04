<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Building2,
    CalendarDays,
    Flag,
    Mail,
    Phone,
    Star,
    UserRound,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import RatingBreakdown from '@/components/RatingBreakdown.vue';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { getInitials } from '@/composables/useInitials';

type Account = {
    id: number;
    name: string;
    person_name: string;
    role_label: string;
    field: string | null;
    email: string;
    phone: string | null;
    jabatan: string | null;
    avatar_url: string | null;
    rating: number;
    review_count: number;
    rating_breakdown: Record<number, number>;
    joined_at: string | null;
    is_self: boolean;
    can_review: boolean;
    review_tracking_id: number | null;
    can_report: boolean;
};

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

const props = defineProps<{
    account: Account;
    reviews: ReviewItem[];
}>();

const reviewForm = useForm({ rating: 5, comment: '' });
const reportForm = useForm({ reason: '', description: '' });
const showReportForm = ref(false);

function submitReview(): void {
    reviewForm.post(`/accounts/${props.account.id}/reviews`, {
        preserveScroll: true,
        onSuccess: () => reviewForm.reset('comment'),
    });
}

function submitReport(): void {
    reportForm.post(`/accounts/${props.account.id}/report`, {
        preserveScroll: true,
        onSuccess: () => {
            reportForm.reset();
            showReportForm.value = false;
        },
    });
}

const joinedLabel = computed(() => {
    if (!props.account.joined_at) {
        return null;
    }

    return new Date(props.account.joined_at).toLocaleDateString('id-ID', {
        month: 'long',
        year: 'numeric',
    });
});

function formatDate(value: string | null): string {
    if (!value) {
        return 'Baru saja';
    }

    return new Date(value).toLocaleDateString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    });
}
</script>

<template>
    <Head :title="account.name" />

    <div class="min-h-full bg-[#f7f8fa] pb-10">
        <div class="mx-auto w-full max-w-[1180px] px-4 py-6 xl:px-0">
            <Link
                href="/dashboard"
                class="inline-flex items-center gap-1.5 text-sm font-medium text-sm-card/70 transition-colors hover:text-sm-navy"
            >
                <ArrowLeft class="size-4" />
                Kembali ke dashboard
            </Link>

            <section
                class="mt-4 overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm"
            >
                <div class="h-28 bg-gradient-to-r from-sm-navy to-sm-card" />

                <div class="px-6 pb-6">
                    <div
                        class="-mt-12 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between"
                    >
                        <div class="flex items-end gap-4">
                            <Avatar
                                class="size-24 rounded-2xl ring-4 ring-white"
                            >
                                <AvatarImage
                                    v-if="account.avatar_url"
                                    :src="account.avatar_url"
                                    :alt="account.name"
                                />
                                <AvatarFallback
                                    class="rounded-2xl bg-sm-card text-2xl font-semibold text-white"
                                >
                                    {{ getInitials(account.name) }}
                                </AvatarFallback>
                            </Avatar>

                            <div class="pb-1">
                                <h1 class="text-2xl font-semibold text-sm-navy">
                                    {{ account.name }}
                                </h1>
                                <p
                                    class="mt-1 flex flex-wrap items-center gap-2 text-sm text-sm-card/70"
                                >
                                    <span
                                        class="rounded-full bg-sm-navy/5 px-2.5 py-1 text-[11px] font-semibold text-sm-navy"
                                    >
                                        {{ account.role_label }}
                                    </span>
                                    <span v-if="account.field">
                                        {{ account.field }}
                                    </span>
                                </p>
                            </div>
                        </div>

                        <div class="flex items-center gap-3">
                            <div
                                class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-2 text-center"
                            >
                                <p
                                    class="flex items-center justify-center gap-1 text-lg font-semibold text-amber-700"
                                >
                                    <Star
                                        class="size-4 fill-amber-400 text-amber-400"
                                    />
                                    {{
                                        account.rating > 0
                                            ? account.rating.toFixed(1)
                                            : '-'
                                    }}
                                </p>
                                <p
                                    class="text-[10px] font-medium text-amber-700/80"
                                >
                                    {{ account.review_count }} ulasan
                                </p>
                            </div>

                            <Link
                                v-if="account.is_self"
                                href="/settings/profile"
                                class="rounded-lg border border-gray-300 px-3 py-2 text-xs font-semibold text-sm-navy transition-colors hover:bg-gray-50"
                            >
                                Edit profil
                            </Link>
                        </div>
                    </div>

                    <div class="mt-6 grid gap-3 sm:grid-cols-2">
                        <div
                            class="flex items-center gap-3 rounded-xl border border-gray-100 bg-gray-50/70 px-4 py-3"
                        >
                            <Mail class="size-4 shrink-0 text-sm-card/60" />
                            <div class="min-w-0">
                                <p
                                    class="text-[10px] font-medium tracking-wide text-gray-400 uppercase"
                                >
                                    Email
                                </p>
                                <p class="truncate text-sm text-sm-navy">
                                    {{ account.email }}
                                </p>
                            </div>
                        </div>

                        <div
                            class="flex items-center gap-3 rounded-xl border border-gray-100 bg-gray-50/70 px-4 py-3"
                        >
                            <Phone class="size-4 shrink-0 text-sm-card/60" />
                            <div class="min-w-0">
                                <p
                                    class="text-[10px] font-medium tracking-wide text-gray-400 uppercase"
                                >
                                    Telepon
                                </p>
                                <p class="truncate text-sm text-sm-navy">
                                    {{ account.phone || 'Belum diisi' }}
                                </p>
                            </div>
                        </div>

                        <div
                            class="flex items-center gap-3 rounded-xl border border-gray-100 bg-gray-50/70 px-4 py-3"
                        >
                            <UserRound
                                class="size-4 shrink-0 text-sm-card/60"
                            />
                            <div class="min-w-0">
                                <p
                                    class="text-[10px] font-medium tracking-wide text-gray-400 uppercase"
                                >
                                    Penanggung jawab
                                </p>
                                <p class="truncate text-sm text-sm-navy">
                                    {{ account.person_name }}
                                    <span
                                        v-if="account.jabatan"
                                        class="text-sm-card/60"
                                    >
                                        · {{ account.jabatan }}
                                    </span>
                                </p>
                            </div>
                        </div>

                        <div
                            class="flex items-center gap-3 rounded-xl border border-gray-100 bg-gray-50/70 px-4 py-3"
                        >
                            <CalendarDays
                                class="size-4 shrink-0 text-sm-card/60"
                            />
                            <div class="min-w-0">
                                <p
                                    class="text-[10px] font-medium tracking-wide text-gray-400 uppercase"
                                >
                                    Bergabung
                                </p>
                                <p class="truncate text-sm text-sm-navy">
                                    {{ joinedLabel || 'Baru bergabung' }}
                                </p>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <section
                class="mt-5 overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm"
            >
                <div
                    class="flex items-center justify-between border-b border-gray-100 px-6 py-4"
                >
                    <h2 class="text-base font-semibold text-sm-navy">Ulasan</h2>
                    <span class="text-xs text-sm-card/60"
                        >{{ account.review_count }} ulasan diterima</span
                    >
                </div>

                <div
                    v-if="account.review_count > 0"
                    class="border-b border-gray-100 px-6 py-4"
                >
                    <p class="mb-2 text-[11px] font-medium text-sm-card/60">
                        Sebaran rating
                    </p>
                    <RatingBreakdown
                        :breakdown="account.rating_breakdown"
                        :total="account.review_count"
                    />
                </div>

                <div
                    v-if="account.can_review"
                    class="border-b border-gray-100 px-6 py-4"
                >
                    <p class="text-sm font-semibold text-sm-navy">
                        Beri ulasan & rating
                    </p>
                    <p class="mt-1 text-[11px] text-sm-card/60">
                        Anda memiliki kolaborasi selesai dengan akun ini.
                    </p>
                    <form class="mt-3 space-y-3" @submit.prevent="submitReview">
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
                            <span class="text-sm font-semibold text-sm-navy"
                                >{{ reviewForm.rating }}/5</span
                            >
                        </div>
                        <InputError :message="reviewForm.errors.rating" />
                        <textarea
                            v-model="reviewForm.comment"
                            rows="3"
                            maxlength="1000"
                            class="w-full resize-y rounded-lg border border-gray-300 px-3 py-2 text-sm outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                            placeholder="Tulis ulasan (opsional)"
                        ></textarea>
                        <InputError :message="reviewForm.errors.comment" />
                        <button
                            type="submit"
                            :disabled="reviewForm.processing"
                            class="inline-flex h-10 items-center justify-center rounded-lg bg-sm-red px-4 text-xs font-semibold text-white hover:bg-sm-red-dark disabled:opacity-60"
                        >
                            Kirim Ulasan
                        </button>
                    </form>
                </div>

                <div
                    v-if="account.can_report"
                    class="border-b border-gray-100 px-6 py-4"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <div>
                            <p class="text-sm font-semibold text-sm-navy">
                                Laporkan akun
                            </p>
                            <p class="text-[11px] text-sm-card/60">
                                Laporkan jika ada perilaku tidak pantas atau
                                penipuan.
                            </p>
                        </div>
                        <button
                            type="button"
                            class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-red-200 bg-red-50 px-3 text-xs font-semibold text-red-700 hover:bg-red-100"
                            @click="showReportForm = !showReportForm"
                        >
                            <Flag class="h-3.5 w-3.5" />
                            {{ showReportForm ? 'Tutup' : 'Laporkan' }}
                        </button>
                    </div>
                    <form
                        v-if="showReportForm"
                        class="mt-3 space-y-3"
                        @submit.prevent="submitReport"
                    >
                        <div>
                            <label
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                                >Alasan
                                <span class="text-sm-red">*</span></label
                            >
                            <select
                                v-model="reportForm.reason"
                                class="h-10 w-full rounded-lg border border-gray-300 px-3 text-sm outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                            >
                                <option value="">Pilih alasan</option>
                                <option value="Penipuan">Penipuan</option>
                                <option value="Spam">Spam</option>
                                <option value="Informasi palsu">
                                    Informasi palsu
                                </option>
                                <option value="Perilaku tidak pantas">
                                    Perilaku tidak pantas
                                </option>
                                <option value="Lainnya">Lainnya</option>
                            </select>
                            <InputError :message="reportForm.errors.reason" />
                        </div>
                        <div>
                            <label
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                                >Detail (opsional)</label
                            >
                            <textarea
                                v-model="reportForm.description"
                                rows="3"
                                maxlength="2000"
                                class="w-full resize-y rounded-lg border border-gray-300 px-3 py-2 text-sm outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                                placeholder="Jelaskan masalahnya"
                            ></textarea>
                            <InputError
                                :message="reportForm.errors.description"
                            />
                        </div>
                        <button
                            type="submit"
                            :disabled="reportForm.processing"
                            class="inline-flex h-10 items-center justify-center rounded-lg bg-red-600 px-4 text-xs font-semibold text-white hover:bg-red-700 disabled:opacity-60"
                        >
                            Kirim Laporan
                        </button>
                    </form>
                </div>

                <div v-if="reviews.length === 0" class="px-6 py-10 text-center">
                    <Building2 class="mx-auto size-8 text-gray-300" />
                    <p class="mt-2 text-sm font-medium text-sm-navy">
                        Belum ada ulasan
                    </p>
                    <p class="mt-1 text-xs text-sm-card/60">
                        Ulasan muncul setelah kerja sama dengan akun ini
                        selesai.
                    </p>
                </div>

                <ul v-else class="divide-y divide-gray-100">
                    <li
                        v-for="review in reviews"
                        :key="review.id"
                        class="flex gap-3 px-6 py-4"
                    >
                        <Avatar class="size-9 shrink-0">
                            <AvatarImage
                                v-if="review.reviewer_avatar"
                                :src="review.reviewer_avatar"
                                :alt="review.reviewer_name"
                            />
                            <AvatarFallback
                                class="bg-sm-card text-xs font-semibold text-white"
                            >
                                {{ getInitials(review.reviewer_name) }}
                            </AvatarFallback>
                        </Avatar>

                        <div class="min-w-0 flex-1">
                            <div
                                class="flex flex-wrap items-center gap-x-2 gap-y-1"
                            >
                                <p class="text-sm font-semibold text-sm-navy">
                                    {{ review.reviewer_name }}
                                </p>
                                <span
                                    v-if="review.reviewer_role"
                                    class="rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-medium text-gray-600"
                                >
                                    {{ review.reviewer_role }}
                                </span>
                                <span class="text-[11px] text-gray-400">
                                    {{ formatDate(review.created_at) }}
                                </span>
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
            </section>
        </div>
    </div>
</template>
