<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Ban, Clock, FileWarning, ShieldAlert, UserCheck } from '@lucide/vue';
import { computed, type Component } from 'vue';
import DashboardHero from '@/components/dashboard/DashboardHero.vue';
import StatCard from '@/components/dashboard/StatCard.vue';
import PageShell from '@/components/layout/PageShell.vue';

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
    {
        key: keyof Stats;
        label: string;
        icon: Component;
        tone: string;
        hint: string;
        windowLabel: string;
        href?: string;
    }[]
>(() => [
    {
        key: 'pending_verifications',
        label: 'Menunggu verifikasi',
        icon: Clock,
        tone: 'bg-amber-50 text-amber-600',
        hint: 'Pengajuan verifikasi baru',
        windowLabel: 'Antrean aktif',
        href: '/admin/verifications?status=pending',
    },
    {
        key: 'revision_verifications',
        label: 'Perlu revisi',
        icon: FileWarning,
        tone: 'bg-blue-50 text-blue-600',
        hint: 'Menunggu perbaikan berkas',
        windowLabel: 'Antrean aktif',
        href: '/admin/verifications?status=revision',
    },
    {
        key: 'suspended',
        label: 'Suspended',
        icon: ShieldAlert,
        tone: 'bg-orange-50 text-orange-600',
        hint: 'Akun ditangguhkan sementara',
        windowLabel: 'Total saat ini',
    },
    {
        key: 'banned',
        label: 'Banned',
        icon: Ban,
        tone: 'bg-red-50 text-sm-red',
        hint: 'Akun diblokir permanen',
        windowLabel: 'Total saat ini',
    },
    {
        key: 'open_reports',
        label: 'Laporan terbuka',
        icon: UserCheck,
        tone: 'bg-emerald-50 text-emerald-600',
        hint: 'Laporan menunggu moderasi',
        windowLabel: 'Antrean aktif',
        href: '/admin/reports',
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

    <PageShell>
        <div class="space-y-6">
            <DashboardHero
                :title="`Halo, ${props.admin.name} 👋`"
                subtitle="Berikut ringkasan antrean moderasi."
                :description="`Masuk sebagai ${props.admin.email}. Tinjau pengajuan verifikasi akun EO dan perusahaan sebelum memberikan keputusan.`"
            />

            <div
                class="grid grid-cols-1 gap-4 min-[420px]:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5"
            >
                <StatCard
                    v-for="card in cards"
                    :key="card.key"
                    :label="card.label"
                    :value="props.stats[card.key]"
                    :icon="card.icon"
                    :tone="card.tone"
                    :hint="card.hint"
                    :window-label="card.windowLabel"
                    :href="card.href ?? null"
                />
            </div>

            <section
                class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
            >
                <div
                    class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"
                >
                    <div>
                        <h2 class="text-lg font-semibold text-sm-navy">
                            Sanksi terbaru
                        </h2>
                        <p class="mt-1 text-sm text-sm-card/65">
                            Lima catatan sanksi terakhir. Tindak lanjut dan
                            pencabutan sanksi dilakukan dari antrean laporan.
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Link
                            href="/admin/reports"
                            class="inline-flex h-10 shrink-0 items-center justify-center rounded-lg border border-gray-200 px-4 text-xs font-semibold text-sm-navy transition-colors hover:bg-gray-50"
                        >
                            Antrean Laporan
                        </Link>
                        <Link
                            href="/admin/verifications"
                            class="inline-flex h-10 shrink-0 items-center justify-center rounded-lg bg-sm-red px-4 text-xs font-semibold text-white transition-colors hover:bg-sm-red-dark"
                        >
                            Antrean Verifikasi
                        </Link>
                    </div>
                </div>

                <div
                    v-if="props.latest_sanctions.length === 0"
                    class="mt-4 rounded-xl bg-[#F7F8FA] p-4 text-sm text-sm-card/70"
                >
                    Belum ada sanksi.
                </div>

                <div v-else class="mt-4 overflow-x-auto">
                    <table class="w-full min-w-[600px] text-left text-sm">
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
                        <tbody class="divide-y divide-gray-100">
                            <tr
                                v-for="row in props.latest_sanctions"
                                :key="row.id"
                            >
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
    </PageShell>
</template>
