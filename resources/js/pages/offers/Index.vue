<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import {
    Building2,
    CalendarDays,
    Check,
    CircleAlert,
    FileText,
    Handshake,
    MapPin,
    Megaphone,
    RotateCcw,
    Wallet,
    X,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import StatSummaryCards, {
    type StatSummaryCardItem,
} from '@/components/layout/StatSummaryCards.vue';
import { formatRupiahInput, rupiahInputDigits } from '@/lib/utils';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { respond as respondOffer } from '@/routes/offers';

type OfferItem = {
    id: number;
    parent_id: number | null;
    status: string;
    status_label: string;
    from_me: boolean;
    can_respond: boolean;
    support_type: string;
    amount: number | null;
    description: string | null;
    benefits: string | null;
    reject_reason: string | null;
    event_ids: number[];
    events: {
        id: number;
        title: string;
        type: string | null;
        budget_needed: number | null;
    }[];
    available_events: {
        id: number;
        title: string;
        type: string | null;
        budget_needed: number | null;
    }[];
    created_at: string | null;
    proposal: {
        id: number;
        title: string;
        category: string | null;
        location?: string | null;
        period?: string | null;
        owner_name?: string | null;
        ended?: boolean;
        url: string;
    };
    company_name: string;
    counterpart_id?: number;
    counterpart_name: string;
    counterpart_avatar?: string | null;
    counterpart_url?: string | null;
    counterpart_role_label?: string;
    sender_name?: string;
    sender_role_label?: string;
    sender_avatar?: string | null;
    sender_url?: string | null;
    sender_label: string;
    campaign_title: string | null;
    deal: boolean;
    is_completed?: boolean;
};

type Counts = {
    all: number;
    action: number;
    negotiating: number;
    accepted: number;
    rejected: number;
    completed?: number;
};

type Filter = 'all' | 'action' | 'negotiating' | 'accepted' | 'rejected';
type RespondAction = 'accept' | 'reject' | 'counter';

const props = defineProps<{
    items: OfferItem[];
    counts: Counts;
    statCards?: StatSummaryCardItem[];
    supportTypes: string[];
    role: 'eo' | 'company';
}>();

const summaryCards = computed<StatSummaryCardItem[]>(
    () =>
        props.statCards ?? [
            {
                key: props.role === 'company' ? 'sent' : 'incoming',
                label:
                    props.role === 'company'
                        ? 'Penawaran Terkirim'
                        : 'Penawaran Masuk',
                value: props.counts.all,
                icon: props.role === 'company' ? 'send' : 'inbox',
                tone: 'blue',
                windowLabel: 'Total keseluruhan',
            },
            {
                key: 'approved',
                label: 'Disetujui',
                value: props.counts.accepted,
                icon: 'check',
                tone: 'emerald',
                windowLabel: 'Total keseluruhan',
            },
            {
                key: 'waiting',
                label: 'Menunggu Respons',
                value: props.counts.negotiating,
                icon: 'clock',
                tone: 'amber',
                windowLabel: 'Total keseluruhan',
            },
            {
                key: 'rejected',
                label: 'Ditolak',
                value: props.counts.rejected,
                icon: 'x',
                tone: 'red',
                windowLabel: 'Total keseluruhan',
            },
            {
                key: 'completed',
                label: 'Selesai',
                value: props.counts.completed ?? 0,
                icon: 'flag',
                tone: 'slate',
                windowLabel: 'Total keseluruhan',
            },
        ],
);

const activeFilter = ref<Filter>('all');
const activeOffer = ref<OfferItem | null>(null);
const mode = ref<RespondAction>('accept');
const dialogOpen = ref(false);
const eventIdsTouched = ref(false);

const form = useForm({
    action: 'accept' as RespondAction,
    reject_reason: '',
    support_type: 'Dana',
    amount: '',
    message: '',
    benefits: '',
    event_ids: [] as number[],
});

const tabs: { key: Filter; label: string }[] = [
    { key: 'all', label: 'Semua' },
    { key: 'action', label: 'Perlu Respons' },
    { key: 'negotiating', label: 'Negosiasi' },
    { key: 'accepted', label: 'Disetujui' },
    { key: 'rejected', label: 'Ditolak' },
];

const filtered = computed(() => {
    if (activeFilter.value === 'all') {
        return props.items;
    }

    if (activeFilter.value === 'action') {
        return props.items.filter((item) => item.can_respond);
    }

    if (activeFilter.value === 'negotiating') {
        return props.items.filter((item) =>
            ['pending', 'counter'].includes(item.status),
        );
    }

    return props.items.filter((item) => item.status === activeFilter.value);
});

const subtitle = computed(() =>
    props.role === 'company'
        ? 'Kelola penawaran yang Anda kirim ke Event Organizer dan penawaran balik yang perlu Anda respons.'
        : 'Kelola penawaran sponsor yang masuk dan kirim penawaran balik untuk mencapai kesepakatan.',
);

const dialogTitle = computed(() => {
    if (mode.value === 'accept') {
        return 'Setujui Penawaran';
    }

    if (mode.value === 'reject') {
        return 'Tolak Penawaran';
    }

    return 'Kirim Penawaran Balik';
});

const submitLabel = computed(() => {
    if (form.processing) {
        return 'Memproses...';
    }

    return mode.value === 'accept'
        ? 'Setujui Penawaran'
        : mode.value === 'reject'
          ? 'Tolak Penawaran'
          : 'Kirim Penawaran Balik';
});

function formatRupiah(value: number | null): string {
    return value === null ? '-' : `Rp ${value.toLocaleString('id-ID')}`;
}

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

function statusTone(status: string): string {
    if (status === 'accepted') {
        return 'bg-emerald-100 text-emerald-700';
    }

    if (status === 'rejected') {
        return 'bg-red-100 text-sm-red';
    }

    if (status === 'counter') {
        return 'bg-amber-100 text-amber-700';
    }

    return 'bg-blue-100 text-blue-700';
}

function openRespond(offer: OfferItem, action: RespondAction): void {
    activeOffer.value = offer;
    mode.value = action;
    form.reset();
    form.clearErrors();
    form.action = action;
    form.support_type = offer.support_type || 'Dana';
    form.amount = offer.amount === null ? '' : formatRupiahInput(offer.amount);
    form.event_ids = [...offer.event_ids];
    // Centang awal hanya untuk tampilan. Selama tidak disentuh, payload
    // counter sengaja TIDAK mengirim `event_ids` agar induk diwarisi.
    eventIdsTouched.value = false;
    dialogOpen.value = true;
}

function closeDialog(open: boolean): void {
    dialogOpen.value = open;

    if (!open) {
        activeOffer.value = null;
        form.reset();
        form.clearErrors();
    }
}

function submit(): void {
    if (activeOffer.value === null) {
        return;
    }

    form.transform((data) => {
        if (mode.value === 'counter' && !eventIdsTouched.value) {
            const payload: Record<string, unknown> = { ...data };
            delete payload.event_ids;

            return payload;
        }

        return data;
    });

    form.post(respondOffer.url(activeOffer.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            dialogOpen.value = false;
            activeOffer.value = null;
            form.reset();
        },
    });
}
</script>

<template>
    <Head title="Penawaran" />

    <div class="min-h-full bg-[#F7F8FA] pb-10">
        <div class="mx-auto w-full max-w-[1180px] px-4 py-6 xl:px-0">
            <div
                class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between"
            >
                <div>
                    <h1
                        class="text-2xl font-semibold text-sm-navy lg:text-[30px]"
                    >
                        Penawaran
                    </h1>
                    <p class="mt-2 max-w-2xl text-sm text-sm-card/70">
                        {{ subtitle }}
                    </p>
                </div>

                <Link
                    :href="
                        role === 'company' ? '/sponsor/proposals' : '/proposals'
                    "
                    class="inline-flex h-10 shrink-0 items-center justify-center gap-2 rounded-lg border border-gray-200 bg-white px-4 text-xs font-semibold text-sm-navy transition-colors hover:bg-gray-50"
                >
                    <FileText class="h-4 w-4" />
                    {{
                        role === 'company' ? 'Proposal Masuk' : 'Proposal Saya'
                    }}
                </Link>
            </div>

            <!-- Ringkasan -->
            <div class="mt-6">
                <StatSummaryCards
                    :cards="summaryCards"
                    aria-label="Statistik penawaran"
                />
            </div>

            <!-- Filter -->
            <div class="mt-6 flex flex-wrap gap-2">
                <button
                    v-for="tab in tabs"
                    :key="tab.key"
                    type="button"
                    class="inline-flex items-center gap-2 rounded-full border px-4 py-2 text-xs font-semibold transition-colors"
                    :class="
                        activeFilter === tab.key
                            ? 'border-sm-red bg-sm-red text-white'
                            : 'border-gray-200 bg-white text-sm-card/70 hover:bg-gray-50'
                    "
                    @click="activeFilter = tab.key"
                >
                    {{ tab.label }}
                    <span class="ml-1 opacity-80">
                        {{
                            tab.key === 'all'
                                ? counts.all
                                : tab.key === 'action'
                                  ? counts.action
                                  : tab.key === 'negotiating'
                                    ? counts.negotiating
                                    : tab.key === 'accepted'
                                      ? counts.accepted
                                      : counts.rejected
                        }}
                    </span>
                </button>
            </div>

            <!-- Daftar penawaran -->
            <div
                v-if="filtered.length === 0"
                class="mt-6 rounded-2xl border border-dashed border-gray-300 bg-gray-50 p-10 text-center"
            >
                <span
                    class="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-red-50 text-sm-red"
                >
                    <Handshake class="h-7 w-7" />
                </span>
                <h2 class="mt-4 text-lg font-semibold text-sm-navy">
                    Belum ada penawaran
                </h2>
                <p
                    class="mx-auto mt-2 max-w-md text-sm leading-relaxed text-sm-card/70"
                >
                    Penawaran akan muncul di sini setelah salah satu pihak
                    mengirimkan nominal dukungan pada sebuah proposal.
                </p>
            </div>

            <div v-else class="mt-6 space-y-4">
                <article
                    v-for="offer in filtered"
                    :key="offer.id"
                    class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                >
                    <!-- Konteks proposal (serupa tampilan Riwayat Kolaborasi) -->
                    <div
                        class="flex flex-col gap-3 border-b border-gray-100 pb-4 lg:flex-row lg:items-start lg:justify-between"
                    >
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <Link
                                    :href="offer.proposal.url"
                                    class="text-lg font-semibold text-sm-navy transition-colors hover:text-sm-red"
                                >
                                    {{ offer.proposal.title }}
                                </Link>
                                <span
                                    class="rounded-full px-2.5 py-0.5 text-[10px] font-semibold"
                                    :class="statusTone(offer.status)"
                                >
                                    {{ offer.status_label }}
                                </span>
                                <span
                                    v-if="offer.is_completed"
                                    class="rounded-full bg-slate-100 px-2.5 py-0.5 text-[10px] font-semibold text-slate-700"
                                >
                                    Selesai
                                </span>
                            </div>
                            <p class="mt-1 text-xs text-sm-card/65">
                                Event berdasarkan proposal ·
                                {{
                                    offer.proposal.owner_name ??
                                    offer.counterpart_name
                                }}
                            </p>
                            <div
                                class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-[11px] text-sm-card/65"
                            >
                                <span
                                    v-if="offer.proposal.category"
                                    class="inline-flex items-center gap-1"
                                >
                                    <Building2 class="h-3.5 w-3.5" />
                                    {{ offer.proposal.category }}
                                </span>
                                <span
                                    v-if="offer.proposal.period"
                                    class="inline-flex items-center gap-1"
                                >
                                    <CalendarDays class="h-3.5 w-3.5" />
                                    {{ offer.proposal.period }}
                                </span>
                                <span
                                    v-if="offer.proposal.location"
                                    class="inline-flex items-center gap-1"
                                >
                                    <MapPin class="h-3.5 w-3.5" />
                                    {{ offer.proposal.location }}
                                </span>
                                <span
                                    v-if="offer.campaign_title"
                                    class="inline-flex items-center gap-1 font-medium text-sm-red"
                                >
                                    <Megaphone class="h-3.5 w-3.5" />
                                    {{ offer.campaign_title }}
                                </span>
                                <span v-else class="text-gray-500">
                                    Berdasarkan profil perusahaan
                                </span>
                            </div>
                        </div>

                        <div class="flex shrink-0 flex-wrap gap-2">
                            <Link
                                :href="offer.proposal.url"
                                class="inline-flex h-9 items-center justify-center rounded-lg border border-gray-200 bg-white px-3 text-xs font-semibold text-sm-navy transition-colors hover:bg-gray-50"
                            >
                                Detail Proposal
                            </Link>
                        </div>
                    </div>

                    <!-- Blok akun mitra & pengirim penawaran (serupa sub-kartu Riwayat Kolaborasi) -->
                    <div class="mt-4 rounded-xl border border-gray-200 p-4">
                        <div
                            class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"
                        >
                            <div class="flex min-w-0 items-start gap-3">
                                <span
                                    class="flex h-10 w-10 shrink-0 items-center justify-center overflow-hidden rounded-full bg-sm-navy text-sm font-semibold text-white"
                                >
                                    <img
                                        v-if="offer.counterpart_avatar"
                                        :src="offer.counterpart_avatar"
                                        :alt="offer.counterpart_name"
                                        class="h-full w-full object-cover"
                                    />
                                    <template v-else>{{
                                        offer.counterpart_name
                                            .charAt(0)
                                            .toUpperCase()
                                    }}</template>
                                </span>
                                <div class="min-w-0">
                                    <div
                                        class="flex flex-wrap items-center gap-2"
                                    >
                                        <Link
                                            v-if="offer.counterpart_url"
                                            :href="offer.counterpart_url"
                                            class="truncate text-sm font-semibold text-sm-navy hover:underline"
                                        >
                                            {{ offer.counterpart_name }}
                                        </Link>
                                        <span
                                            v-else
                                            class="truncate text-sm font-semibold text-sm-navy"
                                        >
                                            {{ offer.counterpart_name }}
                                        </span>
                                        <span
                                            v-if="offer.counterpart_role_label"
                                            class="rounded-full bg-gray-100 px-2 py-0.5 text-[10px] font-medium text-sm-card/75"
                                        >
                                            {{ offer.counterpart_role_label }}
                                        </span>
                                    </div>
                                    <p class="mt-1 text-[11px] text-sm-card/65">
                                        {{ offer.support_type }} ·
                                        {{ formatRupiah(offer.amount) }}
                                    </p>
                                    <div
                                        class="mt-1 flex flex-wrap items-center gap-1.5 text-[11px] text-gray-500"
                                    >
                                        <span>Penawaran oleh</span>
                                        <Link
                                            v-if="offer.sender_url"
                                            :href="offer.sender_url"
                                            class="font-semibold text-sm-navy hover:underline"
                                        >
                                            {{
                                                offer.sender_name ??
                                                offer.sender_label
                                            }}
                                        </Link>
                                        <span
                                            v-else
                                            class="font-semibold text-sm-navy"
                                        >
                                            {{
                                                offer.sender_name ??
                                                offer.sender_label
                                            }}
                                        </span>
                                        <span
                                            v-if="offer.sender_role_label"
                                            class="text-gray-400"
                                        >
                                            ({{ offer.sender_role_label }})
                                        </span>
                                        <span
                                            v-if="offer.from_me"
                                            class="rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-medium text-gray-600"
                                        >
                                            Anda
                                        </span>
                                        <span>·</span>
                                        <span>{{
                                            formatDate(offer.created_at)
                                        }}</span>
                                    </div>
                                </div>
                            </div>

                            <div class="shrink-0 text-left sm:text-right">
                                <p
                                    class="flex items-center gap-1 text-[11px] font-semibold text-sm-card/60 sm:justify-end"
                                >
                                    <Wallet class="h-3.5 w-3.5" />
                                    {{ offer.support_type }}
                                </p>
                                <p class="mt-1 text-lg font-bold text-sm-navy">
                                    {{ formatRupiah(offer.amount) }}
                                </p>
                            </div>
                        </div>

                        <p
                            v-if="offer.description"
                            class="mt-4 rounded-xl bg-gray-50 px-4 py-3 text-sm leading-relaxed text-sm-card/85"
                        >
                            {{ offer.description }}
                        </p>

                        <div v-if="offer.benefits" class="mt-3">
                            <p class="text-[11px] font-semibold text-sm-card">
                                Benefit yang ditawarkan
                            </p>
                            <p
                                class="mt-1 text-xs leading-relaxed text-sm-card/75"
                            >
                                {{ offer.benefits }}
                            </p>
                        </div>

                        <div v-if="offer.events.length > 0" class="mt-3">
                            <p class="text-[11px] font-semibold text-sm-card">
                                Rangkaian yang ditawarkan
                            </p>
                            <div class="mt-1 flex flex-wrap gap-1.5">
                                <span
                                    v-for="event in offer.events"
                                    :key="event.id"
                                    class="rounded-full bg-blue-50 px-2 py-0.5 text-[10px] font-medium text-blue-700"
                                >
                                    {{ event.title }}
                                </span>
                            </div>
                        </div>

                        <p
                            v-if="offer.reject_reason"
                            class="mt-3 rounded-lg border border-red-100 bg-red-50 px-3 py-2 text-xs text-sm-red"
                        >
                            Alasan penolakan: {{ offer.reject_reason }}
                        </p>

                        <div
                            class="mt-4 flex flex-wrap items-center gap-2 border-t border-gray-100 pt-4"
                        >
                            <template v-if="offer.can_respond">
                                <button
                                    type="button"
                                    class="inline-flex h-9 items-center gap-1.5 rounded-lg bg-emerald-600 px-4 text-xs font-semibold text-white transition-colors hover:bg-emerald-700"
                                    @click="openRespond(offer, 'accept')"
                                >
                                    <Check class="h-3.5 w-3.5" />
                                    Setujui
                                </button>
                                <button
                                    type="button"
                                    class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-amber-300 bg-amber-50 px-4 text-xs font-semibold text-amber-700 transition-colors hover:bg-amber-100"
                                    @click="openRespond(offer, 'counter')"
                                >
                                    <RotateCcw class="h-3.5 w-3.5" />
                                    Penawaran Balik
                                </button>
                                <button
                                    type="button"
                                    class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-red-200 px-4 text-xs font-semibold text-sm-red transition-colors hover:bg-red-50"
                                    @click="openRespond(offer, 'reject')"
                                >
                                    <X class="h-3.5 w-3.5" />
                                    Tolak
                                </button>
                            </template>
                            <p
                                v-else
                                class="flex items-center gap-1.5 text-xs text-sm-card/60"
                            >
                                <Building2 class="h-3.5 w-3.5" />
                                {{
                                    offer.from_me
                                        ? `Menunggu respons ${offer.counterpart_name}.`
                                        : offer.deal
                                          ? 'Negosiasi sudah mencapai kesepakatan.'
                                          : 'Penawaran ini sudah diproses.'
                                }}
                            </p>
                        </div>
                    </div>
                </article>
            </div>
        </div>

        <!-- Dialog respons -->
        <Dialog :open="dialogOpen" @update:open="closeDialog">
            <DialogContent
                class="max-h-[90vh] w-[calc(100%-1.5rem)] overflow-y-auto p-5 sm:max-w-lg sm:p-6"
            >
                <DialogHeader>
                    <DialogTitle class="text-lg font-semibold text-sm-navy">
                        {{ dialogTitle }}
                    </DialogTitle>
                    <DialogDescription class="text-xs text-sm-card/70">
                        <template v-if="activeOffer">
                            Mitra:
                            <strong class="text-sm-navy">{{
                                activeOffer.counterpart_name
                            }}</strong>
                            · {{ formatRupiah(activeOffer.amount) }} ·
                            {{ activeOffer.proposal.title }}
                        </template>
                    </DialogDescription>
                </DialogHeader>

                <form class="space-y-4" @submit.prevent="submit">
                    <div
                        v-if="Object.keys(form.errors).length > 0"
                        class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-[12px] text-red-700"
                    >
                        <p class="flex items-center gap-1.5 font-semibold">
                            <CircleAlert class="size-4 shrink-0" />
                            Respons belum bisa dikirim
                        </p>
                        <ul class="mt-1 list-disc space-y-0.5 pl-5">
                            <li
                                v-for="(message, field) in form.errors"
                                :key="field"
                            >
                                {{ message }}
                            </li>
                        </ul>
                    </div>

                    <div
                        v-if="activeOffer && activeOffer.events.length > 0"
                        class="rounded-xl border border-blue-100 bg-blue-50 px-3 py-2 text-[12px] text-blue-800"
                    >
                        <p class="font-semibold">Rangkaian yang ditargetkan</p>
                        <p class="mt-0.5">
                            {{
                                activeOffer.events
                                    .map((event) => event.title)
                                    .join(', ')
                            }}
                        </p>
                    </div>

                    <template v-if="mode === 'accept'">
                        <p
                            class="rounded-xl border border-emerald-100 bg-emerald-50 px-4 py-3 text-sm leading-relaxed text-emerald-800"
                        >
                            Dengan menyetujui penawaran ini, proposal akan
                            berstatus <strong>deal</strong> dan penawaran lain
                            pada tracking yang sama akan ditutup otomatis.
                        </p>
                    </template>

                    <template v-else-if="mode === 'reject'">
                        <div>
                            <label
                                for="reject-reason"
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                            >
                                Alasan penolakan (opsional)
                            </label>
                            <textarea
                                id="reject-reason"
                                v-model="form.reject_reason"
                                rows="3"
                                maxlength="1000"
                                class="w-full resize-y rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-sm-navy outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                                placeholder="Contoh: nominal masih di bawah kebutuhan minimum event."
                            ></textarea>
                            <InputError
                                :message="form.errors.reject_reason"
                                class="mt-1"
                            />
                        </div>
                    </template>

                    <template v-else>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <div>
                                <label
                                    for="counter-support"
                                    class="mb-1 block text-xs font-semibold text-sm-navy"
                                >
                                    Jenis dukungan
                                    <span class="text-sm-red">*</span>
                                </label>
                                <select
                                    id="counter-support"
                                    v-model="form.support_type"
                                    class="h-10 w-full rounded-lg border border-gray-300 bg-white px-3 text-sm text-sm-navy outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                                >
                                    <option
                                        v-for="type in supportTypes"
                                        :key="type"
                                        :value="type"
                                    >
                                        {{ type }}
                                    </option>
                                </select>
                                <InputError
                                    :message="form.errors.support_type"
                                    class="mt-1"
                                />
                            </div>

                            <div>
                                <label
                                    for="counter-amount"
                                    class="mb-1 block text-xs font-semibold text-sm-navy"
                                >
                                    Nominal <span class="text-sm-red">*</span>
                                </label>
                                <input
                                    id="counter-amount"
                                    :value="formatRupiahInput(form.amount)"
                                    type="text"
                                    inputmode="numeric"
                                    class="h-10 w-full rounded-lg border border-gray-300 bg-white px-3 text-sm text-sm-navy outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                                    placeholder="25.000.000"
                                    @input="
                                        form.amount = rupiahInputDigits(
                                            ($event.target as HTMLInputElement)
                                                .value,
                                        )
                                    "
                                />
                                <InputError
                                    :message="form.errors.amount"
                                    class="mt-1"
                                />
                            </div>
                        </div>

                        <div
                            v-if="
                                activeOffer &&
                                activeOffer.available_events.length > 0
                            "
                        >
                            <p class="mb-1 text-xs font-semibold text-sm-navy">
                                Rangkaian penawaran balik
                            </p>
                            <p class="mb-2 text-[11px] text-gray-500">
                                Tidak menyentuh pilihan = mewarisi target induk.
                                Kosongkan semua centang untuk menghapus target.
                            </p>
                            <div class="space-y-1.5">
                                <label
                                    v-for="event in activeOffer.available_events"
                                    :key="event.id"
                                    class="flex cursor-pointer items-start gap-2 rounded-lg border px-2.5 py-2 text-[12px]"
                                    :class="
                                        form.event_ids.includes(event.id)
                                            ? 'border-sm-red bg-red-50 text-sm-red'
                                            : 'border-gray-200 text-sm-card'
                                    "
                                >
                                    <input
                                        v-model="form.event_ids"
                                        type="checkbox"
                                        :value="event.id"
                                        class="mt-0.5 size-3.5 accent-[#D0021B]"
                                        @change="eventIdsTouched = true"
                                    />
                                    <span>{{ event.title }}</span>
                                </label>
                            </div>
                            <InputError
                                class="mt-1"
                                :message="form.errors['event_ids']"
                            />
                        </div>

                        <div>
                            <label
                                for="counter-message"
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                            >
                                Pesan (opsional)
                            </label>
                            <textarea
                                id="counter-message"
                                v-model="form.message"
                                rows="3"
                                maxlength="1000"
                                class="w-full resize-y rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-sm-navy outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                                placeholder="Jelaskan alasan penyesuaian nominal..."
                            ></textarea>
                            <InputError
                                :message="form.errors.message"
                                class="mt-1"
                            />
                        </div>

                        <div>
                            <label
                                for="counter-benefits"
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                            >
                                Benefit yang ditawarkan (opsional)
                            </label>
                            <textarea
                                id="counter-benefits"
                                v-model="form.benefits"
                                rows="2"
                                maxlength="1000"
                                class="w-full resize-y rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-sm-navy outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                                placeholder="Contoh: logo utama pada banner dan panggung."
                            ></textarea>
                            <InputError
                                :message="form.errors.benefits"
                                class="mt-1"
                            />
                        </div>
                    </template>

                    <InputError :message="form.errors.action" />

                    <DialogFooter class="gap-2 border-t border-gray-100 pt-4">
                        <button
                            type="button"
                            class="h-9 rounded-lg border border-gray-200 px-3 text-xs font-semibold text-gray-600 transition-colors hover:bg-gray-50"
                            @click="closeDialog(false)"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            :disabled="form.processing"
                            class="inline-flex h-9 items-center gap-1.5 rounded-lg px-4 text-xs font-semibold text-white transition-colors disabled:opacity-60"
                            :class="
                                mode === 'accept'
                                    ? 'bg-emerald-600 hover:bg-emerald-700'
                                    : mode === 'reject'
                                      ? 'bg-sm-red hover:bg-sm-red-dark'
                                      : 'bg-amber-600 hover:bg-amber-700'
                            "
                        >
                            {{ submitLabel }}
                        </button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>
