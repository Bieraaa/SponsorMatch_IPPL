<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowUpRight, MessageSquareQuote, Star } from '@lucide/vue';
import { computed, ref } from 'vue';
import PageHeader from '@/components/layout/PageHeader.vue';
import PageShell from '@/components/layout/PageShell.vue';
import RatingBreakdown from '@/components/RatingBreakdown.vue';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { getInitials } from '@/composables/useInitials';

type ReviewSummary = {
    rating: number | null;
    review_count: number;
    breakdown: Record<number, number>;
};

type ReviewItem = {
    id: number;
    rating: number;
    comment: string | null;
    created_at: string | null;
    counterpart_name: string;
    counterpart_avatar: string | null;
    counterpart_role: string | null;
    counterpart_url: string | null;
    event_title: string | null;
};

const props = defineProps<{
    summary: ReviewSummary;
    received: ReviewItem[];
    written: ReviewItem[];
    publicProfileUrl: string | null;
}>();

type Tab = 'received' | 'written';
const activeTab = ref<Tab>('received');

const tabs = computed(() => [
    {
        key: 'received' as Tab,
        label: 'Ulasan diterima',
        count: props.received.length,
    },
    {
        key: 'written' as Tab,
        label: 'Ulasan saya',
        count: props.written.length,
    },
]);

const visibleReviews = computed(() =>
    activeTab.value === 'received' ? props.received : props.written,
);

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

function roundedRating(value: number | null): number {
    return value === null ? 0 : Math.round(value);
}

function formatRating(value: number | null): string {
    return value === null ? '—' : value.toFixed(1);
}
</script>

<template>
    <Head title="Ulasan" />

    <PageShell>
        <PageHeader
            title="Ulasan"
            description="Semua ulasan yang Anda terima dan berikan setelah kerja sama selesai. Ulasan yang diterima juga tampil di profil publik Anda."
        >
            <template #actions>
                <Link
                    v-if="publicProfileUrl"
                    :href="publicProfileUrl"
                    class="inline-flex h-10 items-center gap-2 rounded-lg border border-gray-200 bg-white px-4 text-xs font-semibold text-sm-navy hover:bg-gray-50"
                >
                    <ArrowUpRight class="size-4" />
                    Lihat profil publik
                </Link>
            </template>
        </PageHeader>

        <section
            class="mt-6 grid gap-4 rounded-2xl border border-gray-200 bg-white p-5 shadow-sm sm:grid-cols-[auto_1fr] sm:items-center sm:gap-8 sm:p-6"
            aria-label="Ringkasan rating"
        >
            <div class="flex items-center gap-4">
                <div class="text-center">
                    <p class="text-4xl leading-none font-bold text-sm-navy">
                        {{ formatRating(summary.rating) }}
                    </p>
                    <p class="mt-1 text-[11px] font-medium text-sm-card/60">
                        dari 5
                    </p>
                </div>
                <div>
                    <div
                        class="flex items-center gap-0.5"
                        :aria-label="`Rating ${formatRating(summary.rating)} dari 5`"
                    >
                        <Star
                            v-for="star in 5"
                            :key="`summary-${star}`"
                            class="size-4"
                            :class="
                                star <= roundedRating(summary.rating)
                                    ? 'fill-amber-400 text-amber-400'
                                    : 'text-gray-300'
                            "
                            aria-hidden="true"
                        />
                    </div>
                    <p class="mt-1 text-xs text-sm-card/70">
                        {{ summary.review_count }} ulasan diterima
                    </p>
                </div>
            </div>

            <div class="min-w-0">
                <RatingBreakdown
                    v-if="summary.review_count > 0"
                    :breakdown="summary.breakdown"
                    :total="summary.review_count"
                />
                <p v-else class="text-xs text-sm-card/60">
                    Belum ada ulasan. Rating akan muncul setelah mitra kerja
                    sama mengirim ulasan.
                </p>
            </div>
        </section>

        <div class="mt-6 flex flex-wrap gap-2" role="tablist">
            <button
                v-for="tab in tabs"
                :key="tab.key"
                type="button"
                role="tab"
                :aria-selected="activeTab === tab.key"
                class="inline-flex h-9 items-center gap-2 rounded-lg border px-3 text-xs font-semibold transition-colors"
                :class="
                    activeTab === tab.key
                        ? 'border-sm-red bg-sm-red text-white'
                        : 'border-gray-200 bg-white text-sm-navy hover:bg-gray-50'
                "
                @click="activeTab = tab.key"
            >
                {{ tab.label }}
                <span
                    class="rounded-full px-1.5 py-0.5 text-[10px]"
                    :class="
                        activeTab === tab.key
                            ? 'bg-white/20'
                            : 'bg-gray-100 text-gray-600'
                    "
                >
                    {{ tab.count }}
                </span>
            </button>
        </div>

        <section
            class="mt-4 overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm"
        >
            <div
                v-if="visibleReviews.length === 0"
                class="flex flex-col items-center justify-center px-6 py-14 text-center"
            >
                <span
                    class="flex size-12 items-center justify-center rounded-full bg-gray-100 text-gray-400"
                    aria-hidden="true"
                >
                    <MessageSquareQuote class="size-6" />
                </span>
                <p class="mt-3 font-semibold text-sm-navy">
                    {{
                        activeTab === 'received'
                            ? 'Belum ada ulasan diterima'
                            : 'Belum ada ulasan yang Anda berikan'
                    }}
                </p>
                <p class="mt-1 max-w-md text-sm text-sm-card/60">
                    {{
                        activeTab === 'received'
                            ? 'Ulasan dari mitra akan muncul di sini setelah kerja sama selesai.'
                            : 'Beri ulasan lewat halaman Riwayat Kolaborasi setelah kerja sama selesai.'
                    }}
                </p>
            </div>

            <ul v-else class="divide-y divide-gray-100">
                <li
                    v-for="review in visibleReviews"
                    :key="`${activeTab}-${review.id}`"
                    class="flex gap-3 p-5 sm:gap-4 sm:p-6"
                >
                    <Avatar class="size-10 shrink-0">
                        <AvatarImage
                            v-if="review.counterpart_avatar"
                            :src="review.counterpart_avatar"
                            :alt="review.counterpart_name"
                        />
                        <AvatarFallback
                            class="bg-sm-card text-xs font-semibold text-white"
                        >
                            {{ getInitials(review.counterpart_name) || '?' }}
                        </AvatarFallback>
                    </Avatar>

                    <div class="min-w-0 flex-1">
                        <div
                            class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between"
                        >
                            <div class="min-w-0">
                                <p class="text-[11px] text-sm-card/60">
                                    {{
                                        activeTab === 'received'
                                            ? 'Dari'
                                            : 'Untuk'
                                    }}
                                </p>
                                <div
                                    class="flex flex-wrap items-center gap-x-2 gap-y-1"
                                >
                                    <Link
                                        v-if="review.counterpart_url"
                                        :href="review.counterpart_url"
                                        class="truncate text-sm font-semibold text-sm-navy hover:underline"
                                    >
                                        {{ review.counterpart_name }}
                                    </Link>
                                    <span
                                        v-else
                                        class="truncate text-sm font-semibold text-sm-navy"
                                    >
                                        {{ review.counterpart_name }}
                                    </span>
                                    <span
                                        v-if="review.counterpart_role"
                                        class="rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-medium text-gray-600"
                                    >
                                        {{ review.counterpart_role }}
                                    </span>
                                    <span class="text-[11px] text-gray-400">
                                        {{ formatDate(review.created_at) }}
                                    </span>
                                </div>
                            </div>

                            <div
                                class="flex shrink-0 items-center gap-0.5"
                                :aria-label="`${review.rating} dari 5 bintang`"
                            >
                                <Star
                                    v-for="star in 5"
                                    :key="`${review.id}-${star}`"
                                    class="size-4"
                                    :class="
                                        star <= review.rating
                                            ? 'fill-amber-400 text-amber-400'
                                            : 'text-gray-300'
                                    "
                                    aria-hidden="true"
                                />
                            </div>
                        </div>

                        <p
                            v-if="review.event_title"
                            class="mt-3 text-xs font-medium text-sm-red"
                        >
                            Kerja sama: {{ review.event_title }}
                        </p>

                        <p class="mt-2 text-sm leading-relaxed text-sm-card/80">
                            {{
                                review.comment ||
                                'Tidak ada komentar pada ulasan ini.'
                            }}
                        </p>
                    </div>
                </li>
            </ul>
        </section>
    </PageShell>
</template>
