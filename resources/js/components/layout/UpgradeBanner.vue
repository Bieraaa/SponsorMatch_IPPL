<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowRight, Crown } from '@lucide/vue';
</script>

<template>
    <!--
        Banner langganan dipakai bersama oleh dashboard/rekomendasi EO dan
        perusahaan. Selalu diletakkan PALING BAWAH, setelah rekomendasi.
        Layout horizontal: deskripsi di kiri, CTA "Lihat Paket" mentok kanan.
    -->
    <section
        class="flex flex-col gap-4 rounded-2xl bg-gradient-to-r from-sm-red to-[#5D0F19] p-5 text-white shadow-sm sm:flex-row sm:items-center sm:justify-between sm:p-6"
    >
        <div class="flex min-w-0 items-start gap-3">
            <span
                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-white/10"
            >
                <Crown class="h-5 w-5 text-sm-amber" />
            </span>
            <div class="min-w-0">
                <h2 class="text-lg font-bold sm:text-xl">Upgrade ke Premium</h2>
                <p
                    class="mt-1 text-xs leading-relaxed text-white/85 sm:text-sm"
                >
                    Kuota tanpa batas untuk fitur utama sesuai peran Anda,
                    dengan negosiasi balik untuk Event Organizer.
                </p>
            </div>
        </div>

        <Link
            href="/billing"
            class="inline-flex h-10 w-full shrink-0 items-center justify-center gap-2 rounded-lg bg-sm-amber px-5 text-xs font-semibold text-sm-navy transition-opacity hover:opacity-90 sm:w-auto"
        >
            Lihat Paket
            <ArrowRight class="h-4 w-4" />
        </Link>
    </section>
</template>
