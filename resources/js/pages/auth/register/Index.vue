<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { login } from '@/routes';

/**
 * Halaman "Role Pick" — /register (BLOK A).
 *
 * Langkah pertama pendaftaran: pengguna MEMILIH PERAN. Setelah memilih,
 * pengguna diarahkan ke URL form yang berbeda per peran:
 *   - Event Organizer → /register/eo
 *   - Perusahaan      → /register/perusahaan
 *
 * KENAPA DIPISAH PER URL (bukan satu form dengan field dinamis):
 *   1. Field yang diminta berbeda (EO: nama event organizer; Perusahaan:
 *      nama perusahaan, NPWP, NIB). URL berbeda = halaman & validasi jelas.
 *   2. Tombol "Kembali" browser dan tautan yang dibagikan bekerja wajar.
 *   3. Setiap form bisa punya validasi sendiri tanpa logika bercabang.
 *
 * Halaman ini dirender TANPA AuthLayout (lihat app.ts → 'auth/register*'
 * mengembalikan null) karena desainnya full-screen navy #161E2F.
 *
 * Ukuran/warna diukur dari export Figma "Role pick.png" (1440×1024):
 * kartu 500×550, border 5px, radius 24, tombol 445×58 r14.
 */

const roles = [
    {
        href: '/register/eo',
        title: 'Event Organizer',
        subtitle: 'Untuk Komunitas & Penyelenggara Event',
        desc: 'Temukan dan kelola sponsor yang tepat untuk acara anda dengan rekomendasi yang transparan. Dapatkan pencocokan yang sesuai dengan kebutuhan acara anda.',
        features: [
            'Unggah proposal PDF (ekstraksi opsional)',
            'Dapatkan rekomendasi yang sesuai',
            'Kelola dan tracking proposal',
            'Akses laporan dan statistik event',
        ],
        icon: '/assets/ikon_role_eo.png',
    },
    {
        href: '/register/perusahaan',
        title: 'Perusahaan',
        subtitle: 'Untuk Brand & Corporate',
        desc: 'Temukan event yang sesuai dengan campaign anda dan bangun kolaborasi jangka panjang dengan komunitas dan penyelenggara event',
        features: [
            'Akses proposal event yang relevan',
            'Kelola Penawaran & Kerja Sama',
            'Pantau Pipeline dan Riwayat Kolaborasi',
            'Kelola Campaign',
        ],
        icon: '/assets/ikon_role_perusahaan.png',
    },
];
</script>

<template>
    <Head title="Daftar" />

    <div class="min-h-screen bg-sm-navy text-white">
        <div class="mx-auto w-full max-w-[1102px] px-4 pb-12 sm:pb-14">
            <div class="pt-10 sm:pt-16 lg:pt-[124px]">
                <!--
                    Heading tengah 40px bold. "Sponsor" merah di dalam kata
                    SponsorMatch (dua warna dalam satu kata = pola brand).
                -->
                <h1
                    class="text-center text-[28px] leading-tight font-bold sm:text-[40px]"
                >
                    Mulai Perjalanan di <span class="text-sm-red">Sponsor</span
                    ><span>Match</span>
                </h1>
                <!-- Sub-heading 2 baris; max-w memaksa wrap sebelum "SponsorMatch" seperti desain -->
                <p
                    class="mx-auto mt-3 max-w-[625px] text-center text-sm leading-relaxed text-white/90 sm:mt-[14px] sm:text-base sm:leading-[30px]"
                >
                    Pilih peran sesuai dengan kebutuhan anda untuk memperoleh
                    pengalaman terbaik di SponsorMatch
                </p>
            </div>

            <!-- Dua kartu peran — 500×550, border 5px, radius 24 (diukur dari Figma) -->
            <div
                class="mt-8 flex flex-col items-center gap-6 sm:mt-12 sm:gap-8 lg:mt-[64px] lg:flex-row lg:justify-center lg:gap-[70px]"
            >
                <div
                    v-for="r in roles"
                    :key="r.href"
                    class="flex min-h-[420px] w-full max-w-[500px] shrink-0 flex-col rounded-[24px] border-[4px] border-[#384358] bg-[linear-gradient(180deg,#384358_0%,#232D46_8%,#192134_100%)] transition-colors duration-200 focus-within:border-sm-red hover:border-sm-red sm:border-[5px] lg:min-h-[550px]"
                >
                    <div
                        class="flex h-full flex-1 flex-col px-5 pt-5 pb-6 sm:px-[22px] sm:pt-[20px] sm:pb-[34px]"
                    >
                        <!-- Baris judul: ikon peran (crop dari Figma, PNG transparan) + judul/subjudul -->
                        <div class="flex items-center gap-3 sm:gap-[13px]">
                            <img
                                :src="r.icon"
                                alt=""
                                class="h-12 w-12 shrink-0 object-contain sm:h-16 sm:w-16"
                            />
                            <div class="min-w-0">
                                <h3
                                    class="text-2xl leading-tight font-bold sm:text-[28px]"
                                >
                                    {{ r.title }}
                                </h3>
                                <p class="mt-1 text-sm sm:mt-1.5 sm:text-base">
                                    {{ r.subtitle }}
                                </p>
                            </div>
                        </div>

                        <!-- Deskripsi peran 16px leading 30px -->
                        <p
                            class="mt-3 text-sm leading-relaxed text-white/90 sm:mt-[10px] sm:text-base sm:leading-[30px]"
                        >
                            {{ r.desc }}
                        </p>

                        <!--
                            Daftar fitur: lingkaran peach Ø40 + centang knockout
                            #161E2F — pola identik dengan manfaat di Pricing.vue.
                        -->
                        <ul class="mt-3 mb-6 space-y-2 sm:mt-[10px]">
                            <li
                                v-for="f in r.features"
                                :key="f"
                                class="flex items-center gap-3 sm:gap-[13px]"
                            >
                                <span
                                    class="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-sm-peach sm:h-10 sm:w-10"
                                >
                                    <svg
                                        viewBox="0 0 24 24"
                                        class="h-4 w-4 sm:h-[18px] sm:w-[18px]"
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
                                <span class="text-sm sm:text-base">{{
                                    f
                                }}</span>
                            </li>
                        </ul>

                        <!-- Tombol full-width 58px r14 merah → buka form peran terkait -->
                        <Link
                            :href="r.href"
                            class="mt-auto grid h-[52px] w-full cursor-pointer place-items-center rounded-[14px] bg-sm-red text-sm font-semibold text-white transition-colors hover:bg-[#C41F31] focus-visible:ring-2 focus-visible:ring-sm-peach focus-visible:outline-none sm:h-[58px] sm:text-base"
                        >
                            Daftar Sekarang
                        </Link>
                    </div>
                </div>
            </div>

            <!-- "Kembali" ke landing page (link teks + panah kiri 18px, kiri-sejajar kartu) -->
            <Link
                href="/"
                class="mt-[52px] inline-flex items-center gap-[18px] text-base text-white transition-colors hover:text-sm-peach"
            >
                <ArrowLeft class="h-[18px] w-[18px]" aria-hidden="true" />
                Kembali
            </Link>
        </div>
    </div>
</template>
