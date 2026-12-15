<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const navLinks = [
    { label: 'Beranda', href: '#beranda' },
    { label: 'Tentang', href: '#tentang' },
    { label: 'Langganan', href: '#langganan' },
    { label: 'FAQ', href: '#faq' },
];

const page = usePage();

const authUser = computed(
    () =>
        (page.props.auth as { user?: { role?: string } | null } | undefined)
            ?.user ?? null,
);

const accountLinks = computed(() =>
    authUser.value
        ? [
              {
                  label: 'Dashboard',
                  href:
                      authUser.value.role === 'admin'
                          ? '/admin/dashboard'
                          : '/dashboard',
              },
          ]
        : [
              { label: 'Masuk', href: '/login' },
              { label: 'Daftar', href: '/register' },
          ],
);
</script>

<template>
    <footer
        class="snap-end border-t border-white/5 bg-sm-footer font-jakarta text-sm-navy"
    >
        <div class="mx-auto max-w-[1440px] px-5 py-10 lg:px-10">
            <div class="grid gap-10 md:grid-cols-[1.5fr_1fr_1fr_auto]">
                <!-- Brand -->
                <div>
                    <img
                        src="/assets/logo_sponsormatch_lengkap.svg"
                        alt="SponsorMatch"
                        class="h-8 w-auto"
                    />
                    <p class="mt-4 max-w-xs text-sm leading-6 text-sm-navy/70">
                        Membantu event organizer menemukan dan mengelola sponsor
                        melalui rekomendasi dan pencocokan yang transparan.
                    </p>
                </div>

                <!-- Navigasi -->
                <div>
                    <h3 class="font-poppins text-sm font-semibold">Navigasi</h3>
                    <ul class="mt-4 space-y-3 text-sm">
                        <li v-for="item in navLinks" :key="item.href">
                            <a
                                :href="item.href"
                                class="text-sm-navy/70 transition-colors hover:text-sm-red"
                            >
                                {{ item.label }}
                            </a>
                        </li>
                    </ul>
                </div>

                <!-- Akun -->
                <div>
                    <h3 class="font-poppins text-sm font-semibold">Akun</h3>
                    <ul class="mt-4 space-y-3 text-sm">
                        <li v-for="item in accountLinks" :key="item.href">
                            <Link
                                :href="item.href"
                                class="text-sm-navy/70 transition-colors hover:text-sm-red"
                            >
                                {{ item.label }}
                            </Link>
                        </li>
                    </ul>
                </div>

                <!-- Kontak -->
                <div>
                    <h3 class="font-poppins text-sm font-semibold">
                        Hubungi Kami
                    </h3>
                    <div class="mt-4 flex items-center gap-3">
                        <a
                            href="mailto:hello@sponsormatch.id"
                            aria-label="Email SponsorMatch"
                            class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-sm-navy transition-colors hover:bg-sm-red"
                        >
                            <img
                                src="/assets/vector_email_putih.svg"
                                alt=""
                                class="h-4 w-4"
                            />
                        </a>
                        <a
                            href="mailto:hello@sponsormatch.id"
                            class="text-sm text-sm-navy/80 transition-colors hover:text-sm-red"
                        >
                            hello@sponsormatch.id
                        </a>
                    </div>
                </div>
            </div>

            <hr class="my-7 border-sm-navy/10" />

            <p class="text-center text-xs text-sm-navy/60">
                © 2026 SponsorMatch. Seluruh hak cipta dilindungi.
            </p>
        </div>
    </footer>
</template>
