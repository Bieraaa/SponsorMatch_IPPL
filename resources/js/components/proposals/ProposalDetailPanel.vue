<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { X } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import ProposalDetailContent from '@/components/proposals/ProposalDetailContent.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { formatRupiahRange } from '@/lib/utils';
import { index as collaborationsIndex } from '@/routes/collaborations';
import {
    destroy as destroyProposal,
    dokumen,
    publish as publishRoute,
    send as sendForm,
    tindakLanjut,
} from '@/routes/proposals';
import type { ProposalDetail, ProposalStatusKey } from '@/types/proposal';

/**
 * Popup dialog detail proposal (berlaku di semua ukuran layar).
 *
 * Memakai komponen Dialog Reka UI agar fokus terkunci di dalam modal,
 * mendukung tombol Esc / klik backdrop, header tetap terlihat saat isi
 * di-scroll, dan menampilkan skeleton saat partial reload sedang berlangsung.
 */
const props = withDefaults(
    defineProps<{
        open: boolean;
        detail: ProposalDetail | null;
        loading?: boolean;
    }>(),
    {
        loading: false,
    },
);

const emit = defineEmits<{
    close: [];
    closeAutoFocus: [event: Event];
    edit: [detail: ProposalDetail];
}>();

const statusStyle: Record<ProposalStatusKey, string> = {
    draft: 'bg-gray-100 text-gray-700 border-gray-200',
    ready: 'bg-violet-50 text-violet-700 border-violet-200',
    sent: 'bg-blue-50 text-blue-700 border-blue-200',
    waiting: 'bg-amber-50 text-amber-700 border-amber-200',
    approved: 'bg-emerald-50 text-emerald-700 border-emerald-200',
    rejected: 'bg-red-50 text-sm-red border-red-200',
};

const budgetLabel = computed(() => {
    if (!props.detail) {
        return '';
    }

    const { budgetMin, budgetMax } = props.detail.offer;

    return formatRupiahRange(budgetMin, budgetMax);
});

const isShowingSkeleton = computed(() => props.loading || !props.detail);

/** Laporan event hanya dibuka kalau memang ada datanya. */
const showReport = ref(false);

watch(
    () => props.detail?.id,
    () => {
        showReport.value = false;
    },
);

function handleOpenChange(nextOpen: boolean): void {
    if (!nextOpen) {
        emit('close');
    }
}

function handleCloseAutoFocus(event: Event): void {
    emit('closeAutoFocus', event);
}

/** Unduh dokumen lewat route yang sudah otorisasinya dicek di backend. */
function download(): void {
    if (props.detail) {
        window.location.href = dokumen(props.detail.id).url;
    }
}

/** Terbitkan proposal draft menjadi siap dikirim. */
function publish(): void {
    if (props.detail) {
        router.post(
            publishRoute(props.detail.id),
            {},
            { preserveScroll: true },
        );
    }
}

function openSend(): void {
    if (props.detail) {
        window.location.href = sendForm(props.detail.id).url;
    }
}

/** Event selesai → langsung buka dialog laporan event. */
function createReport(): void {
    if (props.detail) {
        window.location.href = collaborationsIndex.url({
            query: { report: props.detail.id },
        });
    }
}

/** Catat follow-up baru untuk tracking proposal ini. */
function followUp(): void {
    const trackingId = props.detail?.actions.trackingId;

    if (trackingId) {
        router.post(tindakLanjut(trackingId), {}, { preserveScroll: true });
    }
}

function destroy(): void {
    if (!props.detail?.actions.canDelete) {
        return;
    }

    if (
        !window.confirm(
            `Hapus proposal "${props.detail.title}"? Proposal yang sudah dikirim tetapi belum diterima juga akan ikut terhapus.`,
        )
    ) {
        return;
    }

    router.delete(destroyProposal.url(props.detail.id), {
        preserveScroll: true,
        onSuccess: () => emit('close'),
    });
}
</script>

<template>
    <Dialog :open="open" @update:open="handleOpenChange">
        <DialogContent
            :show-close-button="false"
            class="flex max-h-[90vh] w-[calc(100%-1.5rem)] flex-col gap-0 overflow-hidden bg-white p-0 text-sm-navy sm:max-w-3xl"
            @close-auto-focus="handleCloseAutoFocus"
        >
            <!-- Header tetap terlihat saat isi di-scroll -->
            <DialogHeader
                class="shrink-0 border-b border-gray-100 px-4 py-4 text-left sm:px-6"
            >
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0 flex-1">
                        <DialogDescription
                            class="text-[11px] font-medium tracking-wide text-gray-400 uppercase"
                        >
                            <template v-if="!isShowingSkeleton && detail">
                                Proposal #{{ detail.nomor }}
                            </template>
                            <template v-else> Detail Proposal </template>
                        </DialogDescription>
                        <DialogTitle
                            class="mt-0.5 text-base leading-snug font-semibold text-sm-navy"
                        >
                            {{
                                !isShowingSkeleton && detail
                                    ? detail.title
                                    : 'Memuat detail proposal...'
                            }}
                        </DialogTitle>
                        <span
                            v-if="!isShowingSkeleton && detail?.event.ended"
                            class="mt-1.5 inline-flex items-center rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-700"
                        >
                            Event selesai
                        </span>
                    </div>

                    <div class="flex shrink-0 items-center gap-2">
                        <span
                            v-if="!isShowingSkeleton && detail"
                            class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-[11px] font-medium whitespace-nowrap"
                            :class="statusStyle[detail.status]"
                        >
                            {{ detail.statusLabel }}
                        </span>
                        <button
                            type="button"
                            class="inline-flex size-8 items-center justify-center rounded-lg text-gray-400 transition-colors hover:bg-gray-100 hover:text-sm-navy"
                            aria-label="Tutup detail proposal"
                            @click="emit('close')"
                        >
                            <X class="size-4" />
                        </button>
                    </div>
                </div>
            </DialogHeader>

            <!-- Isi dialog (scrollable) -->
            <div class="min-h-0 flex-1 overflow-y-auto">
                <!-- Skeleton saat memuat detail -->
                <div
                    v-if="isShowingSkeleton"
                    class="space-y-5 p-6"
                    role="status"
                    aria-label="Memuat detail proposal"
                >
                    <div class="flex gap-3">
                        <div
                            class="size-14 shrink-0 animate-pulse rounded-xl bg-gray-200"
                        ></div>
                        <div class="flex-1 space-y-2">
                            <div
                                class="h-4 w-2/3 animate-pulse rounded bg-gray-200"
                            ></div>
                            <div
                                class="h-3 w-1/3 animate-pulse rounded bg-gray-100"
                            ></div>
                            <div
                                class="h-3 w-1/2 animate-pulse rounded bg-gray-100"
                            ></div>
                        </div>
                    </div>

                    <div class="space-y-2 border-t border-gray-100 pt-4">
                        <div
                            class="h-3.5 w-36 animate-pulse rounded bg-gray-200"
                        ></div>
                        <div
                            class="h-16 w-full animate-pulse rounded-xl bg-gray-100"
                        ></div>
                    </div>

                    <div class="space-y-2 border-t border-gray-100 pt-4">
                        <div
                            class="h-3.5 w-40 animate-pulse rounded bg-gray-200"
                        ></div>
                        <div
                            class="h-12 w-full animate-pulse rounded-xl bg-gray-100"
                        ></div>
                    </div>

                    <div class="flex gap-2 border-t border-gray-100 pt-4">
                        <div
                            class="h-9 flex-1 animate-pulse rounded-lg bg-gray-200"
                        ></div>
                        <div
                            class="h-9 flex-1 animate-pulse rounded-lg bg-gray-100"
                        ></div>
                    </div>
                </div>

                <!-- Konten lengkap detail proposal -->
                <ProposalDetailContent
                    v-else-if="detail"
                    :detail="detail"
                    :status-style="statusStyle"
                    :budget-label="budgetLabel"
                    :show-report="showReport"
                    hide-header
                    @close="emit('close')"
                    @download="download"
                    @follow-up="followUp"
                    @toggle-report="showReport = !showReport"
                    @publish="publish"
                    @edit="emit('edit', detail)"
                    @send="openSend"
                    @create-report="createReport"
                    @delete="destroy"
                />
            </div>
        </DialogContent>
    </Dialog>
</template>
