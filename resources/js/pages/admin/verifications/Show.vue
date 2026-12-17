<script setup lang="ts">
import axios from 'axios';
import { toast } from 'vue-sonner';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Download, ExternalLink, Eye } from '@lucide/vue';
import { computed, ref } from 'vue';
import PageHeader from '@/components/layout/PageHeader.vue';
import PageShell from '@/components/layout/PageShell.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

type Doc = {
    id: number;
    document_type: string;
    original_name: string | null;
    mime_type: string | null;
    file_size: number | null;
    version: number;
    review_status: string;
    review_note: string | null;
};
type NumberRow = {
    id: number;
    type: string;
    masked: string;
    verified_at: string | null;
};

type HistoryRow = {
    id: number;
    from_status: string | null;
    to_status: string;
    note: string | null;
    created_at: string | null;
    actor: { id: number; name: string } | null;
};

const props = defineProps<{
    submission: {
        id: number;
        type: string;
        status: string;
        version: number;
        submitted_at: string | null;
        reviewed_at: string | null;
        review_note: string | null;
        rejection_reason: string | null;
        user: {
            id: number;
            name: string;
            email: string;
            role_label: string | null;
            verification_status: string | null;
            verification_status_label: string | null;
            account_status: string | null;
            company_name: string | null;
            eo_name: string | null;
        };
        documents: Doc[];
        identity_numbers: NumberRow[];
    };
    identity_flags: Record<
        string,
        { duplicate: boolean; banned_match: boolean }
    >;
    histories: HistoryRow[];
}>();

const revealed = ref<Record<string, string>>({});
const previewDoc = ref<Doc | null>(null);
const previewOpen = ref(false);

const documentTypeLabels: Record<string, string> = {
    ktp: 'KTP Penanggung Jawab',
    nib_document: 'Dokumen NIB',
    npwp_document: 'Dokumen NPWP',
    legalitas: 'Akta / Legalitas Badan Usaha',
    company_document: 'Dokumen Perusahaan Pendukung',
    surat_kuasa: 'Surat Kuasa',
    assignment_letter: 'Surat Tugas / SK',
};

function documentInlineUrl(docId: number): string {
    return `/admin/verifications/${props.submission.id}/documents/${docId}`;
}

function documentDownloadUrl(docId: number): string {
    return `/admin/verifications/${props.submission.id}/documents/${docId}?download=1`;
}

function isImageMime(mime: string | null): boolean {
    return Boolean(mime && mime.toLowerCase().startsWith('image/'));
}

function isPdfMime(mime: string | null): boolean {
    return Boolean(mime && mime.toLowerCase() === 'application/pdf');
}

const previewUrl = computed(() =>
    previewDoc.value ? documentInlineUrl(previewDoc.value.id) : '',
);

function openPreview(doc: Doc): void {
    previewDoc.value = doc;
    previewOpen.value = true;
}

function closePreview(open: boolean): void {
    previewOpen.value = open;
    if (!open) {
        previewDoc.value = null;
    }
}
const docStatuses = ref<Record<string, string>>(
    Object.fromEntries(
        props.submission.documents.map((d) => [
            String(d.id),
            d.review_status || 'pending',
        ]),
    ),
);
const docNotes = ref<Record<string, string>>(
    Object.fromEntries(
        props.submission.documents.map((d) => [
            String(d.id),
            d.review_note ?? '',
        ]),
    ),
);
const form = useForm({
    decision: 'approve',
    note: '',
    document_statuses: docStatuses.value as Record<string, string>,
    document_notes: docNotes.value as Record<string, string>,
});

const revisionDocCount = computed(
    () =>
        props.submission.documents.filter(
            (doc) => docStatuses.value[String(doc.id)] === 'revision',
        ).length,
);

async function reveal(type: string) {
    try {
        const { data } = await axios.post<{ type: string; value: string }>(
            `/admin/verifications/${props.submission.id}/reveal-number`,
            { type },
        );
        revealed.value[data.type] = data.value;
    } catch {
        toast.error(
            'Gagal membuka nomor identitas. Muat ulang halaman lalu coba lagi.',
        );
    }
}

function submitReview(decision: string) {
    form.decision = decision;
    form.document_statuses = docStatuses.value;
    form.document_notes = docNotes.value;
    form.post(`/admin/verifications/${props.submission.id}/review`, {
        preserveScroll: true,
    });
}
</script>

<template>
    <Head :title="`Verifikasi #${props.submission.id}`" />
    <PageShell>
        <div class="space-y-4">
            <PageHeader
                :title="`Detail Verifikasi #${props.submission.id}`"
                :description="`${props.submission.user.name} · ${props.submission.user.email} · ${props.submission.user.role_label}`"
            >
                <template #actions>
                    <Link
                        href="/admin/verifications"
                        class="inline-flex h-10 items-center justify-center rounded-lg border border-gray-200 bg-white px-4 text-xs font-semibold text-sm-navy transition-colors hover:bg-gray-50"
                    >
                        Kembali
                    </Link>
                </template>
            </PageHeader>

            <div
                class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
            >
                <div class="grid gap-3 text-sm sm:grid-cols-2">
                    <div>
                        <span class="text-sm-card/60">Tipe:</span>
                        <span class="font-medium">{{
                            props.submission.type
                        }}</span>
                    </div>
                    <div>
                        <span class="text-sm-card/60">Status submission:</span>
                        <span class="font-medium">{{
                            props.submission.status
                        }}</span>
                    </div>
                    <div>
                        <span class="text-sm-card/60">Status user:</span>
                        <span class="font-medium">{{
                            props.submission.user.verification_status_label
                        }}</span>
                    </div>
                    <div>
                        <span class="text-sm-card/60">Account:</span>
                        <span class="font-medium">{{
                            props.submission.user.account_status
                        }}</span>
                    </div>
                    <div>
                        <span class="text-sm-card/60">Perusahaan/EO:</span>
                        <span class="font-medium">{{
                            props.submission.user.company_name ||
                            props.submission.user.eo_name ||
                            '—'
                        }}</span>
                    </div>
                    <div>
                        <span class="text-sm-card/60">Diajukan:</span>
                        <span class="font-medium">{{
                            props.submission.submitted_at || '—'
                        }}</span>
                    </div>
                </div>
            </div>

            <div
                class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
            >
                <h2 class="font-semibold text-sm-navy">Nomor Identitas</h2>
                <div class="mt-3 space-y-2">
                    <div
                        v-for="n in props.submission.identity_numbers"
                        :key="n.id"
                        class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-[#F7F8FA] px-3 py-2 text-sm"
                    >
                        <div>
                            <span class="font-medium uppercase">{{
                                n.type
                            }}</span>
                            <span class="ml-2 text-sm-card/70">{{
                                revealed[n.type] || n.masked
                            }}</span>
                            <span
                                v-if="props.identity_flags[n.type]?.duplicate"
                                class="ml-2 rounded bg-amber-100 px-2 py-0.5 text-xs text-amber-800"
                                >Duplikat NIB/NPWP</span
                            >
                            <span
                                v-if="
                                    props.identity_flags[n.type]?.banned_match
                                "
                                class="ml-2 rounded bg-red-100 px-2 py-0.5 text-xs text-red-800"
                                >Cocok akun banned (admin)</span
                            >
                        </div>
                        <button
                            type="button"
                            class="text-sm font-semibold text-sm-red underline"
                            @click="reveal(n.type)"
                        >
                            Tampilkan nomor penuh
                        </button>
                    </div>
                    <p
                        v-if="props.submission.identity_numbers.length === 0"
                        class="text-sm text-sm-card/60"
                    >
                        Tidak ada nomor identitas.
                    </p>
                </div>
            </div>

            <div
                class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
            >
                <h2 class="font-semibold text-sm-navy">Dokumen</h2>
                <div class="mt-3 space-y-3">
                    <div
                        v-for="doc in props.submission.documents"
                        :key="doc.id"
                        class="rounded-lg border p-3 text-sm transition-colors"
                        :class="
                            docStatuses[String(doc.id)] === 'revision'
                                ? 'border-amber-400 bg-amber-50/70'
                                : 'border-gray-200 bg-white'
                        "
                    >
                        <div
                            class="flex flex-wrap items-center justify-between gap-2"
                        >
                            <div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <p class="font-medium text-sm-navy">
                                        {{
                                            documentTypeLabels[
                                                doc.document_type
                                            ] ?? doc.document_type
                                        }}
                                        <span class="text-xs text-sm-card/60"
                                            >v{{ doc.version }}</span
                                        >
                                    </p>
                                    <span
                                        v-if="
                                            docStatuses[String(doc.id)] ===
                                            'revision'
                                        "
                                        class="rounded-full border border-amber-300 bg-amber-100 px-2 py-0.5 text-[11px] font-semibold text-amber-800"
                                    >
                                        Perlu revisi
                                    </span>
                                    <span
                                        v-else-if="
                                            docStatuses[String(doc.id)] ===
                                            'approved'
                                        "
                                        class="rounded-full bg-emerald-100 px-2 py-0.5 text-[11px] font-semibold text-emerald-700"
                                    >
                                        Disetujui
                                    </span>
                                </div>
                                <p class="text-xs text-sm-card/60">
                                    {{ doc.original_name }} ·
                                    {{ doc.mime_type }}
                                </p>
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <button
                                    type="button"
                                    class="inline-flex h-8 items-center gap-1.5 rounded-lg bg-sm-navy px-3 text-xs font-semibold text-white transition-colors hover:bg-sm-card"
                                    @click="openPreview(doc)"
                                >
                                    <Eye class="size-3.5" aria-hidden="true" />
                                    Pratinjau
                                </button>
                                <a
                                    :href="documentInlineUrl(doc.id)"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex h-8 items-center gap-1.5 rounded-lg border border-gray-200 bg-white px-3 text-xs font-semibold text-sm-navy transition-colors hover:bg-gray-50"
                                >
                                    <ExternalLink
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />
                                    Tab Baru
                                </a>
                                <a
                                    :href="documentDownloadUrl(doc.id)"
                                    class="inline-flex h-8 items-center gap-1.5 rounded-lg border border-gray-200 bg-white px-3 text-xs font-semibold text-sm-card/80 transition-colors hover:bg-gray-50"
                                >
                                    <Download
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />
                                    Unduh
                                </a>
                            </div>
                        </div>
                        <div class="mt-2 grid gap-2 sm:grid-cols-2">
                            <div>
                                <label class="text-xs text-sm-card/60"
                                    >Status dokumen</label
                                >
                                <select
                                    v-model="docStatuses[String(doc.id)]"
                                    class="mt-1 w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm"
                                >
                                    <option value="pending">
                                        Menunggu tinjauan
                                    </option>
                                    <option value="approved">Disetujui</option>
                                    <option value="revision">
                                        Perlu revisi
                                    </option>
                                    <option value="rejected">Ditolak</option>
                                </select>
                            </div>
                            <div
                                v-if="
                                    docStatuses[String(doc.id)] ===
                                        'revision' ||
                                    docStatuses[String(doc.id)] === 'rejected'
                                "
                            >
                                <label class="text-xs text-amber-800"
                                    >Catatan khusus berkas (opsional)</label
                                >
                                <input
                                    v-model="docNotes[String(doc.id)]"
                                    type="text"
                                    maxlength="500"
                                    placeholder="Misal: Foto KTP buram, mohon unggah ulang yang jelas"
                                    class="mt-1 w-full rounded-lg border border-amber-300 bg-white px-3 py-2 text-sm"
                                />
                            </div>
                        </div>
                    </div>
                    <p
                        v-if="props.submission.documents.length === 0"
                        class="text-sm text-sm-card/60"
                    >
                        Tidak ada dokumen.
                    </p>
                </div>
            </div>

            <div
                class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
            >
                <h2 class="font-semibold text-sm-navy">Aksi Admin</h2>
                <label class="mt-3 block text-sm text-sm-card/70"
                    >Catatan / alasan</label
                >
                <textarea
                    v-model="form.note"
                    rows="3"
                    class="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
                ></textarea>
                <div class="mt-4 flex flex-wrap gap-2">
                    <button
                        type="button"
                        class="h-10 rounded-lg bg-emerald-600 px-4 text-xs font-semibold text-white"
                        :disabled="form.processing"
                        @click="submitReview('approve')"
                    >
                        Setujui
                    </button>
                    <button
                        type="button"
                        class="h-10 rounded-lg bg-amber-500 px-4 text-xs font-semibold text-white"
                        :disabled="form.processing"
                        @click="submitReview('revision')"
                    >
                        Minta Revisi
                    </button>
                    <button
                        type="button"
                        class="h-10 rounded-lg bg-red-600 px-4 text-xs font-semibold text-white"
                        :disabled="form.processing"
                        @click="submitReview('reject')"
                    >
                        Tolak
                    </button>
                    <button
                        type="button"
                        class="h-10 rounded-lg bg-slate-700 px-4 text-xs font-semibold text-white"
                        :disabled="form.processing"
                        @click="submitReview('reopen')"
                    >
                        Buka Kembali
                    </button>
                    <button
                        type="button"
                        class="h-10 rounded-lg bg-blue-600 px-4 text-xs font-semibold text-white"
                        :disabled="form.processing"
                        @click="submitReview('request_reverify')"
                    >
                        Minta Verifikasi Ulang
                    </button>
                </div>
                <p class="mt-2 text-xs text-sm-card/70">
                    Saat meminta revisi, tandai berkas yang bermasalah dengan
                    status <strong>Perlu revisi</strong>. Berkas lain yang tidak
                    ditandai revisi akan tetap tersimpan pada akun pengguna ({{
                        revisionDocCount
                    }}
                    berkas ditandai perlu revisi).
                </p>
                <p v-if="form.errors.decision" class="mt-2 text-sm text-sm-red">
                    {{ form.errors.decision }}
                </p>
                <p v-if="form.errors.note" class="mt-2 text-sm text-sm-red">
                    {{ form.errors.note }}
                </p>
            </div>

            <div
                class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
            >
                <h2 class="font-semibold text-sm-navy">Riwayat Keputusan</h2>
                <div class="mt-3 space-y-2">
                    <div
                        v-for="h in props.histories"
                        :key="h.id"
                        class="rounded-lg bg-[#F7F8FA] px-3 py-2 text-sm"
                    >
                        <p class="font-medium text-sm-navy">
                            {{ h.from_status || '—' }} → {{ h.to_status }}
                        </p>
                        <p class="text-xs text-sm-card/60">
                            {{ h.created_at || '—' }} ·
                            {{ h.actor?.name || 'Sistem' }}
                        </p>
                        <p v-if="h.note" class="mt-1 text-sm-card/75">
                            {{ h.note }}
                        </p>
                    </div>
                    <p
                        v-if="props.histories.length === 0"
                        class="text-sm text-sm-card/60"
                    >
                        Belum ada riwayat.
                    </p>
                </div>
            </div>
        </div>

        <Dialog :open="previewOpen" @update:open="closePreview">
            <DialogContent
                class="flex max-h-[90vh] w-[calc(100%-1.5rem)] flex-col overflow-hidden p-4 sm:max-w-4xl sm:p-6"
            >
                <DialogHeader>
                    <DialogTitle class="text-base font-semibold text-sm-navy">
                        {{
                            previewDoc
                                ? (documentTypeLabels[
                                      previewDoc.document_type
                                  ] ?? previewDoc.document_type)
                                : 'Pratinjau Dokumen'
                        }}
                    </DialogTitle>
                    <DialogDescription
                        v-if="previewDoc"
                        class="flex flex-wrap items-center justify-between gap-2 text-xs text-sm-card/70"
                    >
                        <span>
                            {{ previewDoc.original_name }} ·
                            {{ previewDoc.mime_type }}
                        </span>
                        <span class="flex items-center gap-3">
                            <a
                                :href="previewUrl"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="font-semibold text-sm-navy hover:underline"
                            >
                                Buka di tab baru
                            </a>
                            <a
                                :href="documentDownloadUrl(previewDoc.id)"
                                class="font-semibold text-sm-red hover:underline"
                            >
                                Unduh berkas
                            </a>
                        </span>
                    </DialogDescription>
                </DialogHeader>

                <div
                    v-if="previewDoc"
                    class="mt-2 flex-1 overflow-auto rounded-xl border border-gray-200 bg-gray-50"
                >
                    <img
                        v-if="isImageMime(previewDoc.mime_type)"
                        :src="previewUrl"
                        :alt="previewDoc.original_name || 'Pratinjau dokumen'"
                        class="mx-auto max-h-[72vh] w-auto object-contain p-2"
                    />
                    <iframe
                        v-else-if="isPdfMime(previewDoc.mime_type)"
                        :src="previewUrl"
                        :title="previewDoc.original_name || 'Pratinjau PDF'"
                        class="h-[72vh] w-full border-0"
                    />
                    <div v-else class="p-6 text-center text-sm text-sm-card/75">
                        Format berkas ini tidak dapat dipratinjau langsung di
                        browser.
                        <a
                            :href="documentDownloadUrl(previewDoc.id)"
                            class="ml-1 font-semibold text-sm-red underline"
                        >
                            Unduh berkas
                        </a>
                    </div>
                </div>
            </DialogContent>
        </Dialog>
    </PageShell>
</template>
