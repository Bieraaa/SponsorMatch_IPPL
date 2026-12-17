<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import {
    Camera,
    ChevronDown,
    CircleAlert,
    Info,
    Lock,
    Star,
    Upload,
} from '@lucide/vue';
import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import CompanyProfileForm from '@/components/company/CompanyProfileForm.vue';
import CompanyVerificationSummaryCard, {
    type OwnerCompanyVerification,
} from '@/components/company/CompanyVerificationSummaryCard.vue';
import DeleteUser from '@/components/DeleteUser.vue';
import InputError from '@/components/InputError.vue';
import RatingBreakdown from '@/components/RatingBreakdown.vue';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { getInitials } from '@/composables/useInitials';
import { update as updateProfile } from '@/routes/profile';
import { send } from '@/routes/verification';
import type {
    CampaignCategoryOption,
    CompanyProfileForm as CompanyProfileFormData,
    UploadConfig,
} from '@/types/company';

/**
 * Halaman Profil / Pengaturan Akun (Figma "Profil", 19 Okt 2026).
 *
 * Prinsip penting:
 *  - Akun SELALU diambil dari props `auth.user` (pengguna yang login),
 *    bukan dari parameter/ID di URL.
 *  - Hanya nama, nomor telepon, dan foto profil yang bisa diubah.
 *  - Email & peran akun ditampilkan read-only. Peran akun ditetapkan saat
 *    pendaftaran dan TIDAK boleh diubah dari form ini (mencegah eskalasi
 *    hak akses).
 *  - Foto baru hanya di-PREVIEW di browser. File baru benar-benar diunggah
 *    saat "Simpan Perubahan" ditekan, sehingga "Batal" tidak menyentuh
 *    foto profil yang sudah tersimpan.
 */
type ProfilePhotoConfig = {
    maxSizeKb: number;
    extensions: string[];
    mimetypes: string[];
};

type ProfileReview = {
    id: number;
    rating: number;
    comment: string | null;
    createdAt: string | null;
    reviewerName: string;
    reviewerAvatar: string | null;
    reviewerRole: string | null;
    eventTitle: string | null;
};

type RatingSummary = {
    rating: number | null;
    average: number | null;
    reviewCount: number;
    breakdown: Record<number, number>;
};

const props = withDefaults(
    defineProps<{
        mustVerifyEmail?: boolean;
        status?: string | null;
        profilePhoto?: ProfilePhotoConfig;
        ratingSummary?: RatingSummary;
        reviews?: ProfileReview[];
        publicProfileUrl?: string | null;
        activeCollaborationCount?: number;
        activeCampaignCount?: number;
        activeProposalCount?: number;
        /** Profil perusahaan (hanya untuk akun sponsor). */
        companyProfile?: CompanyProfileFormData | null;
        companyCategories?: CampaignCategoryOption[];
        companyLogoConfig?: UploadConfig | null;
        /** Nama penanggung jawab & nama perusahaan terkunci. */
        identityLocked?: boolean;
        verificationStatus?: {
            value: string | null;
            label: string | null;
            is_verified: boolean;
        };
        /** Ringkasan data registrasi & verifikasi khusus pemilik akun perusahaan. */
        companyVerification?: OwnerCompanyVerification | null;
        /** Ringkasan data registrasi & verifikasi khusus pemilik akun (perusahaan & EO). */
        ownerVerification?: OwnerCompanyVerification | null;
    }>(),
    {
        mustVerifyEmail: false,
        status: null,
        identityLocked: false,
        verificationStatus: () => ({
            value: null,
            label: null,
            is_verified: false,
        }),
        companyVerification: null,
        ownerVerification: null,
        companyProfile: null,
        companyCategories: () => [],
        companyLogoConfig: null,
        profilePhoto: () => ({
            maxSizeKb: 2048,
            extensions: ['jpg', 'jpeg', 'png'],
            mimetypes: ['image/jpeg', 'image/png'],
        }),
        ratingSummary: () => ({
            rating: null,
            average: null,
            reviewCount: 0,
            breakdown: { 5: 0, 4: 0, 3: 0, 2: 0, 1: 0 },
        }),
        reviews: () => [],
        publicProfileUrl: null,
        activeCollaborationCount: 0,
        activeCampaignCount: 0,
        activeProposalCount: 0,
    },
);

const page = usePage();
const user = computed(() => page.props.auth.user);

const activeOwnerVerification = computed(
    () => props.ownerVerification ?? props.companyVerification ?? null,
);

const roleValue = computed(() =>
    user.value.role === 'sponsor' ? 'sponsor' : 'eo',
);
const roleLabel = computed(() =>
    roleValue.value === 'sponsor' ? 'Perusahaan' : 'Event Organizer',
);

const form = useForm({
    name: user.value.name ?? '',
    nomor_telepon: (user.value.nomor_telepon as string | null) ?? '',
});

/** File foto mentah disimpan di luar reactive() agar tidak dibungkus Proxy Vue. */
const pendingAvatarFile = shallowRef<File | null>(null);

watch(
    () => [user.value.name, user.value.nomor_telepon] as const,
    ([nextName, nextPhone]) => {
        if (!form.processing) {
            form.name = nextName ?? '';
            form.nomor_telepon = (nextPhone as string | null) ?? '';
        }
    },
);

/** Error validasi file dari sisi browser (sebelum request dikirim). */
const clientError = ref<string | null>(null);
/** Error umum dari server (500 / jaringan) — bukan error validasi field. */
const serverError = ref<string | null>(null);
/** Nama file yang sedang di-preview (belum tersimpan). */
const selectedFileName = ref<string | null>(null);

const fileInput = ref<HTMLInputElement | null>(null);
/** Object URL preview — wajib di-revoke supaya memori tidak bocor. */
const previewUrl = ref<string | null>(null);

const acceptTypes = computed(() =>
    (props.profilePhoto.mimetypes.length > 0
        ? props.profilePhoto.mimetypes
        : ['image/jpeg', 'image/png']
    ).join(','),
);
const allowedExtensions = computed(() =>
    props.profilePhoto.extensions.length > 0
        ? props.profilePhoto.extensions.map((ext) => ext.toLowerCase())
        : ['jpg', 'jpeg', 'png'],
);
const maxSizeBytes = computed(() => props.profilePhoto.maxSizeKb * 1024);
const maxSizeLabel = computed(() => {
    const kb = props.profilePhoto.maxSizeKb;

    return kb >= 1024 && kb % 1024 === 0 ? `${kb / 1024} MB` : `${kb} KB`;
});

const avatarSrc = computed(() => previewUrl.value ?? user.value.avatar ?? null);
const initials = computed(() => getInitials(user.value.name));
const hasPendingAvatar = computed(() => pendingAvatarFile.value !== null);
const avatarError = computed(
    () => (form.errors as Record<string, string | undefined>).avatar,
);
const profileFormErrors = computed(() =>
    Object.values(form.errors as Record<string, string | undefined>).filter(
        (msg): msg is string => typeof msg === 'string' && msg.trim() !== '',
    ),
);

function roundedRating(value: number | null): number {
    return value === null ? 0 : Math.round(value);
}

function formatRating(value: number | null): string {
    return value === null ? '—' : value.toFixed(1);
}

function formatReviewDate(value: string | null): string {
    if (!value) {
        return '';
    }

    return new Date(value).toLocaleDateString('id-ID', {
        day: 'numeric',
        month: 'long',
        year: 'numeric',
    });
}

function openFilePicker(): void {
    if (form.processing) {
        return;
    }

    fileInput.value?.click();
}

function revokePreview(): void {
    if (previewUrl.value) {
        URL.revokeObjectURL(previewUrl.value);
        previewUrl.value = null;
    }
}

/** Validasi file di browser — server tetap memvalidasi ulang isi binary asli. */
function validateFile(file: File): string | null {
    const extension = file.name.split('.').pop()?.toLowerCase() ?? '';

    if (!allowedExtensions.value.includes(extension)) {
        return 'Format foto harus JPG, JPEG, atau PNG.';
    }

    if (file.size > maxSizeBytes.value) {
        return `Ukuran foto maksimal ${maxSizeLabel.value}. Pilih file yang lebih kecil.`;
    }

    return null;
}

function onFileChange(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];

    clientError.value = null;

    if (!file) {
        return;
    }

    const error = validateFile(file);

    if (error) {
        clientError.value = error;
        // File tidak valid: JANGAN mengganti foto yang sedang tampil.
        pendingAvatarFile.value = null;
        selectedFileName.value = null;
        revokePreview();
        input.value = '';

        return;
    }

    revokePreview();
    previewUrl.value = URL.createObjectURL(file);
    pendingAvatarFile.value = file;
    selectedFileName.value = file.name;
    form.clearErrors('avatar' as never);
}

function cancelPhoto(): void {
    revokePreview();
    pendingAvatarFile.value = null;
    selectedFileName.value = null;
    clientError.value = null;
    form.clearErrors('avatar' as never);

    if (fileInput.value) {
        fileInput.value.value = '';
    }
}

function resetForm(): void {
    if (form.processing) {
        return;
    }

    form.name = user.value.name ?? '';
    form.nomor_telepon = (user.value.nomor_telepon as string | null) ?? '';
    form.clearErrors();
    cancelPhoto();
    serverError.value = null;
}

function submit(): void {
    if (form.processing) {
        return;
    }

    serverError.value = null;
    form.clearErrors();

    const commonOptions = {
        preserveScroll: true,
        onSuccess: () => {
            revokePreview();
            pendingAvatarFile.value = null;
            selectedFileName.value = null;
            clientError.value = null;

            if (fileInput.value) {
                fileInput.value.value = '';
            }
        },
        onHttpException: () => {
            serverError.value =
                'Server gagal memproses perubahan. Silakan coba lagi beberapa saat lagi.';
        },
        onNetworkError: () => {
            serverError.value =
                'Tidak dapat terhubung ke server. Periksa koneksi kamu lalu coba lagi.';
        },
    };

    const avatarFile = pendingAvatarFile.value;

    if (avatarFile instanceof File) {
        const fd = new FormData();
        fd.append('_method', 'PATCH');
        fd.append('name', form.name);
        fd.append('nomor_telepon', form.nomor_telepon ?? '');
        fd.append('avatar', avatarFile, avatarFile.name);

        form.transform(() => fd as unknown as Record<string, unknown>).post(
            updateProfile.url(),
            commonOptions,
        );
    } else {
        form.transform((data) => ({
            name: data.name,
            nomor_telepon: data.nomor_telepon,
        })).patch(updateProfile.url(), commonOptions);
    }
}

const removeHttpExceptionListener = router.on('httpException', () => {
    serverError.value =
        'Server gagal memproses perubahan. Silakan coba lagi beberapa saat lagi.';
});
const removeNetworkErrorListener = router.on('networkError', () => {
    serverError.value =
        'Tidak dapat terhubung ke server. Periksa koneksi kamu lalu coba lagi.';
});

onBeforeUnmount(() => {
    revokePreview();
    removeHttpExceptionListener();
    removeNetworkErrorListener();
});

const inputClass =
    'h-11 rounded-lg border-gray-300 bg-white px-3 text-sm text-sm-navy placeholder:text-gray-400 focus-visible:border-sm-red focus-visible:ring-sm-red/25 dark:bg-white';
</script>

<template>
    <Head title="Profil" />

    <div class="min-h-full bg-[#F7F8FA] pb-12">
        <div class="mx-auto w-full max-w-[1180px] px-4 py-6 xl:px-0">
            <!-- ===================== Header ===================== -->
            <header class="mb-6">
                <h1
                    class="text-2xl leading-tight font-semibold text-sm-navy lg:text-[30px]"
                >
                    Profil
                </h1>
                <p class="mt-2 max-w-2xl text-sm text-sm-card/70">
                    Kelola informasi profil kamu
                </p>
            </header>

            <!-- Status verifikasi identitas (hanya bila kartu verifikasi inline tidak tersedia) -->
            <div
                v-if="
                    !activeOwnerVerification && !verificationStatus.is_verified
                "
                class="mb-5 flex flex-col gap-2 rounded-xl border border-sm-navy/15 bg-white px-4 py-3 text-sm text-sm-navy sm:flex-row sm:items-center sm:justify-between"
            >
                <p class="flex items-start gap-2">
                    <Info class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    <span>
                        Status verifikasi identitas:
                        <span class="font-semibold">
                            {{ verificationStatus.label ?? 'Belum mengajukan' }}
                        </span>
                        <span v-if="verificationStatus.value !== 'pending'">
                            — selesaikan verifikasi untuk membuka semua fitur.
                        </span>
                    </span>
                </p>
                <Link
                    href="/verification"
                    class="inline-flex w-fit shrink-0 items-center justify-center rounded-lg bg-sm-red px-3 py-2 text-xs font-semibold text-white transition-colors hover:bg-sm-red-dark"
                >
                    {{
                        verificationStatus.value === 'pending'
                            ? 'Lihat status verifikasi'
                            : 'Lengkapi verifikasi'
                    }}
                </Link>
            </div>

            <!-- Email belum terverifikasi (fitur lama tetap dipertahankan) -->
            <div
                v-if="mustVerifyEmail && !user.email_verified_at"
                class="mb-5 flex flex-col gap-2 rounded-xl border border-sm-amber/40 bg-amber-50 px-4 py-3 text-sm text-amber-900 sm:flex-row sm:items-center sm:justify-between"
            >
                <p class="flex items-start gap-2">
                    <CircleAlert
                        class="mt-0.5 size-4 shrink-0"
                        aria-hidden="true"
                    />
                    Alamat email kamu belum diverifikasi.
                </p>
                <Link
                    :href="send()"
                    as="button"
                    class="w-fit font-semibold underline underline-offset-4 hover:text-amber-950"
                >
                    Kirim ulang email verifikasi
                </Link>
            </div>

            <div
                v-if="status === 'verification-link-sent'"
                class="mb-5 rounded-xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800"
                role="status"
            >
                Tautan verifikasi baru sudah dikirim ke alamat email kamu.
            </div>

            <!-- ===================== Kartu utama ===================== -->
            <div
                class="rounded-2xl border border-gray-200/80 bg-white shadow-sm"
            >
                <!-- ---------- Foto profil ---------- -->
                <section
                    class="flex flex-col gap-6 p-6 sm:flex-row sm:items-center sm:p-8"
                    aria-labelledby="photo-heading"
                >
                    <div class="relative w-fit shrink-0">
                        <Avatar class="size-28 rounded-full sm:size-36">
                            <AvatarImage
                                v-if="avatarSrc"
                                :src="avatarSrc"
                                :alt="`Foto profil ${user.name}`"
                                class="object-cover"
                            />
                            <AvatarFallback
                                class="rounded-full bg-sm-card text-4xl font-semibold text-white sm:text-5xl"
                            >
                                {{ initials || '?' }}
                            </AvatarFallback>
                        </Avatar>

                        <button
                            type="button"
                            class="absolute right-0 bottom-0 flex size-10 items-center justify-center rounded-full bg-sm-red text-white ring-4 ring-white transition-colors hover:bg-sm-red-dark focus-visible:ring-4 focus-visible:ring-sm-red/30 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-60 sm:size-11"
                            :disabled="form.processing"
                            aria-label="Ganti foto profil"
                            @click="openFilePicker"
                        >
                            <Camera class="size-5" aria-hidden="true" />
                        </button>
                    </div>

                    <div class="min-w-0 flex-1">
                        <h2
                            id="photo-heading"
                            class="text-lg font-semibold text-sm-navy"
                        >
                            Foto Profil
                        </h2>
                        <p class="mt-1 text-sm text-sm-card/70">
                            JPG atau PNG, maksimal {{ maxSizeLabel }}
                        </p>

                        <div class="mt-4 flex flex-wrap items-center gap-3">
                            <Button
                                type="button"
                                variant="outline"
                                class="h-11 rounded-lg border-sm-red/50 px-5 font-semibold text-sm-red hover:bg-sm-red/5 hover:text-sm-red-dark"
                                :disabled="form.processing"
                                @click="openFilePicker"
                            >
                                <Upload class="size-4" aria-hidden="true" />
                                Pilih Foto
                            </Button>

                            <Button
                                v-if="hasPendingAvatar"
                                type="button"
                                variant="ghost"
                                class="h-11 rounded-lg px-4 text-sm-card/70 hover:text-sm-red"
                                :disabled="form.processing"
                                @click="cancelPhoto"
                            >
                                Batalkan
                            </Button>
                        </div>

                        <p
                            class="mt-3 flex items-start gap-2 text-xs text-sm-card/60"
                        >
                            <Info
                                class="mt-0.5 size-4 shrink-0"
                                aria-hidden="true"
                            />
                            <span>
                                Hanya file JPG, JPEG, atau PNG yang diterima.
                                Maksimal {{ maxSizeLabel }}.
                            </span>
                        </p>

                        <p
                            v-if="selectedFileName"
                            class="mt-2 text-xs font-medium text-sm-card/70"
                        >
                            Dipilih: {{ selectedFileName }} — belum disimpan.
                        </p>

                        <p
                            v-if="clientError"
                            class="mt-2 flex items-start gap-1.5 text-sm text-sm-red"
                            role="alert"
                        >
                            <CircleAlert
                                class="mt-0.5 size-4 shrink-0"
                                aria-hidden="true"
                            />
                            {{ clientError }}
                        </p>
                        <InputError
                            v-else
                            :message="avatarError"
                            class="mt-2"
                        />

                        <!-- Input file asli disembunyikan; tombol di atas memicunya -->
                        <input
                            id="avatar-input"
                            ref="fileInput"
                            type="file"
                            class="hidden"
                            :accept="acceptTypes"
                            aria-label="Pilih foto profil (JPG, JPEG, atau PNG)"
                            @change="onFileChange"
                        />
                    </div>
                </section>

                <div class="mx-6 border-t border-gray-200 sm:mx-8"></div>

                <!-- ---------- Form informasi profil ---------- -->
                <form class="p-6 sm:p-8" novalidate @submit.prevent="submit">
                    <div
                        v-if="serverError"
                        class="mb-6 flex items-start gap-2 rounded-xl border border-sm-red/30 bg-red-50 px-4 py-3 text-sm text-sm-red"
                        role="alert"
                    >
                        <CircleAlert
                            class="mt-0.5 size-4 shrink-0"
                            aria-hidden="true"
                        />
                        {{ serverError }}
                    </div>

                    <div
                        v-if="profileFormErrors.length > 0"
                        class="mb-6 rounded-xl border border-sm-red/30 bg-red-50 px-4 py-3 text-sm text-sm-red"
                        role="alert"
                    >
                        <p class="flex items-center gap-2 font-semibold">
                            <CircleAlert
                                class="size-4 shrink-0"
                                aria-hidden="true"
                            />
                            Perubahan profil belum tersimpan
                        </p>
                        <ul class="mt-1 list-disc space-y-0.5 pl-6 text-xs">
                            <li
                                v-for="(msg, idx) in profileFormErrors"
                                :key="idx"
                            >
                                {{ msg }}
                            </li>
                        </ul>
                    </div>

                    <div
                        class="grid items-start gap-x-6 gap-y-5 md:grid-cols-2"
                    >
                        <!-- Nama Lengkap -->
                        <div class="grid content-start gap-2">
                            <Label
                                for="name"
                                class="text-sm font-semibold text-sm-navy"
                            >
                                Nama Lengkap
                            </Label>
                            <input
                                id="name"
                                v-model="form.name"
                                name="name"
                                type="text"
                                autocomplete="name"
                                :disabled="identityLocked"
                                required
                                maxlength="255"
                                placeholder="Masukkan nama lengkap"
                                :class="[
                                    'w-full border outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/20',
                                    inputClass,
                                    identityLocked
                                        ? 'cursor-not-allowed bg-gray-100'
                                        : '',
                                ]"
                                :aria-invalid="!!form.errors.name"
                                aria-describedby="name-error"
                            />
                            <div id="name-error">
                                <InputError :message="form.errors.name" />
                            </div>
                            <p
                                v-if="identityLocked"
                                class="mt-1.5 text-xs text-sm-card/60"
                            >
                                Nama penanggung jawab terkunci karena akun
                                sudah/sedang diverifikasi.
                            </p>
                        </div>

                        <!-- Jabatan / Peran akun (read-only) -->
                        <div class="grid content-start gap-2">
                            <Label
                                for="jabatan"
                                class="text-sm font-semibold text-sm-navy"
                            >
                                Jabatan
                            </Label>
                            <div class="relative">
                                <select
                                    id="jabatan"
                                    :value="roleValue"
                                    disabled
                                    class="h-11 w-full cursor-not-allowed appearance-none rounded-lg border border-gray-300 bg-white px-3 pr-10 text-sm text-sm-navy disabled:cursor-not-allowed disabled:opacity-100"
                                    aria-describedby="jabatan-hint"
                                >
                                    <option value="eo">Event Organizer</option>
                                    <option value="sponsor">Perusahaan</option>
                                </select>
                                <ChevronDown
                                    class="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-gray-400"
                                    aria-hidden="true"
                                />
                            </div>
                            <p
                                id="jabatan-hint"
                                class="flex items-start gap-1.5 text-xs text-sm-card/60"
                            >
                                <Lock
                                    class="mt-0.5 size-3.5 shrink-0"
                                    aria-hidden="true"
                                />
                                <span>
                                    Peran akun: {{ roleLabel }}. Peran
                                    ditetapkan saat pendaftaran dan tidak dapat
                                    diubah di halaman ini.
                                </span>
                            </p>
                        </div>

                        <!-- Nomor Telepon -->
                        <div class="grid content-start gap-2">
                            <Label
                                for="nomor_telepon"
                                class="text-sm font-semibold text-sm-navy"
                            >
                                Nomor Telepon
                            </Label>
                            <input
                                id="nomor_telepon"
                                v-model="form.nomor_telepon"
                                name="nomor_telepon"
                                type="tel"
                                inputmode="tel"
                                autocomplete="tel"
                                maxlength="30"
                                placeholder="+62 812-3456-7890"
                                :class="[
                                    'w-full border outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/20',
                                    inputClass,
                                ]"
                                :aria-invalid="!!form.errors.nomor_telepon"
                                aria-describedby="nomor_telepon-error"
                            />
                            <div id="nomor_telepon-error">
                                <InputError
                                    :message="form.errors.nomor_telepon"
                                />
                            </div>
                        </div>

                        <!-- Alamat Email (read-only) -->
                        <div class="grid content-start gap-2">
                            <Label
                                for="email"
                                class="text-sm font-semibold text-sm-navy"
                            >
                                Alamat Email
                            </Label>
                            <div class="relative">
                                <Input
                                    id="email"
                                    :model-value="user.email"
                                    name="email"
                                    type="email"
                                    readonly
                                    aria-readonly="true"
                                    aria-describedby="email-hint"
                                    class="h-11 cursor-not-allowed rounded-lg border-gray-300 bg-white px-3 pr-10 text-sm text-sm-navy focus-visible:border-gray-300 focus-visible:ring-0 dark:bg-white"
                                />
                                <Lock
                                    class="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-gray-400"
                                    aria-hidden="true"
                                />
                            </div>
                            <p
                                id="email-hint"
                                class="flex items-start gap-1.5 text-xs text-sm-card/60"
                            >
                                <Info
                                    class="mt-0.5 size-3.5 shrink-0"
                                    aria-hidden="true"
                                />
                                Email tidak dapat diubah melalui halaman ini.
                            </p>
                        </div>
                    </div>

                    <div
                        class="mt-8 flex flex-col-reverse gap-3 border-t border-gray-200 pt-6 sm:flex-row sm:items-center"
                    >
                        <Button
                            type="submit"
                            class="h-11 rounded-lg bg-sm-red px-6 font-semibold text-white hover:bg-sm-red-dark focus-visible:ring-sm-red/30"
                            :disabled="form.processing"
                        >
                            <Spinner
                                v-if="form.processing"
                                class="size-4 text-white"
                            />
                            {{
                                form.processing
                                    ? 'Menyimpan...'
                                    : 'Simpan Perubahan'
                            }}
                        </Button>

                        <Button
                            type="button"
                            variant="outline"
                            class="h-11 rounded-lg border-sm-red/50 px-6 font-semibold text-sm-red hover:bg-sm-red/5 hover:text-sm-red-dark"
                            :disabled="form.processing"
                            @click="resetForm"
                        >
                            Batal
                        </Button>
                    </div>
                </form>
            </div>

            <!-- ===================== Profil Perusahaan (sponsor) ===================== -->
            <CompanyProfileForm
                v-if="companyProfile && companyLogoConfig"
                class="mt-6"
                :profile="companyProfile"
                :categories="companyCategories"
                :logo-config="companyLogoConfig"
                :identity-locked="identityLocked"
            />

            <!-- ===================== Kebutuhan Registrasi & Verifikasi (khusus pemilik akun perusahaan & EO) ===================== -->
            <CompanyVerificationSummaryCard
                v-if="activeOwnerVerification"
                id="verifikasi-akun"
                class="mt-6"
                :verification="activeOwnerVerification"
                :editable="true"
            />

            <!-- ===================== Rating & Ulasan ===================== -->
            <section
                class="mt-6 overflow-hidden rounded-2xl border border-gray-200/80 bg-white shadow-sm"
                aria-labelledby="reviews-heading"
            >
                <div
                    class="flex flex-col gap-5 border-b border-gray-200 p-6 sm:flex-row sm:items-center sm:justify-between sm:p-8"
                >
                    <div class="min-w-0">
                        <h2
                            id="reviews-heading"
                            class="text-lg font-semibold text-sm-navy"
                        >
                            Rating &amp; Ulasan
                        </h2>
                        <p class="mt-1 text-sm text-sm-card/70">
                            Penilaian dari mitra kerja sama tentang akun kamu.
                        </p>
                        <Link
                            v-if="publicProfileUrl"
                            :href="publicProfileUrl"
                            class="mt-2 inline-flex text-xs font-semibold text-sm-red underline underline-offset-4 hover:text-sm-red-dark"
                        >
                            Lihat profil publik
                        </Link>
                    </div>

                    <div
                        class="flex w-fit items-center gap-4 rounded-xl bg-amber-50 px-4 py-3 ring-1 ring-amber-100"
                    >
                        <div class="text-center">
                            <p
                                class="text-3xl leading-none font-bold text-sm-navy"
                            >
                                {{ formatRating(ratingSummary.rating) }}
                            </p>
                            <p
                                class="mt-1 text-[11px] font-medium text-sm-card/60"
                            >
                                dari 5
                            </p>
                        </div>
                        <div>
                            <div
                                class="flex items-center gap-0.5"
                                :aria-label="`Rating ${formatRating(ratingSummary.rating)} dari 5`"
                            >
                                <Star
                                    v-for="star in 5"
                                    :key="`summary-${star}`"
                                    class="size-4"
                                    :class="
                                        star <=
                                        roundedRating(ratingSummary.rating)
                                            ? 'fill-amber-400 text-amber-400'
                                            : 'text-gray-300'
                                    "
                                    aria-hidden="true"
                                />
                            </div>
                            <p class="mt-1 text-xs text-sm-card/70">
                                {{ ratingSummary.reviewCount }} ulasan diterima
                            </p>
                        </div>
                    </div>
                </div>

                <div
                    v-if="ratingSummary.reviewCount > 0"
                    class="border-b border-gray-100 px-6 py-4 sm:px-8"
                >
                    <p class="mb-2 text-[11px] font-medium text-sm-card/60">
                        Sebaran rating
                    </p>
                    <RatingBreakdown
                        :breakdown="ratingSummary.breakdown"
                        :total="ratingSummary.reviewCount"
                    />
                </div>

                <div v-if="reviews.length > 0" class="divide-y divide-gray-100">
                    <article
                        v-for="review in reviews"
                        :key="review.id"
                        class="p-6 sm:p-8"
                    >
                        <div class="flex items-start gap-4">
                            <Avatar class="size-11 shrink-0">
                                <AvatarImage
                                    v-if="review.reviewerAvatar"
                                    :src="review.reviewerAvatar"
                                    :alt="`Foto ${review.reviewerName}`"
                                    class="object-cover"
                                />
                                <AvatarFallback
                                    class="bg-sm-card text-sm font-semibold text-white"
                                >
                                    {{
                                        getInitials(review.reviewerName) || '?'
                                    }}
                                </AvatarFallback>
                            </Avatar>

                            <div class="min-w-0 flex-1">
                                <div
                                    class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between"
                                >
                                    <div class="min-w-0">
                                        <p
                                            class="truncate font-semibold text-sm-navy"
                                        >
                                            {{ review.reviewerName }}
                                        </p>
                                        <p
                                            class="mt-0.5 text-xs text-sm-card/60"
                                        >
                                            <span v-if="review.reviewerRole">
                                                {{ review.reviewerRole }}
                                            </span>
                                            <span
                                                v-if="
                                                    review.reviewerRole &&
                                                    review.createdAt
                                                "
                                            >
                                                ·
                                            </span>
                                            <span v-if="review.createdAt">
                                                {{
                                                    formatReviewDate(
                                                        review.createdAt,
                                                    )
                                                }}
                                            </span>
                                        </p>
                                    </div>

                                    <div
                                        class="flex shrink-0 items-center gap-0.5"
                                        :aria-label="`${review.rating} dari 5 bintang`"
                                    >
                                        <Star
                                            v-for="star in 5"
                                            :key="`review-${review.id}-${star}`"
                                            class="size-4"
                                            :class="
                                                star <= review.rating
                                                    ? 'fill-amber-400 text-amber-400'
                                                    : 'text-gray-300'
                                            "
                                            aria-hidden="true"
                                        />
                                    </div>
                                </div>

                                <p
                                    v-if="review.eventTitle"
                                    class="mt-3 text-xs font-medium text-sm-red"
                                >
                                    Kerja sama: {{ review.eventTitle }}
                                </p>
                                <p
                                    class="mt-2 text-sm leading-relaxed text-sm-card/80"
                                >
                                    {{
                                        review.comment ||
                                        'Tidak ada komentar pada ulasan ini.'
                                    }}
                                </p>
                            </div>
                        </div>
                    </article>
                </div>

                <div
                    v-else
                    class="flex flex-col items-center justify-center px-6 py-12 text-center"
                >
                    <span
                        class="flex size-12 items-center justify-center rounded-full bg-gray-100 text-gray-400"
                        aria-hidden="true"
                    >
                        <Star class="size-6" />
                    </span>
                    <p class="mt-3 font-semibold text-sm-navy">
                        Belum ada ulasan
                    </p>
                    <p class="mt-1 max-w-md text-sm text-sm-card/60">
                        Ulasan dari mitra kerja sama akan muncul di sini setelah
                        kerja sama selesai.
                    </p>
                </div>
            </section>

            <!-- ===================== Zona Berbahaya ===================== -->
            <DeleteUser
                class="mt-6"
                :active-collaboration-count="activeCollaborationCount"
                :active-campaign-count="activeCampaignCount"
                :active-proposal-count="activeProposalCount"
            />
        </div>
    </div>
</template>
