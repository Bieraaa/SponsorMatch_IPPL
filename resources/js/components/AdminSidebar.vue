<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { Flag, LayoutGrid, LogOut, ShieldCheck, Users } from '@lucide/vue';
import { computed, type Component } from 'vue';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    useSidebar,
} from '@/components/ui/sidebar';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { getInitials } from '@/composables/useInitials';

type AdminNavItem = {
    title: string;
    href: string;
    icon: Component;
    exact?: boolean;
};

const page = usePage();
const user = computed(() => page.props.auth?.user);
const { isCurrentUrl, isCurrentOrParentUrl } = useCurrentUrl();
const { isMobile, state } = useSidebar();

const navItems: AdminNavItem[] = [
    {
        title: 'Dashboard',
        href: '/admin/dashboard',
        icon: LayoutGrid,
        exact: true,
    },
    {
        title: 'Verifikasi',
        href: '/admin/verifications',
        icon: ShieldCheck,
    },
    {
        title: 'Akun',
        href: '/admin/users',
        icon: Users,
    },
    {
        title: 'Laporan',
        href: '/admin/reports',
        icon: Flag,
    },
];

function isActive(item: AdminNavItem): boolean {
    return item.exact
        ? isCurrentUrl(item.href)
        : isCurrentOrParentUrl(item.href);
}

function logout(): void {
    router.post('/logout');
}

const containerCls = [
    'mx-1 flex flex-col rounded-t-[12px] rounded-b-[4px]',
    'border-x border-[#E6E6E6] border-b-[#D9D9D9]',
    'pt-[5px] pb-[10px] shadow-[0_1px_3px_rgba(22,30,47,0.06)]',
    'group-data-[collapsible=icon]:mx-0 group-data-[collapsible=icon]:border-0',
    'group-data-[collapsible=icon]:pt-0 group-data-[collapsible=icon]:pb-0',
    'group-data-[collapsible=icon]:shadow-none',
].join(' ');

const rowCls = [
    'relative flex h-11 w-full items-center gap-2.5 px-3',
    'text-[13px] leading-5 font-medium text-sm-card transition-colors',
    'hover:bg-sm-navy/[0.04]',
    'group-data-[collapsible=icon]:justify-center group-data-[collapsible=icon]:px-0',
].join(' ');

const dividerCls =
    'pointer-events-none absolute inset-x-0 top-full h-[5px] bg-[linear-gradient(to_bottom,#CCCCCC_0_1px,#D8D8D8_1px,#E6E6E6_2px,#F3F3F3_3px,#FBFBFB_4px,transparent_5px)]';

const activeBarCls =
    'pointer-events-none absolute inset-y-0 left-0 w-[3px] bg-sm-red';
</script>

<template>
    <Sidebar
        collapsible="icon"
        variant="inset"
        class="bg-white [&>[data-sidebar=sidebar]]:bg-white"
    >
        <SidebarHeader class="px-1 pt-[14px] pb-0">
            <Link
                href="/admin/dashboard"
                class="flex items-center gap-2 group-data-[collapsible=icon]:hidden"
            >
                <img
                    src="/assets/logo_sponsormatch_sidebar.png"
                    alt="SponsorMatch"
                    width="216"
                    height="37"
                    class="h-auto w-[170px]"
                />
                <span
                    class="rounded-full bg-red-50 px-2 py-0.5 text-[10px] font-semibold tracking-wide text-sm-red uppercase"
                >
                    Admin
                </span>
            </Link>
        </SidebarHeader>

        <SidebarContent class="mt-8">
            <div data-slot="sidebar-group" class="flex w-full min-w-0 flex-col">
                <nav aria-label="Navigasi admin" :class="containerCls">
                    <template v-for="item in navItems" :key="item.href">
                        <Tooltip>
                            <TooltipTrigger as-child>
                                <Link
                                    :href="item.href"
                                    :class="[
                                        rowCls,
                                        isActive(item)
                                            ? 'bg-sm-navy/[0.04] font-semibold text-sm-navy'
                                            : '',
                                    ]"
                                >
                                    <component
                                        :is="item.icon"
                                        class="size-5 shrink-0"
                                    />
                                    <span
                                        class="truncate group-data-[collapsible=icon]:hidden"
                                    >
                                        {{ item.title }}
                                    </span>
                                    <span
                                        v-if="isActive(item)"
                                        :class="activeBarCls"
                                        aria-hidden="true"
                                    />
                                    <span
                                        :class="dividerCls"
                                        aria-hidden="true"
                                    />
                                </Link>
                            </TooltipTrigger>
                            <TooltipContent
                                side="right"
                                align="center"
                                :hidden="state !== 'collapsed' || isMobile"
                            >
                                {{ item.title }}
                            </TooltipContent>
                        </Tooltip>
                    </template>
                </nav>
            </div>
        </SidebarContent>

        <SidebarFooter class="gap-2 border-t border-gray-100 p-3">
            <div
                class="flex items-center gap-2.5 px-1 group-data-[collapsible=icon]:justify-center group-data-[collapsible=icon]:px-0"
            >
                <span
                    class="flex size-8 shrink-0 items-center justify-center rounded-full bg-sm-navy text-xs font-semibold text-white"
                >
                    {{ getInitials(user?.name ?? 'Admin') }}
                </span>
                <div
                    class="min-w-0 flex-1 group-data-[collapsible=icon]:hidden"
                >
                    <p class="truncate text-xs font-semibold text-sm-navy">
                        {{ user?.name ?? 'Admin' }}
                    </p>
                    <p class="truncate text-[11px] text-gray-500">
                        {{ user?.email ?? '' }}
                    </p>
                </div>
            </div>

            <Tooltip>
                <TooltipTrigger as-child>
                    <button
                        type="button"
                        class="flex h-9 w-full items-center gap-2 rounded-lg px-2.5 text-xs font-medium text-sm-navy transition-colors group-data-[collapsible=icon]:justify-center group-data-[collapsible=icon]:px-0 hover:bg-red-50 hover:text-sm-red"
                        @click="logout"
                    >
                        <LogOut class="size-4 shrink-0" aria-hidden="true" />
                        <span class="group-data-[collapsible=icon]:hidden">
                            Keluar
                        </span>
                    </button>
                </TooltipTrigger>
                <TooltipContent
                    side="right"
                    align="center"
                    :hidden="state !== 'collapsed' || isMobile"
                >
                    Keluar
                </TooltipContent>
            </Tooltip>
        </SidebarFooter>
    </Sidebar>
</template>
