<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ArrowRight, CircleAlert, UserCheck, X } from '@lucide/vue';
import { computed, ref, watch } from 'vue';

type OnboardingInfo = {
    is_verified: boolean;
    profile_incomplete: boolean;
    missing_profile_fields: string[];
    profile_url: string;
    verification_url: string;
};

/**
 * Banner arahan onboarding & verifikasi untuk Event Organizer dan Perusahaan.
 *
 * - Belum terverifikasi: akun bisa melihat halaman fitur dan membuat/mengubah
 *   draft (draft proposal untuk EO, draft campaign untuk perusahaan), tetapi
 *   untuk menerbitkan/mengirim/menerima proposal wajib menyelesaikan verifikasi
 *   di halaman Profil. Sekaligus mengingatkan bila profil belum lengkap.
 * - Sudah terverifikasi tetapi profil belum lengkap: tampilkan arahan melengkapi
 *   profil di `/settings/profile`.
 */
const page = usePage();

const currentPath = computed(() => (page.url ?? '').split('?')[0]);

const user = computed(() => page.props.auth.user);

const onboarding = computed<OnboardingInfo | null>(
    () =>
        (page.props as { onboarding?: OnboardingInfo | null }).onboarding ??
        null,
);

const isParticipant = computed(
    () => user.value?.role === 'sponsor' || user.value?.role === 'eo',
);

const verificationStatus = computed(
    () => user.value?.verification_status ?? null,
);

const verificationDismissKey = computed(() =>
    user.value?.id
        ? `sponsormatch:dismiss-verify-banner:${user.value.id}:${verificationStatus.value ?? 'unsubmitted'}`
        : null,
);

const profileDismissKey = computed(() =>
    user.value?.id
        ? `sponsormatch:dismiss-profile-banner:${user.value.id}`
        : null,
);

const dismissedVerification = ref(false);
const dismissedProfile = ref(false);

function syncDismissedFlags(): void {
    if (typeof window === 'undefined') {
        return;
    }

    try {
        dismissedVerification.value = verificationDismissKey.value
            ? window.localStorage.getItem(verificationDismissKey.value) === '1'
            : false;
        dismissedProfile.value = profileDismissKey.value
            ? window.localStorage.getItem(profileDismissKey.value) === '1'
            : false;
    } catch {
        dismissedVerification.value = false;
        dismissedProfile.value = false;
    }
}

watch(
    [verificationDismissKey, profileDismissKey],
    () => {
        syncDismissedFlags();
    },
    { immediate: true },
);

function dismissVerificationBanner(): void {
    dismissedVerification.value = true;
    if (typeof window !== 'undefined' && verificationDismissKey.value) {
        try {
            window.localStorage.setItem(verificationDismissKey.value, '1');
        } catch {
            // Abaikan bila localStorage tidak tersedia.
        }
    }
}

function dismissProfileBanner(): void {
    dismissedProfile.value = true;
    if (typeof window !== 'undefined' && profileDismissKey.value) {
        try {
            window.localStorage.setItem(profileDismissKey.value, '1');
        } catch {
            // Abaikan bila localStorage tidak tersedia.
        }
    }
}

const needsVerification = computed(
    () =>
        isParticipant.value &&
        verificationStatus.value !== 'verified' &&
        !dismissedVerification.value,
);

const missingFields = computed(
    () => onboarding.value?.missing_profile_fields ?? [],
);

const needsProfileOnly = computed(
    () =>
        isParticipant.value &&
        verificationStatus.value === 'verified' &&
        Boolean(onboarding.value?.profile_incomplete) &&
        !dismissedProfile.value &&
        !currentPath.value.startsWith('/settings/profile'),
);

const isOnProfilePage = computed(() =>
    currentPath.value.startsWith('/settings/profile'),
);

const ctaHref = computed(() =>
    needsVerification.value
        ? (onboarding.value?.verification_url ??
          '/settings/profile#verifikasi-akun')
        : (onboarding.value?.profile_url ?? '/settings/profile'),
);

const ctaLabel = computed(() => {
    if (!needsVerification.value) {
        return 'Lengkapi Profil';
    }

    if (verificationStatus.value === 'pending') {
        return isOnProfilePage.value
            ? 'Lihat Bagian Verifikasi'
            : 'Lihat Status Verifikasi';
    }

    return missingFields.value.length > 0
        ? 'Lengkapi Profil & Verifikasi'
        : 'Lengkapi Verifikasi';
});

const roleDraftHint = computed(() =>
    user.value?.role === 'sponsor'
        ? 'Kamu bisa melihat fitur dan menyimpan draft campaign, namun menerbitkan campaign serta menerima atau menawar proposal membutuhkan verifikasi akun.'
        : 'Kamu bisa melihat fitur dan menyimpan draft proposal, namun menerbitkan dan mengirim proposal membutuhkan verifikasi akun.',
);
</script>

<template>
    <div
        v-if="needsVerification"
        class="shrink-0 border-b border-amber-200 bg-amber-50"
        role="status"
    >
        <div
            class="mx-auto flex w-full max-w-[1180px] flex-col gap-2 px-4 py-3 text-xs text-amber-900 sm:flex-row sm:items-center sm:justify-between xl:px-0"
        >
            <div class="flex items-start gap-2">
                <CircleAlert
                    class="mt-0.5 size-4 shrink-0"
                    aria-hidden="true"
                />
                <div class="space-y-0.5">
                    <p>
                        <span class="font-semibold">
                            {{
                                verificationStatus === 'pending'
                                    ? 'Verifikasi akun sedang ditinjau admin.'
                                    : 'Akun belum terverifikasi.'
                            }}
                        </span>
                        {{ roleDraftHint }}
                    </p>
                    <p
                        v-if="missingFields.length > 0"
                        class="text-[11px] text-amber-900/85"
                    >
                        Sekalian lengkapi profil kamu di halaman Profil:
                        <span class="font-medium">{{
                            missingFields.join(', ')
                        }}</span
                        >.
                    </p>
                </div>
            </div>

            <div class="flex shrink-0 items-center gap-2">
                <a
                    v-if="isOnProfilePage"
                    href="#verifikasi-akun"
                    class="inline-flex w-fit shrink-0 items-center gap-1.5 rounded-lg bg-amber-900 px-3 py-2 text-xs font-semibold text-white transition-colors hover:bg-amber-950"
                >
                    {{ ctaLabel }}
                    <ArrowRight class="size-3.5" aria-hidden="true" />
                </a>
                <Link
                    v-else
                    :href="ctaHref"
                    class="inline-flex w-fit shrink-0 items-center gap-1.5 rounded-lg bg-amber-900 px-3 py-2 text-xs font-semibold text-white transition-colors hover:bg-amber-950"
                >
                    {{ ctaLabel }}
                    <ArrowRight class="size-3.5" aria-hidden="true" />
                </Link>
                <button
                    type="button"
                    aria-label="Tutup peringatan"
                    class="inline-flex h-8 items-center gap-1 rounded-lg border border-amber-300 bg-white/70 px-2.5 text-xs font-medium text-amber-900 transition-colors hover:bg-amber-100"
                    @click="dismissVerificationBanner"
                >
                    <span>Nanti saja</span>
                    <X class="size-3.5" aria-hidden="true" />
                </button>
            </div>
        </div>
    </div>

    <div
        v-else-if="needsProfileOnly"
        class="shrink-0 border-b border-blue-200 bg-blue-50"
        role="status"
    >
        <div
            class="mx-auto flex w-full max-w-[1180px] flex-col gap-2 px-4 py-3 text-xs text-blue-900 sm:flex-row sm:items-center sm:justify-between xl:px-0"
        >
            <p class="flex items-start gap-2">
                <UserCheck class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                <span>
                    <span class="font-semibold">Profil belum lengkap.</span>
                    Lengkapi
                    <span class="font-medium">{{
                        missingFields.join(', ')
                    }}</span>
                    di halaman Profil agar akun kamu tampil lebih meyakinkan
                    bagi mitra.
                </span>
            </p>

            <div class="flex shrink-0 items-center gap-2">
                <Link
                    :href="ctaHref"
                    class="inline-flex w-fit shrink-0 items-center gap-1.5 rounded-lg bg-sm-navy px-3 py-2 text-xs font-semibold text-white transition-colors hover:bg-sm-card"
                >
                    {{ ctaLabel }}
                    <ArrowRight class="size-3.5" aria-hidden="true" />
                </Link>
                <button
                    type="button"
                    aria-label="Tutup pengingat lengkapi profil"
                    class="inline-flex h-8 items-center gap-1 rounded-lg border border-blue-200 bg-white/80 px-2.5 text-xs font-medium text-blue-900 transition-colors hover:bg-blue-100"
                    @click="dismissProfileBanner"
                >
                    <span>Nanti saja</span>
                    <X class="size-3.5" aria-hidden="true" />
                </button>
            </div>
        </div>
    </div>
</template>
