<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    AlertCircle,
    ArrowRight,
    BadgeCheck,
    CalendarDays,
    Check,
    CreditCard,
    Crown,
    Info,
    Mail,
    Receipt,
    ShieldCheck,
    Sparkles,
    Wallet,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import axios from 'axios';
import { toast } from 'vue-sonner';
import PageHeader from '@/components/layout/PageHeader.vue';
import PageShell from '@/components/layout/PageShell.vue';
import {
    formatPlanEndDate,
    formatTokenReset,
    type TokenUsage,
} from '@/lib/subscription';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

type Plan = {
    key: 'free' | 'premium';
    name: string;
    description: string;
    price: number;
    duration_days: number;
    features: string[];
    highlight: boolean;
};

type Invoice = {
    id: number;
    number: string;
    date: string;
    amount: number;
    provider: string;
    status: string;
    status_key: string;
    verification_notice?: string | null;
    can_check: boolean;
    check_url: string;
    status_url?: string;
    check_unavailable_message?: string | null;
};

const props = defineProps<{
    role: 'eo' | 'company';
    current_plan: 'free' | 'premium';
    current_plan_label: string;
    current_plan_ends_at?: string | null;
    plans: Plan[];
    invoices: Invoice[];
    poll_payment_id?: number | null;
    usage?: {
        proposal_upload?: TokenUsage;
        offer_send?: TokenUsage;
        campaign_create?: TokenUsage;
    };
    payment_ready: boolean;
    payment_message?: string | null;
    can_purchase: boolean;
}>();

const page = usePage();
const pollError = ref<string | null>(null);
const pollingActive = ref(false);
let pollTimer: ReturnType<typeof setTimeout> | null = null;
let pollAttempts = 0;
const MAX_POLL_ATTEMPTS = 12;
const POLL_INTERVAL_MS = 3000;

const billingError = computed<string | null>(() => {
    if (pollError.value) {
        return pollError.value;
    }

    const errors = page.props.errors as Record<string, string> | undefined;

    return errors?.billing ?? null;
});

function stopPolling(): void {
    pollingActive.value = false;

    if (pollTimer !== null) {
        clearTimeout(pollTimer);
        pollTimer = null;
    }
}

async function pollPaymentStatus(statusUrl: string): Promise<void> {
    if (!pollingActive.value || pollAttempts >= MAX_POLL_ATTEMPTS) {
        stopPolling();

        return;
    }

    pollAttempts += 1;

    try {
        const response = await axios.get<{
            status: string;
            status_key: string;
            is_premium: boolean;
            stop_polling: boolean;
            message: string | null;
        }>(statusUrl);

        const data = response.data;

        if (data.status === 'paid' || data.is_premium) {
            stopPolling();
            pollError.value = null;

            if (data.message) {
                toast.success(data.message);
            }

            // Muat ulang props bersama agar badge navbar dan halaman Langganan
            // langsung berubah dari Reguler ke Premium tanpa refresh manual.
            router.reload({
                only: [
                    'plan',
                    'auth',
                    'current_plan',
                    'current_plan_label',
                    'current_plan_ends_at',
                    'invoices',
                    'usage',
                    'poll_payment_id',
                ],
            });

            return;
        }

        if (data.stop_polling) {
            stopPolling();

            if (data.status_key === 'awaiting_verification' && data.message) {
                pollError.value = data.message;
            } else if (data.message) {
                toast.info(data.message);
            }

            router.reload({
                only: ['invoices', 'poll_payment_id'],
            });

            return;
        }
    } catch {
        stopPolling();

        return;
    }

    if (pollAttempts < MAX_POLL_ATTEMPTS) {
        pollTimer = setTimeout(() => {
            void pollPaymentStatus(statusUrl);
        }, POLL_INTERVAL_MS);
    } else {
        stopPolling();
    }
}

onMounted(() => {
    if (!props.poll_payment_id) {
        return;
    }

    const target = props.invoices.find(
        (invoice) =>
            invoice.id === props.poll_payment_id &&
            invoice.status_key === 'pending' &&
            Boolean(invoice.status_url),
    );

    if (!target?.status_url) {
        return;
    }

    pollingActive.value = true;
    pollAttempts = 0;
    pollTimer = setTimeout(() => {
        void pollPaymentStatus(target.status_url as string);
    }, POLL_INTERVAL_MS);
});

onBeforeUnmount(() => {
    stopPolling();
});

const currentPlanEndsLabel = computed(() =>
    formatPlanEndDate(props.current_plan_ends_at),
);

const activeQuotaItems = computed(() => {
    if (props.current_plan === 'premium' || !props.usage) {
        return [];
    }

    if (props.role === 'company') {
        const items: { label: string; usage: TokenUsage }[] = [];

        if (props.usage.offer_send && !props.usage.offer_send.unlimited) {
            items.push({
                label: 'Token penawaran',
                usage: props.usage.offer_send,
            });
        }

        if (
            props.usage.campaign_create &&
            !props.usage.campaign_create.unlimited
        ) {
            items.push({
                label: 'Token campaign',
                usage: props.usage.campaign_create,
            });
        }

        return items;
    }

    if (props.usage.proposal_upload && !props.usage.proposal_upload.unlimited) {
        return [
            {
                label: 'Token unggah proposal',
                usage: props.usage.proposal_upload,
            },
        ];
    }

    return [];
});

const quotaResetLabel = computed(() =>
    formatTokenReset(activeQuotaItems.value[0]?.usage.resets_at),
);

const selectedPlan = ref<'free' | 'premium'>('premium');
const infoOpen = ref(false);
const processing = ref(false);

const premiumPlanKey = computed(() =>
    props.role === 'company' ? 'premium_company' : 'premium_eo',
);

function subscribe(): void {
    if (!props.payment_ready || !props.can_purchase || processing.value) {
        return;
    }

    processing.value = true;
    router.post(
        '/billing/subscribe',
        { plan: premiumPlanKey.value },
        {
            preserveScroll: true,
            onFinish: () => {
                processing.value = false;
            },
        },
    );
}

const plan = computed(
    () =>
        props.plans.find((item) => item.key === selectedPlan.value) ??
        props.plans[0],
);

const price = computed(() => plan.value.price);

const summary = computed(() => ({
    plan: plan.value.name,
    cycle: `${plan.value.duration_days} hari`,
    price: price.value,
    priceLabel: price.value === 0 ? 'Gratis' : rupiah(price.value),
    endsAt: props.current_plan_ends_at,
}));

function rupiah(value: number): string {
    return 'Rp ' + value.toLocaleString('id-ID');
}

function choosePlan(key: 'free' | 'premium'): void {
    selectedPlan.value = key;
}
</script>

<template>
    <Head title="Langganan & Pembayaran" />

    <PageShell>
        <PageHeader
            title="Langganan & Pembayaran"
            :description="
                role === 'company'
                    ? 'Kelola paket langganan perusahaan dan siapkan pembayaran untuk fitur yang lebih lengkap.'
                    : 'Kelola paket langganan Event Organizer dan siapkan pembayaran untuk fitur yang lebih lengkap.'
            "
        >
            <template #actions>
                <Link
                    href="/bantuan"
                    class="inline-flex h-10 items-center justify-center gap-2 rounded-lg border border-gray-200 bg-white px-4 text-xs font-semibold text-sm-navy transition-colors hover:bg-gray-50"
                >
                    <Info class="h-4 w-4" />
                    Pusat Bantuan
                </Link>
            </template>
        </PageHeader>

        <div
            v-if="pollingActive"
            class="mt-5 flex items-center gap-2 rounded-2xl border border-blue-200 bg-blue-50/80 px-4 py-3 text-xs text-blue-900"
            role="status"
        >
            <span
                class="size-2 animate-ping rounded-full bg-blue-600"
                aria-hidden="true"
            ></span>
            <span>
                Memeriksa pembaruan status pembayaran secara otomatis. Badge
                paket akan langsung diperbarui setelah pembayaran terkonfirmasi.
            </span>
        </div>

        <div
            v-if="billingError"
            class="mt-5 flex items-start gap-3 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-xs leading-relaxed text-red-900"
            role="alert"
        >
            <AlertCircle class="mt-0.5 h-4 w-4 shrink-0 text-sm-red" />
            <div class="min-w-0">
                <p class="font-semibold text-red-950">
                    Verifikasi pembayaran belum berhasil
                </p>
                <p class="mt-0.5 text-[11px] text-red-800">
                    {{ billingError }}
                </p>
            </div>
        </div>

        <div
            v-if="payment_ready"
            class="mt-5 rounded-2xl border border-sky-200 bg-sky-50/70 px-4 py-3 text-[11px] leading-relaxed text-sky-900"
        >
            <strong>Mode sandbox:</strong> tidak ada uang sungguhan yang
            diproses. Gunakan metode simulasi yang disediakan Midtrans Sandbox.
        </div>

        <!-- Status gateway -->
        <div
            v-if="!payment_ready"
            class="mt-5 flex flex-col gap-3 rounded-2xl border border-amber-200 bg-amber-50/70 px-4 py-3 sm:flex-row sm:items-start"
        >
            <span
                class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-amber-100 text-amber-700"
            >
                <Info class="h-5 w-5" />
            </span>
            <div class="min-w-0">
                <p class="text-xs font-semibold text-amber-900">
                    {{ payment_message ?? 'Pembayaran belum dikonfigurasi' }}
                </p>
                <p class="mt-0.5 text-[11px] leading-relaxed text-amber-800/80">
                    Paket dan ringkasan di bawah tetap bisa dilihat. Transaksi
                    baru tersedia setelah kredensial Midtrans sandbox diisi oleh
                    administrator.
                </p>
            </div>
        </div>

        <div
            class="mt-6 grid items-start gap-6 xl:grid-cols-[minmax(0,1fr)_294px]"
        >
            <div class="min-w-0 space-y-6">
                <!-- Paket -->
                <section>
                    <div class="flex flex-wrap items-end justify-between gap-3">
                        <div>
                            <h2 class="text-lg font-bold text-sm-navy">
                                Pilih Paket
                            </h2>
                            <p class="mt-0.5 text-xs text-sm-card/65">
                                Paket saat ini:
                                <span class="font-semibold text-sm-navy">
                                    {{ current_plan_label }}
                                </span>
                                <span
                                    v-if="
                                        current_plan === 'premium' &&
                                        currentPlanEndsLabel
                                    "
                                    class="ml-1 text-emerald-700"
                                >
                                    · Aktif hingga {{ currentPlanEndsLabel }}
                                </span>
                            </p>
                        </div>

                        <span
                            class="inline-flex items-center gap-1 rounded-lg border border-gray-200 bg-white px-3 py-1.5 text-[11px] font-semibold text-sm-card/70"
                        >
                            <CalendarDays class="h-3.5 w-3.5" />
                            Paket 30 hari
                        </span>
                    </div>

                    <div
                        v-if="activeQuotaItems.length > 0"
                        class="mt-4 rounded-2xl border border-amber-200 bg-amber-50/70 px-4 py-3 text-xs text-amber-950"
                    >
                        <div
                            class="flex flex-wrap items-center gap-x-4 gap-y-1"
                        >
                            <span
                                v-for="quota in activeQuotaItems"
                                :key="quota.label"
                                class="font-semibold"
                            >
                                {{ quota.label }}:
                                {{ quota.usage.remaining ?? 0 }}/{{
                                    quota.usage.limit ?? 0
                                }}
                                tersisa minggu ini
                            </span>
                        </div>
                        <p
                            v-if="quotaResetLabel"
                            class="mt-1 text-[11px] text-amber-900/80"
                        >
                            Terisi ulang {{ quotaResetLabel }}.
                        </p>
                    </div>

                    <div class="mt-4 grid gap-4 md:grid-cols-2">
                        <article
                            v-for="item in plans"
                            :key="item.key"
                            class="relative flex h-full flex-col rounded-2xl border bg-white p-5 shadow-sm transition-colors"
                            :class="
                                selectedPlan === item.key
                                    ? 'border-sm-red ring-1 ring-sm-red/20'
                                    : 'border-gray-200'
                            "
                        >
                            <span
                                v-if="item.highlight"
                                class="absolute -top-3 right-4 inline-flex items-center gap-1 rounded-full bg-sm-red px-2.5 py-1 text-[10px] font-semibold text-white shadow-sm"
                            >
                                <Sparkles class="h-3 w-3" />
                                Rekomendasi
                            </span>

                            <div class="flex items-center gap-2">
                                <span
                                    class="flex h-9 w-9 items-center justify-center rounded-full"
                                    :class="
                                        item.key === 'premium'
                                            ? 'bg-sm-red text-white'
                                            : 'bg-gray-100 text-sm-card'
                                    "
                                >
                                    <Crown
                                        v-if="item.key === 'premium'"
                                        class="h-5 w-5"
                                    />
                                    <Wallet v-else class="h-5 w-5" />
                                </span>
                                <div>
                                    <h3
                                        class="text-base font-bold text-sm-navy"
                                    >
                                        {{ item.name }}
                                    </h3>
                                    <p class="text-[11px] text-sm-card/60">
                                        {{
                                            item.key === current_plan
                                                ? 'Paket aktif'
                                                : 'Tersedia untuk diaktifkan'
                                        }}
                                    </p>
                                </div>
                            </div>

                            <p
                                class="mt-3 min-h-[2.6em] text-[11px] leading-relaxed text-sm-card/70"
                            >
                                {{ item.description }}
                            </p>

                            <p class="mt-4 flex items-end gap-1">
                                <span
                                    class="text-2xl leading-none font-bold text-sm-navy"
                                >
                                    {{
                                        item.key === 'free'
                                            ? 'Gratis'
                                            : rupiah(item.price)
                                    }}
                                </span>
                                <span
                                    v-if="item.key !== 'free'"
                                    class="text-[11px] text-sm-card/60"
                                >
                                    /{{ item.duration_days }} hari
                                </span>
                            </p>

                            <ul
                                class="mt-4 flex-1 space-y-2 text-[11px] leading-relaxed text-sm-card/80"
                            >
                                <li
                                    v-for="feature in item.features"
                                    :key="feature"
                                    class="flex items-start gap-1.5"
                                >
                                    <Check
                                        class="mt-0.5 h-3.5 w-3.5 shrink-0 text-emerald-600"
                                    />
                                    {{ feature }}
                                </li>
                            </ul>

                            <button
                                type="button"
                                class="mt-5 inline-flex h-10 w-full items-center justify-center gap-2 rounded-lg text-xs font-semibold transition-colors"
                                :class="
                                    selectedPlan === item.key
                                        ? 'bg-sm-navy text-white'
                                        : 'border border-gray-200 bg-white text-sm-navy hover:bg-gray-50'
                                "
                                @click="choosePlan(item.key)"
                            >
                                <BadgeCheck
                                    v-if="selectedPlan === item.key"
                                    class="h-4 w-4"
                                />
                                {{
                                    selectedPlan === item.key
                                        ? 'Paket Dipilih'
                                        : 'Pilih Paket'
                                }}
                            </button>
                        </article>
                    </div>
                </section>

                <!-- Metode pembayaran -->
                <section
                    class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                >
                    <div class="flex items-center gap-2">
                        <CreditCard class="h-5 w-5 text-sm-red" />
                        <h2 class="text-lg font-bold text-sm-navy">
                            Metode Pembayaran
                        </h2>
                    </div>
                    <p class="mt-1 text-xs text-sm-card/65">
                        Metode pembayaran dipilih langsung di halaman checkout
                        Midtrans saat pembayaran diaktifkan. Daftar metode tidak
                        lagi ditentukan di SponsorMatch.
                    </p>
                    <p
                        class="mt-3 flex items-center gap-1.5 text-[10px] text-sm-card/55"
                    >
                        <ShieldCheck class="h-3.5 w-3.5" />
                        Data pembayaran tidak disimpan di server SponsorMatch.
                    </p>
                </section>

                <!-- Riwayat pembayaran -->
                <section
                    class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                >
                    <div class="flex items-center justify-between gap-3">
                        <h2 class="text-lg font-bold text-sm-navy">
                            Riwayat Pembayaran
                        </h2>
                        <span
                            class="rounded-full bg-gray-100 px-2.5 py-1 text-[10px] font-semibold text-sm-card/70"
                        >
                            {{ invoices.length }} transaksi
                        </span>
                    </div>

                    <div
                        v-if="invoices.length === 0"
                        class="mt-3 rounded-xl border border-dashed border-gray-300 bg-gray-50 px-4 py-6 text-center"
                    >
                        <Receipt class="mx-auto h-6 w-6 text-gray-400" />
                        <p class="mt-2 text-xs font-semibold text-sm-navy">
                            Belum ada transaksi
                        </p>
                        <p
                            class="mt-1 text-[10px] leading-relaxed text-sm-card/60"
                        >
                            Invoice akan muncul di sini setelah pembayaran
                            pertama berhasil.
                        </p>
                    </div>

                    <ul v-else class="mt-3 divide-y divide-gray-100">
                        <li
                            v-for="invoice in invoices"
                            :key="invoice.id"
                            class="flex flex-col gap-2 py-3 sm:flex-row sm:items-center sm:justify-between sm:gap-3"
                        >
                            <div class="min-w-0">
                                <p
                                    class="truncate text-xs font-semibold text-sm-navy"
                                >
                                    {{ invoice.number }}
                                </p>
                                <p class="mt-0.5 text-[10px] text-sm-card/55">
                                    {{ invoice.date }}
                                </p>
                            </div>
                            <div class="sm:text-right">
                                <p class="text-xs font-semibold text-sm-navy">
                                    {{ rupiah(invoice.amount) }}
                                </p>
                                <p
                                    class="mt-0.5 text-[10px]"
                                    :class="
                                        invoice.status_key ===
                                        'awaiting_verification'
                                            ? 'font-semibold text-amber-700'
                                            : 'text-sm-card/55'
                                    "
                                >
                                    {{ invoice.status }}
                                </p>
                                <p
                                    v-if="invoice.verification_notice"
                                    class="mt-1 max-w-[240px] text-[10px] leading-relaxed text-amber-700/90"
                                >
                                    {{ invoice.verification_notice }}
                                </p>
                                <Link
                                    v-if="invoice.can_check"
                                    :href="invoice.check_url"
                                    method="post"
                                    as="button"
                                    class="mt-1 text-[10px] font-semibold text-sm-red hover:underline"
                                >
                                    Cek status
                                </Link>
                                <p
                                    v-else-if="
                                        invoice.check_unavailable_message
                                    "
                                    class="mt-1 text-[10px] leading-relaxed text-sm-card/55"
                                >
                                    {{ invoice.check_unavailable_message }}
                                </p>
                            </div>
                        </li>
                    </ul>
                </section>
            </div>

            <!-- Ringkasan -->
            <aside class="min-w-0 space-y-5 xl:sticky xl:top-24">
                <section
                    class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
                >
                    <h2 class="text-base font-bold text-sm-navy">
                        Ringkasan Pesanan
                    </h2>

                    <dl class="mt-4 space-y-2.5 text-xs">
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-sm-card/65">Paket</dt>
                            <dd class="font-semibold text-sm-navy">
                                {{ summary.plan }}
                            </dd>
                        </div>
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-sm-card/65">Siklus</dt>
                            <dd class="font-semibold text-sm-navy">
                                {{ summary.cycle }}
                            </dd>
                        </div>
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-sm-card/65">Harga</dt>
                            <dd class="font-semibold text-sm-navy">
                                {{ summary.priceLabel }}
                            </dd>
                        </div>
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-sm-card/65">Biaya layanan</dt>
                            <dd class="font-semibold text-emerald-600">
                                Gratis
                            </dd>
                        </div>
                    </dl>

                    <div
                        class="mt-4 flex items-center justify-between border-t border-gray-100 pt-3"
                    >
                        <p class="text-sm font-semibold text-sm-navy">Total</p>
                        <p class="text-xl font-bold text-sm-navy">
                            {{ summary.priceLabel }}
                        </p>
                    </div>

                    <button
                        type="button"
                        :disabled="!can_purchase"
                        class="mt-4 inline-flex h-10 w-full items-center justify-center gap-2 rounded-lg bg-sm-red text-xs font-semibold text-white transition-colors hover:bg-sm-red-dark disabled:cursor-not-allowed disabled:opacity-60"
                        @click="infoOpen = true"
                    >
                        {{
                            !can_purchase
                                ? 'Pembelian tidak tersedia'
                                : payment_ready
                                  ? 'Lanjutkan Pembayaran'
                                  : 'Pratinjau Pembayaran'
                        }}
                        <ArrowRight class="h-3.5 w-3.5" />
                    </button>

                    <p
                        class="mt-2 flex items-start gap-1.5 text-[10px] leading-relaxed text-sm-card/55"
                    >
                        <CalendarDays class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                        Paket aktif sampai akhir periode. Pembatalan dapat
                        dilakukan kapan saja.
                    </p>
                </section>

                <section
                    class="rounded-2xl bg-gradient-to-br from-sm-red to-[#5D0F19] p-5 text-white shadow-sm"
                >
                    <div class="flex items-center gap-2">
                        <Crown class="h-6 w-6 shrink-0 text-sm-amber" />
                        <h2 class="text-base font-bold">Butuh bantuan?</h2>
                    </div>
                    <p class="mt-2 text-[11px] leading-relaxed text-white/85">
                        Tim kami dapat membantu memilih paket atau menjelaskan
                        rincian pembayaran.
                    </p>
                    <a
                        href="mailto:halo@sponsormatch.id"
                        class="mt-3 inline-flex h-9 w-full items-center justify-center gap-2 rounded-lg bg-sm-amber text-xs font-semibold text-sm-navy transition-opacity hover:opacity-90"
                    >
                        <Mail class="h-3.5 w-3.5" />
                        Hubungi Kami
                    </a>
                </section>
            </aside>
        </div>

        <!-- Dialog info pembayaran -->
        <Dialog :open="infoOpen" @update:open="infoOpen = $event">
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle class="text-lg font-semibold text-sm-navy">
                        {{
                            payment_ready
                                ? 'Lanjut ke pembayaran Midtrans'
                                : 'Pembayaran belum dikonfigurasi'
                        }}
                    </DialogTitle>
                    <DialogDescription
                        class="text-xs leading-relaxed text-sm-card/70"
                    >
                        <template v-if="!payment_ready">
                            Kredensial Midtrans sandbox belum diisi. Tidak ada
                            tagihan yang dibuat dan paket langganan Anda belum
                            berubah.
                        </template>
                        <template v-else>
                            Anda akan diarahkan ke halaman checkout Midtrans
                            Sandbox. Premium aktif hanya setelah webhook atau
                            pengecekan status pembayaran berhasil.
                        </template>
                    </DialogDescription>
                </DialogHeader>

                <div
                    class="rounded-xl border border-gray-200 bg-gray-50 px-3 py-2.5 text-[11px] leading-relaxed text-sm-card/75"
                >
                    <p class="font-semibold text-sm-navy">
                        {{ summary.plan }} · {{ summary.cycle }}
                    </p>
                    <p class="mt-0.5">
                        {{ payment_ready ? 'Total' : 'Total pratinjau' }}:
                        {{ summary.priceLabel }} · {{ summary.cycle }}
                    </p>
                </div>

                <DialogFooter>
                    <button
                        v-if="payment_ready"
                        type="button"
                        :disabled="processing || !can_purchase"
                        class="inline-flex h-10 items-center justify-center rounded-lg bg-sm-red px-4 text-xs font-semibold text-white transition-colors hover:bg-sm-red-dark disabled:cursor-not-allowed disabled:opacity-60"
                        @click="subscribe"
                    >
                        {{
                            processing ? 'Membuat tagihan...' : 'Bayar Sekarang'
                        }}
                    </button>
                    <button
                        v-else
                        type="button"
                        class="inline-flex h-10 items-center justify-center rounded-lg bg-sm-red px-4 text-xs font-semibold text-white transition-colors hover:bg-sm-red-dark"
                        @click="infoOpen = false"
                    >
                        Mengerti
                    </button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </PageShell>
</template>
