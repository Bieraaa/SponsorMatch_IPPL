<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { Bookmark, Crown } from '@lucide/vue';
import { computed, ref } from 'vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import type { SharedPlan } from '@/lib/subscription';

const props = withDefaults(
    defineProps<{
        targetUserId: number;
        bookmarked?: boolean;
        compact?: boolean;
    }>(),
    {
        bookmarked: false,
        compact: false,
    },
);

const page = usePage();
const plan = computed<SharedPlan | undefined>(
    () => page.props.plan as SharedPlan | undefined,
);
const isPremium = computed(() => Boolean(plan.value?.is_premium));

const busy = ref(false);
const upgradeOpen = ref(false);

function handleClick(): void {
    if (busy.value) {
        return;
    }

    if (props.bookmarked) {
        busy.value = true;
        router.delete(`/bookmarks/${props.targetUserId}`, {
            preserveScroll: true,
            onFinish: () => {
                busy.value = false;
            },
        });

        return;
    }

    if (!isPremium.value) {
        upgradeOpen.value = true;

        return;
    }

    busy.value = true;
    router.post(
        '/bookmarks',
        { target_user_id: props.targetUserId },
        {
            preserveScroll: true,
            onFinish: () => {
                busy.value = false;
            },
        },
    );
}
</script>

<template>
    <button
        type="button"
        :disabled="busy"
        :aria-pressed="bookmarked ? 'true' : 'false'"
        :title="
            bookmarked
                ? 'Hapus dari Mitra Tersimpan'
                : isPremium
                  ? 'Simpan ke Mitra Tersimpan'
                  : 'Fitur khusus Premium'
        "
        class="inline-flex items-center justify-center gap-1.5 rounded-lg border font-semibold transition-colors disabled:cursor-not-allowed disabled:opacity-60"
        :class="[
            compact ? 'h-9 px-2.5 text-xs' : 'px-3 py-2 text-xs',
            bookmarked
                ? 'border-amber-300 bg-amber-50 text-amber-800 hover:bg-amber-100'
                : 'border-gray-200 bg-white text-sm-navy hover:bg-gray-50',
        ]"
        @click.stop="handleClick"
    >
        <Bookmark
            class="size-3.5 shrink-0"
            :class="bookmarked ? 'fill-amber-500 text-amber-600' : ''"
        />
        <span v-if="!compact">{{ bookmarked ? 'Tersimpan' : 'Simpan' }}</span>
    </button>

    <Dialog :open="upgradeOpen" @update:open="upgradeOpen = $event">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle
                    class="flex items-center gap-2 text-base font-semibold text-sm-navy"
                >
                    <Crown class="size-4 text-amber-500" />
                    Simpan Mitra dengan Premium
                </DialogTitle>
                <DialogDescription
                    class="text-xs leading-relaxed text-sm-card/75"
                >
                    Fitur bookmark mitra potensial tersedia khusus untuk akun
                    Premium. Upgrade paket untuk menyimpan profil perusahaan
                    atau Event Organizer favorit beserta catatan tindak lanjut.
                </DialogDescription>
            </DialogHeader>
            <DialogFooter class="gap-2 sm:justify-end">
                <button
                    type="button"
                    class="rounded-lg border border-gray-200 px-3 py-2 text-xs font-semibold text-sm-navy hover:bg-gray-50"
                    @click="upgradeOpen = false"
                >
                    Nanti saja
                </button>
                <Link
                    href="/billing"
                    class="inline-flex items-center gap-1.5 rounded-lg bg-sm-red px-4 py-2 text-xs font-semibold text-white hover:bg-sm-red-dark"
                >
                    <Crown class="size-3.5" />
                    Lihat Paket Premium
                </Link>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
