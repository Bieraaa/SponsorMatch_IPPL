<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import PageHeader from '@/components/layout/PageHeader.vue';
import PageShell from '@/components/layout/PageShell.vue';

type Party = {
    id: number;
    name: string;
    email: string;
    role: string | null;
    role_label: string | null;
    account_status: string | null;
    account_status_label?: string | null;
    is_admin?: boolean;
    is_self?: boolean;
};

type Evidence = {
    id: number;
    original_name: string;
    mime_type: string;
    file_size: number;
    url: string;
};

type History = {
    id: number;
    from_status: string | null;
    to_status: string;
    note: string | null;
    actor: string | null;
    created_at: string | null;
};

type Sanction = {
    id: number;
    type: string;
    type_label: string;
    reason_public: string;
    internal_note: string | null;
    starts_at: string | null;
    ends_at: string | null;
    lifted_at: string | null;
    in_force: boolean;
};

const props = defineProps<{
    report: {
        id: number;
        category: string;
        chronology: string;
        status: string;
        status_label: string;
        context: Record<string, unknown> | null;
        closure_note: string | null;
        migrated_from_legacy: boolean;
        created_at: string | null;
        updated_at: string | null;
        closed_by: string | null;
        reporter: Party | null;
        reported: Party | null;
        evidences: Evidence[];
        histories: History[];
    };
    sanctions: {
        count: number;
        in_force: number;
        items: Sanction[];
    };
    reporter_stats: {
        total_reports: number;
        open_reports: number;
        closed_reports: number;
        last_report_at: string | null;
    } | null;
    ban_confirmation_name: string | null;
    sanction_type_labels: Record<string, string>;
}>();

const isClosed = computed(
    () =>
        props.report.status === 'resolved' ||
        props.report.status === 'rejected',
);

const canActOnTarget = computed(
    () =>
        props.report.reported !== null &&
        !props.report.reported.is_admin &&
        !props.report.reported.is_self,
);

const underReviewForm = useForm({});
const closeForm = useForm({ note: '' });
const warnForm = useForm({ reason_public: '', internal_note: '' });
const suspendForm = useForm({
    reason_public: '',
    internal_note: '',
    ends_at: '',
});
const banForm = useForm({
    reason_public: '',
    internal_note: '',
    confirm_name: '',
});
const liftForm = useForm({ reason: '' });
const reopenForm = useForm({ note: '' });

function markUnderReview(): void {
    underReviewForm.post(`/admin/reports/${props.report.id}/under-review`, {
        preserveScroll: true,
    });
}

function closeNoAction(): void {
    closeForm.post(`/admin/reports/${props.report.id}/close`, {
        preserveScroll: true,
    });
}

function warn(): void {
    warnForm.post(`/admin/reports/${props.report.id}/warn`, {
        preserveScroll: true,
    });
}

function suspend(): void {
    suspendForm.post(`/admin/reports/${props.report.id}/suspend`, {
        preserveScroll: true,
    });
}

function ban(): void {
    banForm.post(`/admin/reports/${props.report.id}/ban`, {
        preserveScroll: true,
    });
}

function liftSanction(): void {
    liftForm.post(`/admin/reports/${props.report.id}/lift`, {
        preserveScroll: true,
    });
}

function reopen(): void {
    reopenForm.post(`/admin/reports/${props.report.id}/reopen`, {
        preserveScroll: true,
    });
}

function formatDate(value: string | null): string {
    if (!value) {
        return '—';
    }

    return new Intl.DateTimeFormat('id-ID', {
        dateStyle: 'medium',
        timeStyle: 'short',
    }).format(new Date(value));
}

function formatSize(bytes: number): string {
    if (bytes >= 1024 * 1024) {
        return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
    }

    return `${Math.max(1, Math.round(bytes / 1024))} KB`;
}

function statusTone(status: string): string {
    switch (status) {
        case 'submitted':
            return 'bg-amber-100 text-amber-800';
        case 'under_review':
            return 'bg-blue-100 text-blue-800';
        case 'resolved':
            return 'bg-emerald-100 text-emerald-800';
        case 'rejected':
            return 'bg-gray-200 text-gray-700';
        default:
            return 'bg-gray-100 text-gray-700';
    }
}
</script>

<template>
    <Head :title="`Laporan #${props.report.id}`" />

    <PageShell>
        <div class="space-y-4">
            <PageHeader
                :title="`Detail Laporan #${props.report.id}`"
                :description="`Kategori: ${props.report.category}`"
            >
                <template #actions>
                    <Link
                        href="/admin/reports"
                        class="inline-flex h-10 items-center justify-center rounded-lg border border-gray-200 bg-white px-4 text-xs font-semibold text-sm-navy transition-colors hover:bg-gray-50"
                    >
                        Kembali
                    </Link>
                </template>
            </PageHeader>

            <div
                class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
            >
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <span
                        class="inline-flex rounded-full px-3 py-1 text-xs font-semibold"
                        :class="statusTone(props.report.status)"
                    >
                        {{ props.report.status_label }}
                    </span>
                    <span
                        v-if="props.report.migrated_from_legacy"
                        class="inline-flex rounded-full bg-gray-100 px-3 py-1 text-xs font-semibold text-gray-600"
                        >Disalin dari laporan lama</span
                    >
                </div>

                <div class="mt-4 grid gap-3 text-sm sm:grid-cols-2">
                    <div>
                        <span class="text-sm-card/60">Pelapor:</span>
                        <span class="font-medium">{{
                            props.report.reporter?.name ?? 'Akun tidak tersedia'
                        }}</span>
                        <span class="block text-xs text-sm-card/60">
                            {{ props.report.reporter?.email }} ·
                            {{ props.report.reporter?.role_label }}
                        </span>
                    </div>
                    <div>
                        <span class="text-sm-card/60">Terlapor:</span>
                        <span class="font-medium">{{
                            props.report.reported?.name ?? 'Akun tidak tersedia'
                        }}</span>
                        <span class="block text-xs text-sm-card/60">
                            {{ props.report.reported?.email }} ·
                            {{ props.report.reported?.role_label }} ·
                            {{ props.report.reported?.account_status_label }}
                        </span>
                    </div>
                    <div>
                        <span class="text-sm-card/60">Dikirim:</span>
                        <span class="font-medium">{{
                            formatDate(props.report.created_at)
                        }}</span>
                    </div>
                    <div>
                        <span class="text-sm-card/60"
                            >Terakhir diperbarui:</span
                        >
                        <span class="font-medium">{{
                            formatDate(props.report.updated_at)
                        }}</span>
                    </div>
                    <div v-if="props.report.closed_by">
                        <span class="text-sm-card/60">Ditutup oleh:</span>
                        <span class="font-medium">{{
                            props.report.closed_by
                        }}</span>
                    </div>
                </div>

                <div
                    v-if="props.report.closure_note"
                    class="mt-4 rounded-lg bg-[#F7F8FA] p-3 text-sm text-sm-card/80"
                >
                    <p class="text-xs font-semibold text-sm-card/60 uppercase">
                        Catatan internal penutupan
                    </p>
                    <p class="mt-1 whitespace-pre-line">
                        {{ props.report.closure_note }}
                    </p>
                </div>
            </div>

            <div
                class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
            >
                <h2 class="font-semibold text-sm-navy">Kronologi</h2>
                <p class="mt-3 text-sm whitespace-pre-line text-sm-card/80">
                    {{ props.report.chronology }}
                </p>
            </div>

            <div
                class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
            >
                <h2 class="font-semibold text-sm-navy">Bukti</h2>
                <div
                    v-if="props.report.evidences.length"
                    class="mt-3 space-y-2"
                >
                    <a
                        v-for="evidence in props.report.evidences"
                        :key="evidence.id"
                        :href="evidence.url"
                        class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-gray-200 px-3 py-2 text-sm hover:bg-gray-50"
                    >
                        <span class="font-medium text-sm-navy">
                            {{ evidence.original_name }}
                        </span>
                        <span class="text-xs text-sm-card/60">
                            {{ evidence.mime_type }} ·
                            {{ formatSize(evidence.file_size) }}
                        </span>
                    </a>
                </div>
                <p v-else class="mt-3 text-sm text-sm-card/60">
                    Pelapor tidak melampirkan bukti.
                </p>
            </div>

            <div
                class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
            >
                <h2 class="font-semibold text-sm-navy">
                    Riwayat Sanksi Terlapor
                </h2>
                <p class="mt-1 text-xs text-sm-card/60">
                    {{ props.sanctions.count }} catatan ·
                    {{ props.sanctions.in_force }} masih berlaku
                </p>
                <div v-if="props.sanctions.items.length" class="mt-3 space-y-2">
                    <div
                        v-for="sanction in props.sanctions.items"
                        :key="sanction.id"
                        class="rounded-lg bg-[#F7F8FA] px-3 py-2 text-sm"
                    >
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-semibold text-sm-navy">{{
                                sanction.type_label
                            }}</span>
                            <span
                                class="rounded-full px-2 py-0.5 text-[10px] font-semibold"
                                :class="
                                    sanction.in_force
                                        ? 'bg-red-100 text-red-700'
                                        : 'bg-gray-200 text-gray-600'
                                "
                            >
                                {{
                                    sanction.in_force
                                        ? 'Berlaku'
                                        : 'Tidak berlaku'
                                }}
                            </span>
                        </div>
                        <p class="mt-1 text-sm-card/80">
                            {{ sanction.reason_public }}
                        </p>
                        <p class="text-xs text-sm-card/60">
                            Mulai {{ formatDate(sanction.starts_at) }}
                            <template v-if="sanction.ends_at">
                                · Berakhir {{ formatDate(sanction.ends_at) }}
                            </template>
                            <template v-if="sanction.lifted_at">
                                · Dicabut {{ formatDate(sanction.lifted_at) }}
                            </template>
                        </p>
                    </div>
                </div>
                <p v-else class="mt-3 text-sm text-sm-card/60">
                    Belum ada sanksi untuk akun ini.
                </p>
            </div>

            <div
                v-if="props.reporter_stats"
                class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
            >
                <h2 class="font-semibold text-sm-navy">Riwayat Pelapor</h2>
                <div class="mt-3 grid gap-3 text-sm sm:grid-cols-3">
                    <div>
                        <span class="text-sm-card/60">Total laporan:</span>
                        <span class="font-medium">{{
                            props.reporter_stats.total_reports
                        }}</span>
                    </div>
                    <div>
                        <span class="text-sm-card/60">Masih terbuka:</span>
                        <span class="font-medium">{{
                            props.reporter_stats.open_reports
                        }}</span>
                    </div>
                    <div>
                        <span class="text-sm-card/60">Sudah ditutup:</span>
                        <span class="font-medium">{{
                            props.reporter_stats.closed_reports
                        }}</span>
                    </div>
                </div>
            </div>

            <div
                class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
            >
                <h2 class="font-semibold text-sm-navy">Tindak Lanjut Admin</h2>

                <div
                    v-if="!canActOnTarget"
                    class="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800"
                >
                    Akun terlapor tidak dapat ditindaklanjuti dari halaman ini
                    (admin, diri sendiri, atau akun sudah tidak tersedia).
                </div>

                <div v-else class="mt-4 space-y-6">
                    <div class="flex flex-wrap gap-2">
                        <button
                            v-if="props.report.status === 'submitted'"
                            type="button"
                            class="h-10 rounded-lg bg-blue-600 px-4 text-xs font-semibold text-white disabled:opacity-60"
                            :disabled="underReviewForm.processing"
                            @click="markUnderReview"
                        >
                            Tandai Sedang Diperiksa
                        </button>
                        <button
                            v-if="isClosed"
                            type="button"
                            class="h-10 rounded-lg bg-slate-700 px-4 text-xs font-semibold text-white disabled:opacity-60"
                            :disabled="reopenForm.processing"
                            @click="reopen"
                        >
                            Buka Kembali
                        </button>
                        <button
                            v-if="!isClosed"
                            type="button"
                            class="h-10 rounded-lg bg-gray-600 px-4 text-xs font-semibold text-white disabled:opacity-60"
                            :disabled="closeForm.processing"
                            @click="closeNoAction"
                        >
                            Tutup Tanpa Tindakan
                        </button>
                    </div>

                    <div class="rounded-xl border border-gray-200 p-4">
                        <h3 class="font-semibold text-sm-navy">Peringatan</h3>
                        <p class="mt-1 text-xs text-sm-card/60">
                            Catatan peringatan tidak mengubah akses akun.
                        </p>
                        <label class="mt-3 block text-xs text-sm-card/70"
                            >Alasan publik (dilihat akun)</label
                        >
                        <textarea
                            v-model="warnForm.reason_public"
                            rows="2"
                            class="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
                        ></textarea>
                        <p
                            v-if="warnForm.errors.reason_public"
                            class="mt-1 text-xs text-sm-red"
                        >
                            {{ warnForm.errors.reason_public }}
                        </p>
                        <label class="mt-2 block text-xs text-sm-card/70"
                            >Catatan internal (opsional)</label
                        >
                        <textarea
                            v-model="warnForm.internal_note"
                            rows="2"
                            class="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
                        ></textarea>
                        <button
                            type="button"
                            class="mt-3 h-10 rounded-lg bg-amber-500 px-4 text-xs font-semibold text-white disabled:opacity-60"
                            :disabled="warnForm.processing"
                            @click="warn"
                        >
                            Kirim Peringatan
                        </button>
                    </div>

                    <div class="rounded-xl border border-gray-200 p-4">
                        <h3 class="font-semibold text-sm-navy">
                            Penangguhan Sementara
                        </h3>
                        <label class="mt-3 block text-xs text-sm-card/70"
                            >Alasan publik (dilihat akun)</label
                        >
                        <textarea
                            v-model="suspendForm.reason_public"
                            rows="2"
                            class="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
                        ></textarea>
                        <p
                            v-if="suspendForm.errors.reason_public"
                            class="mt-1 text-xs text-sm-red"
                        >
                            {{ suspendForm.errors.reason_public }}
                        </p>
                        <label class="mt-2 block text-xs text-sm-card/70"
                            >Berakhir pada</label
                        >
                        <input
                            v-model="suspendForm.ends_at"
                            type="datetime-local"
                            class="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
                        />
                        <p
                            v-if="suspendForm.errors.ends_at"
                            class="mt-1 text-xs text-sm-red"
                        >
                            {{ suspendForm.errors.ends_at }}
                        </p>
                        <label class="mt-2 block text-xs text-sm-card/70"
                            >Catatan internal (opsional)</label
                        >
                        <textarea
                            v-model="suspendForm.internal_note"
                            rows="2"
                            class="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
                        ></textarea>
                        <button
                            type="button"
                            class="mt-3 h-10 rounded-lg bg-orange-500 px-4 text-xs font-semibold text-white disabled:opacity-60"
                            :disabled="suspendForm.processing"
                            @click="suspend"
                        >
                            Tangguhkan Akun
                        </button>
                    </div>

                    <div
                        class="rounded-xl border border-red-200 bg-red-50/40 p-4"
                    >
                        <h3 class="font-semibold text-sm-navy">
                            Blokir Permanen
                        </h3>
                        <p class="mt-1 text-xs text-sm-card/60">
                            Ketik nama akun persis untuk konfirmasi dua langkah.
                        </p>
                        <label class="mt-3 block text-xs text-sm-card/70"
                            >Alasan publik (dilihat akun)</label
                        >
                        <textarea
                            v-model="banForm.reason_public"
                            rows="2"
                            class="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
                        ></textarea>
                        <p
                            v-if="banForm.errors.reason_public"
                            class="mt-1 text-xs text-sm-red"
                        >
                            {{ banForm.errors.reason_public }}
                        </p>
                        <label class="mt-2 block text-xs text-sm-card/70"
                            >Catatan internal (opsional)</label
                        >
                        <textarea
                            v-model="banForm.internal_note"
                            rows="2"
                            class="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
                        ></textarea>
                        <label class="mt-2 block text-xs text-sm-card/70">
                            Ketik nama akun:
                            <span class="font-semibold text-sm-navy">{{
                                props.ban_confirmation_name
                            }}</span>
                        </label>
                        <input
                            v-model="banForm.confirm_name"
                            type="text"
                            class="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
                        />
                        <p
                            v-if="banForm.errors.confirm_name"
                            class="mt-1 text-xs text-sm-red"
                        >
                            {{ banForm.errors.confirm_name }}
                        </p>
                        <button
                            type="button"
                            class="mt-3 h-10 rounded-lg bg-sm-red px-4 text-xs font-semibold text-white disabled:opacity-60"
                            :disabled="banForm.processing"
                            @click="ban"
                        >
                            Blokir Permanen
                        </button>
                    </div>

                    <div
                        v-if="props.sanctions.in_force > 0"
                        class="rounded-xl border border-emerald-200 bg-emerald-50/40 p-4"
                    >
                        <h3 class="font-semibold text-sm-navy">Cabut Sanksi</h3>
                        <p class="mt-1 text-xs text-sm-card/60">
                            Akun aktif kembali setelah sanksi suspensi/blokir
                            dicabut.
                        </p>
                        <label class="mt-3 block text-xs text-sm-card/70"
                            >Alasan pencabutan</label
                        >
                        <textarea
                            v-model="liftForm.reason"
                            rows="2"
                            class="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
                        ></textarea>
                        <p
                            v-if="liftForm.errors.reason"
                            class="mt-1 text-xs text-sm-red"
                        >
                            {{ liftForm.errors.reason }}
                        </p>
                        <button
                            type="button"
                            class="mt-3 h-10 rounded-lg bg-emerald-600 px-4 text-xs font-semibold text-white disabled:opacity-60"
                            :disabled="liftForm.processing"
                            @click="liftSanction"
                        >
                            Cabut Sanksi
                        </button>
                    </div>

                    <div
                        v-if="isClosed"
                        class="rounded-xl border border-gray-200 p-4"
                    >
                        <h3 class="font-semibold text-sm-navy">
                            Catatan Pembukaan Kembali
                        </h3>
                        <textarea
                            v-model="reopenForm.note"
                            rows="2"
                            class="mt-2 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
                        ></textarea>
                        <p
                            v-if="reopenForm.errors.note"
                            class="mt-1 text-xs text-sm-red"
                        >
                            {{ reopenForm.errors.note }}
                        </p>
                    </div>

                    <div
                        v-if="!isClosed"
                        class="rounded-xl border border-gray-200 p-4"
                    >
                        <h3 class="font-semibold text-sm-navy">
                            Catatan Penutupan Tanpa Tindakan
                        </h3>
                        <textarea
                            v-model="closeForm.note"
                            rows="2"
                            class="mt-2 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
                        ></textarea>
                        <p
                            v-if="closeForm.errors.note"
                            class="mt-1 text-xs text-sm-red"
                        >
                            {{ closeForm.errors.note }}
                        </p>
                    </div>
                </div>
            </div>

            <div
                class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
            >
                <h2 class="font-semibold text-sm-navy">Riwayat Laporan</h2>
                <div class="mt-3 space-y-2">
                    <div
                        v-for="history in props.report.histories"
                        :key="history.id"
                        class="rounded-lg bg-[#F7F8FA] px-3 py-2 text-sm"
                    >
                        <p class="font-medium text-sm-navy">
                            {{ history.from_status || '—' }} →
                            {{ history.to_status }}
                        </p>
                        <p class="text-xs text-sm-card/60">
                            {{ formatDate(history.created_at) }} ·
                            {{ history.actor || 'Sistem' }}
                        </p>
                        <p v-if="history.note" class="mt-1 text-sm-card/75">
                            {{ history.note }}
                        </p>
                    </div>
                    <p
                        v-if="props.report.histories.length === 0"
                        class="text-sm text-sm-card/60"
                    >
                        Belum ada riwayat.
                    </p>
                </div>
            </div>
        </div>
    </PageShell>
</template>
