<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { Menu, X } from '@lucide/vue';
import { computed, ref } from 'vue';

const links = [
    { label: 'Beranda', href: '#beranda' },
    { label: 'Tentang', href: '#tentang' },
    { label: 'Langganan', href: '#langganan' },
    { label: 'FAQ', href: '#faq' },
];

const page = usePage();
const mobileOpen = ref(false);

const authUser = computed(
    () =>
        (page.props.auth as { user?: { role?: string } | null } | undefined)
            ?.user ?? null,
);

const dashboardHref = computed(() =>
    authUser.value?.role === 'admin' ? '/admin/dashboard' : '/dashboard',
);

function closeMobile(): void {
    mobileOpen.value = false;
}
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
                <template v-if="authUser">
                    <Link
                        :href="dashboardHref"
                        class="inline-flex items-center gap-1.5 rounded-lg bg-sm-red px-4 py-2 font-poppins text-sm font-medium text-white transition-colors hover:bg-sm-red-dark"
                    >
                        Dashboard
                        <img
                            src="/assets/vector_next_kanan_putih.svg"
                            alt=""
                            class="h-3 w-3"
                        />
                    </Link>
                </template>
                <template v-else>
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
                </template>

                <button
                    type="button"
                    class="inline-flex size-9 items-center justify-center rounded-lg border border-gray-200 text-sm-navy transition-colors hover:bg-gray-50 md:hidden"
                    :aria-expanded="mobileOpen"
                    aria-label="Toggle menu navigasi"
                    @click="mobileOpen = !mobileOpen"
                >
                    <X v-if="mobileOpen" class="size-5" />
                    <Menu v-else class="size-5" />
                </button>
            </div>
        </nav>

        <div
            v-if="mobileOpen"
            class="border-t border-gray-100 bg-white px-5 py-4 shadow-md md:hidden"
        >
            <ul class="space-y-3 font-poppins text-sm font-medium">
                <li v-for="item in links" :key="item.href">
                    <a
                        :href="item.href"
                        class="block py-1 text-sm-navy transition-colors hover:text-sm-red"
                        @click="closeMobile"
                    >
                        {{ item.label }}
                    </a>
                </li>
            </ul>

            <div
                v-if="!authUser"
                class="mt-4 flex flex-col gap-2 border-t border-gray-100 pt-4 sm:hidden"
            >
                <Link
                    href="/register"
                    class="inline-flex items-center justify-center gap-1.5 rounded-lg bg-sm-red px-4 py-2.5 font-poppins text-sm font-medium text-white transition-colors hover:bg-sm-red-dark"
                    @click="closeMobile"
                >
                    Daftar Sekarang
                    <img
                        src="/assets/vector_next_kanan_putih.svg"
                        alt=""
                        class="h-3 w-3"
                    />
                </Link>
            </div>
        </div>
    </header>
</template>
