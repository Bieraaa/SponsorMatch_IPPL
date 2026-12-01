<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Ban, Clock, FileWarning, ShieldAlert, UserCheck } from '@lucide/vue';
import { computed, type Component } from 'vue';

type Stats = {
    pending_verifications: number;
    revision_verifications: number;
    suspended: number;
    banned: number;
    open_reports: number;
};

type SanctionRow = {
    id: number;
    type: string;
    user_name: string | null;
    reason: string;
    ends_at: string | null;
    created_at: string | null;
};

const props = defineProps<{
    admin: { name: string; email: string };
    stats: Stats;
    latest_sanctions: SanctionRow[];
}>();

const cards = computed<
    { key: keyof Stats; label: string; icon: Component; tone: string }[]
>(() => [
    {
        key: 'pending_verifications',
        label: 'Menunggu verifikasi',
        icon: Clock,
        tone: 'bg-amber-50 text-amber-700',
    },
    {
        key: 'revision_verifications',
        label: 'Perlu revisi',
        icon: FileWarning,
        tone: 'bg-blue-50 text-blue-700',
    },
    {
        key: 'suspended',
        label: 'Suspended',
        icon: ShieldAlert,
        tone: 'bg-orange-50 text-orange-700',
    },
    {
        key: 'banned',
        label: 'Banned',
        icon: Ban,
        tone: 'bg-red-50 text-sm-red',
    },
    {
        key: 'open_reports',
        label: 'Laporan terbuka',
        icon: UserCheck,
        tone: 'bg-emerald-50 text-emerald-700',
    },
]);

function formatDate(value: string | null): string {
    if (!value) {
        return '—';
    }

    return new Intl.DateTimeFormat('id-ID', {
        dateStyle: 'medium',
        timeStyle: 'short',
    }).format(new Date(value));
}
</script>

<template>
    <Head title="Dashboard Admin" />

    <div>
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold text-sm-navy">
                    Dashboard Admin
                </h1>
                <p class="mt-1 text-sm text-sm-card/70">
                    Halo, {{ props.admin.name }}. Berikut ringkasan antrean
                    moderasi.
                </p>
            </div>
            <div class="flex items-center gap-3">
                <Link
                    href="/admin/verifications"
                    class="rounded-lg bg-sm-red px-4 py-2 text-sm font-semibold text-white hover:bg-sm-red-dark"
                    >Antrean Verifikasi</Link
                >
                <p class="text-xs text-sm-card/60">{{ props.admin.email }}</p>
            </div>
        </div>

        <div class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
            <div
                v-for="card in cards"
                :key="card.key"
                class="rounded-2xl border border-sm-navy/10 bg-white p-5 shadow-sm"
            >
                <span
                    class="flex size-9 items-center justify-center rounded-full"
                    :class="card.tone"
                >
                    <component :is="card.icon" class="size-4" />
                </span>
                <p class="mt-3 text-2xl font-semibold text-sm-navy">
                    {{ props.stats[card.key] }}
                </p>
                <p class="mt-0.5 text-xs text-sm-card/65">{{ card.label }}</p>
            </div>
        </div>

        <section
            class="mt-8 rounded-2xl border border-sm-navy/10 bg-white p-5 shadow-sm"
        >
            <h2 class="text-lg font-semibold text-sm-navy">Sanksi terbaru</h2>
            <p class="mt-1 text-sm text-sm-card/65">
                Lima catatan sanksi terakhir. Aksi admin lengkap dibangun pada
                tahap moderasi.
            </p>

            <div
                v-if="props.latest_sanctions.length === 0"
                class="mt-4 rounded-xl bg-[#F7F8FA] p-4 text-sm text-sm-card/70"
            >
                Belum ada sanksi.
            </div>

            <div v-else class="mt-4 overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead
                        class="text-xs tracking-wide text-sm-card/60 uppercase"
                    >
                        <tr>
                            <th class="px-2 py-2">Akun</th>
                            <th class="px-2 py-2">Jenis</th>
                            <th class="px-2 py-2">Alasan</th>
                            <th class="px-2 py-2">Berakhir</th>
                            <th class="px-2 py-2">Dibuat</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-sm-navy/5">
                        <tr v-for="row in props.latest_sanctions" :key="row.id">
                            <td class="px-2 py-2 font-medium text-sm-navy">
                                {{ row.user_name ?? 'Akun terhapus' }}
                            </td>
                            <td class="px-2 py-2 text-sm-card/75">
                                {{ row.type }}
                            </td>
                            <td class="max-w-xs px-2 py-2 text-sm-card/75">
                                {{ row.reason }}
                            </td>
                            <td class="px-2 py-2 text-sm-card/75">
                                {{ formatDate(row.ends_at) }}
                            </td>
                            <td class="px-2 py-2 text-sm-card/75">
                                {{ formatDate(row.created_at) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>
