<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    ArrowLeft,
    BadgeCheck,
    CalendarDays,
    Check,
    Download,
    FileText,
    MapPin,
    Paperclip,
    Target,
    Upload,
    Wallet,
    X,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import {
    formatRupiah,
    formatRupiahInput,
    formatRupiahRange,
    rupiahInputDigits,
} from '@/lib/utils';
import PageShell from '@/components/layout/PageShell.vue';
import {
    dokumen,
    index,
    offer as offerRoute,
    respond as respondRoute,
} from '@/routes/sponsor/proposals';

type EventOption = {
    id: number;
    title: string;
    type: string | null;
    budget_needed: number | null;
};

type Offer = {
    id: number;
    fromSponsor: boolean;
    senderName?: string;
    senderRole?: string;
    supportType: string;
    amount: number | null;
    status: string;
    statusLabel: string;
    message: string | null;
    eventIds: number[];
    events: EventOption[];
    createdAt: string | null;
};

type Tracking = {
    id: number;
    stage: string;
    stageLabel: string;
    initiatedBy: string;
    sentAt: string | null;
};

type Support = {
    supportType: string;
    summary: string;
    amount: number | null;
    itemName: string | null;
    serviceForm: string | null;
    notes: string | null;
    eventIds: number[];
    events: string[];
    confirmedAt: string | null;
    proof: {
        available: boolean;
        label: string | null;
        uploadedAt: string | null;
        url: string | null;
    };
};

type Proposal = {
    id: number;
    title: string;
    description: string;
    targetAudience: string;
    location: string;
    needType: string;
    budgetMin: number;
    budgetMax: number;
    benefits: string;
    startDate: string | null;
    endDate: string | null;
    kategori: string | null;
    eoName: string | null;
    documentAvailable: boolean;
};

/**
 * Halaman detail proposal di sisi sponsor.
 *
 * Tiga aksi yang tersedia (semuanya menulis ke database):
 *  1. Unduh dokumen  → sponsor.proposals.dokumen
 *  2. Ajukan penawaran → sponsor.proposals.offer (stage → negotiating)
 *  3. Terima / Tolak proposal → sponsor.proposals.respond (deal / rejected)
 */
const props = defineProps<{
    tracking: Tracking;
    proposal: Proposal;
    offers: Offer[];
    campaignTitle: string | null;
    support: Support | null;
    supportTypes: string[];
    eventOptions: EventOption[];
    proofConfig: {
        max_kb: number;
        extensions: string[];
    };
}>();

const page = usePage<{ errors: Record<string, string> }>();
const errors = computed(() => page.props.errors ?? {});

const supportType = ref('Dana');
const amount = ref('');
const supportDetail = ref('');
const message = ref('');
const selectedEventIds = ref<number[]>([]);
const submitting = ref(false);

/** Bukti bantuan (baru tersedia setelah konfirmasi). */
const proofInput = ref<HTMLInputElement | null>(null);
const proofFile = ref<File | null>(null);
const proofLabel = ref('');
const proofError = ref<string | null>(null);
const proofUploading = ref(false);

/** Tracking yang sudah final tidak bisa diubah lagi. */
const isFinal = computed(() =>
    ['deal', 'waiting_report', 'done', 'rejected'].includes(
        props.tracking.stage,
    ),
);

function formatDate(value: string | null): string {
    if (!value) {
        return '-';
    }

    return new Date(value).toLocaleDateString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    });
}

function sendOffer(): void {
    submitting.value = true;

    router.post(
        offerRoute(props.tracking.id),
        {
            support_type: supportType.value,
            amount: supportType.value === 'Dana' ? amount.value : null,
            detail:
                supportType.value === 'Dana'
                    ? null
                    : supportDetail.value || null,
            message: message.value || null,
            event_ids: selectedEventIds.value,
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                amount.value = '';
                supportDetail.value = '';
                message.value = '';
                selectedEventIds.value = [];
            },
            onFinish: () => {
                submitting.value = false;
            },
        },
    );
}

const proofAccept = computed(() =>
    props.proofConfig.extensions.map((ext) => `.${ext}`).join(','),
);

function pickProof(): void {
    proofInput.value?.click();
}

function onProofChange(event: Event): void {
    const input = event.target as HTMLInputElement;
    proofFile.value = input.files?.[0] ?? null;
    proofError.value = null;
}

function submitProof(): void {
    if (!proofFile.value) {
        proofError.value = 'Pilih file bukti terlebih dahulu.';
        return;
    }

    proofUploading.value = true;

    router.post(
        `/sponsor/proposals/${props.tracking.id}/bukti`,
        {
            proof: proofFile.value,
            proof_label:
                proofLabel.value ||
                (props.support?.supportType === 'Dana'
                    ? 'Bukti transfer'
                    : props.support?.supportType === 'Barang'
                      ? 'Berita serah terima'
                      : 'Bukti bantuan jasa'),
        },
        {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                proofFile.value = null;
                proofLabel.value = '';

                if (proofInput.value) {
                    proofInput.value.value = '';
                }
            },
            onFinish: () => {
                proofUploading.value = false;
            },
        },
    );
}

function openProof(): void {
    if (props.support?.proof.url) {
        window.location.href = props.support.proof.url;
    }
}

function respond(action: 'accept' | 'reject'): void {
    router.post(
        respondRoute(props.tracking.id),
        { action },
        { preserveScroll: true },
    );
}

function download(): void {
    window.location.href = dokumen(props.proposal.id).url;
}

const benefits = computed(() =>
    props.proposal.benefits
        ? props.proposal.benefits
              .split(/[\n,;]/)
              .map((item) => item.trim())
              .filter(Boolean)
        : [],
);

const offerStatusStyle: Record<string, string> = {
    pending: 'bg-amber-50 text-amber-700 border-amber-200',
    accepted: 'bg-emerald-50 text-emerald-700 border-emerald-200',
    rejected: 'bg-red-50 text-red-700 border-red-200',
    counter: 'bg-violet-50 text-violet-700 border-violet-200',
};
</script>

<template>
    <Head :title="proposal.title" />

    <PageShell>
        <Link
            :href="index().url"
            class="inline-flex items-center gap-1.5 text-sm text-sm-card/70 transition-colors hover:text-sm-navy"
        >
            <ArrowLeft class="size-4" />
            Kembali ke Proposal Masuk
        </Link>

        <header class="mt-4 flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0">
                <p
                    class="text-xs font-medium tracking-wide text-sm-red uppercase"
                >
                    {{ proposal.kategori }}
                </p>
                <h1
                    class="mt-1 text-2xl leading-tight font-semibold text-sm-navy lg:text-[30px]"
                >
                    {{ proposal.title }}
                </h1>
                <p class="mt-2 text-sm text-sm-card/70">
                    Diajukan oleh {{ proposal.eoName ?? 'Event Organizer' }}
                </p>
            </div>
            <button
                v-if="proposal.documentAvailable"
                type="button"
                class="inline-flex h-10 items-center justify-center gap-2 rounded-lg border border-gray-200 bg-white px-4 text-xs font-semibold text-sm-navy transition-colors hover:bg-gray-50"
                @click="download"
            >
                <Download class="size-4" />
                Unduh Dokumen
            </button>
            <p v-else class="text-[12px] text-sm-card/60">
                Dokumen belum tersedia
            </p>
        </header>

        <div
            class="mt-6 grid items-start gap-6 xl:grid-cols-[minmax(0,1fr)_340px]"
        >
            <div class="min-w-0 space-y-6">
                <section
                    class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                >
                    <h2 class="text-[15px] font-semibold text-sm-navy">
                        Deskripsi Proposal
                    </h2>
                    <p
                        class="mt-2 text-[13px] leading-relaxed whitespace-pre-line text-sm-card/75"
                    >
                        {{ proposal.description || 'Tidak ada deskripsi.' }}
                    </p>
                </section>

                <section
                    class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                >
                    <h2 class="text-[15px] font-semibold text-sm-navy">
                        Informasi Acara
                    </h2>
                    <div
                        class="mt-3 grid gap-2 text-[12px] text-sm-card/75 sm:grid-cols-2"
                    >
                        <p class="flex items-center gap-2">
                            <MapPin class="size-4 shrink-0 text-gray-400" />{{
                                proposal.location || '-'
                            }}
                        </p>
                        <p class="flex items-center gap-2">
                            <CalendarDays
                                class="size-4 shrink-0 text-gray-400"
                            />
                            {{ formatDate(proposal.startDate) }} –
                            {{ formatDate(proposal.endDate) }}
                        </p>
                        <p class="flex items-center gap-2">
                            <Target class="size-4 shrink-0 text-gray-400" />{{
                                proposal.targetAudience || '-'
                            }}
                        </p>
                        <p class="flex items-center gap-2">
                            <FileText
                                class="size-4 shrink-0 text-gray-400"
                            />Jenis:
                            {{ proposal.needType }}
                        </p>
                    </div>
                </section>

                <section
                    class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                >
                    <h2 class="text-[15px] font-semibold text-sm-navy">
                        Benefit yang Diinginkan
                    </h2>
                    <ul class="mt-3 space-y-1.5 text-[12px] text-sm-card/75">
                        <li
                            v-for="(benefit, i) in benefits"
                            :key="i"
                            class="flex items-start gap-2"
                        >
                            <span
                                class="mt-1.5 size-1.5 shrink-0 rounded-full bg-sm-red"
                            ></span>
                            <span>{{ benefit }}</span>
                        </li>
                        <li v-if="benefits.length === 0" class="text-gray-400">
                            Tidak disebutkan
                        </li>
                    </ul>
                </section>

                <section
                    v-if="offers.length"
                    class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                >
                    <h2 class="text-[15px] font-semibold text-sm-navy">
                        Riwayat Penawaran
                    </h2>
                    <ul class="mt-3 space-y-2">
                        <li
                            v-for="item in offers"
                            :key="item.id"
                            class="rounded-xl border border-gray-100 p-3"
                        >
                            <div
                                class="flex flex-wrap items-center justify-between gap-2"
                            >
                                <p class="text-[13px] font-medium text-sm-navy">
                                    {{ item.supportType }}
                                    <span v-if="item.amount">
                                        – {{ formatRupiah(item.amount) }}
                                    </span>
                                </p>
                                <span
                                    class="rounded-full border px-2 py-0.5 text-[11px] font-medium"
                                    :class="
                                        offerStatusStyle[item.status] ??
                                        'border-gray-200 bg-gray-50 text-gray-600'
                                    "
                                >
                                    {{ item.statusLabel }}
                                </span>
                            </div>
                            <p
                                v-if="item.message"
                                class="mt-1 text-[11px] text-gray-500"
                            >
                                {{ item.message }}
                            </p>
                            <p
                                v-if="item.events.length > 0"
                                class="mt-1 text-[11px] text-gray-500"
                            >
                                Rangkaian:
                                {{
                                    item.events
                                        .map((event) => event.title)
                                        .join(', ')
                                }}
                            </p>
                            <div
                                class="mt-1 flex flex-wrap items-center gap-1.5 text-[11px] text-gray-500"
                            >
                                <span class="font-semibold text-sm-navy">{{
                                    item.senderName ??
                                    (item.fromSponsor
                                        ? 'Perusahaan Anda'
                                        : (proposal.eoName ??
                                          'Event Organizer'))
                                }}</span>
                                <span
                                    v-if="item.senderRole"
                                    class="text-gray-400"
                                    >({{ item.senderRole }})</span
                                >
                                <span
                                    v-if="item.fromSponsor"
                                    class="rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-medium text-gray-600"
                                    >Anda</span
                                >
                                <span>·</span>
                                <span>{{ formatDate(item.createdAt) }}</span>
                            </div>
                        </li>
                    </ul>
                </section>
            </div>

            <div class="min-w-0 space-y-5">
                <section
                    class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                >
                    <h2
                        class="flex items-center gap-2 text-[15px] font-semibold text-sm-navy"
                    >
                        <Wallet class="size-4" /> Anggaran
                    </h2>
                    <p class="mt-2 text-lg font-semibold text-sm-navy">
                        {{
                            formatRupiahRange(
                                proposal.budgetMin,
                                proposal.budgetMax,
                            )
                        }}
                    </p>
                </section>

                <section
                    class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                >
                    <div class="flex items-center justify-between gap-2">
                        <h2 class="text-[15px] font-semibold text-sm-navy">
                            Status
                        </h2>
                        <span
                            class="rounded-full bg-gray-100 px-2 py-0.5 text-[11px] font-medium text-gray-600"
                        >
                            {{ tracking.stageLabel }}
                        </span>
                    </div>

                    <div v-if="!isFinal" class="mt-3 flex gap-2">
                        <button
                            type="button"
                            class="inline-flex h-9 flex-1 items-center justify-center gap-1.5 rounded-lg bg-emerald-600 text-[13px] font-medium text-white transition-colors hover:bg-emerald-700"
                            @click="respond('accept')"
                        >
                            <Check class="size-4" />
                            Terima
                        </button>
                        <button
                            type="button"
                            class="inline-flex h-9 flex-1 items-center justify-center gap-1.5 rounded-lg border border-gray-200 text-[13px] font-medium text-gray-600 transition-colors hover:bg-gray-50"
                            @click="respond('reject')"
                        >
                            <X class="size-4" />
                            Tolak
                        </button>
                    </div>
                    <p v-else class="mt-2 text-[12px] text-gray-500">
                        Proposal ini sudah selesai diproses.
                    </p>
                </section>

                <!-- Konfirmasi bantuan + bukti penyaluran -->
                <section
                    v-if="support"
                    class="rounded-2xl border border-emerald-200 bg-white p-5 shadow-sm"
                >
                    <h2
                        class="flex items-center gap-2 text-[15px] font-semibold text-sm-navy"
                    >
                        <BadgeCheck class="size-4 text-emerald-600" />
                        Bantuan Dikonfirmasi
                    </h2>
                    <p
                        class="mt-2 rounded-lg bg-emerald-50 px-3 py-2 text-[12px] font-medium text-emerald-800"
                    >
                        {{ support.summary }}
                    </p>
                    <p
                        v-if="support.notes"
                        class="mt-2 text-[11px] leading-relaxed text-gray-500"
                    >
                        {{ support.notes }}
                    </p>
                    <p
                        v-if="support.events.length > 0"
                        class="mt-2 text-[11px] text-emerald-800"
                    >
                        Rangkaian kesepakatan: {{ support.events.join(', ') }}
                    </p>

                    <div
                        v-if="support.proof.available"
                        class="mt-3 rounded-xl border border-gray-200 p-3"
                    >
                        <p
                            class="flex items-center gap-1.5 text-[12px] font-medium text-sm-navy"
                        >
                            <Paperclip class="size-3.5 text-gray-400" />
                            {{ support.proof.label ?? 'Bukti bantuan' }}
                        </p>
                        <p class="mt-0.5 text-[11px] text-gray-500">
                            Diunggah
                            {{ formatDate(support.proof.uploadedAt) }}
                        </p>
                        <button
                            type="button"
                            class="mt-2 inline-flex h-8 items-center gap-1.5 rounded-lg border border-gray-200 px-2.5 text-[11px] font-medium text-sm-navy transition-colors hover:bg-gray-50"
                            @click="openProof"
                        >
                            <Download class="size-3.5" />
                            Lihat Bukti
                        </button>
                    </div>

                    <div class="mt-3 border-t border-gray-100 pt-3">
                        <h3 class="text-[12px] font-semibold text-sm-navy">
                            {{
                                support.proof.available
                                    ? 'Ganti Bukti Bantuan'
                                    : 'Unggah Bukti Bantuan'
                            }}
                        </h3>
                        <p
                            class="mt-0.5 text-[11px] leading-relaxed text-gray-500"
                        >
                            {{
                                support.supportType === 'Dana'
                                    ? 'Unggah bukti transfer dana.'
                                    : support.supportType === 'Barang'
                                      ? 'Unggah berita serah terima barang.'
                                      : 'Unggah bukti bantuan jasa.'
                            }}
                            PDF/JPG/PNG, maks.
                            {{ (proofConfig.max_kb / 1024).toFixed(0) }} MB.
                        </p>

                        <input
                            ref="proofInput"
                            type="file"
                            class="hidden"
                            :accept="proofAccept"
                            @change="onProofChange"
                        />

                        <div class="mt-2 space-y-2">
                            <input
                                v-model="proofLabel"
                                type="text"
                                maxlength="100"
                                class="h-9 w-full rounded-lg border border-gray-200 px-2.5 text-[12px] text-sm-navy"
                                :placeholder="
                                    support.supportType === 'Dana'
                                        ? 'Bukti transfer'
                                        : support.supportType === 'Barang'
                                          ? 'Berita serah terima'
                                          : 'Bukti bantuan jasa'
                                "
                            />
                            <button
                                type="button"
                                class="inline-flex h-9 w-full items-center justify-center gap-1.5 rounded-lg border border-gray-200 bg-white px-3 text-[12px] font-medium text-sm-navy transition-colors hover:bg-gray-50"
                                @click="pickProof"
                            >
                                <Upload class="size-3.5" />
                                {{
                                    proofFile
                                        ? proofFile.name
                                        : 'Pilih File Bukti'
                                }}
                            </button>
                            <p
                                v-if="proofError"
                                class="text-[11px] text-red-600"
                            >
                                {{ proofError }}
                            </p>
                            <button
                                type="button"
                                class="inline-flex h-9 w-full items-center justify-center gap-1.5 rounded-lg bg-emerald-600 text-[12px] font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
                                :disabled="proofUploading"
                                @click="submitProof"
                            >
                                <Upload class="size-3.5" />
                                {{
                                    proofUploading
                                        ? 'Mengunggah...'
                                        : 'Unggah Bukti'
                                }}
                            </button>
                        </div>
                    </div>
                </section>

                <section
                    v-if="!isFinal"
                    class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                >
                    <h2 class="text-[15px] font-semibold text-sm-navy">
                        Ajukan Penawaran
                    </h2>
                    <p
                        v-if="proposal.eoName"
                        class="mt-1 text-xs font-medium text-sm-navy"
                    >
                        Untuk akun: {{ proposal.eoName }}
                    </p>
                    <p class="mt-1 text-[11px] text-gray-500">
                        Ajukan nominal atau bentuk dukungan lain. Status berubah
                        menjadi negosiasi.
                    </p>
                    <div class="mt-3 space-y-2">
                        <label
                            class="block text-[11px] font-medium text-gray-600"
                        >
                            Bentuk dukungan
                            <select
                                v-model="supportType"
                                class="mt-1 h-9 w-full rounded-lg border border-gray-200 px-2 text-[13px] text-sm-navy"
                            >
                                <option
                                    v-for="type in supportTypes"
                                    :key="type"
                                    :value="type"
                                >
                                    {{ type }}
                                </option>
                            </select>
                        </label>
                        <label
                            v-if="supportType === 'Dana'"
                            class="block text-[11px] font-medium text-gray-600"
                        >
                            Nominal (Rp)
                            <input
                                :value="formatRupiahInput(amount)"
                                type="text"
                                inputmode="numeric"
                                class="mt-1 h-9 w-full rounded-lg border border-gray-200 px-2 text-[13px] text-sm-navy"
                                placeholder="Contoh: 25.000.000"
                                @input="
                                    amount = rupiahInputDigits(
                                        ($event.target as HTMLInputElement)
                                            .value,
                                    )
                                "
                            />
                        </label>
                        <label
                            v-else
                            class="block text-[11px] font-medium text-gray-600"
                        >
                            {{
                                supportType === 'Barang'
                                    ? 'Nama barang bantuan'
                                    : 'Bentuk bantuan jasa'
                            }}
                            <input
                                v-model="supportDetail"
                                type="text"
                                maxlength="255"
                                class="mt-1 h-9 w-full rounded-lg border border-gray-200 px-2 text-[13px] text-sm-navy"
                                :placeholder="
                                    supportType === 'Barang'
                                        ? 'Contoh: 50 unit hamper'
                                        : 'Contoh: diskon 20% untuk peserta'
                                "
                            />
                        </label>
                        <p
                            v-if="errors.amount"
                            class="text-[11px] text-red-600"
                        >
                            {{ errors.amount }}
                        </p>
                        <p
                            v-if="errors.detail"
                            class="text-[11px] text-red-600"
                        >
                            {{ errors.detail }}
                        </p>
                        <div v-if="eventOptions.length > 0">
                            <p
                                class="block text-[11px] font-medium text-gray-600"
                            >
                                Rangkaian yang didukung (opsional, bisa lebih
                                dari satu)
                            </p>
                            <div class="mt-2 space-y-1.5">
                                <label
                                    v-for="event in eventOptions"
                                    :key="event.id"
                                    class="flex cursor-pointer items-start gap-2 rounded-lg border px-2 py-1.5 text-[12px]"
                                    :class="
                                        selectedEventIds.includes(event.id)
                                            ? 'border-sm-red bg-red-50 text-sm-red'
                                            : 'border-gray-200 text-sm-card'
                                    "
                                >
                                    <input
                                        v-model="selectedEventIds"
                                        type="checkbox"
                                        :value="event.id"
                                        class="mt-0.5 size-3.5 accent-[#D0021B]"
                                    />
                                    <span>{{ event.title }}</span>
                                </label>
                            </div>
                            <p
                                v-if="errors['event_ids']"
                                class="mt-1 text-[11px] text-red-600"
                            >
                                {{ errors['event_ids'] }}
                            </p>
                        </div>
                        <label
                            class="block text-[11px] font-medium text-gray-600"
                        >
                            Pesan untuk EO (opsional)
                            <textarea
                                v-model="message"
                                rows="3"
                                class="mt-1 w-full rounded-lg border border-gray-200 px-2 py-1.5 text-[13px] text-sm-navy"
                                placeholder="Tulis catatan penawaran"
                            />
                        </label>
                        <p
                            v-if="errors.message"
                            class="text-[11px] text-red-600"
                        >
                            {{ errors.message }}
                        </p>
                        <button
                            type="button"
                            class="h-9 w-full rounded-lg bg-sm-red text-[13px] font-medium text-white transition-colors hover:bg-sm-red-dark disabled:cursor-not-allowed disabled:opacity-60"
                            :disabled="submitting"
                            @click="sendOffer"
                        >
                            {{ submitting ? 'Mengirim…' : 'Kirim Penawaran' }}
                        </button>
                    </div>
                </section>
            </div>
        </div>
    </PageShell>
</template>
