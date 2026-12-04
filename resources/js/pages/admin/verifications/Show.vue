<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import PageHeader from '@/components/layout/PageHeader.vue';
import PageShell from '@/components/layout/PageShell.vue';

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
const docStatuses = ref<Record<string, string>>(
    Object.fromEntries(
        props.submission.documents.map((d) => [
            String(d.id),
            d.review_status || 'pending',
        ]),
    ),
);
const form = useForm({
    decision: 'approve',
    note: '',
    document_statuses: docStatuses.value as Record<string, string>,
});

async function reveal(type: string) {
    const token =
        document
            .querySelector('meta[name="csrf-token"]')
            ?.getAttribute('content') || '';
    const res = await fetch(
        `/admin/verifications/${props.submission.id}/reveal-number`,
        {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': token,
                Accept: 'application/json',
            },
            body: JSON.stringify({ type }),
        },
    );
    if (res.ok) {
        const data = await res.json();
        revealed.value[data.type] = data.value;
    }
}

function submitReview(decision: string) {
    form.decision = decision;
    form.document_statuses = docStatuses.value;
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
                        class="rounded-lg border border-gray-200 p-3 text-sm"
                    >
                        <div
                            class="flex flex-wrap items-center justify-between gap-2"
                        >
                            <div>
                                <p class="font-medium text-sm-navy">
                                    {{ doc.document_type }}
                                    <span class="text-xs text-sm-card/60"
                                        >v{{ doc.version }}</span
                                    >
                                </p>
                                <p class="text-xs text-sm-card/60">
                                    {{ doc.original_name }} ·
                                    {{ doc.mime_type }}
                                </p>
                            </div>
                            <a
                                :href="`/admin/verifications/${props.submission.id}/documents/${doc.id}`"
                                class="font-semibold text-sm-red underline"
                                target="_blank"
                                >Buka dokumen</a
                            >
                        </div>
                        <div class="mt-2">
                            <label class="text-xs text-sm-card/60"
                                >Status dokumen</label
                            >
                            <select
                                v-model="docStatuses[String(doc.id)]"
                                class="mt-1 w-full rounded-lg border border-gray-200 px-3 py-2 text-sm"
                            >
                                <option value="pending">pending</option>
                                <option value="approved">approved</option>
                                <option value="revision">revision</option>
                                <option value="rejected">rejected</option>
                            </select>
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
                <p v-if="form.errors.decision" class="mt-2 text-sm text-sm-red">
                    {{ form.errors.decision }}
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
    </PageShell>
</template>
