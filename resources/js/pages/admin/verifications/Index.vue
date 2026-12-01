<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';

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
    };
    filters: { status: string };
}>();

function filterStatus(status: string) {
    router.get(
        '/admin/verifications',
        { status },
        { preserveState: true, replace: true },
    );
}
</script>

<template>
    <Head title="Verifikasi Akun" />
    <div class="min-h-svh bg-[#F7F8FA] p-6">
        <div class="mx-auto max-w-6xl">
            <div class="flex items-center justify-between gap-3">
                <div>
                    <h1 class="text-2xl font-semibold text-sm-navy">
                        Antrean Verifikasi
                    </h1>
                    <p class="text-sm text-sm-card/70">
                        Tinjau pengajuan verifikasi dan perubahan data.
                    </p>
                </div>
                <Link
                    href="/admin/dashboard"
                    class="text-sm font-semibold text-sm-red underline"
                    >Dashboard</Link
                >
            </div>

            <div class="mt-4 flex flex-wrap gap-2">
                <button
                    v-for="s in [
                        'pending',
                        'revision',
                        'approved',
                        'rejected',
                        'all',
                    ]"
                    :key="s"
                    type="button"
                    class="rounded-lg px-3 py-2 text-sm font-medium"
                    :class="
                        props.filters.status === s
                            ? 'bg-sm-navy text-white'
                            : 'border border-sm-navy/10 bg-white text-sm-navy'
                    "
                    @click="filterStatus(s)"
                >
                    {{ s }}
                </button>
            </div>

            <div
                class="mt-4 overflow-x-auto rounded-2xl border border-sm-navy/10 bg-white shadow-sm"
            >
                <table class="w-full text-left text-sm">
                    <thead
                        class="bg-sm-navy/5 text-xs text-sm-card/60 uppercase"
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
                    <tbody class="divide-y divide-sm-navy/5">
                        <tr v-for="row in props.submissions.data" :key="row.id">
                            <td class="px-4 py-3">
                                <div class="font-medium text-sm-navy">
                                    {{ row.user?.name }}
                                </div>
                                <div class="text-xs text-sm-card/60">
                                    {{ row.user?.email }} ·
                                    {{ row.user?.role_label }}
                                </div>
                            </td>
                            <td class="px-4 py-3">{{ row.type }}</td>
                            <td class="px-4 py-3">{{ row.status }}</td>
                            <td class="px-4 py-3">v{{ row.version }}</td>
                            <td class="px-4 py-3">{{ row.documents_count }}</td>
                            <td class="px-4 py-3">
                                {{ row.submitted_at ?? '—' }}
                            </td>
                            <td class="px-4 py-3">
                                <Link
                                    :href="`/admin/verifications/${row.id}`"
                                    class="font-semibold text-sm-red underline"
                                    >Detail</Link
                                >
                            </td>
                        </tr>
                        <tr v-if="props.submissions.data.length === 0">
                            <td
                                colspan="7"
                                class="px-4 py-8 text-center text-sm-card/60"
                            >
                                Tidak ada pengajuan.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>
