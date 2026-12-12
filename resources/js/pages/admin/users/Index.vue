<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { Search } from '@lucide/vue';
import { ref, watch } from 'vue';
import PageHeader from '@/components/layout/PageHeader.vue';
import PageShell from '@/components/layout/PageShell.vue';
import SponsorPagination from '@/components/recommendations/SponsorPagination.vue';

type UserRow = {
    id: number;
    name: string;
    email: string;
    role: string | null;
    role_label: string | null;
    organization_name: string | null;
    industry: string | null;
    verification_status: string | null;
    verification_status_label: string | null;
    account_status: string | null;
    account_status_label: string | null;
    created_at: string | null;
    last_login_at: string | null;
};

type Counts = {
    all: number;
    sponsor: number;
    eo: number;
    pending_verification: number;
    suspended_or_banned: number;
};

const props = defineProps<{
    users: {
        data: UserRow[];
        links: Array<{ url: string | null; label: string; active: boolean }>;
        current_page: number;
        last_page: number;
        total: number;
        from: number | null;
        to: number | null;
    };
    filters: { role: string; search: string };
    counts: Counts;
}>();

const search = ref(props.filters.search);

watch(
    () => props.filters.search,
    (value) => {
        search.value = value;
    },
);

const roleTabs: Array<{ key: 'all' | 'sponsor' | 'eo'; label: string }> = [
    { key: 'all', label: 'Semua akun' },
    { key: 'sponsor', label: 'Perusahaan' },
    { key: 'eo', label: 'Event Organizer' },
];

const verificationClasses: Record<string, string> = {
    verified: 'bg-emerald-50 text-emerald-700',
    pending: 'bg-amber-50 text-amber-700',
    revision: 'bg-blue-50 text-blue-700',
    rejected: 'bg-red-50 text-sm-red',
    unsubmitted: 'bg-gray-100 text-sm-card/70',
};

const accountClasses: Record<string, string> = {
    active: 'bg-emerald-50 text-emerald-700',
    suspended: 'bg-orange-50 text-orange-700',
    banned: 'bg-red-50 text-sm-red',
};

function buildParams(
    role: string,
    searchValue: string,
    page?: number,
): Record<string, string | number> {
    const params: Record<string, string | number> = { role };
    const trimmed = searchValue.trim();

    if (trimmed !== '') {
        params.search = trimmed;
    }

    if (page !== undefined && page > 1) {
        params.page = page;
    }

    return params;
}

function filterRole(role: string): void {
    router.get('/admin/users', buildParams(role, search.value), {
        preserveState: true,
        replace: true,
    });
}

function submitSearch(): void {
    router.get('/admin/users', buildParams(props.filters.role, search.value), {
        preserveState: true,
        replace: true,
    });
}

function resetSearch(): void {
    search.value = '';
    router.get('/admin/users', buildParams(props.filters.role, ''), {
        preserveState: true,
        replace: true,
    });
}

function changePage(page: number): void {
    router.get(
        '/admin/users',
        buildParams(props.filters.role, search.value, page),
        { preserveState: true, preserveScroll: true },
    );
}

function formatDate(value: string | null): string {
    if (!value) {
        return '—';
    }

    return new Intl.DateTimeFormat('id-ID', {
        dateStyle: 'medium',
    }).format(new Date(value));
}
</script>

<template>
    <Head title="Akun Pengguna" />

    <PageShell>
        <PageHeader
            title="Akun Pengguna"
            description="Lihat seluruh akun Event Organizer dan perusahaan, lalu saring berdasarkan peran atau cari nama, email, dan organisasi."
        />

        <div class="mt-6 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div
                class="rounded-xl border border-gray-200 bg-white px-4 py-3 shadow-sm"
            >
                <p class="text-xs font-medium text-sm-card/60">Total akun</p>
                <p class="mt-1 text-xl font-semibold text-sm-navy">
                    {{ props.counts.all }}
                </p>
            </div>
            <div
                class="rounded-xl border border-gray-200 bg-white px-4 py-3 shadow-sm"
            >
                <p class="text-xs font-medium text-sm-card/60">Perusahaan</p>
                <p class="mt-1 text-xl font-semibold text-sm-navy">
                    {{ props.counts.sponsor }}
                </p>
            </div>
            <div
                class="rounded-xl border border-gray-200 bg-white px-4 py-3 shadow-sm"
            >
                <p class="text-xs font-medium text-sm-card/60">
                    Event Organizer
                </p>
                <p class="mt-1 text-xl font-semibold text-sm-navy">
                    {{ props.counts.eo }}
                </p>
            </div>
            <div
                class="rounded-xl border border-gray-200 bg-white px-4 py-3 shadow-sm"
            >
                <p class="text-xs font-medium text-sm-card/60">
                    Menunggu verifikasi
                </p>
                <p class="mt-1 text-xl font-semibold text-sm-navy">
                    {{ props.counts.pending_verification }}
                </p>
            </div>
        </div>

        <div
            class="mt-6 flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between"
        >
            <div class="flex flex-wrap gap-2">
                <button
                    v-for="tab in roleTabs"
                    :key="tab.key"
                    type="button"
                    class="inline-flex items-center gap-2 rounded-full border px-4 py-2 text-xs font-semibold transition-colors"
                    :class="
                        props.filters.role === tab.key
                            ? 'border-sm-red bg-sm-red text-white'
                            : 'border-gray-200 bg-white text-sm-navy hover:border-gray-300'
                    "
                    :aria-pressed="props.filters.role === tab.key"
                    @click="filterRole(tab.key)"
                >
                    {{ tab.label }}
                    <span
                        class="rounded-full px-1.5 py-0.5 text-[10px] font-semibold"
                        :class="
                            props.filters.role === tab.key
                                ? 'bg-white/20 text-white'
                                : 'bg-gray-100 text-sm-card/70'
                        "
                    >
                        {{ props.counts[tab.key] }}
                    </span>
                </button>
            </div>

            <form
                class="flex w-full items-center gap-2 lg:w-auto"
                @submit.prevent="submitSearch"
            >
                <div class="relative min-w-0 flex-1 lg:w-72">
                    <Search
                        class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-sm-card/40"
                        aria-hidden="true"
                    />
                    <input
                        v-model="search"
                        type="search"
                        name="search"
                        placeholder="Cari nama, email, atau organisasi"
                        class="h-10 w-full rounded-lg border border-gray-200 bg-white pr-3 pl-9 text-sm text-sm-navy placeholder:text-sm-card/40 focus:border-sm-red focus:ring-2 focus:ring-sm-red/20 focus:outline-none"
                    />
                </div>
                <button
                    type="submit"
                    class="inline-flex h-10 shrink-0 items-center justify-center rounded-lg bg-sm-navy px-4 text-xs font-semibold text-white transition-colors hover:bg-sm-navy/90"
                >
                    Cari
                </button>
                <button
                    v-if="props.filters.search !== ''"
                    type="button"
                    class="inline-flex h-10 shrink-0 items-center justify-center rounded-lg border border-gray-200 px-3 text-xs font-semibold text-sm-navy transition-colors hover:bg-gray-50"
                    @click="resetSearch"
                >
                    Reset
                </button>
            </form>
        </div>

        <div
            class="mt-5 overflow-x-auto rounded-2xl border border-gray-200 bg-white shadow-sm"
        >
            <table class="w-full text-left text-sm">
                <thead
                    class="border-b border-gray-100 text-xs tracking-wide text-sm-card/60 uppercase"
                >
                    <tr>
                        <th class="px-4 py-3">Akun</th>
                        <th class="px-4 py-3">Organisasi</th>
                        <th class="px-4 py-3">Peran</th>
                        <th class="px-4 py-3">Verifikasi</th>
                        <th class="px-4 py-3">Status akun</th>
                        <th class="px-4 py-3">Terdaftar</th>
                        <th class="px-4 py-3">Login terakhir</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    <tr
                        v-for="row in props.users.data"
                        :key="row.id"
                        class="transition-colors hover:bg-gray-50"
                    >
                        <td class="px-4 py-3">
                            <div class="font-medium text-sm-navy">
                                {{ row.name }}
                            </div>
                            <div class="text-xs text-sm-card/60">
                                {{ row.email }}
                            </div>
                        </td>
                        <td class="px-4 py-3">
                            <div class="font-medium text-sm-navy">
                                {{ row.organization_name ?? '—' }}
                            </div>
                            <div
                                v-if="row.industry"
                                class="text-xs text-sm-card/60"
                            >
                                {{ row.industry }}
                            </div>
                        </td>
                        <td class="px-4 py-3">
                            <span
                                class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold"
                                :class="
                                    row.role === 'sponsor'
                                        ? 'bg-blue-50 text-blue-700'
                                        : 'bg-purple-50 text-purple-700'
                                "
                            >
                                {{ row.role_label ?? row.role }}
                            </span>
                        </td>
                        <td class="px-4 py-3">
                            <span
                                class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold"
                                :class="
                                    verificationClasses[
                                        row.verification_status ?? 'unsubmitted'
                                    ] ?? 'bg-gray-100 text-sm-card/70'
                                "
                            >
                                {{ row.verification_status_label ?? '—' }}
                            </span>
                        </td>
                        <td class="px-4 py-3">
                            <span
                                class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold"
                                :class="
                                    accountClasses[row.account_status ?? ''] ??
                                    'bg-gray-100 text-sm-card/70'
                                "
                            >
                                {{ row.account_status_label ?? '—' }}
                            </span>
                        </td>
                        <td class="px-4 py-3 text-sm-card/70">
                            {{ formatDate(row.created_at) }}
                        </td>
                        <td class="px-4 py-3 text-sm-card/70">
                            {{ formatDate(row.last_login_at) }}
                        </td>
                    </tr>
                    <tr v-if="props.users.data.length === 0">
                        <td
                            colspan="7"
                            class="px-4 py-8 text-center text-sm text-sm-card/60"
                        >
                            {{
                                props.filters.search !== ''
                                    ? 'Tidak ada akun yang cocok dengan pencarian.'
                                    : 'Belum ada akun pada filter ini.'
                            }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <SponsorPagination
            :current-page="props.users.current_page"
            :last-page="props.users.last_page"
            :total="props.users.total"
            :from="props.users.from"
            :to="props.users.to"
            entity-label="akun"
            @change="changePage"
        />
    </PageShell>
</template>
