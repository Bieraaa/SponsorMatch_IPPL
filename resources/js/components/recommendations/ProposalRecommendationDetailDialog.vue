<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import {
    Banknote,
    Building2,
    CalendarDays,
    CheckCircle2,
    FileText,
    HandCoins,
    MapPin,
    Target,
    Users,
} from '@lucide/vue';
import { computed, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { formatRupiahInput, rupiahInputDigits } from '@/lib/utils';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { interest as interestRoute } from '@/routes/company/recommendations';
import type { ProposalRecommendationItem } from '@/types/recommendation';

/**
 * Dialog "Lihat Proposal" pada halaman Rekomendasi Event perusahaan.
 *
 * Isi proposal ditampilkan langsung dari data database (tanpa mengunduh
 * PDF). Setelah membaca, perusahaan dapat mengonfirmasi bentuk bantuan:
 * dana (nominal), barang (nama barang), atau jasa (bentuk jasa/diskon).
 * Form bukti transfer / berita serah terima / bukti jasa muncul pada
 * halaman detail proposal SETELAH konfirmasi tersimpan.
 */
const props = defineProps<{
    open: boolean;
    recommendation: ProposalRecommendationItem | null;
}>();

const emit = defineEmits<{
    'update:open': [value: boolean];
}>();

const form = useForm({
    support_type: 'Dana',
    amount: '',
    item_name: '',
    service_form: '',
    message: '',
    event_ids: [] as number[],
});

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

watch(
    () => [props.open, props.recommendation?.proposal_id] as const,
    ([isOpen, proposalId]) => {
        form.reset();
        form.clearErrors();
        // Kartu "sponsoring sebagian" membawa saran rangkaian; form
        // langsung meniru saran tersebut, tetap bisa diubah pengguna.
        form.event_ids = [...(props.recommendation?.suggested_event_ids ?? [])];

        if (isOpen && proposalId) {
            void fetch(`/company/recommendations/${proposalId}/view`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'X-XSRF-TOKEN': xsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                    Accept: 'application/json',
                },
            });
        }
    },
    { immediate: true },
);

const item = computed(() => props.recommendation);

const benefits = computed(() => {
    const raw = item.value?.benefits ?? '';

    if (raw.trim() === '') {
        return [];
    }

    return raw
        .split(/[\n,;]/)
        .map((value) => value.trim())
        .filter(Boolean);
});

const period = computed(() => {
    const start = item.value?.start_date;
    const end = item.value?.end_date;

    if (!start && !end) {
        return 'Tanggal belum ditentukan';
    }

    const format = (value: string) =>
        new Date(value).toLocaleDateString('id-ID', {
            day: '2-digit',
            month: 'long',
            year: 'numeric',
        });

    return start === end || !end
        ? `${format(start ?? end ?? '')}`
        : `${format(start ?? '')} – ${format(end)}`;
});

const budget = computed(() => {
    if (!item.value) {
        return '-';
    }

    const format = (value: number) => `Rp ${value.toLocaleString('id-ID')}`;

    return item.value.budget_min === item.value.budget_max
        ? format(item.value.budget_min)
        : `${format(item.value.budget_min)} – ${format(item.value.budget_max)}`;
});

const canConfirm = computed(() => item.value?.can_confirm === true);

function eventTitle(id: number): string {
    return (
        item.value?.event_options.find((event) => event.id === id)?.title ??
        `Rangkaian #${id}`
    );
}

function submit(): void {
    if (!item.value || !canConfirm.value) {
        return;
    }

    form.post(interestRoute(item.value.proposal_id).url, {
        preserveScroll: true,
        onSuccess: () => {
            emit('update:open', false);
        },
    });
}
</script>

<template>
    <Dialog :open="open" @update:open="emit('update:open', $event)">
        <DialogContent class="max-h-[90vh] overflow-y-auto p-5 sm:max-w-2xl">
            <DialogHeader>
                <DialogTitle class="pr-8 text-left text-base text-sm-navy">
                    {{ item?.title ?? 'Detail Proposal' }}
                </DialogTitle>
                <DialogDescription class="text-left text-[12px]">
                    Diajukan oleh {{ item?.eo_name ?? 'Event Organizer' }} ·
                    {{ item?.category ?? 'Tanpa kategori' }}
                </DialogDescription>
            </DialogHeader>

            <template v-if="item">
                <!-- Ringkasan -->
                <div
                    class="grid gap-2 rounded-xl bg-gray-50 p-3 text-[12px] text-sm-card/80 sm:grid-cols-2"
                >
                    <p class="flex items-center gap-1.5">
                        <CalendarDays class="size-4 shrink-0 text-gray-400" />
                        {{ period }}
                    </p>
                    <p class="flex items-center gap-1.5">
                        <MapPin class="size-4 shrink-0 text-gray-400" />
                        {{ item.location ?? 'Lokasi belum diisi' }}
                    </p>
                    <p class="flex items-center gap-1.5">
                        <Banknote class="size-4 shrink-0 text-gray-400" />
                        {{ budget }}
                    </p>
                    <p class="flex items-center gap-1.5">
                        <Target class="size-4 shrink-0 text-gray-400" />
                        {{ item.need_type ?? 'Kebutuhan belum diisi' }}
                    </p>
                    <p
                        v-if="item.target_audience"
                        class="flex items-start gap-1.5 sm:col-span-2"
                    >
                        <Users class="mt-0.5 size-4 shrink-0 text-gray-400" />
                        {{ item.target_audience }}
                    </p>
                </div>

                <span
                    v-if="item.event_ended"
                    class="inline-flex w-fit items-center rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-700"
                >
                    Event selesai
                </span>

                <section
                    v-if="item.event_scores?.length"
                    class="rounded-xl border border-gray-200 p-3"
                >
                    <h3 class="text-[13px] font-semibold text-sm-navy">
                        Kecocokan per rangkaian acara
                    </h3>
                    <ul class="mt-1.5 space-y-1 text-[12px] text-sm-card/75">
                        <li
                            v-for="event in item.event_scores"
                            :key="event.title"
                            class="flex flex-wrap items-center justify-between gap-2"
                        >
                            <span>{{ event.title }} · {{ event.level }}</span>
                            <span
                                v-if="event.budget_needed !== null"
                                class="text-[11px] text-sm-card/60"
                            >
                                Rp
                                {{
                                    event.budget_needed.toLocaleString('id-ID')
                                }}
                            </span>
                        </li>
                    </ul>
                </section>

                <p
                    v-if="item.partial_sponsorship"
                    class="text-[12px] font-medium text-sm-red"
                >
                    {{ item.partial_sponsorship }}
                </p>

                <!-- Isi proposal -->
                <section>
                    <h3 class="text-[13px] font-semibold text-sm-navy">
                        Deskripsi Proposal
                    </h3>
                    <p
                        class="mt-1 text-[12px] leading-relaxed whitespace-pre-line text-sm-card/75"
                    >
                        {{ item.description || 'Tidak ada deskripsi.' }}
                    </p>
                </section>

                <section v-if="benefits.length">
                    <h3 class="text-[13px] font-semibold text-sm-navy">
                        Benefit yang Ditawarkan
                    </h3>
                    <ul class="mt-1.5 space-y-1">
                        <li
                            v-for="benefit in benefits"
                            :key="benefit"
                            class="flex items-start gap-2 text-[12px] text-sm-card/75"
                        >
                            <span
                                class="mt-1.5 size-1.5 shrink-0 rounded-full bg-sm-red"
                            ></span>
                            {{ benefit }}
                        </li>
                    </ul>
                </section>

                <p class="flex items-start gap-1.5 text-[11px] text-gray-500">
                    <FileText class="mt-0.5 size-3.5 shrink-0" />
                    Isi proposal ditampilkan di sini tanpa perlu mengunduh
                    dokumen.
                </p>

                <!-- Sudah dikonfirmasi -->
                <div
                    v-if="item.support_confirmation"
                    class="flex items-start gap-2 rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-[12px] text-emerald-800"
                >
                    <CheckCircle2 class="mt-0.5 size-4 shrink-0" />
                    <div>
                        <p class="font-semibold">Bantuan sudah dikonfirmasi</p>
                        <p class="mt-0.5">
                            {{ item.support_confirmation.summary }}
                        </p>
                        <p
                            v-if="
                                item.support_confirmation.event_ids.length > 0
                            "
                            class="mt-1 text-[11px]"
                        >
                            Rangkaian:
                            {{
                                item.support_confirmation.event_ids
                                    .map(eventTitle)
                                    .join(', ')
                            }}
                        </p>
                        <p class="mt-1 text-[11px]">
                            {{
                                item.support_confirmation.has_proof
                                    ? 'Bukti bantuan sudah diunggah.'
                                    : 'Bukti bantuan belum diunggah.'
                            }}
                            Buka halaman penawaran untuk mengelola bukti.
                        </p>
                    </div>
                </div>

                <!-- Konfirmasi bantuan -->
                <section
                    v-else-if="canConfirm"
                    class="rounded-xl border border-gray-200 p-3"
                >
                    <h3
                        class="flex items-center gap-1.5 text-[13px] font-semibold text-sm-navy"
                    >
                        <HandCoins class="size-4 text-sm-red" />
                        Konfirmasi Bentuk Bantuan
                    </h3>
                    <p class="mt-1 text-[11px] text-gray-500">
                        Pilih bentuk bantuan yang akan perusahaan berikan. Bukti
                        penyaluran diunggah setelah konfirmasi ini.
                    </p>

                    <div class="mt-3 space-y-2.5">
                        <div class="grid grid-cols-3 gap-2">
                            <label
                                v-for="type in item.support_types"
                                :key="type"
                                class="cursor-pointer rounded-lg border px-2 py-2 text-center text-[12px] font-semibold transition-colors"
                                :class="
                                    form.support_type === type
                                        ? 'border-sm-red bg-red-50 text-sm-red'
                                        : 'border-gray-200 text-sm-card hover:border-sm-red/40'
                                "
                            >
                                <input
                                    v-model="form.support_type"
                                    type="radio"
                                    class="sr-only"
                                    :value="type"
                                />
                                {{ type }}
                            </label>
                        </div>

                        <div v-if="form.support_type === 'Dana'">
                            <label
                                for="support-amount"
                                class="text-[11px] font-medium text-gray-600"
                            >
                                Nominal bantuan (Rp)
                            </label>
                            <input
                                id="support-amount"
                                :value="formatRupiahInput(form.amount)"
                                type="text"
                                inputmode="numeric"
                                placeholder="Contoh: 25.000.000"
                                class="mt-1 h-9 w-full rounded-lg border border-gray-200 px-2.5 text-[13px] text-sm-navy"
                                @input="
                                    form.amount = rupiahInputDigits(
                                        ($event.target as HTMLInputElement)
                                            .value,
                                    )
                                "
                            />
                            <InputError
                                class="mt-1"
                                :message="form.errors.amount"
                            />
                        </div>

                        <div v-else-if="form.support_type === 'Barang'">
                            <label
                                for="support-item"
                                class="text-[11px] font-medium text-gray-600"
                            >
                                Nama barang bantuan
                            </label>
                            <input
                                id="support-item"
                                v-model="form.item_name"
                                type="text"
                                maxlength="255"
                                placeholder="Contoh: 50 unit hamper"
                                class="mt-1 h-9 w-full rounded-lg border border-gray-200 px-2.5 text-[13px] text-sm-navy"
                            />
                            <InputError
                                class="mt-1"
                                :message="form.errors.item_name"
                            />
                        </div>

                        <div v-else>
                            <label
                                for="support-service"
                                class="text-[11px] font-medium text-gray-600"
                            >
                                Bentuk bantuan jasa
                            </label>
                            <input
                                id="support-service"
                                v-model="form.service_form"
                                type="text"
                                maxlength="255"
                                placeholder="Contoh: diskon 20% untuk peserta"
                                class="mt-1 h-9 w-full rounded-lg border border-gray-200 px-2.5 text-[13px] text-sm-navy"
                            />
                            <InputError
                                class="mt-1"
                                :message="form.errors.service_form"
                            />
                        </div>

                        <div v-if="item.event_options.length > 0">
                            <p class="text-[11px] font-medium text-gray-600">
                                Rangkaian yang didukung (opsional, bisa lebih
                                dari satu)
                            </p>
                            <p class="mt-0.5 text-[10px] text-gray-400">
                                Kosongkan untuk mendukung seluruh proposal.
                            </p>
                            <div class="mt-2 space-y-1.5">
                                <label
                                    v-for="event in item.event_options"
                                    :key="event.id"
                                    class="flex cursor-pointer items-start gap-2 rounded-lg border px-2.5 py-2 text-[12px] transition-colors"
                                    :class="
                                        form.event_ids.includes(event.id)
                                            ? 'border-sm-red bg-red-50 text-sm-red'
                                            : 'border-gray-200 text-sm-card hover:border-sm-red/40'
                                    "
                                >
                                    <input
                                        v-model="form.event_ids"
                                        type="checkbox"
                                        :value="event.id"
                                        class="mt-0.5 size-3.5 accent-[#D0021B]"
                                    />
                                    <span class="min-w-0">
                                        <span class="font-semibold">{{
                                            event.title
                                        }}</span>
                                        <span
                                            v-if="event.budget_needed !== null"
                                            class="ml-1.5 text-[10px] text-gray-500"
                                        >
                                            Rp
                                            {{
                                                event.budget_needed.toLocaleString(
                                                    'id-ID',
                                                )
                                            }}
                                        </span>
                                    </span>
                                </label>
                            </div>
                            <InputError
                                class="mt-1"
                                :message="form.errors['event_ids']"
                            />
                        </div>

                        <div>
                            <label
                                for="support-message"
                                class="text-[11px] font-medium text-gray-600"
                            >
                                Catatan untuk EO (opsional)
                            </label>
                            <textarea
                                id="support-message"
                                v-model="form.message"
                                rows="2"
                                maxlength="1000"
                                class="mt-1 w-full rounded-lg border border-gray-200 px-2.5 py-1.5 text-[13px] text-sm-navy"
                            ></textarea>
                            <InputError
                                class="mt-1"
                                :message="form.errors.message"
                            />
                        </div>

                        <button
                            type="button"
                            class="inline-flex h-10 w-full items-center justify-center gap-2 rounded-lg bg-sm-red text-[13px] font-semibold text-white transition-colors hover:bg-sm-red-dark disabled:cursor-not-allowed disabled:opacity-60"
                            :disabled="form.processing"
                            @click="submit"
                        >
                            <CheckCircle2 class="size-4" />
                            {{
                                form.processing
                                    ? 'Menyimpan...'
                                    : 'Konfirmasi Bantuan'
                            }}
                        </button>
                    </div>
                </section>

                <div
                    v-else
                    class="rounded-xl border border-gray-200 bg-gray-50 p-3 text-[11px] text-gray-500"
                >
                    <Building2 class="mr-1 inline size-3.5" />
                    Proposal ini sudah diproses. Buka halaman penawaran untuk
                    melihat status kerja sama.
                </div>
            </template>
        </DialogContent>
    </Dialog>
</template>
