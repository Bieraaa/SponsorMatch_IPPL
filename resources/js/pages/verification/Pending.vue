<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    CheckCircle2,
    Clock,
    FileCheck2,
    LogOut,
    RotateCcw,
    ShieldCheck,
    Upload,
    XCircle,
} from '@lucide/vue';
import { computed, type Component } from 'vue';

type DocumentRequirement = { type: string; label: string; required: boolean };
type TextFieldRequirement = { name: string; label: string; required: boolean };
type SubmissionDoc = {
    id: number;
    document_type: string;
    original_name: string | null;
    mime_type: string | null;
    file_size: number | null;
    version: number;
    review_status: string;
    review_note: string | null;
};

const props = defineProps<{
    verification: {
        status: string;
        status_label: string;
        can_edit_identity: boolean;
        is_rejected: boolean;
        is_revision: boolean;
        is_pending: boolean;
        is_verified: boolean;
    };
    requirements: DocumentRequirement[];
    text_field_requirements?: TextFieldRequirement[];
    text_field_values?: Record<string, string | null>;
    number_types: string[];
    number_values: Record<string, string | null>;
    submission: {
        id: number;
        type: string;
        status: string;
        version: number;
        submitted_at: string | null;
        review_note: string | null;
        rejection_reason: string | null;
        documents: SubmissionDoc[];
    } | null;
    contact: { email: string; hours: string };
}>();

const textFieldRequirements = props.text_field_requirements ?? [];
const textFieldValues = props.text_field_values ?? {};

const form = useForm({
    type: 'initial' as 'initial' | 'change',
    numbers: Object.fromEntries(
        props.number_types.map((t) => [t, props.number_values[t] ?? '']),
    ) as Record<string, string>,
    text_fields: Object.fromEntries(
        textFieldRequirements.map((f) => [
            f.name,
            textFieldValues[f.name] ?? '',
        ]),
    ) as Record<string, string>,
    documents: Object.fromEntries(
        props.requirements.map((r) => [r.type, null as File | null]),
    ) as Record<string, File | null>,
});

const icon = computed<Component>(() => {
    if (props.verification.is_rejected) return XCircle;
    if (props.verification.is_revision) return RotateCcw;
    if (props.verification.is_pending) return Clock;
    return FileCheck2;
});

const description = computed(() => {
    if (props.verification.is_rejected)
        return 'Pengajuan verifikasi ditolak. Perbaiki data/dokumen lalu ajukan kembali.';
    if (props.verification.is_revision)
        return 'Admin meminta revisi. Perbaiki data/dokumen yang diminta, lalu ajukan ulang.';
    if (props.verification.is_pending)
        return 'Pengajuan verifikasi sedang diperiksa admin. Kamu akan mendapat notifikasi setelah keputusan dibuat.';
    if (props.verification.is_verified)
        return 'Akun kamu sudah terverifikasi. Kamu bisa mengajukan perubahan data jika diperlukan.';
    return 'Untuk memakai fitur utama SponsorMatch, lengkapi identitas dan unggah dokumen verifikasi.';
});

function onFileChange(type: string, event: Event): void {
    const input = event.target as HTMLInputElement;
    form.documents[type] = input.files?.[0] ?? null;
}

function submit(): void {
    form.type = props.verification.is_verified ? 'change' : 'initial';
    form.post('/verification', {
        forceFormData: true,
        preserveScroll: true,
    });
}

function logout(): void {
    router.post('/logout');
}

const canSubmit = computed(() => !props.verification.is_pending);
</script>

<template>
    <Head title="Verifikasi Identitas" />

    <div class="min-h-svh bg-sm-navy px-4 py-10">
        <div class="mx-auto w-full max-w-3xl">
            <div class="rounded-2xl bg-white p-7 shadow-xl">
                <div class="flex items-start gap-3">
                    <span
                        class="flex size-11 shrink-0 items-center justify-center rounded-full bg-sm-navy/5 text-sm-navy"
                    >
                        <component :is="icon" class="size-5" />
                    </span>
                    <div>
                        <p
                            class="text-xs font-semibold tracking-wide text-sm-card/60 uppercase"
                        >
                            Verifikasi identitas
                        </p>
                        <h1 class="mt-1 text-2xl font-semibold text-sm-navy">
                            {{ props.verification.status_label }}
                        </h1>
                    </div>
                </div>

                <p class="mt-5 text-sm leading-relaxed text-sm-card/80">
                    {{ description }}
                </p>

                <div
                    v-if="
                        props.submission?.review_note ||
                        props.submission?.rejection_reason
                    "
                    class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
                >
                    <p class="font-semibold">Catatan admin</p>
                    <p class="mt-1 whitespace-pre-line">
                        {{
                            props.submission.review_note ||
                            props.submission.rejection_reason
                        }}
                    </p>
                </div>

                <div
                    v-if="props.submission?.documents?.length"
                    class="mt-6 rounded-xl bg-[#F7F8FA] p-4"
                >
                    <p
                        class="text-xs font-semibold tracking-wide text-sm-card/60 uppercase"
                    >
                        Dokumen pengajuan terakhir
                    </p>
                    <ul class="mt-2 space-y-2 text-sm">
                        <li
                            v-for="doc in props.submission.documents"
                            :key="doc.id"
                            class="flex items-center justify-between gap-3 rounded-lg bg-white px-3 py-2"
                        >
                            <div>
                                <p class="font-medium text-sm-navy">
                                    {{ doc.document_type }}
                                </p>
                                <p class="text-xs text-sm-card/60">
                                    {{ doc.original_name }} · v{{
                                        doc.version
                                    }}
                                    · {{ doc.review_status }}
                                </p>
                            </div>
                        </li>
                    </ul>
                </div>

                <form
                    v-if="canSubmit"
                    class="mt-6 space-y-5"
                    @submit.prevent="submit"
                >
                    <div
                        v-if="props.number_types.length"
                        class="rounded-xl border border-sm-navy/10 p-4"
                    >
                        <p class="text-sm font-semibold text-sm-navy">
                            Nomor identitas
                        </p>
                        <div class="mt-3 grid gap-3 sm:grid-cols-2">
                            <div v-for="type in props.number_types" :key="type">
                                <label
                                    :for="`num-${type}`"
                                    class="text-xs font-semibold text-sm-navy uppercase"
                                    >{{ type }}</label
                                >
                                <input
                                    :id="`num-${type}`"
                                    v-model="form.numbers[type]"
                                    type="text"
                                    class="mt-1.5 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm outline-none focus:border-sm-red"
                                />
                                <p
                                    v-if="form.errors[`numbers.${type}`]"
                                    class="mt-1 text-xs text-sm-red"
                                >
                                    {{ form.errors[`numbers.${type}`] }}
                                </p>
                            </div>
                        </div>
                    </div>

                    <div
                        v-if="textFieldRequirements.length"
                        class="rounded-xl border border-sm-navy/10 p-4"
                    >
                        <p class="text-sm font-semibold text-sm-navy">
                            Informasi pendukung
                        </p>
                        <div class="mt-3 space-y-3">
                            <div
                                v-for="field in textFieldRequirements"
                                :key="field.name"
                            >
                                <label
                                    :for="`tf-${field.name}`"
                                    class="text-xs font-semibold text-sm-navy uppercase"
                                    >{{ field.label }}
                                    <span
                                        v-if="field.required"
                                        class="text-sm-red"
                                        >*</span
                                    ></label
                                >
                                <input
                                    :id="`tf-${field.name}`"
                                    v-model="form.text_fields[field.name]"
                                    type="text"
                                    class="mt-1.5 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm outline-none focus:border-sm-red"
                                />
                                <p
                                    v-if="
                                        form.errors[`text_fields.${field.name}`]
                                    "
                                    class="mt-1 text-xs text-sm-red"
                                >
                                    {{
                                        form.errors[`text_fields.${field.name}`]
                                    }}
                                </p>
                            </div>
                        </div>
                    </div>

                    <div class="rounded-xl border border-sm-navy/10 p-4">
                        <p class="text-sm font-semibold text-sm-navy">
                            Dokumen verifikasi
                        </p>
                        <div class="mt-3 space-y-3">
                            <div
                                v-for="req in props.requirements"
                                :key="req.type"
                                class="rounded-lg bg-[#F7F8FA] p-3"
                            >
                                <label
                                    class="block text-sm font-medium text-sm-navy"
                                >
                                    {{ req.label }}
                                    <span
                                        v-if="req.required"
                                        class="text-sm-red"
                                        >*</span
                                    >
                                </label>
                                <input
                                    type="file"
                                    accept=".pdf,.jpg,.jpeg,.png"
                                    class="mt-2 block w-full text-sm"
                                    @change="onFileChange(req.type, $event)"
                                />
                                <p
                                    v-if="form.errors[`documents.${req.type}`]"
                                    class="mt-1 text-xs text-sm-red"
                                >
                                    {{ form.errors[`documents.${req.type}`] }}
                                </p>
                            </div>
                        </div>
                    </div>

                    <div class="flex flex-col gap-2 sm:flex-row">
                        <button
                            type="submit"
                            :disabled="form.processing"
                            class="flex h-11 flex-1 items-center justify-center gap-2 rounded-lg bg-sm-red text-sm font-semibold text-white hover:bg-sm-red-dark disabled:opacity-60"
                        >
                            <Upload class="size-4" />
                            {{
                                form.processing
                                    ? 'Mengirim...'
                                    : props.verification.is_verified
                                      ? 'Ajukan Perubahan Data'
                                      : 'Ajukan Verifikasi'
                            }}
                        </button>
                        <Link
                            href="/dashboard"
                            class="flex h-11 items-center justify-center rounded-lg border border-sm-navy/20 px-5 text-sm font-semibold text-sm-navy hover:bg-sm-navy/5"
                        >
                            Dashboard
                        </Link>
                    </div>
                </form>

                <div
                    v-else
                    class="mt-6 rounded-xl bg-[#F7F8FA] p-4 text-sm text-sm-card/75"
                >
                    Pengajuan sedang diperiksa. Kamu bisa menunggu keputusan
                    admin.
                </div>

                <div
                    class="mt-5 flex items-start gap-2 rounded-xl border border-sm-navy/10 p-4 text-sm"
                >
                    <ShieldCheck
                        class="mt-0.5 size-4 shrink-0 text-sm-navy"
                        aria-hidden="true"
                    />
                    <p class="text-sm-card/75">
                        Pertanyaan tentang verifikasi? Hubungi
                        <a
                            :href="`mailto:${props.contact.email}`"
                            class="font-semibold text-sm-red underline underline-offset-4"
                            >{{ props.contact.email }}</a
                        >
                        ({{ props.contact.hours }}).
                    </p>
                </div>

                <div class="mt-6 flex flex-col gap-2 sm:flex-row">
                    <button
                        type="button"
                        class="flex h-11 items-center justify-center gap-2 rounded-lg border border-sm-navy/20 px-5 text-sm font-semibold text-sm-navy hover:bg-sm-navy/5"
                        @click="logout"
                    >
                        <LogOut class="size-4" aria-hidden="true" />
                        Keluar
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
