<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { CircleAlert, LogOut, Mail, ShieldAlert } from '@lucide/vue';

const props = defineProps<{
    account: {
        name: string;
        email: string;
        status: 'active' | 'suspended' | 'banned' | null;
        status_label: string | null;
        is_banned: boolean;
        is_suspended: boolean;
        sanction_type: string | null;
        sanction_type_label: string | null;
        reason: string | null;
        starts_at: string | null;
        ends_at: string | null;
    };
    contact: {
        email: string;
        hours: string;
    };
}>();

function logout(): void {
    router.post('/logout');
}

function formatDate(value: string | null): string | null {
    if (!value) {
        return null;
    }

    return new Intl.DateTimeFormat('id-ID', {
        dateStyle: 'long',
        timeStyle: 'short',
    }).format(new Date(value));
}
</script>

<template>
    <Head title="Status Akun" />

    <div
        class="flex min-h-svh items-center justify-center bg-sm-navy px-4 py-10"
    >
        <div class="w-full max-w-xl rounded-2xl bg-white p-5 shadow-xl sm:p-7">
            <div class="flex items-start gap-3">
                <span
                    class="flex size-11 shrink-0 items-center justify-center rounded-full"
                    :class="
                        props.account.is_banned
                            ? 'bg-red-100 text-sm-red'
                            : 'bg-amber-100 text-amber-700'
                    "
                >
                    <ShieldAlert
                        v-if="props.account.is_banned"
                        class="size-5"
                    />
                    <CircleAlert v-else class="size-5" />
                </span>
                <div>
                    <p
                        class="text-xs font-semibold tracking-wide text-sm-card/60 uppercase"
                    >
                        Status akun
                    </p>
                    <h1 class="mt-1 text-2xl font-semibold text-sm-navy">
                        {{ props.account.status_label ?? 'Tidak aktif' }}
                    </h1>
                </div>
            </div>

            <p class="mt-5 text-sm leading-relaxed text-sm-card/80">
                <template v-if="props.account.is_banned">
                    Akun kamu diblokir sehingga tidak dapat memakai fitur
                    SponsorMatch. Kamu masih bisa membaca alasan di bawah dan
                    menghubungi admin.
                </template>
                <template v-else>
                    Akun kamu ditangguhkan sementara. Fitur utama tidak dapat
                    dipakai sampai penangguhan berakhir atau dicabut admin.
                </template>
            </p>

            <dl class="mt-6 space-y-3 rounded-xl bg-[#F7F8FA] p-4 text-sm">
                <div>
                    <dt class="text-xs font-semibold text-sm-card/60">
                        Nama akun
                    </dt>
                    <dd class="mt-0.5 text-sm-navy">
                        {{ props.account.name }}
                    </dd>
                </div>
                <div>
                    <dt class="text-xs font-semibold text-sm-card/60">Email</dt>
                    <dd class="mt-0.5 text-sm-navy">
                        {{ props.account.email }}
                    </dd>
                </div>
                <div v-if="props.account.sanction_type_label">
                    <dt class="text-xs font-semibold text-sm-card/60">
                        Jenis sanksi
                    </dt>
                    <dd class="mt-0.5 text-sm-navy">
                        {{ props.account.sanction_type_label }}
                    </dd>
                </div>
                <div v-if="props.account.reason">
                    <dt class="text-xs font-semibold text-sm-card/60">
                        Alasan
                    </dt>
                    <dd class="mt-0.5 leading-relaxed text-sm-navy">
                        {{ props.account.reason }}
                    </dd>
                </div>
                <div v-if="formatDate(props.account.starts_at)">
                    <dt class="text-xs font-semibold text-sm-card/60">
                        Sanksi berlaku sejak
                    </dt>
                    <dd class="mt-0.5 text-sm-navy">
                        {{ formatDate(props.account.starts_at) }}
                    </dd>
                </div>
                <div v-if="formatDate(props.account.ends_at)">
                    <dt class="text-xs font-semibold text-sm-card/60">
                        Penangguhan berakhir
                    </dt>
                    <dd class="mt-0.5 text-sm-navy">
                        {{ formatDate(props.account.ends_at) }}
                    </dd>
                </div>
            </dl>

            <div class="mt-5 rounded-xl border border-sm-navy/10 p-4 text-sm">
                <p class="font-semibold text-sm-navy">Butuh bantuan?</p>
                <p class="mt-1 text-sm-card/75">
                    Hubungi admin di
                    <a
                        :href="`mailto:${props.contact.email}`"
                        class="font-semibold text-sm-red underline underline-offset-4"
                    >
                        {{ props.contact.email }}
                    </a>
                    pada {{ props.contact.hours }}.
                </p>
                <p
                    class="mt-2 flex items-center gap-1.5 text-xs text-sm-card/60"
                >
                    <Mail class="size-3.5" aria-hidden="true" />
                    Sertakan email akun kamu agar admin lebih cepat menemukan
                    data.
                </p>
            </div>

            <button
                type="button"
                class="mt-6 flex h-11 w-full items-center justify-center gap-2 rounded-lg border border-sm-navy/20 text-sm font-semibold text-sm-navy hover:bg-sm-navy/5"
                @click="logout"
            >
                <LogOut class="size-4" aria-hidden="true" />
                Keluar
            </button>
        </div>
    </div>
</template>
