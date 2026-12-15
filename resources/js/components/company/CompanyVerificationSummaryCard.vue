<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3';
import {
    ArrowRight,
    CheckCircle2,
    CircleAlert,
    Clock,
    Download,
    Eye,
    EyeOff,
    FileCheck2,
    FileUp,
    Lock,
    RotateCcw,
    ShieldCheck,
    Upload,
    X,
    XCircle,
} from '@lucide/vue';
import { computed, nextTick, ref } from 'vue';

export type OwnerVerificationNumber = {
    type: string;
    label: string;
    filled: boolean;
    value: string | null;
    masked: string | null;
    verified: boolean;
};

export type OwnerVerificationDocument = {
    type: string;
    label: string;
    required: boolean;
    uploaded: boolean;
    original_name: string | null;
    review_status: string | null;
    review_note: string | null;
    download_url: string | null;
};

export type OwnerVerificationTextField = {
    name: string;
    label: string;
    required: boolean;
    value: string | null;
};

export type OwnerVerificationEoMatrix = {
    label: string;
    numbers: OwnerVerificationNumber[];
    text_fields: OwnerVerificationTextField[];
    documents: OwnerVerificationDocument[];
};

export type OwnerCompanyVerification = {
    role?: 'company' | 'eo';
    status: string;
    status_label: string;
    is_verified: boolean;
    is_pending: boolean;
    is_revision: boolean;
    is_rejected: boolean;
    eo_type?: string | null;
    eo_type_label?: string | null;
    eo_matrices?: Record<string, OwnerVerificationEoMatrix> | null;
    text_fields?: OwnerVerificationTextField[];
    business_form: string | null;
    business_form_label: string;
    is_authorized_representative: boolean;
    numbers: OwnerVerificationNumber[];
    documents: OwnerVerificationDocument[];
    submission: {
        id: number;
        status: string;
        version: number;
        submitted_at: string | null;
        review_note: string | null;
        rejection_reason: string | null;
    } | null;
    verification_url: string;
};

const props = withDefaults(
    defineProps<{
        verification: OwnerCompanyVerification;
        /** Tampilkan form unggah langsung (dipakai di /settings/profile pemilik). */
        editable?: boolean;
    }>(),
    {
        editable: false,
    },
);

const revealedNumbers = ref<Record<string, boolean>>({});
const showChangeForm = ref(false);

function toggleReveal(type: string): void {
    revealedNumbers.value[type] = !revealedNumbers.value[type];
}

const isEo = computed(() => props.verification.role === 'eo');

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

const allNumberItems = computed<OwnerVerificationNumber[]>(() => {
    const map = new Map<string, OwnerVerificationNumber>();
    for (const item of props.verification.numbers) {
        map.set(item.type, item);
    }
    for (const matrix of Object.values(props.verification.eo_matrices ?? {})) {
        for (const item of matrix.numbers) {
            if (!map.has(item.type)) {
                map.set(item.type, item);
            }
        }
    }

    return Array.from(map.values());
});

const allTextFieldItems = computed<OwnerVerificationTextField[]>(() => {
    const map = new Map<string, OwnerVerificationTextField>();
    for (const item of props.verification.text_fields ?? []) {
        map.set(item.name, item);
    }
    for (const matrix of Object.values(props.verification.eo_matrices ?? {})) {
        for (const item of matrix.text_fields) {
            if (!map.has(item.name)) {
                map.set(item.name, item);
            }
        }
    }

    return Array.from(map.values());
});

const allDocumentItems = computed<OwnerVerificationDocument[]>(() => {
    const map = new Map<string, OwnerVerificationDocument>();
    for (const doc of props.verification.documents) {
        map.set(doc.type, doc);
    }
    for (const matrix of Object.values(props.verification.eo_matrices ?? {})) {
        for (const doc of matrix.documents) {
            if (!map.has(doc.type)) {
                map.set(doc.type, doc);
            }
        }
    }

    return Array.from(map.values());
});

const form = useForm({
    type: (props.verification.is_verified ? 'change' : 'initial') as
        | 'initial'
        | 'change',
    eo_type: (props.verification.eo_type ?? '').toLowerCase(),
    business_form: (props.verification.business_form ?? '').toLowerCase(),
    is_authorized_representative: Boolean(
        props.verification.is_authorized_representative,
    ),
    numbers: Object.fromEntries(
        allNumberItems.value.map((item) => [item.type, item.value ?? '']),
    ) as Record<string, string>,
    text_fields: Object.fromEntries(
        allTextFieldItems.value.map((item) => [item.name, item.value ?? '']),
    ) as Record<string, string>,
    documents: Object.fromEntries(
        allDocumentItems.value.map((doc) => [doc.type, null as File | null]),
    ) as Record<string, File | null>,
});

const selectedFileNames = ref<Record<string, string | null>>({});
const clientFileErrors = ref<Record<string, string | null>>({});
const fileInputRefs = new Map<string, HTMLInputElement>();
const errorSummaryRef = ref<HTMLElement | null>(null);

const MAX_DOC_BYTES = 5 * 1024 * 1024;
const ALLOWED_DOC_EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png'];
const ALLOWED_DOC_MIMES = ['application/pdf', 'image/jpeg', 'image/png'];

function setFileInputRef(docType: string, el: unknown): void {
    if (el instanceof HTMLInputElement) {
        fileInputRefs.set(docType, el);
    } else {
        fileInputRefs.delete(docType);
    }
}

function openFilePicker(docType: string): void {
    if (form.processing) {
        return;
    }

    const input = fileInputRefs.get(docType);
    if (input) {
        // Reset value sebelum membuka dialog agar memilih ulang file dengan nama sama tetap memicu @change.
        input.value = '';
        input.click();
    }
}

function clearSelectedFile(docType: string): void {
    form.documents[docType] = null;
    selectedFileNames.value[docType] = null;
    clientFileErrors.value[docType] = null;
    const input = fileInputRefs.get(docType);
    if (input) {
        input.value = '';
    }
}

const showInlineForm = computed(() => {
    if (!props.editable || props.verification.is_pending) {
        return false;
    }

    if (props.verification.is_verified) {
        return showChangeForm.value;
    }

    return true;
});

const showBusinessEntityFields = computed(
    () => !isEo.value || form.eo_type === 'badan_usaha',
);

const activeEoMatrix = computed<OwnerVerificationEoMatrix | null>(() => {
    if (!isEo.value || !props.verification.eo_matrices) {
        return null;
    }

    const key = showInlineForm.value
        ? form.eo_type
        : (props.verification.eo_type ?? '');

    return props.verification.eo_matrices[key] ?? null;
});

const activeNumbers = computed<OwnerVerificationNumber[]>(() => {
    if (!isEo.value) {
        return props.verification.numbers;
    }

    if (showInlineForm.value && form.eo_type === '') {
        return [];
    }

    return activeEoMatrix.value?.numbers ?? props.verification.numbers;
});

const activeTextFields = computed<OwnerVerificationTextField[]>(() => {
    if (!isEo.value) {
        return props.verification.text_fields ?? [];
    }

    if (showInlineForm.value && form.eo_type === '') {
        return [];
    }

    return (
        activeEoMatrix.value?.text_fields ??
        props.verification.text_fields ??
        []
    );
});

const dynamicDocuments = computed(() => {
    const legalForms = ['pt', 'cv', 'koperasi', 'yayasan'];
    const baseDocs = !isEo.value
        ? props.verification.documents
        : showInlineForm.value && form.eo_type === ''
          ? []
          : (activeEoMatrix.value?.documents ?? props.verification.documents);

    return baseDocs.map((doc) => {
        if (!showInlineForm.value || !showBusinessEntityFields.value) {
            return doc;
        }

        if (doc.type === 'legalitas') {
            return {
                ...doc,
                required: legalForms.includes(form.business_form.toLowerCase()),
            };
        }

        if (doc.type === 'surat_kuasa') {
            return {
                ...doc,
                required: !form.is_authorized_representative,
            };
        }

        return doc;
    });
});

const allErrorMessages = computed<string[]>(() => {
    const errors = form.errors as Record<string, string | undefined>;

    return Object.values(errors).filter(
        (msg): msg is string => typeof msg === 'string' && msg.trim() !== '',
    );
});

function onFileChange(docType: string, event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0] ?? null;

    // Jika pengguna menekan Batal pada dialog pilih file, jangan hapus file yang sudah dipilih.
    if (!file) {
        return;
    }

    const ext = file.name.split('.').pop()?.toLowerCase() ?? '';
    if (
        !ALLOWED_DOC_EXTENSIONS.includes(ext) ||
        (file.type !== '' && !ALLOWED_DOC_MIMES.includes(file.type))
    ) {
        clientFileErrors.value[docType] =
            'Format berkas harus PDF, JPG, JPEG, atau PNG.';
        input.value = '';

        return;
    }

    if (file.size > MAX_DOC_BYTES) {
        clientFileErrors.value[docType] =
            'Ukuran berkas maksimal 5 MB. Kompres atau pilih file yang lebih kecil.';
        input.value = '';

        return;
    }

    clientFileErrors.value[docType] = null;
    form.clearErrors(`documents.${docType}` as keyof typeof form.errors);
    form.documents[docType] = file;
    selectedFileNames.value[docType] = file.name;
}

function submitVerification(): void {
    form.type = props.verification.is_verified ? 'change' : 'initial';
    form.transform((data) => {
        const documents: Record<string, File> = {};
        for (const [docType, file] of Object.entries(data.documents)) {
            if (file instanceof File) {
                documents[docType] = file;
            }
        }

        return {
            ...data,
            documents,
            is_authorized_representative: data.is_authorized_representative
                ? '1'
                : '0',
        };
    }).post('/verification', {
        forceFormData: true,
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            selectedFileNames.value = {};
            clientFileErrors.value = {};
            for (const key of Object.keys(form.documents)) {
                form.documents[key] = null;
            }
            showChangeForm.value = false;
        },
        onError: () => {
            nextTick(() => {
                errorSummaryRef.value?.scrollIntoView({
                    behavior: 'smooth',
                    block: 'nearest',
                });
            });
        },
    });
}

const statusTone = computed(() => {
    if (props.verification.is_verified) {
        return 'border-emerald-200 bg-emerald-50 text-emerald-700';
    }
    if (props.verification.is_pending) {
        return 'border-blue-200 bg-blue-50 text-blue-700';
    }
    if (props.verification.is_revision) {
        return 'border-amber-200 bg-amber-50 text-amber-800';
    }
    if (props.verification.is_rejected) {
        return 'border-red-200 bg-red-50 text-sm-red';
    }

    return 'border-gray-200 bg-gray-100 text-gray-700';
});

const ctaLabel = computed(() => {
    if (props.verification.is_verified) {
        return 'Ajukan Perubahan Data';
    }
    if (props.verification.is_pending) {
        return 'Lihat Status Verifikasi';
    }
    if (props.verification.is_revision) {
        return 'Perbaiki & Kirim Ulang';
    }

    return 'Lengkapi Verifikasi';
});

function docReviewLabel(status: string | null): string | null {
    if (!status) {
        return null;
    }

    switch (status) {
        case 'approved':
            return 'Disetujui';
        case 'revision':
            return 'Perlu revisi';
        case 'rejected':
            return 'Ditolak';
        default:
            return 'Menunggu tinjauan';
    }
}
</script>

<template>
    <section
        :aria-label="
            isEo
                ? 'Data registrasi dan verifikasi Event Organizer'
                : 'Data registrasi dan verifikasi perusahaan'
        "
        class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6"
    >
        <div
            class="flex flex-col gap-3 border-b border-gray-100 pb-4 sm:flex-row sm:items-start sm:justify-between"
        >
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                    <h2
                        class="flex items-center gap-2 text-base font-semibold text-sm-navy"
                    >
                        <ShieldCheck
                            class="size-5 shrink-0 text-sm-red"
                            aria-hidden="true"
                        />
                        {{
                            isEo
                                ? 'Kebutuhan Registrasi & Verifikasi Event Organizer'
                                : 'Kebutuhan Registrasi & Verifikasi Perusahaan'
                        }}
                    </h2>
                    <span
                        class="inline-flex items-center gap-1 rounded-full border border-slate-200 bg-slate-50 px-2.5 py-0.5 text-[11px] font-medium text-slate-600"
                    >
                        <Lock class="size-3 shrink-0" aria-hidden="true" />
                        Hanya terlihat oleh Anda
                    </span>
                </div>
                <p class="mt-1 text-xs leading-relaxed text-sm-card/70">
                    Data legalitas, nomor identitas, dan dokumen verifikasi di
                    bawah bersifat privat dan tidak ditampilkan kepada pengguna
                    lain.
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2 sm:shrink-0">
                <span
                    class="inline-flex items-center gap-1 rounded-full border px-3 py-1 text-xs font-semibold"
                    :class="statusTone"
                >
                    <CheckCircle2
                        v-if="verification.is_verified"
                        class="size-3.5"
                    />
                    <Clock
                        v-else-if="verification.is_pending"
                        class="size-3.5"
                    />
                    <RotateCcw
                        v-else-if="verification.is_revision"
                        class="size-3.5"
                    />
                    <XCircle
                        v-else-if="verification.is_rejected"
                        class="size-3.5"
                    />
                    <FileCheck2 v-else class="size-3.5" />
                    {{ verification.status_label }}
                </span>

                <button
                    v-if="editable && verification.is_verified"
                    type="button"
                    class="inline-flex h-9 items-center justify-center gap-1.5 rounded-lg border border-gray-200 bg-white px-3.5 text-xs font-semibold text-sm-navy transition-colors hover:bg-gray-50"
                    @click="showChangeForm = !showChangeForm"
                >
                    {{
                        showChangeForm
                            ? 'Tutup Form Perubahan'
                            : 'Ajukan Perubahan Data'
                    }}
                </button>
                <Link
                    v-else-if="!showInlineForm"
                    :href="verification.verification_url"
                    class="inline-flex h-9 items-center justify-center gap-1.5 rounded-lg bg-sm-red px-3.5 text-xs font-semibold text-white transition-colors hover:bg-sm-red-dark"
                >
                    {{ ctaLabel }}
                    <ArrowRight class="size-3.5" aria-hidden="true" />
                </Link>
            </div>
        </div>

        <div
            v-if="
                verification.submission?.review_note ||
                verification.submission?.rejection_reason
            "
            class="mt-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900"
        >
            <p class="font-semibold">Catatan admin</p>
            <p class="mt-1 whitespace-pre-line">
                {{
                    verification.submission.review_note ||
                    verification.submission.rejection_reason
                }}
            </p>
        </div>

        <!-- ===================== MODE FORM LANGSUNG (Input NIK/NIB/NPWP + Upload KTP/Dokumen) ===================== -->
        <form
            v-if="showInlineForm"
            class="mt-5 space-y-5"
            @submit.prevent="submitVerification"
        >
            <div
                v-if="allErrorMessages.length > 0"
                ref="errorSummaryRef"
                role="alert"
                class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-xs text-sm-red"
            >
                <p class="flex items-center gap-1.5 font-semibold">
                    <CircleAlert class="size-4 shrink-0" aria-hidden="true" />
                    Pengajuan verifikasi belum bisa dikirim
                </p>
                <ul class="mt-1.5 list-disc space-y-0.5 pl-5">
                    <li v-for="(msg, idx) in allErrorMessages" :key="idx">
                        {{ msg }}
                    </li>
                </ul>
            </div>

            <!-- Tipe EO (khusus Event Organizer) -->
            <div
                v-if="isEo"
                class="rounded-xl border border-gray-200 bg-gray-50/60 p-4"
            >
                <p
                    class="text-xs font-semibold tracking-wide text-sm-navy uppercase"
                >
                    Tipe Event Organizer
                </p>
                <div class="mt-3">
                    <label
                        for="profile-eo-type"
                        class="block text-xs font-semibold text-sm-navy"
                    >
                        Jenis entitas EO <span class="text-sm-red">*</span>
                    </label>
                    <select
                        id="profile-eo-type"
                        v-model="form.eo_type"
                        required
                        class="mt-1.5 h-10 w-full rounded-lg border border-gray-300 bg-white px-3 text-sm text-sm-navy outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                    >
                        <option value="">Pilih tipe Event Organizer</option>
                        <option
                            v-for="opt in eoTypeOptions"
                            :key="opt.value"
                            :value="opt.value"
                        >
                            {{ opt.label }}
                        </option>
                    </select>
                    <p class="mt-1 text-[11px] text-gray-500">
                        Kebutuhan nomor identitas dan berkas verifikasi akan
                        menyesuaikan tipe EO yang dipilih.
                    </p>
                </div>
            </div>

            <!-- Badan usaha & perwakilan -->
            <div
                v-if="showBusinessEntityFields"
                class="rounded-xl border border-gray-200 bg-gray-50/60 p-4"
            >
                <p
                    class="text-xs font-semibold tracking-wide text-sm-navy uppercase"
                >
                    Bentuk Badan Usaha &amp; Status Penanggung Jawab
                </p>
                <div class="mt-3 grid gap-3 sm:grid-cols-2">
                    <div>
                        <label
                            for="profile-business-form"
                            class="block text-xs font-semibold text-sm-navy"
                        >
                            Bentuk badan usaha
                        </label>
                        <select
                            id="profile-business-form"
                            v-model="form.business_form"
                            class="mt-1.5 h-10 w-full rounded-lg border border-gray-300 bg-white px-3 text-sm text-sm-navy outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                        >
                            <option value="">Pilih bentuk badan usaha</option>
                            <option
                                v-for="opt in businessFormOptions"
                                :key="opt.value"
                                :value="opt.value"
                            >
                                {{ opt.label }}
                            </option>
                        </select>
                        <p class="mt-1 text-[11px] text-gray-500">
                            PT, CV, Koperasi, atau Yayasan wajib melampirkan
                            akta/legalitas perusahaan.
                        </p>
                    </div>

                    <label
                        class="flex cursor-pointer items-start gap-2.5 rounded-lg border border-gray-200 bg-white p-3"
                    >
                        <input
                            v-model="form.is_authorized_representative"
                            type="checkbox"
                            class="mt-0.5 size-4 rounded border-gray-300 text-sm-red focus:ring-sm-red"
                        />
                        <span class="text-xs leading-relaxed text-sm-navy">
                            <span class="font-semibold">
                                Saya adalah perwakilan berwenang / pemilik sah
                                perusahaan.
                            </span>
                            <span
                                class="mt-0.5 block text-[11px] text-gray-500"
                            >
                                Jika dicentang, surat kuasa tidak wajib. Jika
                                bukan pemilik/direktur, kosongkan lalu unggah
                                surat kuasa.
                            </span>
                        </span>
                    </label>
                </div>
            </div>

            <div
                v-if="isEo && form.eo_type === ''"
                class="rounded-xl border border-dashed border-gray-300 bg-gray-50 p-4 text-xs text-sm-card/75"
            >
                Pilih tipe Event Organizer terlebih dahulu untuk menampilkan
                kolom nomor identitas dan berkas yang perlu diunggah.
            </div>

            <!-- Input nomor identitas (NIK, NIB, NPWP) -->
            <div
                v-if="activeNumbers.length"
                class="rounded-xl border border-gray-200 bg-gray-50/60 p-4"
            >
                <p
                    class="text-xs font-semibold tracking-wide text-sm-navy uppercase"
                >
                    Nomor Identitas (Wajib)
                </p>
                <div class="mt-3 grid gap-3 sm:grid-cols-3">
                    <div v-for="item in activeNumbers" :key="item.type">
                        <label
                            :for="`profile-num-${item.type}`"
                            class="block text-xs font-semibold text-sm-navy"
                        >
                            {{ item.label }}
                            <span class="text-sm-red">*</span>
                        </label>
                        <input
                            :id="`profile-num-${item.type}`"
                            v-model="form.numbers[item.type]"
                            type="text"
                            required
                            class="mt-1.5 h-10 w-full rounded-lg border border-gray-300 bg-white px-3 text-sm text-sm-navy outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                            :placeholder="`Masukkan ${item.type.toUpperCase()}`"
                        />
                        <p
                            v-if="form.errors[`numbers.${item.type}`]"
                            class="mt-1 text-xs text-sm-red"
                        >
                            {{ form.errors[`numbers.${item.type}`] }}
                        </p>
                    </div>
                </div>
            </div>

            <!-- Informasi pendukung (mis. tautan portofolio EO Individu) -->
            <div
                v-if="activeTextFields.length"
                class="rounded-xl border border-gray-200 bg-gray-50/60 p-4"
            >
                <p
                    class="text-xs font-semibold tracking-wide text-sm-navy uppercase"
                >
                    Informasi Pendukung
                </p>
                <div class="mt-3 space-y-3">
                    <div v-for="field in activeTextFields" :key="field.name">
                        <label
                            :for="`profile-tf-${field.name}`"
                            class="block text-xs font-semibold text-sm-navy"
                        >
                            {{ field.label }}
                            <span v-if="field.required" class="text-sm-red"
                                >*</span
                            >
                        </label>
                        <input
                            :id="`profile-tf-${field.name}`"
                            v-model="form.text_fields[field.name]"
                            type="text"
                            :required="field.required"
                            placeholder="https://instagram.com/akun-eo atau tautan portofolio"
                            class="mt-1.5 h-10 w-full rounded-lg border border-gray-300 bg-white px-3 text-sm text-sm-navy outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                        />
                        <p
                            v-if="form.errors[`text_fields.${field.name}`]"
                            class="mt-1 text-xs text-sm-red"
                        >
                            {{ form.errors[`text_fields.${field.name}`] }}
                        </p>
                    </div>
                </div>
            </div>

            <!-- Input upload dokumen (KTP, NIB, NPWP, Legalitas, Surat Kuasa, Pendukung) -->
            <div
                v-if="dynamicDocuments.length"
                class="rounded-xl border border-gray-200 bg-gray-50/60 p-4"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p
                        class="text-xs font-semibold tracking-wide text-sm-navy uppercase"
                    >
                        Unggah Dokumen Verifikasi
                    </p>
                    <p class="text-[11px] text-gray-500">
                        Format PDF, JPG, atau PNG · Maksimal 5 MB per berkas
                    </p>
                </div>

                <div class="mt-3 grid gap-3 sm:grid-cols-2">
                    <div
                        v-for="doc in dynamicDocuments"
                        :key="doc.type"
                        class="rounded-xl border border-gray-200 bg-white p-3.5"
                    >
                        <div
                            class="flex flex-wrap items-center justify-between gap-2"
                        >
                            <span class="text-xs font-semibold text-sm-navy">
                                {{ doc.label }}
                                <span v-if="doc.required" class="text-sm-red"
                                    >*</span
                                >
                            </span>
                            <span
                                class="rounded-full px-2 py-0.5 text-[10px] font-semibold"
                                :class="
                                    doc.required
                                        ? 'bg-red-50 text-sm-red'
                                        : 'bg-gray-100 text-gray-600'
                                "
                            >
                                {{ doc.required ? 'Wajib' : 'Opsional' }}
                            </span>
                        </div>

                        <input
                            :id="`profile-doc-${doc.type}`"
                            :ref="(el) => setFileInputRef(doc.type, el)"
                            type="file"
                            accept=".pdf,.jpg,.jpeg,.png"
                            class="hidden"
                            @change="onFileChange(doc.type, $event)"
                        />

                        <div class="mt-2.5 flex items-center gap-2">
                            <button
                                type="button"
                                :disabled="form.processing"
                                class="flex min-w-0 flex-1 cursor-pointer items-center justify-between gap-2 rounded-lg border border-dashed border-gray-300 bg-gray-50/70 px-3 py-2.5 text-left text-xs transition-colors hover:border-sm-red/50 hover:bg-red-50/30 disabled:cursor-not-allowed disabled:opacity-60"
                                @click="openFilePicker(doc.type)"
                            >
                                <span class="flex min-w-0 items-center gap-2">
                                    <FileUp
                                        class="size-4 shrink-0 text-sm-red"
                                        aria-hidden="true"
                                    />
                                    <span
                                        class="truncate font-medium"
                                        :class="
                                            selectedFileNames[doc.type]
                                                ? 'text-sm-navy'
                                                : 'text-gray-500'
                                        "
                                    >
                                        {{
                                            selectedFileNames[doc.type] ||
                                            (doc.uploaded && doc.original_name
                                                ? `Terunggah: ${doc.original_name}`
                                                : `Pilih file ${doc.label}`)
                                        }}
                                    </span>
                                </span>
                                <span
                                    class="shrink-0 rounded-md bg-white px-2 py-1 text-[11px] font-semibold text-sm-navy ring-1 ring-gray-200"
                                >
                                    {{
                                        selectedFileNames[doc.type]
                                            ? 'Ganti File'
                                            : 'Pilih File'
                                    }}
                                </span>
                            </button>

                            <button
                                v-if="selectedFileNames[doc.type]"
                                type="button"
                                :disabled="form.processing"
                                :aria-label="`Hapus file ${doc.label}`"
                                class="inline-flex size-9 shrink-0 items-center justify-center rounded-lg border border-gray-200 bg-white text-gray-500 transition-colors hover:border-red-200 hover:bg-red-50 hover:text-sm-red"
                                @click="clearSelectedFile(doc.type)"
                            >
                                <X class="size-4" aria-hidden="true" />
                            </button>
                        </div>

                        <p
                            v-if="clientFileErrors[doc.type]"
                            class="mt-1.5 text-xs text-sm-red"
                        >
                            {{ clientFileErrors[doc.type] }}
                        </p>

                        <div
                            v-if="doc.uploaded && doc.download_url"
                            class="mt-2 flex items-center justify-between text-[11px] text-gray-500"
                        >
                            <span class="truncate">
                                Berkas sebelumnya: {{ doc.original_name }}
                            </span>
                            <a
                                :href="doc.download_url"
                                class="inline-flex shrink-0 items-center gap-1 font-semibold text-sm-navy hover:text-sm-red"
                            >
                                <Download class="size-3" />
                                Unduh
                            </a>
                        </div>

                        <p
                            v-if="form.errors[`documents.${doc.type}`]"
                            class="mt-1.5 text-xs text-sm-red"
                        >
                            {{ form.errors[`documents.${doc.type}`] }}
                        </p>
                    </div>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3 pt-1">
                <p class="text-xs text-gray-500">
                    Dokumen disimpan terenkripsi dan hanya dapat dilihat oleh
                    Anda serta admin verifikasi.
                </p>
                <button
                    type="submit"
                    :disabled="form.processing"
                    class="inline-flex h-10 items-center justify-center gap-2 rounded-lg bg-sm-red px-5 text-xs font-semibold text-white transition-colors hover:bg-sm-red-dark disabled:opacity-60"
                >
                    <Upload class="size-4" aria-hidden="true" />
                    {{
                        form.processing &&
                        form.progress &&
                        typeof form.progress.percentage === 'number' &&
                        form.progress.percentage < 100
                            ? `Mengunggah ${form.progress.percentage}%...`
                            : form.processing
                              ? 'Mengirim pengajuan...'
                              : verification.is_verified
                                ? 'Kirim Perubahan Data'
                                : isEo
                                  ? 'Ajukan Verifikasi EO'
                                  : 'Ajukan Verifikasi Perusahaan'
                    }}
                </button>
            </div>
        </form>

        <!-- ===================== MODE RINGKASAN READ-ONLY (Pending / Verified / Preview Profil Publik Milik Sendiri) ===================== -->
        <template v-else>
            <!-- Ringkasan entitas / badan usaha & perwakilan -->
            <div class="mt-4 grid gap-3 sm:grid-cols-2">
                <div
                    v-if="isEo"
                    class="rounded-xl border border-gray-100 bg-gray-50/70 p-3.5"
                >
                    <p
                        class="text-[11px] font-semibold tracking-wide text-gray-500 uppercase"
                    >
                        Tipe Event Organizer
                    </p>
                    <p class="mt-1 text-sm font-semibold text-sm-navy">
                        {{ verification.eo_type_label ?? 'Belum dipilih' }}
                    </p>
                </div>
                <div
                    v-if="!isEo || verification.eo_type === 'badan_usaha'"
                    class="rounded-xl border border-gray-100 bg-gray-50/70 p-3.5"
                >
                    <p
                        class="text-[11px] font-semibold tracking-wide text-gray-500 uppercase"
                    >
                        Bentuk badan usaha
                    </p>
                    <p class="mt-1 text-sm font-semibold text-sm-navy">
                        {{ verification.business_form_label }}
                    </p>
                </div>
                <div
                    v-if="!isEo || verification.eo_type === 'badan_usaha'"
                    class="rounded-xl border border-gray-100 bg-gray-50/70 p-3.5"
                >
                    <p
                        class="text-[11px] font-semibold tracking-wide text-gray-500 uppercase"
                    >
                        Status penanggung jawab
                    </p>
                    <p class="mt-1 text-sm font-semibold text-sm-navy">
                        {{
                            verification.is_authorized_representative
                                ? 'Perwakilan berwenang / pemilik sah'
                                : 'Memerlukan surat kuasa'
                        }}
                    </p>
                </div>
            </div>

            <!-- Nomor identitas -->
            <div v-if="activeNumbers.length" class="mt-5">
                <h3
                    class="text-xs font-semibold tracking-wide text-gray-500 uppercase"
                >
                    Nomor identitas terdaftar
                </h3>
                <div class="mt-2 grid gap-2.5 sm:grid-cols-3">
                    <div
                        v-for="item in activeNumbers"
                        :key="item.type"
                        class="rounded-xl border border-gray-200 bg-white p-3"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <p class="text-[11px] font-semibold text-gray-500">
                                {{ item.label }}
                            </p>
                            <span
                                class="rounded-full px-2 py-0.5 text-[10px] font-semibold"
                                :class="
                                    item.verified
                                        ? 'bg-emerald-50 text-emerald-700'
                                        : item.filled
                                          ? 'bg-blue-50 text-blue-700'
                                          : 'bg-amber-50 text-amber-800'
                                "
                            >
                                {{
                                    item.verified
                                        ? 'Terverifikasi'
                                        : item.filled
                                          ? 'Terisi'
                                          : 'Belum diisi'
                                }}
                            </span>
                        </div>

                        <div
                            class="mt-2 flex items-center justify-between gap-2"
                        >
                            <p
                                class="truncate font-mono text-xs font-medium text-sm-navy"
                            >
                                <template v-if="item.filled">
                                    {{
                                        revealedNumbers[item.type]
                                            ? item.value
                                            : item.masked
                                    }}
                                </template>
                                <span v-else class="font-sans text-gray-400">
                                    Belum dilengkapi
                                </span>
                            </p>
                            <button
                                v-if="item.filled"
                                type="button"
                                class="inline-flex size-7 shrink-0 items-center justify-center rounded-md text-gray-500 transition-colors hover:bg-gray-100 hover:text-sm-navy"
                                :aria-label="
                                    revealedNumbers[item.type]
                                        ? `Sembunyikan ${item.label}`
                                        : `Tampilkan ${item.label}`
                                "
                                @click="toggleReveal(item.type)"
                            >
                                <EyeOff
                                    v-if="revealedNumbers[item.type]"
                                    class="size-3.5"
                                />
                                <Eye v-else class="size-3.5" />
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Kebutuhan dokumen verifikasi -->
            <div class="mt-5">
                <h3
                    class="text-xs font-semibold tracking-wide text-gray-500 uppercase"
                >
                    Kebutuhan dokumen verifikasi
                </h3>
                <ul
                    class="mt-2 divide-y divide-gray-100 rounded-xl border border-gray-200"
                >
                    <li
                        v-for="doc in dynamicDocuments"
                        :key="doc.type"
                        class="flex flex-col gap-2 px-3.5 py-3 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <p class="text-xs font-semibold text-sm-navy">
                                    {{ doc.label }}
                                </p>
                                <span
                                    class="rounded-full px-2 py-0.5 text-[10px] font-semibold"
                                    :class="
                                        doc.required
                                            ? 'bg-red-50 text-sm-red'
                                            : 'bg-gray-100 text-gray-600'
                                    "
                                >
                                    {{ doc.required ? 'Wajib' : 'Opsional' }}
                                </span>
                            </div>
                            <p
                                v-if="doc.uploaded && doc.original_name"
                                class="mt-0.5 truncate text-[11px] text-gray-500"
                            >
                                {{ doc.original_name }}
                                <template
                                    v-if="docReviewLabel(doc.review_status)"
                                >
                                    · {{ docReviewLabel(doc.review_status) }}
                                </template>
                            </p>
                            <p v-else class="mt-0.5 text-[11px] text-gray-400">
                                Belum diunggah
                            </p>
                            <p
                                v-if="doc.review_note"
                                class="mt-1 text-[11px] text-amber-800"
                            >
                                Catatan: {{ doc.review_note }}
                            </p>
                        </div>

                        <div class="flex shrink-0 items-center gap-2">
                            <span
                                class="rounded-full px-2.5 py-0.5 text-[10px] font-semibold"
                                :class="
                                    doc.uploaded
                                        ? 'bg-emerald-50 text-emerald-700'
                                        : doc.required
                                          ? 'bg-amber-50 text-amber-800'
                                          : 'bg-gray-100 text-gray-500'
                                "
                            >
                                {{
                                    doc.uploaded
                                        ? 'Sudah diunggah'
                                        : 'Belum diunggah'
                                }}
                            </span>
                            <a
                                v-if="doc.uploaded && doc.download_url"
                                :href="doc.download_url"
                                class="inline-flex h-8 items-center gap-1 rounded-lg border border-gray-200 px-2.5 text-[11px] font-medium text-sm-navy transition-colors hover:bg-gray-50"
                            >
                                <Download class="size-3.5" aria-hidden="true" />
                                Unduh
                            </a>
                        </div>
                    </li>
                </ul>
            </div>
        </template>
    </section>
</template>
