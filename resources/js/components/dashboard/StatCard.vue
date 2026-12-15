<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { TrendingDown, TrendingUp } from '@lucide/vue';
import { computed, type Component } from 'vue';

/**
 * Kartu statistik standar dashboard (EO, perusahaan, dan admin).
 *
 * Desain disamakan dengan `StatSummaryCards.vue` (Proposal Saya, Campaign Saya,
 * Penawaran, Proposal Masuk, Riwayat Kolaborasi): label & angka di kiri, ikon
 * kotak membulat lembut di kanan atas, serta indikator tren/keterangan dan
 * label jendela waktu di bawah. Jika `href` diisi, kartu menjadi tautan.
 */
const props = withDefaults(
    defineProps<{
        label: string;
        value: number | string;
        icon: Component;
        /** Class latar + warna ikon kotak lembut, mis. `bg-blue-50 text-blue-600`. */
        tone?: string;
        hint?: string | null;
        diff?: number | null;
        windowLabel?: string | null;
        href?: string | null;
    }>(),
    {
        tone: 'bg-red-50 text-sm-red',
        hint: null,
        diff: null,
        windowLabel: null,
        href: null,
    },
);

const tag = computed(() => (props.href ? Link : 'article'));

const diffClass = computed(() => {
    if (props.diff === null || props.diff === 0) {
        return 'text-gray-400';
    }

    return props.diff > 0 ? 'text-emerald-600' : 'text-sm-red';
});

const diffText = computed(() => {
    if (props.diff === null) {
        return '';
    }

    if (props.diff === 0) {
        return '—';
    }

    const sign = props.diff > 0 ? '+' : '';

    return `${sign}${props.diff} dibanding 30 hari lalu`;
});
</script>

<template>
    <component
        :is="tag"
        :href="href || undefined"
        class="flex h-full flex-col justify-between rounded-2xl border border-gray-200 bg-white p-4 shadow-sm transition-shadow hover:shadow-md"
    >
        <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <p
                    class="truncate text-[13px] font-medium text-gray-500"
                    :title="label"
                >
                    {{ label }}
                </p>
                <p
                    class="mt-1.5 text-[28px] leading-none font-semibold text-sm-navy"
                >
                    {{ value }}
                </p>
            </div>
            <span
                class="flex size-10 shrink-0 items-center justify-center rounded-xl"
                :class="tone"
            >
                <component :is="icon" class="size-5" :stroke-width="2" />
            </span>
        </div>

        <div class="mt-3 space-y-0.5">
            <p
                v-if="diff !== null"
                class="flex items-center gap-1 text-[11px] font-medium"
                :class="diffClass"
            >
                <TrendingUp v-if="diff > 0" class="size-3.5 shrink-0" />
                <TrendingDown v-else-if="diff < 0" class="size-3.5 shrink-0" />
                <span class="truncate">{{ diffText }}</span>
            </p>
            <p
                v-else-if="hint"
                class="line-clamp-2 text-[11px] font-medium text-gray-500"
                :title="hint"
            >
                {{ hint }}
            </p>

            <p
                v-if="windowLabel"
                class="text-[10px] font-medium tracking-wide text-gray-400"
            >
                {{ windowLabel }}
            </p>
        </div>
    </component>
</template>
