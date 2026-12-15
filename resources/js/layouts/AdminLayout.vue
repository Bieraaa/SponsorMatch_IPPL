<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { ShieldCheck } from '@lucide/vue';
import { computed } from 'vue';
import AdminSidebar from '@/components/AdminSidebar.vue';
import AppContent from '@/components/AppContent.vue';
import AppShell from '@/components/AppShell.vue';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { Toaster } from '@/components/ui/sonner';

const page = usePage();
const adminName = computed(() => page.props.auth?.user?.name ?? 'Admin');
</script>

<template>
    <AppShell variant="sidebar" class="h-svh overflow-hidden">
        <AdminSidebar />
        <AppContent variant="sidebar" class="h-svh min-w-0 overflow-hidden">
            <header
                class="flex h-16 shrink-0 items-center justify-between gap-3 border-b border-gray-200 bg-white px-4 sm:px-6"
            >
                <div class="flex items-center gap-2.5">
                    <SidebarTrigger class="-ml-1 text-sm-navy" />
                    <span
                        class="text-sm font-semibold text-sm-navy sm:text-[15px]"
                    >
                        Panel Admin
                    </span>
                </div>

                <div
                    class="inline-flex items-center gap-1.5 rounded-full bg-red-50 px-3 py-1 text-xs font-semibold text-sm-red"
                >
                    <ShieldCheck class="size-3.5 shrink-0" aria-hidden="true" />
                    <span class="max-w-[160px] truncate">{{ adminName }}</span>
                </div>
            </header>

            <main
                scroll-region
                class="min-h-0 flex-1 overflow-x-clip overflow-y-auto bg-[#F7F8FA]"
            >
                <slot />
            </main>
        </AppContent>
        <Toaster />
    </AppShell>
</template>
