<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    CheckCircle2,
    CircleAlert,
    Clock,
    FileCheck2,
    FileUp,
    LogOut,
    RotateCcw,
    ShieldCheck,
    Upload,
    XCircle,
} from '@lucide/vue';
import { computed, ref, watch, type Component } from 'vue';

type DocumentRequirement = { type: string; label: string; required: boolean };
type TextFieldRequirement = { name: string; label: string; required: boolean };
type EoMatrixConfig = {
    label: string;
    numbers: string[];
    text_fields: TextFieldRequirement[];
    requirements: DocumentRequirement[];
};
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
        mode?: 'initial' | 'change';
    };
    identity?: {
        name?: string | null;
        company_name?: string | null;
        eo_name?: string | null;
        eo_type?: string | null;
        business_form?: string | null;
        is_authorized_representative?: boolean | null;
    };
    proposed_identity?: Record<string, unknown>;
    eo_matrices?: Record<string, EoMatrixConfig> | null;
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

const textFieldValues = props.text_field_values ?? {};

const isCompany = computed(
    () =>
        props.identity !== undefined &&
        Object.prototype.hasOwnProperty.call(props.identity, 'company_name'),
);

const initialEoType = String(
    props.proposed_identity?.eo_type ?? props.identity?.eo_type ?? '',
).toLowerCase();

const initialBusinessForm = String(
    props.proposed_identity?.business_form ??
        props.identity?.business_form ??
        '',
).toLowerCase();

const initialAuthorizedRep = Boolean(
    props.proposed_identity?.is_authorized_representative ??
    props.identity?.is_authorized_representative ??
    false,
);

const eoTypeOptions = [
    { value: 'individu', label: 'EO Individu (Perorangan)' },
    { value: 'organisasi', label: 'EO Organisasi / Komunitas / UKM' },
    {
        value: 'badan_usaha',
        label: 'EO Badan Usaha (PT / CV / Yayasan / dll.)',
    },
];

const businessFormOptions = [
    { value: 'pt', label: 'PT (Perseroan Terbatas)' },
    { value: 'cv', label: 'CV (Persekutuan Komanditer)' },
    { value: 'ud', label: 'UD (Usaha Dagang)' },
    { value: 'koperasi', label: 'Koperasi' },
    { value: 'yayasan', label: 'Yayasan' },
    { value: 'other', label: 'Lainnya' },
];

const allNumberKeys = Array.from(
    new Set([
        ...props.number_types,
        ...Object.values(props.eo_matrices ?? {}).flatMap((m) => m.numbers),
    ]),
);
const allTextFieldKeys = Array.from(
    new Set([
        ...(props.text_field_requirements ?? []).map((f) => f.name),
        ...Object.values(props.eo_matrices ?? {}).flatMap((m) =>
            m.text_fields.map((f) => f.name),
        ),
    ]),
);
const allDocumentKeys = Array.from(
    new Set([
        ...props.requirements.map((r) => r.type),
        ...Object.values(props.eo_matrices ?? {}).flatMap((m) =>
            m.requirements.map((r) => r.type),
        ),
    ]),
);

const form = useForm({
    type: 'initial' as 'initial' | 'change',
    eo_type: initialEoType,
    business_form: initialBusinessForm,
    is_authorized_representative: initialAuthorizedRep,
    numbers: Object.fromEntries(
        allNumberKeys.map((t) => [t, props.number_values[t] ?? '']),
    ) as Record<string, string>,
    text_fields: Object.fromEntries(
        allTextFieldKeys.map((name) => [name, textFieldValues[name] ?? '']),
    ) as Record<string, string>,
    documents: Object.fromEntries(
        allDocumentKeys.map((type) => [type, null as File | null]),
    ) as Record<string, File | null>,
});

const showBusinessEntitySection = computed(
    () => isCompany.value || form.eo_type === 'badan_usaha',
);

const activeEoMatrix = computed<EoMatrixConfig | null>(() => {
    if (isCompany.value || !props.eo_matrices) {
        return null;
    }

    return props.eo_matrices[form.eo_type] ?? null;
});

const activeNumberTypes = computed<string[]>(() => {
    if (isCompany.value) {
        return props.number_types;
    }

    if (form.eo_type === '') {
        return [];
    }

    return activeEoMatrix.value?.numbers ?? props.number_types;
});

const activeTextFieldRequirements = computed<TextFieldRequirement[]>(() => {
    if (isCompany.value) {
        return props.text_field_requirements ?? [];
    }

    if (form.eo_type === '') {
        return [];
    }

    return (
        activeEoMatrix.value?.text_fields ?? props.text_field_requirements ?? []
    );
});

const dynamicRequirements = computed<DocumentRequirement[]>(() => {
    const legalForms = ['pt', 'cv', 'koperasi', 'yayasan'];
    const baseReqs = isCompany.value
        ? props.requirements
        : form.eo_type === ''
          ? []
          : (activeEoMatrix.value?.requirements ?? props.requirements);

    return baseReqs.map((req) => {
        if (!showBusinessEntitySection.value) {
            return req;
        }

        if (req.type === 'legalitas') {
            return {
                ...req,
                required: legalForms.includes(form.business_form.toLowerCase()),
            };
        }

        if (req.type === 'surat_kuasa') {
            return {
                ...req,
                required: !form.is_authorized_representative,
            };
        }

        return req;
    });
});

watch(
    () => form.eo_type,
    () => {
        form.clearErrors('eo_type');
    },
);

const documentTypeLabels: Record<string, string> = {
    ktp: 'KTP Penanggung Jawab',
    nib_document: 'Dokumen NIB',
    npwp_document: 'Dokumen NPWP',
    legalitas: 'Akta / Legalitas Badan Usaha',
    company_document: 'Dokumen Perusahaan Pendukung',
    surat_kuasa: 'Surat Kuasa',
    assignment_letter: 'Surat Tugas / SK',
};

const reviewStatusLabels: Record<string, string> = {
    pending: 'Menunggu tinjauan',
    approved: 'Disetujui',
    rejected: 'Ditolak',
    revision: 'Perlu revisi',
};

const topLevelError = computed(() => {
    const errors = form.errors as Record<string, string | undefined>;

    return (
        errors.verification ??
        errors.business_form ??
        errors.is_authorized_representative ??
        errors.eo_type ??
        null
    );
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

const selectedFileNames = ref<Record<string, string | null>>({});

const numberLabels: Record<string, string> = {
    nik: 'NIK Penanggung Jawab',
    nib: 'NIB (Nomor Induk Berusaha)',
    npwp: 'NPWP Perusahaan',
};

function onFileChange(type: string, event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0] ?? null;
    form.documents[type] = file;
    selectedFileNames.value[type] = file?.name ?? null;
}

function submit(): void {
    form.type = props.verification.is_verified ? 'change' : 'initial';
    form.transform((data) => ({
        ...data,
        is_authorized_representative: data.is_authorized_representative
            ? '1'
            : '0',
    })).post('/verification', {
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
                                    {{
                                        documentTypeLabels[doc.document_type] ??
                                        doc.document_type
                                    }}
                                </p>
                                <p class="text-xs text-sm-card/60">
                                    {{ doc.original_name }} · v{{ doc.version }}
                                    ·
                                    {{
                                        reviewStatusLabels[doc.review_status] ??
                                        doc.review_status
                                    }}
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
                        v-if="topLevelError"
                        role="alert"
                        class="flex items-start gap-2 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-xs text-sm-red"
                    >
                        <CircleAlert
                            class="mt-0.5 size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <span>{{ topLevelError }}</span>
                    </div>

                    <div
                        v-if="!isCompany"
                        class="rounded-xl border border-sm-navy/10 p-4"
                    >
                        <p class="text-sm font-semibold text-sm-navy">
                            Tipe Event Organizer
                        </p>
                        <div class="mt-3">
                            <label
                                for="eo-type"
                                class="text-xs font-semibold text-sm-navy uppercase"
                            >
                                Jenis entitas EO
                                <span class="text-sm-red">*</span>
                            </label>
                            <select
                                id="eo-type"
                                v-model="form.eo_type"
                                required
                                class="mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm outline-none focus:border-sm-red"
                            >
                                <option value="">
                                    Pilih tipe Event Organizer
                                </option>
                                <option
                                    v-for="opt in eoTypeOptions"
                                    :key="opt.value"
                                    :value="opt.value"
                                >
                                    {{ opt.label }}
                                </option>
                            </select>
                            <p class="mt-1 text-xs text-sm-card/65">
                                Dokumen yang dibutuhkan akan menyesuaikan tipe
                                EO yang kamu pilih.
                            </p>
                        </div>
                    </div>

                    <div
                        v-if="showBusinessEntitySection"
                        class="rounded-xl border border-sm-navy/10 p-4"
                    >
                        <p class="text-sm font-semibold text-sm-navy">
                            Status badan usaha &amp; perwakilan
                        </p>
                        <div class="mt-3 space-y-3">
                            <div>
                                <label
                                    for="business-form"
                                    class="text-xs font-semibold text-sm-navy uppercase"
                                >
                                    Bentuk badan usaha
                                </label>
                                <select
                                    id="business-form"
                                    v-model="form.business_form"
                                    class="mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm outline-none focus:border-sm-red"
                                >
                                    <option value="">
                                        Pilih bentuk badan usaha
                                    </option>
                                    <option
                                        v-for="opt in businessFormOptions"
                                        :key="opt.value"
                                        :value="opt.value"
                                    >
                                        {{ opt.label }}
                                    </option>
                                </select>
                                <p class="mt-1 text-xs text-sm-card/65">
                                    Untuk PT, CV, Koperasi, atau Yayasan,
                                    dokumen akta/legalitas perusahaan wajib
                                    diunggah.
                                </p>
                            </div>

                            <label
                                class="flex cursor-pointer items-start gap-2.5 rounded-lg bg-[#F7F8FA] p-3"
                            >
                                <input
                                    v-model="form.is_authorized_representative"
                                    type="checkbox"
                                    class="mt-0.5 size-4 rounded border-gray-300 text-sm-red focus:ring-sm-red"
                                />
                                <span
                                    class="text-xs leading-relaxed text-sm-navy"
                                >
                                    <span class="font-semibold">
                                        Saya adalah perwakilan berwenang /
                                        pemilik sah perusahaan.
                                    </span>
                                    <span class="block text-sm-card/70">
                                        Jika dicentang, dokumen surat kuasa
                                        tidak wajib diunggah. Jika bukan
                                        pemilik/direktur, kosongkan lalu unggah
                                        surat kuasa.
                                    </span>
                                </span>
                            </label>
                        </div>
                    </div>

                    <div
                        v-if="!isCompany && form.eo_type === ''"
                        class="rounded-xl border border-dashed border-sm-navy/20 bg-[#F7F8FA] p-4 text-sm text-sm-card/75"
                    >
                        Pilih tipe Event Organizer terlebih dahulu untuk
                        menampilkan kolom nomor identitas dan dokumen yang perlu
                        diunggah.
                    </div>

                    <div
                        v-if="activeNumberTypes.length"
                        class="rounded-xl border border-sm-navy/10 p-4"
                    >
                        <p class="text-sm font-semibold text-sm-navy">
                            Nomor identitas
                        </p>
                        <div class="mt-3 grid gap-3 sm:grid-cols-2">
                            <div v-for="type in activeNumberTypes" :key="type">
                                <label
                                    :for="`num-${type}`"
                                    class="text-xs font-semibold text-sm-navy"
                                >
                                    {{
                                        numberLabels[type] ?? type.toUpperCase()
                                    }}
                                    <span class="text-sm-red">*</span>
                                </label>
                                <input
                                    :id="`num-${type}`"
                                    v-model="form.numbers[type]"
                                    type="text"
                                    required
                                    :placeholder="`Masukkan ${type.toUpperCase()}`"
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
                        v-if="activeTextFieldRequirements.length"
                        class="rounded-xl border border-sm-navy/10 p-4"
                    >
                        <p class="text-sm font-semibold text-sm-navy">
                            Informasi pendukung
                        </p>
                        <div class="mt-3 space-y-3">
                            <div
                                v-for="field in activeTextFieldRequirements"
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

                    <div
                        v-if="dynamicRequirements.length"
                        class="rounded-xl border border-sm-navy/10 p-4"
                    >
                        <p class="text-sm font-semibold text-sm-navy">
                            Dokumen verifikasi
                        </p>
                        <div class="mt-3 space-y-3">
                            <div
                                v-for="req in dynamicRequirements"
                                :key="req.type"
                                class="rounded-lg bg-[#F7F8FA] p-3"
                            >
                                <label
                                    class="flex flex-wrap items-center gap-2 text-sm font-medium text-sm-navy"
                                >
                                    <span>
                                        {{ req.label }}
                                        <span
                                            v-if="req.required"
                                            class="text-sm-red"
                                            >*</span
                                        >
                                    </span>
                                    <span
                                        class="rounded-full px-2 py-0.5 text-[10px] font-semibold"
                                        :class="
                                            req.required
                                                ? 'bg-red-50 text-sm-red'
                                                : 'bg-gray-200/70 text-gray-600'
                                        "
                                    >
                                        {{
                                            req.required ? 'Wajib' : 'Opsional'
                                        }}
                                    </span>
                                </label>
                                <label
                                    :for="`doc-${req.type}`"
                                    class="mt-2.5 flex cursor-pointer items-center justify-between gap-2 rounded-lg border border-dashed border-gray-300 bg-white px-3 py-2.5 text-xs transition-colors hover:border-sm-red/50 hover:bg-red-50/30"
                                >
                                    <span
                                        class="flex min-w-0 items-center gap-2"
                                    >
                                        <FileUp
                                            class="size-4 shrink-0 text-sm-red"
                                            aria-hidden="true"
                                        />
                                        <span
                                            class="truncate font-medium"
                                            :class="
                                                selectedFileNames[req.type]
                                                    ? 'text-sm-navy'
                                                    : 'text-gray-500'
                                            "
                                        >
                                            {{
                                                selectedFileNames[req.type] ||
                                                `Pilih file ${req.label} (PDF/JPG/PNG, maks 5 MB)`
                                            }}
                                        </span>
                                    </span>
                                    <span
                                        class="shrink-0 rounded-md bg-gray-50 px-2.5 py-1 text-[11px] font-semibold text-sm-navy ring-1 ring-gray-200"
                                    >
                                        Pilih File
                                    </span>
                                    <input
                                        :id="`doc-${req.type}`"
                                        type="file"
                                        accept=".pdf,.jpg,.jpeg,.png"
                                        class="sr-only"
                                        @change="onFileChange(req.type, $event)"
                                    />
                                </label>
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
                            href="/settings/profile"
                            class="flex h-11 items-center justify-center rounded-lg border border-sm-navy/20 px-5 text-sm font-semibold text-sm-navy hover:bg-sm-navy/5"
                        >
                            Profil
                        </Link>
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
