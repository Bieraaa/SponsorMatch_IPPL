<script setup lang="ts">
import {
    Check,
    ClipboardList,
    Clock,
    FileText,
    Flag,
    Handshake,
    Inbox,
    Megaphone,
    MessageCircle,
    Send,
    TrendingDown,
    TrendingUp,
    Users,
    X,
} from '@lucide/vue';
import { computed } from 'vue';
import type { Component } from 'vue';

export type StatCardTone =
    | 'blue'
    | 'emerald'
    | 'amber'
    | 'red'
    | 'slate'
    | 'indigo'
    | 'purple';

export type StatCardIcon =
    | 'send'
    | 'inbox'
    | 'check'
    | 'clock'
    | 'x'
    | 'flag'
    | 'list'
    | 'megaphone'
    | 'file'
    | 'handshake'
    | 'message'
    | 'users';

export type StatSummaryCardItem = {
    key: string;
    label: string;
    value: number;
    icon: StatCardIcon;
    tone: StatCardTone;
    /** Jendela waktu data, mis. "30 hari terakhir" atau "Total keseluruhan". */
    windowLabel?: string | null;
    /**
     * Persen perubahan dibanding periode sebelumnya.
     * - `undefined`: kartu total (tidak memakai pembanding periode).
     * - `null`: tidak ada pembanding -> tampilkan "—".
     */
    change?: number | null;
    /** Keterangan ringkas untuk kartu total. */
    hint?: string | null;
};

const props = withDefaults(
    defineProps<{
        cards: StatSummaryCardItem[];
        ariaLabel?: string;
    }>(),
    {
        ariaLabel: 'Ringkasan statistik',
    },
);

const iconMap: Record<StatCardIcon, Component> = {
    send: Send,
    inbox: Inbox,
    check: Check,
    clock: Clock,
    x: X,
    flag: Flag,
    list: ClipboardList,
    megaphone: Megaphone,
    file: FileText,
    handshake: Handshake,
    message: MessageCircle,
    users: Users,
};

const toneMap: Record<StatCardTone, string> = {
    blue: 'bg-blue-50 text-blue-600',
    emerald: 'bg-emerald-50 text-emerald-600',
    amber: 'bg-amber-50 text-amber-600',
    red: 'bg-red-50 text-sm-red',
    slate: 'bg-slate-100 text-slate-600',
    indigo: 'bg-indigo-50 text-indigo-600',
    purple: 'bg-purple-50 text-purple-600',
};

const gridClass = computed(() => {
    if (props.cards.length >= 5) {
        return 'grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5';
    }

    if (props.cards.length === 3) {
        return 'grid grid-cols-1 gap-4 sm:grid-cols-3';
    }

    return 'grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4';
});

const resolvedCards = computed(() =>
    props.cards.map((card) => ({
        ...card,
        iconComponent: iconMap[card.icon] ?? Send,
        iconClass: toneMap[card.tone] ?? toneMap.blue,
    })),
);

function trendText(card: StatSummaryCardItem): string {
    if (card.change === null || card.change === undefined) {
        return '—';
    }

    const sign = card.change > 0 ? '+' : '';

    return `${sign}${card.change}% dari periode sebelumnya`;
}

function trendClass(card: StatSummaryCardItem): string {
    if (card.change === null || card.change === undefined) {
        return 'text-gray-400';
    }

    if (card.change > 0) {
        return 'text-emerald-600';
    }

    if (card.change < 0) {
        return 'text-sm-red';
    }

    return 'text-gray-500';
}
</script>

<template>
    <section :aria-label="ariaLabel" :class="gridClass">
        <article
            v-for="card in resolvedCards"
            :key="card.key"
            class="flex h-full flex-col justify-between rounded-2xl border border-gray-200 bg-white p-4 shadow-sm transition-shadow hover:shadow-md"
        >
            <div class="flex items-start justify-between gap-3">
                <div class="min-w-0">
                    <p
                        class="truncate text-[13px] font-medium text-gray-500"
                        :title="card.label"
                    >
                        {{ card.label }}
                    </p>
                    <p
                        class="mt-1.5 text-[28px] leading-none font-semibold text-sm-navy"
                    >
                        {{ card.value }}
                    </p>
                </div>
                <span
                    class="flex size-10 shrink-0 items-center justify-center rounded-xl"
                    :class="card.iconClass"
                >
                    <component
                        :is="card.iconComponent"
                        class="size-5"
                        :stroke-width="2"
                    />
                </span>
            </div>

            <div class="mt-3 space-y-0.5">
                <p
                    v-if="card.change !== undefined"
                    class="flex items-center gap-1 text-[11px] font-medium"
                    :class="trendClass(card)"
                >
                    <TrendingUp
                        v-if="card.change !== null && card.change > 0"
                        class="size-3.5 shrink-0"
                    />
                    <TrendingDown
                        v-else-if="card.change !== null && card.change < 0"
                        class="size-3.5 shrink-0"
                    />
                    <span class="truncate">{{ trendText(card) }}</span>
                </p>
                <p
                    v-else-if="card.hint"
                    class="line-clamp-1 text-[11px] font-medium text-gray-500"
                    :title="card.hint"
                >
                    {{ card.hint }}
                </p>

                <p
                    v-if="card.windowLabel"
                    class="text-[10px] font-medium tracking-wide text-gray-400"
                >
                    {{ card.windowLabel }}
                </p>
            </div>
        </article>
    </section>
</template>
