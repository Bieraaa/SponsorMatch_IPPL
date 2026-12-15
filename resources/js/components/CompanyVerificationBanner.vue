<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ArrowRight, CircleAlert } from '@lucide/vue';
import { computed } from 'vue';

/**
 * Banner mode lihat-saja untuk perusahaan dan Event Organizer yang belum
 * terverifikasi.
 *
 * Akun boleh masuk dashboard dan membuka halaman fitur, tetapi semua aksi
 * tulis diblokir backend sampai admin menyetujui verifikasi. Banner ini
 * mengarahkan pengguna ke bagian verifikasi pada halaman Profil mereka.
 */
const page = usePage();

const currentPath = computed(() => (page.url ?? '').split('?')[0]);

const verificationStatus = computed(
    () => page.props.auth.user?.verification_status ?? null,
);

const shouldShow = computed(() => {
    const user = page.props.auth.user;

    return (
        (user?.role === 'sponsor' || user?.role === 'eo') &&
        user?.verification_status !== 'verified' &&
        !currentPath.value.startsWith('/verification')
    );
});

const ctaLabel = computed(() =>
    verificationStatus.value === 'pending'
        ? 'Lihat Status Verifikasi'
        : 'Lengkapi Verifikasi',
);
</script>

<template>
    <div
        v-if="shouldShow"
        class="shrink-0 border-b border-amber-200 bg-amber-50"
        role="status"
    >
        <div
            class="mx-auto flex w-full max-w-[1180px] flex-col gap-2 px-4 py-3 text-xs text-amber-900 sm:flex-row sm:items-center sm:justify-between xl:px-0"
        >
            <p class="flex items-start gap-2">
                <CircleAlert
                    class="mt-0.5 size-4 shrink-0"
                    aria-hidden="true"
                />
                <span>
                    <span class="font-semibold">Akun belum terverifikasi.</span>
                    Anda hanya dapat melihat fitur sampai admin menyetujui
                    verifikasi.
                </span>
            </p>

            <Link
                href="/settings/profile#verifikasi-akun"
                class="inline-flex w-fit shrink-0 items-center gap-1.5 rounded-lg bg-amber-900 px-3 py-2 text-xs font-semibold text-white transition-colors hover:bg-amber-950"
            >
                {{ ctaLabel }}
                <ArrowRight class="size-3.5" aria-hidden="true" />
            </Link>
        </div>
    </div>
</template>
