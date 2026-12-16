<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import SponsorPagination from '@/components/recommendations/SponsorPagination.vue';
import PageHeader from '@/components/layout/PageHeader.vue';
import PageShell from '@/components/layout/PageShell.vue';

type Row = {
    id: number;
    type: string;
    status: string;
    version: number;
    submitted_at: string | null;
    user: {
        id: number;
        name: string;
        email: string;
        role_label: string | null;
        verification_status: string | null;
    } | null;
    documents_count: number;
};

const props = defineProps<{
    submissions: {
        data: Row[];
        links: Array<{ url: string | null; label: string; active: boolean }>;
        current_page: number;
        last_page: number;
        total: number;
        from: number | null;
        to: number | null;
    };
    filters: { status: string };
}>();

const statusTabs = [
    { key: 'pending', label: 'Menunggu' },
    { key: 'revision', label: 'Perlu revisi' },
    { key: 'approved', label: 'Disetujui' },
    { key: 'rejected', label: 'Ditolak' },
    { key: 'all', label: 'Semua' },
];

const typeLabels: Record<string, string> = {
    initial: 'Verifikasi Awal',
    change: 'Perubahan Data',
};

const statusLabels: Record<string, string> = {
    pending: 'Menunggu',
    revision: 'Perlu Revisi',
    approved: 'Disetujui',
    rejected: 'Ditolak',
};

const statusClasses: Record<string, string> = {
    pending: 'bg-amber-50 text-amber-700',
    revision: 'bg-blue-50 text-blue-700',
    approved: 'bg-emerald-50 text-emerald-700',
    rejected: 'bg-red-50 text-sm-red',
};

function formatDate(value: string | null): string {
    if (!value) {
        return '—';
    }

    return new Intl.DateTimeFormat('id-ID', {
        dateStyle: 'medium',
        timeStyle: 'short',
    }).format(new Date(value));
}

function filterStatus(status: string) {
    router.get(
        '/admin/verifications',
        { status },
        { preserveState: true, replace: true },
    );
}

function changePage(page: number) {
    router.get(
        '/admin/verifications',
        { status: props.filters.status, page },
        { preserveState: true, preserveScroll: true },
    );
}
</script>

<template>
    <Head title="Verifikasi Akun" />

    <PageShell>
        <PageHeader
            title="Antrean Verifikasi"
            description="Tinjau pengajuan verifikasi dan perubahan data akun EO maupun perusahaan."
        />

        <div class="mt-6 flex flex-wrap gap-2">
            <button
                v-for="tab in statusTabs"
                :key="tab.key"
                type="button"
                class="inline-flex items-center gap-2 rounded-full border px-4 py-2 text-xs font-semibold transition-colors"
                :class="
                    props.filters.status === tab.key
                        ? 'border-sm-red bg-sm-red text-white'
                        : 'border-gray-200 bg-white text-sm-navy hover:border-gray-300'
                "
                @click="filterStatus(tab.key)"
            >
                {{ tab.label }}
            </button>
        </div>

        <div
            class="mt-5 overflow-x-auto rounded-2xl border border-gray-200 bg-white shadow-sm"
        >
            <table class="w-full min-w-[680px] text-left text-sm">
                <thead
                    class="border-b border-gray-100 text-xs tracking-wide text-sm-card/60 uppercase"
                >
                    <tr>
                        <th class="px-4 py-3">User</th>
                        <th class="px-4 py-3">Tipe</th>
                        <th class="px-4 py-3">Status</th>
                        <th class="px-4 py-3">Versi</th>
                        <th class="px-4 py-3">Dokumen</th>
                        <th class="px-4 py-3">Diajukan</th>
                        <th class="px-4 py-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    <tr
                        v-for="row in props.submissions.data"
                        :key="row.id"
                        class="transition-colors hover:bg-gray-50"
                    >
                        <td class="px-4 py-3">
                            <div class="font-medium text-sm-navy">
                                {{ row.user?.name }}
                            </div>
                            <div class="text-xs text-sm-card/60">
                                {{ row.user?.email }} ·
                                {{ row.user?.role_label }}
                            </div>
                        </td>
                        <td class="px-4 py-3 text-sm-card/80">
                            <span
                                class="inline-flex rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-semibold text-sm-navy"
                            >
                                {{ typeLabels[row.type] ?? row.type }}
                            </span>
                        </td>
                        <td class="px-4 py-3">
                            <span
                                class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold"
                                :class="
                                    statusClasses[row.status] ??
                                    'bg-gray-100 text-sm-card/70'
                                "
                            >
                                {{ statusLabels[row.status] ?? row.status }}
                            </span>
                        </td>
                        <td class="px-4 py-3 text-sm-card/80">
                            v{{ row.version }}
                        </td>
                        <td class="px-4 py-3 text-sm-card/80">
                            {{ row.documents_count }}
                        </td>
                        <td class="px-4 py-3 text-sm-card/80">
                            {{ formatDate(row.submitted_at) }}
                        </td>
                        <td class="px-4 py-3 text-right">
                            <Link
                                :href="`/admin/verifications/${row.id}`"
                                class="font-semibold text-sm-red hover:underline"
                                >Detail</Link
                            >
                        </td>
                    </tr>
                    <tr v-if="props.submissions.data.length === 0">
                        <td
                            colspan="7"
                            class="px-4 py-8 text-center text-sm text-sm-card/60"
                        >
                            Tidak ada pengajuan.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <SponsorPagination
            :current-page="props.submissions.current_page"
            :last-page="props.submissions.last_page"
            :total="props.submissions.total"
            :from="props.submissions.from"
            :to="props.submissions.to"
            entity-label="pengajuan"
            @change="changePage"
        />
    </PageShell>
</template>
