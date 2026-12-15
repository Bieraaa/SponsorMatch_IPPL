<script setup lang="ts">
import { computed } from 'vue';
import StatSummaryCards, {
    type StatCardIcon,
    type StatCardTone,
    type StatSummaryCardItem,
} from '@/components/layout/StatSummaryCards.vue';
import type { ProposalStat, ProposalStatKey } from '@/types/proposal';

/**
 * Lima kartu statistik proposal (Terkirim, Disetujui, Menunggu Respons,
 * Ditolak, dan Selesai) memakai komponen kartu ringkasan bersama.
 */
const props = defineProps<{
    stats: ProposalStat[];
}>();

const visualMap: Record<
    ProposalStatKey,
    { icon: StatCardIcon; tone: StatCardTone }
> = {
    sent: { icon: 'send', tone: 'blue' },
    approved: { icon: 'check', tone: 'emerald' },
    waiting: { icon: 'clock', tone: 'amber' },
    rejected: { icon: 'x', tone: 'red' },
    completed: { icon: 'flag', tone: 'slate' },
};

const cards = computed<StatSummaryCardItem[]>(() =>
    props.stats.map((stat) => {
        const visual = visualMap[stat.key] ?? visualMap.sent;

        return {
            key: stat.key,
            label: stat.label,
            value: stat.value,
            icon: visual.icon,
            tone: visual.tone,
            change: stat.change,
            windowLabel: stat.windowLabel ?? null,
        };
    }),
);
</script>

<template>
    <StatSummaryCards :cards="cards" aria-label="Statistik proposal" />
</template>
