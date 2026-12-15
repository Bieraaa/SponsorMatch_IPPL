<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Spinner } from '@/components/ui/spinner';
import { login } from '@/routes';
import { update } from '@/routes/password';

const props = defineProps<{
    token: string;
    email: string;
    passwordRules: string;
}>();

const inputEmail = ref(props.email);
</script>

<template>
    <Head title="Atur Ulang Password" />

    <div
        class="flex min-h-svh items-center justify-center bg-sm-navy px-4 py-10"
    >
        <div class="w-full max-w-lg rounded-2xl bg-white p-7 shadow-xl sm:p-9">
            <div class="text-center">
                <img
                    src="/assets/logo.png"
                    alt="SponsorMatch"
                    class="mx-auto h-10 w-auto"
                />
                <h1 class="mt-6 text-2xl font-bold text-sm-navy sm:text-3xl">
                    Atur Ulang Password
                </h1>
                <p class="mt-2 text-sm leading-relaxed text-sm-card/75">
                    Masukkan kata sandi baru untuk akun kamu di bawah ini.
                </p>
            </div>

            <Form
                v-bind="update.form()"
                :transform="(data) => ({ ...data, token, email })"
                :reset-on-success="['password', 'password_confirmation']"
                v-slot="{ errors, processing }"
                class="mt-6 space-y-5"
            >
                <div>
                    <label
                        for="email"
                        class="block text-xs font-semibold text-sm-navy uppercase"
                    >
                        Email
                    </label>
                    <input
                        id="email"
                        v-model="inputEmail"
                        type="email"
                        name="email"
                        autocomplete="email"
                        readonly
                        class="mt-1.5 h-12 w-full rounded-xl border border-gray-200 bg-gray-50 px-4 text-sm text-sm-card/80 outline-none"
                    />
                    <InputError :message="errors.email" class="mt-1.5" />
                </div>

                <div>
                    <label
                        for="password"
                        class="block text-xs font-semibold text-sm-navy uppercase"
                    >
                        Kata Sandi Baru
                    </label>
                    <PasswordInput
                        id="password"
                        name="password"
                        autocomplete="new-password"
                        class="mt-1.5 block h-12 w-full rounded-xl"
                        autofocus
                        placeholder="Masukkan kata sandi baru"
                        :passwordrules="passwordRules"
                    />
                    <InputError :message="errors.password" class="mt-1.5" />
                </div>

                <div>
                    <label
                        for="password_confirmation"
                        class="block text-xs font-semibold text-sm-navy uppercase"
                    >
                        Konfirmasi Kata Sandi
                    </label>
                    <PasswordInput
                        id="password_confirmation"
                        name="password_confirmation"
                        autocomplete="new-password"
                        class="mt-1.5 block h-12 w-full rounded-xl"
                        placeholder="Ulangi kata sandi baru"
                        :passwordrules="passwordRules"
                    />
                    <InputError
                        :message="errors.password_confirmation"
                        class="mt-1.5"
                    />
                </div>

                <button
                    type="submit"
                    :disabled="processing"
                    data-test="reset-password-button"
                    class="flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-sm-red text-sm font-semibold text-white transition-colors hover:bg-sm-red-dark disabled:opacity-70"
                >
                    <Spinner v-if="processing" class="h-4 w-4" />
                    Simpan Password Baru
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
