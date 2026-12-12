<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { Flag, LayoutDashboard, LogOut, ShieldCheck, Users } from '@lucide/vue';
import { useCurrentUrl } from '@/composables/useCurrentUrl';

const { isCurrentUrl, isCurrentOrParentUrl } = useCurrentUrl();

function logout(): void {
    router.post('/logout');
}
</script>

<template>
    <div class="min-h-svh bg-[#F7F8FA]">
        <header class="sticky top-0 z-30 border-b border-gray-200 bg-white">
            <div
                class="mx-auto flex h-16 w-full max-w-[1180px] items-center justify-between gap-3 px-4 xl:px-0"
            >
                <Link
                    href="/admin/dashboard"
                    class="flex min-w-0 items-center gap-2"
                >
                    <img
                        src="/assets/logo_sponsormatch_sidebar.png"
                        alt="SponsorMatch"
                        width="216"
                        height="37"
                        class="h-auto w-[150px] sm:w-[180px]"
                    />
                    <span
                        class="hidden rounded-full bg-red-50 px-2 py-0.5 text-[10px] font-semibold tracking-wide text-sm-red uppercase sm:inline"
                    >
                        Admin
                    </span>
                </Link>

                <nav class="flex shrink-0 items-center gap-1 text-sm">
                    <Link
                        href="/admin/dashboard"
                        class="flex items-center gap-1.5 rounded-lg px-3 py-2 font-medium transition-colors"
                        :class="
                            isCurrentUrl('/admin/dashboard')
                                ? 'bg-sm-navy text-white'
                                : 'text-sm-navy hover:bg-gray-100'
                        "
                    >
                        <LayoutDashboard class="size-4" aria-hidden="true" />
                        <span class="hidden sm:inline">Dashboard</span>
                    </Link>
                    <Link
                        href="/admin/verifications"
                        class="flex items-center gap-1.5 rounded-lg px-3 py-2 font-medium transition-colors"
                        :class="
                            isCurrentOrParentUrl('/admin/verifications')
                                ? 'bg-sm-navy text-white'
                                : 'text-sm-navy hover:bg-gray-100'
                        "
                    >
                        <ShieldCheck class="size-4" aria-hidden="true" />
                        <span class="hidden sm:inline">Verifikasi</span>
                    </Link>
                    <Link
                        href="/admin/users"
                        class="flex items-center gap-1.5 rounded-lg px-3 py-2 font-medium transition-colors"
                        :class="
                            isCurrentOrParentUrl('/admin/users')
                                ? 'bg-sm-navy text-white'
                                : 'text-sm-navy hover:bg-gray-100'
                        "
                    >
                        <Users class="size-4" aria-hidden="true" />
                        <span class="hidden sm:inline">Akun</span>
                    </Link>
                    <Link
                        href="/admin/reports"
                        class="flex items-center gap-1.5 rounded-lg px-3 py-2 font-medium transition-colors"
                        :class="
                            isCurrentOrParentUrl('/admin/reports')
                                ? 'bg-sm-navy text-white'
                                : 'text-sm-navy hover:bg-gray-100'
                        "
                    >
                        <Flag class="size-4" aria-hidden="true" />
                        <span class="hidden sm:inline">Laporan</span>
                    </Link>
                    <button
                        type="button"
                        class="flex items-center gap-1.5 rounded-lg px-3 py-2 font-medium text-sm-navy transition-colors hover:bg-gray-100"
                        @click="logout"
                    >
                        <LogOut class="size-4" aria-hidden="true" />
                        <span class="hidden sm:inline">Keluar</span>
                    </button>
                </nav>
            </div>
        </header>

        <main>
            <slot />
        </main>
    </div>
</template>
