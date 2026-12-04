<script setup lang="ts">
import { Star } from '@lucide/vue';
import { computed } from 'vue';

/**
 * Sebaran bintang 5→1 untuk sebuah ringkasan rating.
 *
 * Angka mentah ditampilkan agar pengguna tahu berapa ulasan yang membentuk
 * rata-rata — bukan hanya satu angka yang bisa terasa "kosong".
 */
const props = defineProps<{
    breakdown: Record<number, number>;
    total: number;
}>();

const stars = [5, 4, 3, 2, 1];

const counts = computed<Record<number, number>>(() => ({
    5: Number(props.breakdown[5] ?? 0),
    4: Number(props.breakdown[4] ?? 0),
    3: Number(props.breakdown[3] ?? 0),
    2: Number(props.breakdown[2] ?? 0),
    1: Number(props.breakdown[1] ?? 0),
}));

function percent(value: number): number {
    if (props.total <= 0) {
        return 0;
    }

    return Math.round((value / props.total) * 100);
}
</script>

<template>
    <div class="space-y-1.5">
        <div
            v-for="star in stars"
            :key="star"
            class="flex items-center gap-2 text-[11px] text-sm-card/60"
        >
            <span class="w-3 text-right font-medium text-sm-navy">{{
                star
            }}</span>
            <Star class="size-3 shrink-0 fill-amber-400 text-amber-400" />
            <div
                class="h-1.5 min-w-16 flex-1 overflow-hidden rounded-full bg-gray-100"
            >
                <div
                    class="h-full rounded-full bg-amber-400 transition-[width] duration-300"
                    :style="{ width: `${percent(counts[star])}%` }"
                />
            </div>
            <span class="w-6 text-right tabular-nums">{{ counts[star] }}</span>
        </div>
    </div>
</template>
