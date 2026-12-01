<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { LayoutDashboard, LogOut, ShieldCheck } from '@lucide/vue';

function logout(): void {
    router.post('/logout');
}
</script>

<template>
    <div class="min-h-svh bg-[#F7F8FA]">
        <header class="border-b border-sm-navy/10 bg-sm-navy text-white">
            <div
                class="mx-auto flex h-16 w-full max-w-6xl items-center justify-between px-4"
            >
                <Link
                    href="/admin/dashboard"
                    class="flex items-center gap-2 font-semibold"
                >
                    <ShieldCheck
                        class="size-5 text-sm-red"
                        aria-hidden="true"
                    />
                    SponsorMatch
                    <span
                        class="rounded-full bg-white/10 px-2 py-0.5 text-[10px] tracking-wide uppercase"
                    >
                        Admin
                    </span>
                </Link>

                <div class="flex items-center gap-3 text-sm">
                    <Link
                        href="/admin/dashboard"
                        class="flex items-center gap-1.5 rounded-lg px-3 py-2 hover:bg-white/10"
                    >
                        <LayoutDashboard class="size-4" aria-hidden="true" />
                        Dashboard
                    </Link>
                    <button
                        type="button"
                        class="flex items-center gap-1.5 rounded-lg px-3 py-2 hover:bg-white/10"
                        @click="logout"
                    >
                        <LogOut class="size-4" aria-hidden="true" />
                        Keluar
                    </button>
                </div>
            </div>
        </header>

        <main class="mx-auto w-full max-w-6xl px-4 py-8">
            <slot />
        </main>
    </div>
</template>
