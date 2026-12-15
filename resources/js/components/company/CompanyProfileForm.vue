<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { formatRupiahInput, rupiahInputDigits } from '@/lib/utils';
import { Building2, ImagePlus, Save, Tags } from '@lucide/vue';
import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { update } from '@/routes/company/profile';
import type {
    CampaignCategoryOption,
    CompanyProfileForm as CompanyProfileFormData,
    UploadConfig,
} from '@/types/company';

/**
 * Form profil perusahaan yang digabung ke halaman Pengaturan Akun.
 *
 * Profil adalah sumber utama rekomendasi/pencocokan. Minimal nama perusahaan dan
 * bidang industri wajib diisi; campaign tetap opsional.
 */
const props = defineProps<{
    profile: CompanyProfileFormData;
    categories: CampaignCategoryOption[];
    logoConfig: UploadConfig;
    /** Nama perusahaan terkunci saat akun verified/pending. */
    identityLocked?: boolean;
}>();

const fileInput = ref<HTMLInputElement | null>(null);
const logoPreview = ref<string | null>(props.profile.logo_url);
const pendingLogoFile = shallowRef<File | null>(null);
let objectUrl: string | null = null;

const form = useForm({
    company_name: props.profile.company_name ?? '',
    industry: props.profile.industry ?? '',
    description: props.profile.description ?? '',
    website: props.profile.website ?? '',
    sponsorship_min: props.profile.sponsorship_min?.toString() ?? '',
    sponsorship_max: props.profile.sponsorship_max?.toString() ?? '',
    event_types: props.profile.event_types ?? '',
    target_audience: props.profile.target_audience ?? '',
    categories: [...props.profile.categories],
});

const logoError = computed(
    () => (form.errors as Record<string, string | undefined>).logo,
);
const companyFormErrors = computed(() =>
    Object.values(form.errors as Record<string, string | undefined>).filter(
        (msg): msg is string => typeof msg === 'string' && msg.trim() !== '',
    ),
);

watch(
    () => props.profile.logo_url,
    (value) => {
        if (objectUrl === null) {
            logoPreview.value = value;
        }
    },
);

const accept = computed(() =>
    props.logoConfig.extensions.map((extension) => `.${extension}`).join(','),
);

const formats = computed(() =>
    props.logoConfig.extensions
        .map((extension) => extension.toUpperCase())
        .join(', '),
);

const maxSizeMb = computed(() =>
    (props.logoConfig.max_kb / 1024).toFixed(1).replace('.0', ''),
);

function pickLogo(): void {
    fileInput.value?.click();
}

function onLogoChange(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0] ?? null;

    if (!file) {
        return;
    }

    pendingLogoFile.value = file;

    if (objectUrl !== null) {
        URL.revokeObjectURL(objectUrl);
        objectUrl = null;
    }

    objectUrl = URL.createObjectURL(file);
    logoPreview.value = objectUrl;
}

function submit(): void {
    const logoFile = pendingLogoFile.value;

    const options = {
        preserveScroll: true,
        onSuccess: () => {
            pendingLogoFile.value = null;

            if (objectUrl !== null) {
                URL.revokeObjectURL(objectUrl);
                objectUrl = null;
            }

            if (fileInput.value) {
                fileInput.value.value = '';
            }
        },
    };

    if (logoFile instanceof File) {
        const fd = new FormData();
        fd.append('_method', 'PATCH');
        fd.append('company_name', form.company_name);
        fd.append('industry', form.industry);
        fd.append('description', form.description ?? '');
        fd.append('website', form.website ?? '');
        fd.append('sponsorship_min', form.sponsorship_min ?? '');
        fd.append('sponsorship_max', form.sponsorship_max ?? '');
        fd.append('event_types', form.event_types ?? '');
        fd.append('target_audience', form.target_audience ?? '');
        for (const catId of form.categories) {
            fd.append('categories[]', String(catId));
        }
        fd.append('logo', logoFile, logoFile.name);

        form.transform(() => fd as unknown as Record<string, unknown>).post(
            update().url,
            options,
        );
    } else {
        form.transform((data) => ({ ...data })).patch(update().url, options);
    }
}

onBeforeUnmount(() => {
    if (objectUrl !== null) {
        URL.revokeObjectURL(objectUrl);
    }
});
</script>

<template>
    <form
        class="rounded-2xl border border-gray-200/80 bg-white p-6 shadow-sm sm:p-8"
        @submit.prevent="submit"
    >
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2
                    class="flex items-center gap-2 text-lg font-semibold text-sm-navy"
                >
                    <Building2 class="size-5 text-sm-red" />
                    Profil Perusahaan
                </h2>
                <p class="mt-1 text-sm text-sm-card/70">
                    Profil ini menjadi sumber utama rekomendasi untuk perusahaan
                    kamu.
                </p>
            </div>
        </div>

        <div
            v-if="companyFormErrors.length > 0"
            class="mt-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-xs text-sm-red"
            role="alert"
        >
            <p class="font-semibold">Profil perusahaan belum tersimpan</p>
            <ul class="mt-1 list-disc space-y-0.5 pl-5">
                <li v-for="(msg, idx) in companyFormErrors" :key="idx">
                    {{ msg }}
                </li>
            </ul>
        </div>

        <section class="mt-5">
            <div class="grid gap-5 md:grid-cols-[180px_minmax(0,1fr)]">
                <div>
                    <div
                        class="flex h-[150px] w-[150px] items-center justify-center overflow-hidden rounded-2xl border border-gray-200 bg-gray-50"
                    >
                        <img
                            v-if="logoPreview"
                            :src="logoPreview"
                            alt="Logo perusahaan"
                            class="h-full w-full object-contain p-3"
                        />
                        <ImagePlus v-else class="h-8 w-8 text-gray-400" />
                    </div>

                    <input
                        ref="fileInput"
                        type="file"
                        class="hidden"
                        :accept="accept"
                        @change="onLogoChange"
                    />

                    <button
                        type="button"
                        class="mt-3 w-[150px] rounded-lg border border-gray-300 bg-white px-3 py-2 text-[11px] font-semibold text-sm-navy hover:bg-gray-50"
                        @click="pickLogo"
                    >
                        Pilih Logo
                    </button>

                    <p class="mt-2 text-[10px] leading-relaxed text-sm-card/50">
                        {{ formats }} · maks. {{ maxSizeMb }} MB
                    </p>
                    <InputError :message="logoError" class="mt-1" />
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <label
                            for="company_name"
                            class="text-xs font-semibold text-sm-navy"
                        >
                            Nama perusahaan
                            <span class="text-sm-red">*</span>
                        </label>
                        <input
                            id="company_name"
                            v-model="form.company_name"
                            type="text"
                            maxlength="100"
                            :disabled="props.identityLocked"
                            class="mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm text-sm-navy outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                        />
                        <InputError
                            class="mt-1"
                            :message="form.errors.company_name"
                        />
                        <p
                            v-if="props.identityLocked"
                            class="mt-1.5 text-xs text-sm-card/60"
                        >
                            Nama perusahaan terkunci karena akun sudah/sedang
                            diverifikasi.
                        </p>
                    </div>

                    <div>
                        <label
                            for="industry"
                            class="text-xs font-semibold text-sm-navy"
                        >
                            Bidang industri
                            <span class="text-sm-red">*</span>
                        </label>
                        <input
                            id="industry"
                            v-model="form.industry"
                            type="text"
                            maxlength="100"
                            placeholder="Contoh: Teknologi, Otomotif"
                            class="mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm text-sm-navy outline-none placeholder:text-gray-400 focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                        />
                        <InputError
                            class="mt-1"
                            :message="form.errors.industry"
                        />
                    </div>

                    <div>
                        <label
                            for="website"
                            class="text-xs font-semibold text-sm-navy"
                        >
                            Website
                        </label>
                        <input
                            id="website"
                            v-model="form.website"
                            type="url"
                            maxlength="255"
                            placeholder="https://perusahaan.co.id"
                            class="mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm text-sm-navy outline-none placeholder:text-gray-400 focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                        />
                        <InputError
                            class="mt-1"
                            :message="form.errors.website"
                        />
                    </div>

                    <div class="sm:col-span-2">
                        <label
                            for="description"
                            class="text-xs font-semibold text-sm-navy"
                        >
                            Deskripsi perusahaan
                        </label>
                        <textarea
                            id="description"
                            v-model="form.description"
                            rows="4"
                            maxlength="3000"
                            placeholder="Ceritakan bisnis, produk, dan fokus sponsorship perusahaan."
                            class="mt-1.5 w-full resize-y rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm text-sm-navy outline-none placeholder:text-gray-400 focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                        ></textarea>
                        <InputError
                            class="mt-1"
                            :message="form.errors.description"
                        />
                    </div>
                </div>
            </div>
        </section>

        <section class="mt-7 border-t border-gray-100 pt-6">
            <h3 class="text-sm font-semibold text-sm-navy">
                Preferensi sponsorship
            </h3>

            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                <div>
                    <label
                        for="sponsorship_min"
                        class="text-xs font-semibold text-sm-navy"
                    >
                        Dana sponsorship minimum
                    </label>
                    <input
                        id="sponsorship_min"
                        :value="formatRupiahInput(form.sponsorship_min)"
                        type="text"
                        inputmode="numeric"
                        placeholder="40.000.000"
                        class="mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm text-sm-navy outline-none placeholder:text-gray-400 focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                        @input="
                            form.sponsorship_min = rupiahInputDigits(
                                ($event.target as HTMLInputElement).value,
                            )
                        "
                    />
                    <InputError
                        class="mt-1"
                        :message="form.errors.sponsorship_min"
                    />
                </div>

                <div>
                    <label
                        for="sponsorship_max"
                        class="text-xs font-semibold text-sm-navy"
                    >
                        Dana sponsorship maksimum
                    </label>
                    <input
                        id="sponsorship_max"
                        :value="formatRupiahInput(form.sponsorship_max)"
                        type="text"
                        inputmode="numeric"
                        placeholder="120.000.000"
                        class="mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm text-sm-navy outline-none placeholder:text-gray-400 focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                        @input="
                            form.sponsorship_max = rupiahInputDigits(
                                ($event.target as HTMLInputElement).value,
                            )
                        "
                    />
                    <InputError
                        class="mt-1"
                        :message="form.errors.sponsorship_max"
                    />
                </div>

                <div class="sm:col-span-2">
                    <label
                        for="event_types"
                        class="text-xs font-semibold text-sm-navy"
                    >
                        Jenis event yang diminati
                    </label>
                    <input
                        id="event_types"
                        v-model="form.event_types"
                        type="text"
                        maxlength="500"
                        placeholder="Musik, Olahraga, Edukasi"
                        class="mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm text-sm-navy outline-none placeholder:text-gray-400 focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                    />
                    <p class="mt-1 text-[10px] text-sm-card/55">
                        Pisahkan dengan koma.
                    </p>
                    <InputError
                        class="mt-1"
                        :message="form.errors.event_types"
                    />
                </div>

                <div class="sm:col-span-2">
                    <label
                        for="target_audience"
                        class="text-xs font-semibold text-sm-navy"
                    >
                        Target audiens
                    </label>
                    <input
                        id="target_audience"
                        v-model="form.target_audience"
                        type="text"
                        maxlength="500"
                        placeholder="Gen Z, Milenial muda"
                        class="mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm text-sm-navy outline-none placeholder:text-gray-400 focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                    />
                    <InputError
                        class="mt-1"
                        :message="form.errors.target_audience"
                    />
                </div>
            </div>
        </section>

        <section class="mt-7 border-t border-gray-100 pt-6">
            <h3
                class="flex items-center gap-2 text-sm font-semibold text-sm-navy"
            >
                <Tags class="h-4 w-4 text-sm-red" />
                Kategori sponsorship yang diminati
            </h3>
            <p class="mt-1 text-[11px] text-sm-card/60">
                Kategori membantu sistem mencocokkan profil dengan event yang
                relevan.
            </p>

            <div class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                <label
                    v-for="category in categories"
                    :key="category.id"
                    class="flex cursor-pointer items-start gap-2.5 rounded-lg border border-gray-200 bg-white px-3 py-2.5 text-xs transition-colors hover:border-sm-red/40"
                    :class="{
                        'border-sm-red/50 bg-red-50/40':
                            form.categories.includes(category.id),
                    }"
                >
                    <input
                        v-model="form.categories"
                        type="checkbox"
                        :value="category.id"
                        class="mt-0.5 h-4 w-4 rounded border-gray-300 text-sm-red focus:ring-sm-red"
                    />
                    <span class="min-w-0">
                        <span class="block font-semibold text-sm-navy">
                            {{ category.name }}
                        </span>
                        <span
                            v-if="category.description"
                            class="mt-0.5 block text-[10px] leading-snug text-sm-card/55"
                        >
                            {{ category.description }}
                        </span>
                    </span>
                </label>
            </div>
            <InputError class="mt-1" :message="form.errors.categories" />
        </section>

        <div
            class="mt-7 flex items-center justify-end gap-2 border-t border-gray-200 pt-5"
        >
            <button
                type="submit"
                :disabled="form.processing"
                class="inline-flex h-10 items-center gap-2 rounded-lg bg-sm-red px-4 text-xs font-semibold text-white transition-colors hover:bg-sm-red-dark disabled:cursor-not-allowed disabled:opacity-60"
            >
                <Save class="h-4 w-4" />
                {{ form.processing ? 'Menyimpan...' : 'Simpan Profil' }}
            </button>
        </div>
    </form>
</template>
