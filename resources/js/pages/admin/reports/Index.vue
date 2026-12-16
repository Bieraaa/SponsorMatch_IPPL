<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import PageHeader from '@/components/layout/PageHeader.vue';
import PageShell from '@/components/layout/PageShell.vue';
import SponsorPagination from '@/components/recommendations/SponsorPagination.vue';

type Row = {
    id: number;
    category: string;
    status: string;
    status_label: string;
    reporter_name: string;
    reported_name: string;
    migrated_from_legacy: boolean;
    created_at: string | null;
    updated_at: string | null;
};

type StatusOption = {
    value: string;
    label: string;
};

const props = defineProps<{
    reports: {
        data: Row[];
        links: Array<{ url: string | null; label: string; active: boolean }>;
        current_page: number;
        last_page: number;
        total: number;
        from: number | null;
        to: number | null;
    };
    filters: { status: string; q: string };
    statuses: StatusOption[];
}>();

const search = ref(props.filters.q);

const tabs: StatusOption[] = [
    { value: 'all', label: 'Semua' },
    ...props.statuses,
];

function filterStatus(status: string): void {
    router.get(
        '/admin/reports',
        { status, q: search.value || undefined },
        { preserveState: true, replace: true },
    );
}

function submitSearch(): void {
    router.get(
        '/admin/reports',
        { status: props.filters.status, q: search.value || undefined },
        { preserveState: true, replace: true },
    );
}

function changePage(page: number): void {
    router.get(
        '/admin/reports',
        {
            status: props.filters.status,
            q: props.filters.q || undefined,
            page,
        },
        { preserveState: true, preserveScroll: true },
    );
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
    <Head title="Laporan Akun" />

    <PageShell>
        <PageHeader
            title="Antrean Laporan Akun"
            description="Tinjau laporan akun, periksa bukti, lalu beri tindakan atau tutup laporan. Semua tindakan tercatat untuk audit."
        />

        <div class="mt-6 flex flex-wrap gap-2">
            <button
                v-for="tab in tabs"
                :key="tab.value"
                type="button"
                class="inline-flex items-center gap-2 rounded-full border px-4 py-2 text-xs font-semibold transition-colors"
                :class="
                    props.filters.status === tab.value
                        ? 'border-sm-red bg-sm-red text-white'
                        : 'border-gray-200 bg-white text-sm-navy hover:border-gray-300'
                "
                @click="filterStatus(tab.value)"
            >
                {{ tab.label }}
            </button>
        </div>

        <form
            class="mt-4 flex w-full max-w-lg items-center gap-2"
            @submit.prevent="submitSearch"
        >
            <input
                v-model="search"
                type="search"
                placeholder="Cari nama atau email pelapor/terlapor"
                class="h-10 min-w-0 flex-1 rounded-lg border border-gray-200 bg-white px-3 text-sm outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
            />
            <button
                type="submit"
                class="inline-flex h-10 shrink-0 items-center justify-center rounded-lg bg-sm-navy px-4 text-xs font-semibold text-white hover:bg-sm-navy/90"
            >
                Cari
            </button>
        </form>

        <div
            class="mt-5 overflow-x-auto rounded-2xl border border-gray-200 bg-white shadow-sm"
        >
            <table class="w-full min-w-[640px] text-left text-sm">
                <thead
                    class="border-b border-gray-100 text-xs tracking-wide text-sm-card/60 uppercase"
                >
                    <tr>
                        <th class="px-4 py-3">Terlapor</th>
                        <th class="px-4 py-3">Pelapor</th>
                        <th class="px-4 py-3">Kategori</th>
                        <th class="px-4 py-3">Status</th>
                        <th class="px-4 py-3">Dikirim</th>
                        <th class="px-4 py-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    <tr
                        v-for="row in props.reports.data"
                        :key="row.id"
                        class="transition-colors hover:bg-gray-50"
                    >
                        <td class="px-4 py-3 font-medium text-sm-navy">
                            {{ row.reported_name }}
                        </td>
                        <td class="px-4 py-3 text-sm-card/80">
                            {{ row.reporter_name }}
                        </td>
                        <td class="max-w-xs px-4 py-3 text-sm-card/80">
                            {{ row.category }}
                        </td>
                        <td class="px-4 py-3">
                            <span
                                class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold"
                                :class="statusTone(row.status)"
                            >
                                {{ row.status_label }}
                            </span>
                            <span
                                v-if="row.migrated_from_legacy"
                                class="ml-1 inline-flex rounded-full bg-gray-100 px-2 py-0.5 text-[10px] font-semibold text-gray-600"
                                >Lama</span
                            >
                        </td>
                        <td class="px-4 py-3 text-sm-card/80">
                            {{ formatDate(row.created_at) }}
                        </td>
                        <td class="px-4 py-3 text-right">
                            <Link
                                :href="`/admin/reports/${row.id}`"
                                class="font-semibold text-sm-red hover:underline"
                                >Detail</Link
                            >
                        </td>
                    </tr>
                    <tr v-if="props.reports.data.length === 0">
                        <td
                            colspan="6"
                            class="px-4 py-8 text-center text-sm text-sm-card/60"
                        >
                            Tidak ada laporan untuk filter ini.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <SponsorPagination
            :current-page="props.reports.current_page"
            :last-page="props.reports.last_page"
            :total="props.reports.total"
            :from="props.reports.from"
            :to="props.reports.to"
            entity-label="laporan"
            @change="changePage"
        />
    </PageShell>
</template>
