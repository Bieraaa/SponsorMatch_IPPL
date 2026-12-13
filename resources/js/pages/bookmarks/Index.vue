<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Bookmark, Crown, ExternalLink, Pencil, Trash2 } from '@lucide/vue';
import { ref } from 'vue';
import PageHeader from '@/components/layout/PageHeader.vue';
import PageShell from '@/components/layout/PageShell.vue';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { getInitials } from '@/composables/useInitials';

type BookmarkEntry = {
    id: number;
    target_user_id: number;
    name: string;
    role_label: string;
    subtitle: string;
    avatar_url: string | null;
    is_premium: boolean;
    is_available: boolean;
    profile_url: string | null;
    note: string | null;
    saved_at: string | null;
};

defineProps<{
    bookmarks: BookmarkEntry[];
    can_add_bookmark: boolean;
}>();

const editingId = ref<number | null>(null);
const noteDraft = ref('');
const savingId = ref<number | null>(null);

function startEdit(entry: BookmarkEntry): void {
    editingId.value = entry.id;
    noteDraft.value = entry.note ?? '';
}

function cancelEdit(): void {
    editingId.value = null;
    noteDraft.value = '';
}

function saveNote(entry: BookmarkEntry): void {
    savingId.value = entry.id;
    router.patch(
        `/bookmarks/${entry.id}`,
        { note: noteDraft.value },
        {
            preserveScroll: true,
            onSuccess: () => {
                editingId.value = null;
                noteDraft.value = '';
            },
            onFinish: () => {
                savingId.value = null;
            },
        },
    );
}

function removeBookmark(entry: BookmarkEntry): void {
    router.delete(`/bookmarks/${entry.target_user_id}`, {
        preserveScroll: true,
    });
}

function formatSavedDate(value: string | null): string {
    if (!value) {
        return '-';
    }

    return new Date(value).toLocaleDateString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    });
}
</script>

<template>
    <Head title="Mitra Tersimpan" />

    <PageShell>
        <PageHeader
            title="Mitra Tersimpan"
            subtitle="Daftar perusahaan dan Event Organizer potensial yang Anda simpan untuk ditindaklanjuti."
        >
            <template #actions>
                <span
                    class="inline-flex items-center gap-1.5 rounded-full border border-gray-200 bg-white px-3 py-1.5 text-xs font-semibold text-sm-navy"
                >
                    <Bookmark class="size-3.5 text-amber-600" />
                    {{ bookmarks.length }} mitra tersimpan
                </span>
            </template>
        </PageHeader>

        <!-- Keterangan saat bukan Premium -->
        <div
            v-if="!can_add_bookmark"
            class="mt-5 flex flex-col gap-3 rounded-2xl border border-amber-200 bg-amber-50/80 p-4 sm:flex-row sm:items-center sm:justify-between"
        >
            <div class="min-w-0">
                <p
                    class="flex items-center gap-1.5 text-xs font-semibold text-amber-900"
                >
                    <Crown class="size-4 shrink-0 text-amber-600" />
                    Penambahan bookmark baru memerlukan paket Premium
                </p>
                <p class="mt-1 text-xs leading-relaxed text-amber-800/90">
                    <template v-if="bookmarks.length > 0">
                        Mitra yang sudah Anda simpan tetap dapat dilihat di
                        halaman ini. Upgrade ke Premium untuk kembali menyimpan
                        mitra potensial baru.
                    </template>
                    <template v-else>
                        Upgrade ke paket Premium untuk menyimpan perusahaan atau
                        Event Organizer potensial dari halaman rekomendasi dan
                        profil publik.
                    </template>
                </p>
            </div>
            <Link
                href="/billing"
                class="inline-flex shrink-0 items-center justify-center gap-1.5 rounded-lg bg-sm-navy px-4 py-2 text-xs font-semibold text-white transition-colors hover:bg-sm-card"
            >
                <Crown class="size-3.5 text-sm-amber" />
                Upgrade ke Premium
            </Link>
        </div>

        <!-- Daftar bookmark -->
        <section
            v-if="bookmarks.length > 0"
            class="mt-6 grid gap-4 md:grid-cols-2"
        >
            <article
                v-for="entry in bookmarks"
                :key="entry.id"
                class="flex flex-col rounded-2xl border border-gray-200 bg-white p-5 shadow-sm"
            >
                <div class="flex items-start justify-between gap-3">
                    <div class="flex min-w-0 items-center gap-3">
                        <Avatar class="size-12 shrink-0 rounded-xl">
                            <AvatarImage
                                v-if="entry.avatar_url"
                                :src="entry.avatar_url"
                                :alt="entry.name"
                            />
                            <AvatarFallback
                                class="rounded-xl bg-sm-card text-sm font-semibold text-white"
                            >
                                {{ getInitials(entry.name) }}
                            </AvatarFallback>
                        </Avatar>
                        <div class="min-w-0">
                            <Link
                                v-if="entry.profile_url"
                                :href="entry.profile_url"
                                class="block truncate text-sm font-semibold text-sm-navy hover:text-sm-red"
                            >
                                {{ entry.name }}
                            </Link>
                            <p
                                v-else
                                class="truncate text-sm font-semibold text-sm-navy"
                            >
                                {{ entry.name }}
                            </p>
                            <div
                                class="mt-1 flex flex-wrap items-center gap-1.5"
                            >
                                <span
                                    class="rounded-full bg-gray-100 px-2 py-0.5 text-[10px] font-semibold text-sm-navy"
                                >
                                    {{ entry.role_label }}
                                </span>
                                <span
                                    v-if="entry.is_premium"
                                    class="inline-flex items-center gap-0.5 rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-800"
                                >
                                    <Crown class="size-2.5 text-amber-600" />
                                    Premium
                                </span>
                                <span
                                    v-if="!entry.is_available"
                                    class="rounded-full bg-red-50 px-2 py-0.5 text-[10px] font-semibold text-sm-red"
                                >
                                    Akun tidak aktif
                                </span>
                            </div>
                        </div>
                    </div>

                    <button
                        type="button"
                        class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg border border-gray-200 text-gray-400 transition-colors hover:border-red-200 hover:bg-red-50 hover:text-sm-red"
                        title="Hapus dari Mitra Tersimpan"
                        @click="removeBookmark(entry)"
                    >
                        <Trash2 class="size-4" />
                    </button>
                </div>

                <p class="mt-2 text-xs text-sm-card/70">
                    {{ entry.subtitle }}
                </p>

                <!-- Catatan opsional -->
                <div class="mt-3 flex-1 rounded-xl bg-gray-50 p-3">
                    <template v-if="editingId === entry.id">
                        <label
                            class="block text-[11px] font-semibold text-sm-navy"
                        >
                            Catatan pribadi
                        </label>
                        <textarea
                            v-model="noteDraft"
                            rows="2"
                            maxlength="500"
                            placeholder="Tambahkan catatan tindak lanjut untuk mitra ini..."
                            class="mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-2.5 py-1.5 text-xs text-sm-navy focus:border-sm-navy focus:outline-none"
                        />
                        <div class="mt-2 flex items-center justify-end gap-2">
                            <button
                                type="button"
                                class="rounded-lg border border-gray-200 bg-white px-2.5 py-1 text-[11px] font-semibold text-sm-card hover:bg-gray-50"
                                @click="cancelEdit"
                            >
                                Batal
                            </button>
                            <button
                                type="button"
                                :disabled="savingId === entry.id"
                                class="rounded-lg bg-sm-navy px-3 py-1 text-[11px] font-semibold text-white hover:bg-sm-card disabled:opacity-60"
                                @click="saveNote(entry)"
                            >
                                Simpan Catatan
                            </button>
                        </div>
                    </template>
                    <template v-else>
                        <div class="flex items-start justify-between gap-2">
                            <p
                                class="text-xs leading-relaxed"
                                :class="
                                    entry.note
                                        ? 'text-sm-navy'
                                        : 'text-gray-400 italic'
                                "
                            >
                                {{ entry.note || 'Belum ada catatan.' }}
                            </p>
                            <button
                                type="button"
                                class="inline-flex shrink-0 items-center gap-1 text-[11px] font-semibold text-sm-navy/70 hover:text-sm-navy"
                                @click="startEdit(entry)"
                            >
                                <Pencil class="size-3" />
                                Catatan
                            </button>
                        </div>
                    </template>
                </div>

                <div
                    class="mt-4 flex items-center justify-between gap-2 border-t border-gray-100 pt-3"
                >
                    <span class="text-[11px] text-gray-400">
                        Disimpan {{ formatSavedDate(entry.saved_at) }}
                    </span>
                    <Link
                        v-if="entry.profile_url"
                        :href="entry.profile_url"
                        class="inline-flex items-center gap-1 text-xs font-semibold text-sm-red hover:underline"
                    >
                        Lihat Profil
                        <ExternalLink class="size-3.5" />
                    </Link>
                </div>
            </article>
        </section>

        <!-- Empty state -->
        <section
            v-else
            class="mt-6 rounded-2xl border border-dashed border-gray-300 bg-white p-10 text-center"
        >
            <span
                class="mx-auto flex size-12 items-center justify-center rounded-full bg-amber-50 text-amber-600"
            >
                <Bookmark class="size-6" />
            </span>
            <h2 class="mt-4 text-base font-semibold text-sm-navy">
                Belum ada mitra tersimpan
            </h2>
            <p
                class="mx-auto mt-1.5 max-w-md text-xs leading-relaxed text-sm-card/70"
            >
                Simpan profil perusahaan sponsor atau Event Organizer potensial
                melalui tombol Simpan pada halaman rekomendasi atau profil
                publik.
            </p>
        </section>
    </PageShell>
</template>
