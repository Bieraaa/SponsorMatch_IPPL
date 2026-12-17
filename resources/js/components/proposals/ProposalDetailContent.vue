<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    Building2,
    CalendarDays,
    ClipboardCheck,
    Crown,
    Download,
    Eye,
    FileText,
    History,
    ListChecks,
    Lock,
    MapPin,
    Pencil,
    Target,
    Trash2,
    Users,
    Wallet,
    X,
} from '@lucide/vue';
import { formatRupiah } from '@/lib/utils';
import type { ProposalDetail, ProposalStatusKey } from '@/types/proposal';

/**
 * Isi detail proposal yang dirender di dalam dialog modal.
 */
defineProps<{
    detail: ProposalDetail;
    statusStyle: Record<ProposalStatusKey, string>;
    budgetLabel: string;
    showReport: boolean;
    hideHeader?: boolean;
}>();

const emit = defineEmits<{
    close: [];
    download: [];
    followUp: [];
    toggleReport: [];
    publish: [];
    edit: [];
    send: [];
    createReport: [];
    delete: [];
}>();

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

function formatDateTime(value: string | null): string {
    if (!value) {
        return '-';
    }

    return new Date(value).toLocaleString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

function formatBytes(size: number | null): string {
    if (size === null) {
        return 'Belum tersedia';
    }

    if (size < 1024) {
        return `${size} B`;
    }

    if (size < 1024 * 1024) {
        return `${(size / 1024).toFixed(1)} KB`;
    }

    return `${(size / (1024 * 1024)).toFixed(1)} MB`;
}
</script>

<template>
    <div :class="hideHeader ? 'p-4 sm:p-6' : 'p-4 sm:p-5'">
        <!-- Header (disembunyikan saat dipakai di dalam DialogHeader) -->
        <header
            v-if="!hideHeader"
            class="flex items-start justify-between gap-3"
        >
            <div class="min-w-0">
                <h2 class="text-[15px] font-semibold text-sm-navy">
                    Detail Proposal
                </h2>
                <p
                    class="text-[10px] font-medium tracking-wide text-gray-400 uppercase"
                >
                    Proposal #{{ detail.nomor }}
                </p>
                <p class="mt-1 text-sm leading-snug font-medium text-sm-navy">
                    {{ detail.title }}
                </p>
                <span
                    v-if="detail.event.ended"
                    class="mt-1.5 inline-flex items-center rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-700"
                >
                    Event selesai
                </span>
            </div>
            <div class="flex shrink-0 items-center gap-2">
                <span
                    class="inline-flex items-center rounded-full border px-2 py-0.5 text-[11px] font-medium"
                    :class="statusStyle[detail.status]"
                >
                    {{ detail.statusLabel }}
                </span>
                <button
                    type="button"
                    class="inline-flex size-7 items-center justify-center rounded-md text-gray-400 transition-colors hover:bg-gray-100 hover:text-sm-navy"
                    aria-label="Tutup detail proposal"
                    @click="emit('close')"
                >
                    <X class="size-4" />
                </button>
            </div>
        </header>

        <!-- Informasi Event -->
        <section :class="hideHeader ? '' : 'mt-5'">
            <h3
                class="flex items-center gap-1.5 text-[13px] font-semibold text-sm-navy"
            >
                <CalendarDays class="size-4 text-gray-400" />
                Informasi Event
            </h3>

            <div class="mt-3 flex gap-3">
                <div
                    class="flex size-14 shrink-0 items-center justify-center rounded-xl bg-sm-navy text-white"
                    aria-hidden="true"
                >
                    <CalendarDays class="size-6" />
                </div>
                <div class="min-w-0 text-[12px]">
                    <p class="truncate text-[13px] font-medium text-sm-navy">
                        {{ detail.event.name }}
                    </p>
                    <p class="mt-1 text-gray-500">
                        {{ detail.event.kategori ?? '-' }}
                    </p>
                    <dl class="mt-2 space-y-1 text-gray-600">
                        <div class="flex items-center gap-1.5">
                            <CalendarDays
                                class="size-3.5 shrink-0 text-gray-400"
                            />
                            <dd>{{ formatDate(detail.event.date) }}</dd>
                        </div>
                        <div class="flex items-center gap-1.5">
                            <MapPin class="size-3.5 shrink-0 text-gray-400" />
                            <dd class="truncate">
                                {{ detail.event.location }}
                            </dd>
                        </div>
                        <div
                            v-if="detail.event.estimatedParticipant"
                            class="flex items-center gap-1.5"
                        >
                            <Users class="size-3.5 shrink-0 text-gray-400" />
                            <dd>
                                {{
                                    detail.event.estimatedParticipant.toLocaleString(
                                        'id-ID',
                                    )
                                }}
                                peserta
                            </dd>
                        </div>
                        <div class="flex items-start gap-1.5">
                            <Target class="size-3.5 shrink-0 text-gray-400" />
                            <dd class="text-gray-500">
                                {{ detail.event.targetAudience }}
                            </dd>
                        </div>
                    </dl>
                </div>
            </div>
        </section>

        <!-- Rangkaian Acara -->
        <section class="mt-5 border-t border-gray-100 pt-4">
            <h3
                class="flex items-center gap-1.5 text-[13px] font-semibold text-sm-navy"
            >
                <ListChecks class="size-4 text-gray-400" />
                Rangkaian Acara
            </h3>

            <template v-if="detail.events.events.length">
                <ul class="mt-3 space-y-2">
                    <li
                        v-for="item in detail.events.events"
                        :key="item.id"
                        class="rounded-lg border border-gray-200 bg-gray-50/60 p-2.5 text-[12px]"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="font-medium text-sm-navy">
                                    {{ item.title }}
                                </p>
                                <p
                                    v-if="item.type"
                                    class="mt-0.5 text-[10px] tracking-wide text-gray-400 uppercase"
                                >
                                    {{ item.type }}
                                </p>
                            </div>
                            <span
                                v-if="item.budget_needed"
                                class="shrink-0 font-semibold text-sm-navy"
                            >
                                {{ formatRupiah(item.budget_needed) }}
                            </span>
                        </div>
                        <p
                            v-if="item.starts_at || item.ends_at"
                            class="mt-1.5 flex items-center gap-1.5 text-gray-600"
                        >
                            <CalendarDays
                                class="size-3.5 shrink-0 text-gray-400"
                            />
                            {{ formatDate(item.starts_at) }}
                            <template
                                v-if="
                                    item.ends_at &&
                                    item.ends_at !== item.starts_at
                                "
                            >
                                – {{ formatDate(item.ends_at) }}
                            </template>
                        </p>
                        <p
                            v-if="item.expected_participants"
                            class="mt-1 flex items-center gap-1.5 text-gray-600"
                        >
                            <Users class="size-3.5 shrink-0 text-gray-400" />
                            {{
                                item.expected_participants.toLocaleString(
                                    'id-ID',
                                )
                            }}
                            peserta
                        </p>
                        <p
                            v-if="item.description"
                            class="mt-1 leading-relaxed text-gray-500"
                        >
                            {{ item.description }}
                        </p>
                        <p
                            v-if="item.sponsor_benefits"
                            class="mt-1 leading-relaxed text-gray-500"
                        >
                            Benefit: {{ item.sponsor_benefits }}
                        </p>
                    </li>
                </ul>

                <p
                    v-for="warning in detail.events.warnings"
                    :key="warning"
                    class="mt-2 rounded-lg border border-amber-200 bg-amber-50 px-2 py-1.5 text-[11px] leading-relaxed text-amber-800"
                >
                    {{ warning }}
                </p>
            </template>

            <p v-else class="mt-2 text-[11px] leading-relaxed text-gray-400">
                Proposal ini tidak punya rangkaian terpisah dan diperlakukan
                sebagai satu acara tunggal.
            </p>
        </section>

        <!-- Sponsor Tujuan -->
        <section class="mt-5 border-t border-gray-100 pt-4">
            <h3
                class="flex items-center gap-1.5 text-[13px] font-semibold text-sm-navy"
            >
                <Building2 class="size-4 text-gray-400" />
                Sponsor Tujuan
            </h3>

            <div class="mt-3 flex items-center gap-3">
                <span
                    v-if="detail.sponsor.name"
                    class="flex size-10 shrink-0 items-center justify-center rounded-full bg-sm-card text-xs font-semibold text-white"
                >
                    {{ detail.sponsor.initials }}
                </span>
                <span
                    v-else
                    class="flex size-10 shrink-0 items-center justify-center rounded-full bg-gray-100 text-gray-400"
                    aria-hidden="true"
                >
                    <Building2 class="size-4" />
                </span>
                <div class="min-w-0">
                    <p class="truncate text-[13px] font-medium text-sm-navy">
                        {{ detail.sponsor.name ?? 'Belum ada sponsor' }}
                    </p>
                    <p class="text-[11px] text-gray-500">
                        {{ detail.sponsor.industry ?? '-' }}
                    </p>
                </div>
            </div>
        </section>

        <!-- Penawaran Sponsorship -->
        <section class="mt-5 border-t border-gray-100 pt-4">
            <h3
                class="flex items-center gap-1.5 text-[13px] font-semibold text-sm-navy"
            >
                <Wallet class="size-4 text-gray-400" />
                Penawaran Sponsorship
            </h3>

            <p class="mt-3 text-sm font-semibold text-sm-navy">
                {{ budgetLabel }}
            </p>
            <p
                v-if="detail.offer.amount || detail.offer.supportType"
                class="mt-0.5 text-[11px] text-gray-500"
            >
                Penawaran sponsor:
                <template v-if="detail.offer.amount">
                    {{ formatRupiah(detail.offer.amount) }}
                </template>
                <span v-if="detail.offer.supportType">
                    {{
                        detail.offer.amount
                            ? `(${detail.offer.supportType})`
                            : detail.offer.supportType
                    }}</span
                >
            </p>

            <ul v-if="detail.offer.benefits.length" class="mt-3 space-y-1.5">
                <li
                    v-for="benefit in detail.offer.benefits"
                    :key="benefit"
                    class="flex items-start gap-2 text-[12px] text-gray-600"
                >
                    <span
                        class="mt-1.5 size-1.5 shrink-0 rounded-full bg-sm-red"
                    ></span>
                    <span>{{ benefit }}</span>
                </li>
            </ul>
            <p v-else class="mt-3 text-[12px] text-gray-400">
                Belum ada benefit yang dicantumkan.
            </p>
        </section>

        <!-- Dokumen Proposal -->
        <section class="mt-5 border-t border-gray-100 pt-4">
            <h3
                class="flex items-center gap-1.5 text-[13px] font-semibold text-sm-navy"
            >
                <FileText class="size-4 text-gray-400" />
                Dokumen Proposal
            </h3>

            <div
                class="mt-3 flex items-center gap-3 rounded-xl border border-gray-200 p-3"
            >
                <span
                    class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-gray-100"
                >
                    <FileText class="size-4 text-gray-500" />
                </span>
                <div class="min-w-0 flex-1">
                    <p class="truncate text-[12px] font-medium text-sm-navy">
                        {{ detail.document.fileName }}
                    </p>
                    <p class="text-[11px] text-gray-500">
                        {{ formatBytes(detail.document.size) }}
                        <span v-if="detail.document.uploadedAt">
                            · {{ formatDate(detail.document.uploadedAt) }}
                        </span>
                    </p>
                </div>
                <button
                    type="button"
                    class="inline-flex items-center gap-1 rounded-lg border border-gray-200 px-2 py-1 text-[11px] font-medium text-sm-navy transition-colors hover:bg-gray-50 disabled:cursor-not-allowed disabled:text-gray-300"
                    :disabled="!detail.document.available"
                    @click="emit('download')"
                >
                    <Download class="size-3.5" />
                    Unduh
                </button>
            </div>
        </section>

        <!-- Perusahaan yang Membuka Proposal (KF-5.3) -->
        <section
            v-if="detail.viewers"
            class="mt-5 border-t border-gray-100 pt-4"
        >
            <div class="flex items-center justify-between gap-2">
                <h3
                    class="flex items-center gap-1.5 text-[13px] font-semibold text-sm-navy"
                >
                    <Eye class="size-4 text-gray-400" />
                    Perusahaan yang Membuka
                </h3>
                <span
                    class="rounded-full bg-gray-100 px-2 py-0.5 text-[10px] font-semibold text-sm-navy"
                >
                    {{ detail.viewers.count }} perusahaan
                </span>
            </div>

            <p
                v-if="detail.viewers.count === 0"
                class="mt-2 text-[11px] text-gray-400"
            >
                Belum ada perusahaan yang membuka proposal ini.
            </p>

            <div
                v-else-if="detail.viewers.locked"
                class="mt-2.5 rounded-xl border border-amber-200 bg-amber-50/70 p-3"
            >
                <p
                    class="flex items-center gap-1.5 text-[11px] font-semibold text-amber-900"
                >
                    <Lock class="size-3.5 shrink-0 text-amber-700" />
                    Daftar nama perusahaan khusus Premium
                </p>
                <p class="mt-1 text-[11px] leading-relaxed text-amber-800/90">
                    Proposal ini telah dibuka oleh
                    {{ detail.viewers.count }} perusahaan. Upgrade ke Premium
                    untuk melihat nama perusahaan dan waktu terakhir mereka
                    membuka proposal.
                </p>
                <Link
                    href="/billing"
                    class="mt-2 inline-flex items-center gap-1 rounded-lg bg-sm-navy px-2.5 py-1.5 text-[11px] font-semibold text-white transition-colors hover:bg-sm-card"
                >
                    <Crown class="size-3 text-sm-amber" />
                    Upgrade ke Premium
                </Link>
            </div>

            <ul v-else class="mt-2.5 space-y-2">
                <li
                    v-for="viewer in detail.viewers.items"
                    :key="viewer.company_id"
                    class="flex items-center justify-between gap-2 rounded-lg border border-gray-100 bg-gray-50/70 px-3 py-2 text-[11px]"
                >
                    <div class="min-w-0">
                        <Link
                            v-if="viewer.profile_url"
                            :href="viewer.profile_url"
                            class="block truncate font-semibold text-sm-navy hover:text-sm-red"
                        >
                            {{ viewer.name }}
                        </Link>
                        <p v-else class="truncate font-semibold text-sm-navy">
                            {{ viewer.name }}
                        </p>
                        <p class="text-[10px] text-gray-500">
                            Terakhir dibuka
                            {{ formatDateTime(viewer.viewed_at) }}
                        </p>
                    </div>
                    <Link
                        v-if="viewer.profile_url"
                        :href="viewer.profile_url"
                        class="shrink-0 text-[10px] font-semibold text-sm-red hover:underline"
                    >
                        Profil
                    </Link>
                </li>
            </ul>
        </section>

        <!-- Riwayat Status -->
        <section class="mt-5 border-t border-gray-100 pt-4">
            <h3
                class="flex items-center gap-1.5 text-[13px] font-semibold text-sm-navy"
            >
                <History class="size-4 text-gray-400" />
                Riwayat Status
            </h3>

            <ol v-if="detail.timeline.length" class="mt-3 space-y-3">
                <li
                    v-for="(entry, index) in detail.timeline"
                    :key="index"
                    class="flex gap-3"
                >
                    <span class="relative flex flex-col items-center">
                        <span
                            class="mt-1 size-2 rounded-full bg-sm-navy"
                        ></span>
                        <span
                            v-if="index < detail.timeline.length - 1"
                            class="absolute top-3 h-full w-px bg-gray-200"
                        ></span>
                    </span>
                    <div class="min-w-0 pb-1">
                        <p class="text-[12px] font-medium text-sm-navy">
                            {{ entry.label }}
                        </p>
                        <p class="text-[11px] text-gray-500">
                            {{ entry.description }}
                        </p>
                        <p class="mt-0.5 text-[10px] text-gray-400">
                            {{ formatDateTime(entry.at) }}
                        </p>
                    </div>
                </li>
            </ol>
            <p v-else class="mt-3 text-[12px] text-gray-400">
                Belum ada riwayat aktivitas.
            </p>
        </section>

        <!-- Laporan -->
        <section
            v-if="detail.report"
            class="mt-5 border-t border-gray-100 pt-4"
        >
            <button
                type="button"
                class="flex w-full items-center justify-between text-left"
                @click="emit('toggleReport')"
            >
                <span class="text-[13px] font-semibold text-sm-navy"
                    >Laporan Event</span
                >
                <span class="text-[11px] font-medium text-blue-600">
                    {{ showReport ? 'Tutup' : 'Lihat Laporan' }}
                </span>
            </button>

            <div
                v-if="showReport"
                class="mt-2 rounded-xl bg-gray-50 p-3 text-[12px] text-gray-600"
            >
                <p>{{ detail.report.description || 'Tanpa keterangan.' }}</p>
                <p
                    v-if="detail.report.submittedAt"
                    class="mt-1.5 text-[11px] text-gray-500"
                >
                    Dikirim {{ formatDate(detail.report.submittedAt) }}
                </p>
            </div>
        </section>

        <!-- Tombol Aksi -->
        <section
            class="mt-5 flex flex-wrap gap-2 border-t border-gray-100 pt-4"
        >
            <button
                v-if="detail.actions.canEdit"
                type="button"
                class="inline-flex flex-1 items-center justify-center gap-1.5 rounded-lg border border-gray-200 bg-white px-3 py-2 text-[13px] font-medium text-sm-navy transition-colors hover:bg-gray-50"
                @click="emit('edit')"
            >
                <Pencil class="h-4 w-4" />
                Edit Draft
            </button>
            <button
                v-if="detail.status === 'draft' && detail.document.available"
                type="button"
                class="inline-flex flex-1 items-center justify-center gap-1.5 rounded-lg bg-emerald-600 px-3 py-2 text-[13px] font-medium text-white transition-colors hover:bg-emerald-700"
                @click="emit('publish')"
            >
                Terbitkan
            </button>
            <button
                v-if="detail.status === 'draft' && !detail.document.available"
                type="button"
                disabled
                class="inline-flex flex-1 cursor-not-allowed items-center justify-center gap-1.5 rounded-lg bg-gray-100 px-3 py-2 text-[13px] font-medium text-gray-400"
                title="Unggah dokumen proposal terlebih dahulu untuk menerbitkan"
            >
                Terbitkan (perlu dokumen)
            </button>
            <button
                v-if="detail.actions.canSendMore"
                type="button"
                class="inline-flex flex-1 items-center justify-center gap-1.5 rounded-lg bg-sm-navy px-3 py-2 text-[13px] font-medium text-white transition-colors hover:bg-sm-card"
                @click="emit('send')"
            >
                Kirim ke Sponsor Baru
            </button>
            <button
                v-if="detail.actions.canFollowUp"
                type="button"
                class="inline-flex flex-1 items-center justify-center gap-1.5 rounded-lg bg-sm-navy px-3 py-2 text-[13px] font-medium text-white transition-colors hover:bg-sm-card"
                @click="emit('followUp')"
            >
                Follow Up Proposal
            </button>
            <p
                v-else-if="
                    detail.actions.trackingId &&
                    detail.actions.followUpBlockedReason &&
                    !detail.event.ended &&
                    detail.status !== 'approved' &&
                    detail.status !== 'rejected'
                "
                class="w-full rounded-lg border border-amber-200 bg-amber-50/70 px-3 py-2 text-[11px] leading-relaxed text-amber-900"
            >
                {{ detail.actions.followUpBlockedReason }}
            </p>
            <button
                v-if="detail.report"
                type="button"
                class="inline-flex flex-1 items-center justify-center gap-1.5 rounded-lg border border-gray-200 px-3 py-2 text-[13px] font-medium text-sm-navy transition-colors hover:bg-gray-50"
                @click="emit('toggleReport')"
            >
                Lihat Laporan
            </button>
            <button
                v-if="detail.event.ended && detail.actions.canSubmitReport"
                type="button"
                class="inline-flex flex-1 items-center justify-center gap-1.5 rounded-lg bg-emerald-600 px-3 py-2 text-[13px] font-medium text-white transition-colors hover:bg-emerald-700"
                @click="emit('createReport')"
            >
                <ClipboardCheck class="h-4 w-4" />
                Buat Laporan Event
            </button>
            <button
                type="button"
                class="inline-flex flex-1 items-center justify-center gap-1.5 rounded-lg border px-3 py-2 text-[13px] font-medium transition-colors"
                :class="
                    detail.actions.canDelete
                        ? 'border-red-200 bg-red-50 text-red-700 hover:bg-red-100'
                        : 'cursor-not-allowed border-gray-200 bg-gray-100 text-gray-400'
                "
                :disabled="!detail.actions.canDelete"
                :title="
                    detail.actions.canDelete
                        ? 'Hapus proposal ini'
                        : (detail.actions.deleteBlockedReason ??
                          'Proposal tidak bisa dihapus.')
                "
                @click="emit('delete')"
            >
                <Trash2 class="h-4 w-4" />
                Hapus Proposal
            </button>
            <p
                v-if="detail.event.ended"
                class="w-full text-[11px] text-amber-700"
            >
                Event sudah selesai. Proposal tetap tersimpan, tetapi tidak bisa
                dikirim ke perusahaan baru.
                <template v-if="detail.actions.canSubmitReport">
                    Silakan buat laporan pertanggungjawaban event.
                </template>
                <template v-else-if="detail.report">
                    Laporan event sudah dikirim.
                </template>
                <template v-else>
                    Belum ada kolaborasi berjalan yang bisa dilaporkan.
                </template>
            </p>
            <p
                v-else-if="
                    detail.status === 'sent' || detail.status === 'waiting'
                "
                class="w-full text-[11px] text-gray-400"
            >
                Menunggu respons sponsor. Kamu masih bisa mengirim ke perusahaan
                lain sampai tanggal event selesai.
            </p>
            <p
                v-if="detail.status === 'approved'"
                class="w-full text-[11px] text-emerald-600"
            >
                Proposal telah disetujui.
            </p>
            <p
                v-if="detail.status === 'rejected'"
                class="w-full text-[11px] text-sm-red"
            >
                Proposal ditolak.
            </p>
            <p
                v-if="
                    !detail.actions.canDelete &&
                    detail.actions.deleteBlockedReason
                "
                class="w-full rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-[11px] leading-relaxed text-amber-800"
            >
                {{ detail.actions.deleteBlockedReason }}
            </p>
        </section>
    </div>
</template>
