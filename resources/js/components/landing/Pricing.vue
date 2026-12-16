<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useReveal } from '@/composables/useReveal';

export type LandingPricingConfig = {
    extraction_multiplier: number;
    premium_recommendations: number;
};

/**
 * Seksi "Langganan" (#langganan).
 *
 * Manfaat mengikuti sumber tunggal aplikasi:
 *   - config/subscription.php & config/extraction.php → angka batas & masa aktif.
 *   - BillingController::premiumFeatures() → daftar manfaat per peran.
 *
 * Harga tidak ditulis ulang di sini supaya tidak menyimpang dari config.
 * Tampilan: dua kartu berdampingan dengan tinggi sejajar di desktop,
 * bertumpuk di mobile.
 */
const props = defineProps<{
    pricingConfig?: LandingPricingConfig;
}>();

const extractionMultiplier = computed(() =>
    Math.max(1, props.pricingConfig?.extraction_multiplier ?? 3),
);

const premiumRecommendations = computed(() =>
    Math.max(1, props.pricingConfig?.premium_recommendations ?? 24),
);

const plans = computed(() => [
    {
        name: 'Premium EO',
        audience: 'Untuk Event Organizer',
        gradient: 'linear-gradient(180deg, #384358 0%, #161E2F 100%)',
        dividerClass: 'bg-sm-navy',
        buttonClass: 'bg-[#384358] hover:bg-[#414C63]',
        benefits: [
            'Semua fitur Reguler',
            'Unggah proposal tanpa batas mingguan',
            `Cakupan rekomendasi sponsor lebih luas (hingga ${premiumRecommendations.value} kandidat) & filter tersimpan`,
            'Daftar perusahaan dan notifikasi saat proposal dibuka',
            'Negosiasi balik (counter offer)',
            'Follow-up otomatis terjadwal ke mitra kolaborasi selesai (aktif saat penjadwalan server berjalan)',
            `Batas ekstraksi PDF lebih longgar (${extractionMultiplier.value}x batas Reguler)`,
            'Badge Premium pada profil publik',
        ],
    },
    {
        name: 'Premium Sponsor',
        audience: 'Untuk Perusahaan',
        gradient: 'linear-gradient(180deg, #541A2E 0%, #300409 100%)',
        dividerClass: 'bg-sm-red',
        buttonClass: 'bg-sm-red hover:bg-[#9C1625]',
        benefits: [
            'Semua fitur Reguler',
            'Penawaran dan campaign tanpa batas mingguan',
            `Cakupan rekomendasi event lebih luas (hingga ${premiumRecommendations.value} kandidat) & filter tersimpan`,
            'Insight EO pembuka campaign dan pengirim proposal',
            'Notifikasi proaktif match proposal baru',
            `Batas ekstraksi PDF lebih longgar (${extractionMultiplier.value}x batas Reguler)`,
            'Badge Premium pada profil publik',
        ],
    },
]);

// Animasi reveal: aktif saat masuk viewport, reset saat keluar (animasi berulang).
const { el: sectionEl, revealed } = useReveal(0.25);
</script>

<template>
    <section
        id="langganan"
        ref="sectionEl"
        class="flex min-h-svh snap-start scroll-mt-16 items-center bg-sm-navy font-jakarta text-white"
    >
        <div class="mx-auto w-full max-w-[1200px] px-5 py-16 lg:px-10 lg:py-20">
            <!-- Header seksi: rata tengah, ukuran diselaraskan dengan seksi lain. -->
            <div
                class="mx-auto max-w-[820px] text-center transition-all duration-700 ease-out"
                :class="
                    revealed
                        ? 'translate-y-0 opacity-100'
                        : 'translate-y-8 opacity-0'
                "
            >
                <h2
                    class="font-poppins text-3xl leading-tight font-bold sm:text-4xl lg:text-[40px]"
                >
                    Tingkatkan Peluang
                    <span class="text-sm-red">Kerja Sama Anda</span>
                </h2>
                <p
                    class="mx-auto mt-4 max-w-[620px] text-sm leading-7 text-white/85 sm:text-base"
                >
                    Pilih premium sesuai dengan peran anda dan dapatkan akses
                    fitur lengkap untuk hasil yang lebih maksimal
                </p>
                <p class="mt-7 text-sm font-semibold sm:text-base">
                    Pilih paket sesuai peran Anda:
                </p>
            </div>

            <!--
                Grid 2 kolom sejajar di ≥1024px dengan items-stretch + flex-col h-full
                agar tinggi kedua kartu selalu sama meski jumlah poin berbeda.
            -->
            <div
                class="mx-auto mt-9 grid max-w-[900px] grid-cols-1 gap-8 lg:grid-cols-2 lg:items-stretch lg:gap-12"
            >
                <div
                    v-for="(plan, index) in plans"
                    :key="plan.name"
                    class="mx-auto flex h-full w-full max-w-[420px] flex-col rounded-3xl border border-sm-amber shadow-[0_4px_12px_rgba(0,0,0,0.3)] transition-all duration-500 ease-out lg:max-w-none"
                    :class="
                        revealed
                            ? 'translate-y-0 opacity-100'
                            : 'translate-y-6 opacity-0'
                    "
                    :style="{
                        background: plan.gradient,
                        transitionDelay: `${150 + index * 120}ms`,
                    }"
                >
                    <!-- Nama paket + target pengguna -->
                    <div class="px-6 pt-7">
                        <h3 class="font-poppins text-xl font-bold sm:text-2xl">
                            {{ plan.name }}
                        </h3>
                        <p class="mt-1 text-sm text-white/85 sm:text-base">
                            {{ plan.audience }}
                        </p>
                    </div>

                    <!-- Divider -->
                    <div
                        class="mx-5 mt-5 h-0.5"
                        :class="plan.dividerClass"
                    ></div>

                    <!-- Manfaat premium sesuai fitur yang benar-benar tersedia -->
                    <ul class="mt-6 flex-1 space-y-4 pr-5 pl-5">
                        <li
                            v-for="benefit in plan.benefits"
                            :key="benefit"
                            class="flex items-start gap-3"
                        >
                            <span
                                class="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-sm-peach"
                            >
                                <svg
                                    viewBox="0 0 24 24"
                                    class="h-3.5 w-3.5"
                                    fill="none"
                                    stroke="#161E2F"
                                    stroke-width="3"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    aria-hidden="true"
                                >
                                    <path d="M5 13l4 4L19 7" />
                                </svg>
                            </span>
                            <span
                                class="text-sm leading-6 font-medium sm:text-base"
                                >{{ benefit }}</span
                            >
                        </li>
                    </ul>

                    <!-- Divider sebelum blok harga -->
                    <div
                        class="mx-5 mt-7 h-0.5"
                        :class="plan.dividerClass"
                    ></div>

                    <!-- Harga & masa aktif dibaca di halaman Langganan -->
                    <div
                        class="flex flex-col items-stretch gap-4 px-5 py-5 sm:flex-row sm:items-center sm:justify-between sm:px-6 sm:py-6"
                    >
                        <div class="min-w-0">
                            <p class="text-xs text-white/85">Harga terbaru</p>
                            <p
                                class="mt-1 font-poppins text-base leading-snug font-bold sm:text-xl sm:leading-none"
                            >
                                Lihat di halaman Langganan
                            </p>
                        </div>
                        <Link
                            href="/register"
                            class="inline-flex h-11 w-full shrink-0 items-center justify-center rounded-xl font-poppins text-sm font-semibold text-white transition-colors sm:w-[140px]"
                            :class="plan.buttonClass"
                        >
                            Pilih Paket
                        </Link>
                    </div>
                </div>
            </div>
        </div>
    </section>
</template>
