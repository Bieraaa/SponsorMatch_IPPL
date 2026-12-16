<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import { Spinner } from '@/components/ui/spinner';
import { login } from '@/routes';
import { email } from '@/routes/password';

defineProps<{
    status?: string;
}>();
</script>

<template>
    <Head title="Lupa Password" />

    <div
        class="flex min-h-svh items-center justify-center bg-sm-navy px-4 py-10"
    >
        <div class="w-full max-w-lg rounded-2xl bg-white p-5 shadow-xl sm:p-9">
            <div class="text-center">
                <img
                    src="/assets/logo.png"
                    alt="SponsorMatch"
                    class="mx-auto h-10 w-auto"
                />
                <h1 class="mt-6 text-2xl font-bold text-sm-navy sm:text-3xl">
                    Lupa Password?
                </h1>
                <p class="mt-2 text-sm leading-relaxed text-sm-card/75">
                    Masukkan email akun kamu untuk menerima tautan pengaturan
                    ulang kata sandi.
                </p>
            </div>

            <div
                v-if="status"
                class="mt-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-center text-sm font-medium text-emerald-700"
            >
                {{ status }}
            </div>

            <Form
                v-bind="email.form()"
                v-slot="{ errors, processing }"
                class="mt-6 space-y-5"
            >
                <div>
                    <label
                        for="email"
                        class="block text-xs font-semibold text-sm-navy uppercase"
                    >
                        Alamat Email
                    </label>
                    <input
                        id="email"
                        type="email"
                        name="email"
                        autocomplete="email"
                        required
                        v-focus
                        placeholder="nama@domain.com"
                        class="mt-1.5 h-12 w-full rounded-xl border border-gray-300 bg-white px-4 text-sm text-sm-navy outline-none focus:border-sm-red"
                    />
                    <InputError :message="errors.email" class="mt-1.5" />
                </div>

                <button
                    type="submit"
                    :disabled="processing"
                    data-test="email-password-reset-link-button"
                    class="flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-sm-red text-sm font-semibold text-white transition-colors hover:bg-sm-red-dark disabled:opacity-70"
                >
                    <Spinner v-if="processing" class="h-4 w-4" />
                    Kirim Tautan Reset Password
                </button>
            </Form>

            <div class="mt-6 text-center">
                <Link
                    :href="login()"
                    class="inline-flex items-center gap-1.5 text-sm font-semibold text-sm-navy transition-colors hover:text-sm-red"
                >
                    <ArrowLeft class="size-4" />
                    Kembali ke halaman masuk
                </Link>
            </div>
        </div>
    </div>
</template>
