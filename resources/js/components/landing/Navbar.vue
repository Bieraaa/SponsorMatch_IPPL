<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

const links = [
    { label: 'Beranda', href: '#beranda' },
    { label: 'Tentang', href: '#tentang' },
    { label: 'Langganan', href: '#langganan' },
    { label: 'FAQ', href: '#faq' },
];
</script>

<template>
    <header class="sticky top-0 z-50 bg-white text-sm-navy shadow-sm">
        <!-- h-16 dipakai sebagai acuan scroll-mt-16 di semua seksi. -->
        <nav
            class="mx-auto flex h-16 max-w-[1440px] items-center justify-between gap-4 px-5 lg:px-10"
        >
            <a href="#beranda" aria-label="SponsorMatch" class="shrink-0">
                <img
                    src="/assets/logo_sponsormatch_lengkap.svg"
                    alt="SponsorMatch"
                    class="h-8 w-auto"
                />
            </a>

            <ul
                class="hidden items-center gap-8 font-poppins text-sm font-medium md:flex lg:gap-10"
            >
                <li v-for="item in links" :key="item.href">
                    <a
                        :href="item.href"
                        class="transition-colors hover:text-sm-red"
                        >{{ item.label }}</a
                    >
                </li>
            </ul>

            <div class="flex shrink-0 items-center gap-3 sm:gap-5">
                <Link
                    href="/login"
                    class="font-poppins text-sm font-medium transition-colors hover:text-sm-red"
                >
                    Masuk
                </Link>
                <Link
                    href="/register"
                    class="hidden items-center gap-1.5 rounded-lg bg-sm-red px-4 py-2 font-poppins text-sm font-medium text-white transition-colors hover:bg-sm-red-dark sm:inline-flex"
                >
                    Daftar Sekarang
                    <img
                        src="/assets/vector_next_kanan_putih.svg"
                        alt=""
                        class="h-3 w-3"
                    />
                </Link>
            </div>
        </nav>
    </header>
</template>
