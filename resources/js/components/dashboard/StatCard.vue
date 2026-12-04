<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, type Component } from 'vue';

/**
 * Kartu statistik standar dashboard.
 *
 * Satu markup dipakai EO, perusahaan, dan admin supaya tinggi kartu, ukuran
 * ikon, angka, dan jarak antar-elemen selalu sama. Jika `href` diisi, kartu
 * menjadi tautan yang bisa diklik.
 */
const props = withDefaults(
    defineProps<{
        label: string;
        value: number | string;
        icon: Component;
        /** Class latar lingkaran ikon, mis. `bg-sm-red` atau `bg-blue-500`. */
        tone?: string;
        hint?: string | null;
        diff?: number | null;
        href?: string | null;
    }>(),
    {
        tone: 'bg-sm-red',
        hint: null,
        diff: null,
        href: null,
    },
);

const tag = computed(() => (props.href ? Link : 'div'));
</script>

<template>
    <component
        :is="tag"
        :href="href || undefined"
        class="flex h-full min-h-[116px] items-start gap-3 rounded-2xl border border-gray-200 bg-white p-4 shadow-sm"
        :class="href ? 'transition-shadow hover:shadow-md' : ''"
    >
        <span
            class="flex h-12 w-12 shrink-0 items-center justify-center rounded-full text-white"
            :class="tone"
        >
            <component :is="icon" class="h-6 w-6" />
        </span>

        <div class="min-w-0 flex-1">
            <p class="truncate text-sm font-semibold text-sm-navy">
                {{ label }}
            </p>
            <p
                class="mt-0.5 text-[30px] leading-tight font-bold text-sm-navy xl:text-[32px]"
            >
                {{ value }}
            </p>
            <p
                v-if="diff !== null"
                class="mt-1 line-clamp-2 min-h-[2.4em] text-[11px] leading-snug"
                :class="diff >= 0 ? 'text-emerald-600' : 'text-sm-red'"
            >
                {{ diff >= 0 ? '+' : '' }}{{ diff }} dibanding 30 hari lalu
            </p>
            <p
                v-else-if="hint"
                class="mt-1 line-clamp-2 min-h-[2.4em] text-[11px] leading-snug text-sm-card/60"
            >
                {{ hint }}
            </p>
        </div>
    </component>
</template>
