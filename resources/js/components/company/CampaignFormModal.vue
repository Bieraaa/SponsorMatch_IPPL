<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import {
    CircleAlert,
    FileUp,
    ImagePlus,
    Loader2,
    Megaphone,
    ScanText,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import ExtractionReviewPanel from '@/components/ExtractionReviewPanel.vue';
import InputError from '@/components/InputError.vue';
import { formatRupiahInput, rupiahInputDigits } from '@/lib/utils';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { ekstrak, store, update } from '@/routes/company/campaigns';
import type {
    ExtractionErrorCode,
    ExtractionErrorResponse,
    ExtractionFieldResult,
    ExtractionSectionKey,
} from '@/types/extraction';
import type {
    CampaignCategoryOption,
    CampaignObjectiveOption,
    CampaignTaxonomyOption,
    CompanyCampaign,
    UploadConfig,
} from '@/types/company';

/**
 * Dialog buat / edit campaign perusahaan.
 *
 * Campaign bersifat opsional: perusahaan boleh menyimpan sebagai `draft`
 * lebih dulu. Campaign hanya muncul sebagai peluang aktif bila statusnya
 * `active`, lengkap dengan tujuan & kategori, dan tanggal berakhirnya belum
 * lewat. Status `paused` tersedia untuk jeda sementara.
 */
const props = withDefaults(
    defineProps<{
        open: boolean;
        campaign: CompanyCampaign | null;
        categories: CampaignCategoryOption[];
        objectiveOptions: CampaignObjectiveOption[];
        taxonomyOptions: CampaignTaxonomyOption[];
        bannerConfig: UploadConfig;
        pdfMaxKb?: number;
    }>(),
    {
        objectiveOptions: () => [],
        taxonomyOptions: () => [],
        pdfMaxKb: 30720,
    },
);

const pdfMaxMb = computed(() => Math.max(1, Math.round(props.pdfMaxKb / 1024)));

const emit = defineEmits<{
    'update:open': [value: boolean];
}>();

const bannerPreview = ref<string | null>(null);
const bannerName = ref<string | null>(null);

/** PDF brief dipakai untuk ekstraksi dan disimpan saat tombol simpan ditekan. */
const pdfFile = ref<File | null>(null);
const pdfName = ref<string | null>(null);
const pdfSize = ref<number>(0);
const pdfError = ref<string | null>(null);
const extracting = ref(false);
const extractError = ref<string | null>(null);
const extractErrorCode = ref<ExtractionErrorCode | null>(null);
const extractReadSections = ref<ExtractionSectionKey[]>([]);
const extractSkippedSections = ref<ExtractionSectionKey[]>([]);
const scannedUploadAllowed = ref(false);
const extractedLabels = ref<string[]>([]);
const extractedByAi = ref(false);
const extractedResults = ref<Record<string, ExtractionFieldResult>>({});
const extractedWarnings = ref<string[]>([]);
const extractedUnmapped = ref<string[]>([]);
const extractedScanned = ref(false);

/** Persetujuan eksplisit untuk mengirim teks dokumen ke Google Gemini. */
const aiExtractionConsent = ref(false);

/** Persetujuan khusus untuk mengirim berkas PDF pindai penuh. */
const scannedPdfConsent = ref(false);

/** Respons CompanyCampaignController::extract. */
type ExtractFieldValue = string | number | string[] | null;

type CampaignExtractResponse = {
    fields: Record<string, ExtractFieldValue>;
    field_results?: Record<string, ExtractionFieldResult>;
    filled: string[];
    source?: 'gemini' | 'regex';
    scanned?: boolean;
    warnings?: string[];
    unmapped?: string[];
    read_sections?: ExtractionSectionKey[];
    skipped_sections?: ExtractionSectionKey[];
};

type CampaignExtractPayload = CampaignExtractResponse &
    Partial<ExtractionErrorResponse> & {
        allow_scanned_upload?: boolean;
    };

type CampaignFormStatus = 'draft' | 'active' | 'paused';

const form = useForm({
    title: '',
    description: '',
    idKategori: '' as number | string,
    purpose: '',
    objectives: [] as string[],
    target_audience: '',
    event_categories: [] as string[],
    budgetMin: '' as number | string,
    budgetMax: '' as number | string,
    total_budget: '' as number | string,
    supportType: 'Dana',
    benefits: '',
    desired_benefits: '',
    exclusions: '',
    regions: [] as string[],
    estimatedParticipant: '' as number | string,
    periodStart: '',
    periodEnd: '',
    status: 'draft' as CampaignFormStatus,
    banner: null as File | null,
    brief_document: null as File | null,
});

const inputClass =
    'h-10 w-full rounded-lg border border-gray-300 bg-white px-3 text-sm text-sm-navy outline-none placeholder:text-gray-400 focus:border-sm-red focus:ring-2 focus:ring-sm-red/15';

const textareaClass =
    'w-full resize-y rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-sm-navy outline-none placeholder:text-gray-400 focus:border-sm-red focus:ring-2 focus:ring-sm-red/15';

const sectionClass =
    'rounded-xl border border-gray-200 bg-gray-50/50 p-3 sm:p-4';

const sectionTitleClass =
    'text-[13px] font-semibold tracking-wide text-sm-navy uppercase';

const accept = props.bannerConfig.extensions
    .map((extension) => `.${extension}`)
    .join(',');

/** Terima hasil ekstraksi dalam bentuk array maupun string dipisah koma. */
function stringList(value: ExtractFieldValue, allowed?: string[]): string[] {
    const parts = Array.isArray(value)
        ? value
        : typeof value === 'string'
          ? value.split(',')
          : [];

    const items = parts
        .filter((part): part is string => typeof part === 'string')
        .map((part) => part.trim())
        .filter((part) => part !== '' && part !== '[DIHAPUS]');

    const unique = [...new Set(items)];

    return allowed ? unique.filter((item) => allowed.includes(item)) : unique;
}

function toggleSelection(
    field: 'objectives' | 'event_categories',
    key: string,
): void {
    const values = form[field];
    form[field] = values.includes(key)
        ? values.filter((item) => item !== key)
        : [...values, key];
}

function onRegionsInput(event: Event): void {
    form.regions = stringList((event.target as HTMLInputElement).value).slice(
        0,
        10,
    );
}

function resetExtractionReview(): void {
    extractErrorCode.value = null;
    extractReadSections.value = [];
    extractSkippedSections.value = [];
    scannedUploadAllowed.value = false;
    extractedLabels.value = [];
    extractedByAi.value = false;
    extractedResults.value = {};
    extractedWarnings.value = [];
    extractedUnmapped.value = [];
    extractedScanned.value = false;
}

function syncForm(): void {
    form.clearErrors();
    bannerName.value = null;
    pdfFile.value = null;
    pdfName.value = null;
    pdfSize.value = 0;
    pdfError.value = null;
    extractError.value = null;
    resetExtractionReview();
    aiExtractionConsent.value = false;
    scannedPdfConsent.value = false;

    const campaign = props.campaign;

    const status: CampaignFormStatus =
        campaign?.effective_status === 'active'
            ? 'active'
            : campaign?.effective_status === 'paused'
              ? 'paused'
              : 'draft';

    form.defaults({
        title: campaign?.title ?? '',
        description: campaign?.description ?? '',
        idKategori: campaign?.category_id ?? '',
        purpose: campaign?.purpose ?? '',
        objectives: [...(campaign?.objectives ?? [])],
        target_audience: campaign?.target_audience ?? '',
        event_categories: [...(campaign?.event_categories ?? [])],
        budgetMin: campaign?.budget_min ?? '',
        budgetMax: campaign?.budget_max ?? '',
        total_budget: campaign?.total_budget ?? '',
        supportType: campaign?.support_type ?? 'Dana',
        benefits: campaign?.benefits ?? '',
        desired_benefits: campaign?.desired_benefits ?? '',
        exclusions: campaign?.exclusions ?? '',
        regions: [...(campaign?.regions ?? [])],
        estimatedParticipant: campaign?.estimated_participant ?? '',
        periodStart: campaign?.period_start ?? '',
        periodEnd: campaign?.period_end ?? '',
        status,
        banner: null,
        brief_document: null,
    });

    bannerPreview.value = campaign?.banner_url ?? null;
    form.reset();
}

watch(
    () => props.open,
    (open) => {
        if (open) {
            syncForm();
        }
    },
    { immediate: true },
);

function onBannerChange(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0] ?? null;

    form.banner = file;
    bannerName.value = file?.name ?? null;

    if (file) {
        bannerPreview.value = URL.createObjectURL(file);
    }
}

function onPdfChange(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0] ?? null;

    pdfFile.value = file;
    // PDF yang dipakai untuk ekstraksi juga disimpan sebagai brief document
    // saat form disubmit (D8: tidak ada penyimpanan sebelum pengguna menekan
    // tombol simpan).
    form.brief_document = file;
    pdfName.value = file?.name ?? null;
    pdfSize.value = file?.size ?? 0;
    pdfError.value = null;
    extractError.value = null;
    resetExtractionReview();
    aiExtractionConsent.value = false;
    scannedPdfConsent.value = false;

    if (!file) {
        return;
    }

    if (file.type && file.type !== 'application/pdf') {
        pdfError.value = 'File harus berupa PDF.';
        return;
    }

    if (file.size > props.pdfMaxKb * 1024) {
        pdfError.value = `Ukuran file ${formatBytes(file.size)} melebihi batas ${pdfMaxMb.value} MB.`;
    }
}

function formatBytes(size: number): string {
    if (size < 1024) {
        return `${size} B`;
    }

    if (size < 1024 * 1024) {
        return `${(size / 1024).toFixed(1)} KB`;
    }

    return `${(size / (1024 * 1024)).toFixed(1)} MB`;
}

/** Token CSRF untuk request fetch (Laravel menaruhnya di cookie). */
function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/** Tempel hasil ekstraksi ke state form (hanya field yang ditemukan). */
function applyExtracted(fields: CampaignExtractResponse['fields']): void {
    if (typeof fields.title === 'string') {
        form.title = fields.title;
    }

    if (typeof fields.description === 'string') {
        form.description = fields.description;
    }

    if (typeof fields.purpose === 'string') {
        form.purpose = fields.purpose;
    }

    if (fields.idKategori !== null && fields.idKategori !== undefined) {
        form.idKategori = Number(fields.idKategori);
    }

    if (typeof fields.target_audience === 'string') {
        form.target_audience = fields.target_audience;
    }

    if (fields.budgetMin !== null && fields.budgetMin !== undefined) {
        form.budgetMin = String(fields.budgetMin);
    }

    if (fields.budgetMax !== null && fields.budgetMax !== undefined) {
        form.budgetMax = String(fields.budgetMax);
    }

    if (typeof fields.supportType === 'string') {
        form.supportType = fields.supportType;
    }

    if (typeof fields.benefits === 'string') {
        form.benefits = fields.benefits;
    }

    if (
        fields.estimatedParticipant !== null &&
        fields.estimatedParticipant !== undefined
    ) {
        form.estimatedParticipant = String(fields.estimatedParticipant);
    }

    if (typeof fields.periodStart === 'string') {
        form.periodStart = fields.periodStart;
    }

    if (typeof fields.periodEnd === 'string') {
        form.periodEnd = fields.periodEnd;
    }

    // Field Bagian 4.2 diterapkan sebagai usulan. Semua tetap bisa diubah
    // pengguna sebelum tombol simpan ditekan (D8).
    const objectiveKeys = props.objectiveOptions.map((item) => item.key);
    const taxonomyKeys = props.taxonomyOptions.map((item) => item.key);

    if (fields.objectives !== undefined && fields.objectives !== null) {
        form.objectives = stringList(fields.objectives, objectiveKeys);
    }

    if (
        fields.event_categories !== undefined &&
        fields.event_categories !== null
    ) {
        form.event_categories = stringList(
            fields.event_categories,
            taxonomyKeys,
        );
    }

    if (fields.regions !== undefined && fields.regions !== null) {
        form.regions = stringList(fields.regions).slice(0, 10);
    }

    if (fields.total_budget !== undefined && fields.total_budget !== null) {
        form.total_budget = String(fields.total_budget).replace(/\D/g, '');
    }

    if (typeof fields.desired_benefits === 'string') {
        form.desired_benefits = fields.desired_benefits;
    }

    if (typeof fields.exclusions === 'string') {
        form.exclusions = fields.exclusions;
    }
}

/**
 * Minta server membaca PDF campaign dan mengisi form.
 * File baru disimpan permanen bila pengguna menekan tombol simpan.
 */
async function extractFromPdf(): Promise<void> {
    if (!pdfFile.value) {
        extractError.value = 'Pilih file PDF campaign terlebih dahulu.';
        return;
    }

    if (pdfFile.value.type && pdfFile.value.type !== 'application/pdf') {
        extractError.value = 'File harus berupa PDF.';
        return;
    }

    if (pdfFile.value.size > props.pdfMaxKb * 1024) {
        extractError.value = `Ukuran file ${formatBytes(pdfFile.value.size)} melebihi batas ${pdfMaxMb.value} MB.`;
        return;
    }

    extracting.value = true;
    extractError.value = null;
    resetExtractionReview();

    try {
        const body = new FormData();
        body.append('file', pdfFile.value);
        body.append(
            'ai_extraction_consent',
            aiExtractionConsent.value ? '1' : '0',
        );
        body.append('scanned_pdf_consent', scannedPdfConsent.value ? '1' : '0');

        const response = await fetch(ekstrak().url, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            credentials: 'same-origin',
            body,
        });

        if (response.status === 419) {
            extractErrorCode.value = 'SESSION_EXPIRED';
            extractError.value =
                'Sesi kamu sudah berakhir. Muat ulang halaman lalu coba lagi.';
            return;
        }

        const payload = (await response
            .json()
            .catch(() => null)) as CampaignExtractPayload | null;

        if (!response.ok) {
            extractErrorCode.value = payload?.code ?? null;
            extractError.value =
                payload?.message ??
                'Ekstraksi gagal. Coba lagi atau isi form manual.';
            extractReadSections.value = payload?.read_sections ?? [];
            extractSkippedSections.value = payload?.skipped_sections ?? [];
            // Persetujuan pindai hanya muncul bila diizinkan server.
            scannedUploadAllowed.value = payload?.allow_scanned_upload === true;
            return;
        }

        applyExtracted(payload?.fields ?? {});
        extractedLabels.value = payload?.filled ?? [];
        extractedByAi.value = payload?.source === 'gemini';
        extractedResults.value = payload?.field_results ?? {};
        extractedWarnings.value = payload?.warnings ?? [];
        extractedUnmapped.value = payload?.unmapped ?? [];
        extractedScanned.value = payload?.scanned ?? false;
        extractReadSections.value = payload?.read_sections ?? [];
        extractSkippedSections.value = payload?.skipped_sections ?? [];
    } catch {
        extractErrorCode.value = 'NETWORK_ERROR';
        extractError.value =
            'Tidak bisa menghubungi server. Periksa koneksimu lalu coba lagi.';
    } finally {
        extracting.value = false;
    }
}

function close(): void {
    emit('update:open', false);
    form.clearErrors();
}

function submit(): void {
    const options = {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => close(),
    };

    if (props.campaign) {
        form.patch(update(props.campaign.id).url, options);
    } else {
        form.post(store().url, options);
    }
}
</script>

<template>
    <Dialog :open="open" @update:open="emit('update:open', $event)">
        <DialogContent class="max-h-[92vh] overflow-y-auto sm:max-w-2xl">
            <DialogHeader>
                <DialogTitle
                    class="flex items-center gap-2 text-lg font-semibold text-sm-navy"
                >
                    <Megaphone class="h-5 w-5 text-sm-red" />
                    {{ campaign ? 'Edit Campaign' : 'Buat Campaign' }}
                </DialogTitle>
                <DialogDescription class="text-xs text-sm-card/70">
                    Campaign membantu EO memahami kebutuhan sponsorship
                    perusahaan. Kamu tetap bisa menerima proposal meski belum
                    punya campaign.
                </DialogDescription>
            </DialogHeader>

            <form class="space-y-4" @submit.prevent="submit">
                <div
                    v-if="Object.keys(form.errors).length > 0"
                    class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-[12px] text-red-700"
                >
                    <p class="flex items-center gap-1.5 font-semibold">
                        <CircleAlert class="size-4 shrink-0" />
                        Campaign belum bisa disimpan
                    </p>
                    <ul class="mt-1 list-disc space-y-0.5 pl-5">
                        <li
                            v-for="(message, field) in form.errors"
                            :key="field"
                        >
                            {{ message }}
                        </li>
                    </ul>
                </div>

                <!-- ============ Brief PDF + ekstraksi (usulan) ============ -->
                <div
                    class="rounded-xl border border-dashed border-gray-300 bg-gray-50/70 p-3"
                >
                    <div class="flex items-start gap-3">
                        <span
                            class="flex size-10 shrink-0 items-center justify-center rounded-lg border border-gray-200 bg-white text-sm-red"
                        >
                            <FileUp class="size-5" :stroke-width="2" />
                        </span>
                        <div class="min-w-0 flex-1">
                            <label
                                for="campaign-pdf"
                                class="block text-[13px] font-medium text-sm-navy"
                            >
                                Brief campaign (PDF, opsional)
                            </label>
                            <p
                                class="mt-0.5 text-[11px] leading-relaxed text-sm-card/65"
                            >
                                Unggah brief lalu klik
                                <strong>Ekstrak dari PDF</strong> untuk mengisi
                                form sebagai usulan: tujuan, audiens, kategori,
                                anggaran, periode, wilayah, benefit, dan
                                pengecualian. Tinjau semua hasil sebelum
                                menyimpan. Centang persetujuan bila ingin
                                memakai Google Gemini; tanpa persetujuan, PDF
                                hasil pindai harus diisi manual.
                            </p>

                            <input
                                id="campaign-pdf"
                                type="file"
                                accept="application/pdf"
                                class="mt-2 block w-full text-[12px] text-gray-600 file:mr-3 file:rounded-lg file:border-0 file:bg-sm-navy file:px-3 file:py-1.5 file:text-xs file:font-medium file:text-white hover:file:bg-sm-card"
                                @change="onPdfChange"
                            />

                            <p
                                v-if="pdfName"
                                class="mt-1.5 flex items-center gap-1 text-[11px] text-emerald-600"
                            >
                                <FileUp class="size-3.5 shrink-0" />
                                <span class="truncate">{{ pdfName }}</span>
                                <span class="shrink-0 text-emerald-600/70">
                                    · {{ formatBytes(pdfSize) }}
                                </span>
                            </p>
                            <p
                                v-else-if="campaign?.brief_document"
                                class="mt-1.5 truncate text-[11px] text-gray-500"
                            >
                                Brief tersimpan:
                                {{ campaign.brief_document }}
                            </p>

                            <p
                                v-if="pdfError"
                                class="mt-1.5 flex items-start gap-1 rounded-lg border border-red-200 bg-red-50 px-2 py-1.5 text-[11px] leading-relaxed text-red-700"
                            >
                                <CircleAlert class="mt-px size-3.5 shrink-0" />
                                {{ pdfError }}
                            </p>
                            <InputError
                                :message="form.errors.brief_document"
                                class="mt-1"
                            />

                            <label
                                class="mt-2 flex items-start gap-2 rounded-lg border border-gray-200 bg-gray-50 px-2.5 py-2 text-[10px] leading-relaxed text-gray-600"
                            >
                                <input
                                    v-model="aiExtractionConsent"
                                    type="checkbox"
                                    class="mt-0.5 size-3.5 shrink-0 accent-sm-red"
                                />
                                <span>
                                    Saya setuju teks dokumen ini dikirim ke
                                    Google Gemini untuk ekstraksi. Redaksi
                                    berbasis pola hanya untuk email, telepon,
                                    NIK, dan NPWP; nama kontak/alamat tidak
                                    dihapus dan tidak semua format pasti
                                    terdeteksi.
                                </span>
                            </label>

                            <label
                                v-if="scannedUploadAllowed"
                                class="mt-1.5 flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50/60 px-2.5 py-2 text-[10px] leading-relaxed text-amber-700"
                            >
                                <input
                                    v-model="scannedPdfConsent"
                                    type="checkbox"
                                    class="mt-0.5 size-3.5 shrink-0 accent-amber-600"
                                />
                                <span>
                                    Khusus PDF hasil pindai: saya setuju berkas
                                    pindai penuh dikirim ke layanan ekstraksi.
                                    Tanpa centangan ini, PDF pindai wajib diisi
                                    manual dan berkas tidak dikirim.
                                </span>
                            </label>

                            <button
                                type="button"
                                :disabled="!pdfFile || extracting || !!pdfError"
                                class="mt-2 flex h-8 w-full items-center justify-center gap-1.5 rounded-lg border border-sm-navy/20 bg-white px-3 text-[12px] font-medium text-sm-navy transition-colors hover:border-sm-navy/40 hover:bg-sm-navy/5 disabled:cursor-not-allowed disabled:opacity-50"
                                @click="extractFromPdf"
                            >
                                <Loader2
                                    v-if="extracting"
                                    class="size-3.5 animate-spin"
                                />
                                <ScanText v-else class="size-3.5" />
                                <template v-if="extracting">
                                    Membaca dokumen, bisa puluhan detik...
                                </template>
                                <template v-else-if="!pdfFile">
                                    Pilih PDF dulu untuk ekstrak
                                </template>
                                <template v-else>Ekstrak dari PDF</template>
                            </button>

                            <div
                                v-if="extractedLabels.length"
                                class="mt-2 rounded-lg border border-emerald-200 bg-emerald-50 px-2 py-1.5"
                            >
                                <p
                                    class="text-[11px] font-medium text-emerald-700"
                                >
                                    <template v-if="extractedByAi">
                                        Hasil ekstraksi Gemini ·
                                    </template>
                                    {{ extractedLabels.length }} bagian terisi
                                    sebagai usulan. Periksa lagi sebelum
                                    menyimpan.
                                </p>
                                <div class="mt-1 flex flex-wrap gap-1">
                                    <span
                                        v-for="label in extractedLabels"
                                        :key="label"
                                        class="rounded bg-white px-1.5 py-0.5 text-[10px] font-medium text-emerald-700 ring-1 ring-emerald-200"
                                    >
                                        {{ label }}
                                    </span>
                                </div>
                            </div>

                            <ExtractionReviewPanel
                                :results="extractedResults"
                                :filled="extractedLabels"
                                :warnings="extractedWarnings"
                                :unmapped="extractedUnmapped"
                                :scanned="extractedScanned"
                                :source="extractedByAi ? 'gemini' : 'regex'"
                                :loading="extracting"
                                :error-code="extractErrorCode ?? undefined"
                                :error-message="extractError"
                                :read-sections="extractReadSections"
                                :skipped-sections="extractSkippedSections"
                            />

                            <p
                                v-if="extractError"
                                class="mt-2 flex items-start gap-1 rounded-lg border border-amber-200 bg-amber-50 px-2 py-1.5 text-[11px] leading-relaxed text-amber-700"
                            >
                                <CircleAlert class="mt-px size-3.5 shrink-0" />
                                {{ extractError }}
                            </p>

                            <p
                                class="mt-1.5 flex items-center gap-1 text-[10px] text-sm-card/50"
                            >
                                <ScanText class="size-3" />
                                Maks. {{ pdfMaxMb }} MB · PDF saja · tidak
                                memakai token
                            </p>
                        </div>
                    </div>
                </div>

                <div class="relative">
                    <div
                        class="absolute inset-0 flex items-center"
                        aria-hidden="true"
                    >
                        <span class="w-full border-t border-gray-100"></span>
                    </div>
                    <div class="relative flex justify-center">
                        <span
                            class="bg-white px-2 text-[10px] font-medium tracking-wide text-gray-400 uppercase"
                        >
                            atau isi manual
                        </span>
                    </div>
                </div>

                <!-- ================== Identitas & Tujuan ================== -->
                <section :class="sectionClass">
                    <h3 :class="sectionTitleClass">Identitas &amp; Tujuan</h3>
                    <p class="mt-1 text-[10px] text-gray-400">
                        Campaign aktif wajib memiliki minimal satu tujuan.
                    </p>

                    <div class="mt-3 space-y-3">
                        <div>
                            <label
                                for="campaign-title"
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                            >
                                Nama campaign <span class="text-sm-red">*</span>
                            </label>
                            <input
                                id="campaign-title"
                                v-model="form.title"
                                type="text"
                                maxlength="150"
                                :class="inputClass"
                                placeholder="Contoh: Kampanye Produk Baru 2026"
                            />
                            <InputError
                                :message="form.errors.title"
                                class="mt-1"
                            />
                        </div>

                        <div>
                            <label
                                for="campaign-description"
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                            >
                                Deskripsi <span class="text-sm-red">*</span>
                            </label>
                            <textarea
                                id="campaign-description"
                                v-model="form.description"
                                rows="3"
                                maxlength="3000"
                                :class="textareaClass"
                                placeholder="Jelaskan campaign dan peluang kolaborasinya"
                            ></textarea>
                            <InputError
                                :message="form.errors.description"
                                class="mt-1"
                            />
                        </div>

                        <div>
                            <label
                                for="campaign-purpose"
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                            >
                                Ringkasan tujuan
                            </label>
                            <textarea
                                id="campaign-purpose"
                                v-model="form.purpose"
                                rows="2"
                                maxlength="1000"
                                :class="textareaClass"
                                placeholder="Apa yang ingin dicapai dari campaign ini?"
                            ></textarea>
                            <InputError
                                :message="form.errors.purpose"
                                class="mt-1"
                            />
                        </div>

                        <div>
                            <p class="mb-1 text-xs font-semibold text-sm-navy">
                                Tujuan campaign
                                <span class="text-sm-red">*</span>
                            </p>
                            <div class="flex flex-wrap gap-1.5">
                                <label
                                    v-for="option in objectiveOptions"
                                    :key="option.key"
                                    class="inline-flex cursor-pointer items-center gap-1 rounded-full border px-2.5 py-1 text-[11px] transition-colors"
                                    :class="
                                        form.objectives.includes(option.key)
                                            ? 'border-sm-red bg-sm-red/10 font-semibold text-sm-red'
                                            : 'border-gray-200 bg-white text-gray-600 hover:border-sm-navy/30'
                                    "
                                >
                                    <input
                                        type="checkbox"
                                        class="sr-only"
                                        :checked="
                                            form.objectives.includes(option.key)
                                        "
                                        @change="
                                            toggleSelection(
                                                'objectives',
                                                option.key,
                                            )
                                        "
                                    />
                                    {{ option.label }}
                                </label>
                            </div>
                            <p
                                v-if="!objectiveOptions.length"
                                class="mt-1 text-[10px] text-amber-600"
                            >
                                Opsi tujuan belum tersedia dari server.
                            </p>
                            <InputError
                                :message="form.errors.objectives"
                                class="mt-1"
                            />
                        </div>
                    </div>
                </section>

                <!-- ================ Target & Kategori ==================== -->
                <section :class="sectionClass">
                    <h3 :class="sectionTitleClass">Target &amp; Kategori</h3>
                    <p class="mt-1 text-[10px] text-gray-400">
                        Campaign aktif wajib memiliki minimal satu kategori
                        event sesuai taksonomi rekomendasi.
                    </p>

                    <div class="mt-3 grid gap-3 sm:grid-cols-2">
                        <div>
                            <label
                                for="campaign-category"
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                            >
                                Kategori utama
                                <span class="text-sm-red">*</span>
                            </label>
                            <select
                                id="campaign-category"
                                v-model="form.idKategori"
                                :class="inputClass"
                            >
                                <option value="" disabled>
                                    Pilih kategori
                                </option>
                                <option
                                    v-for="category in categories"
                                    :key="category.id"
                                    :value="category.id"
                                >
                                    {{ category.name }}
                                </option>
                            </select>
                            <InputError
                                :message="form.errors.idKategori"
                                class="mt-1"
                            />
                        </div>

                        <div>
                            <label
                                for="campaign-audience"
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                            >
                                Target audiens
                            </label>
                            <input
                                id="campaign-audience"
                                v-model="form.target_audience"
                                type="text"
                                maxlength="500"
                                :class="inputClass"
                                placeholder="Contoh: Gen Z, penggemar musik, 5.000 orang"
                            />
                            <InputError
                                :message="form.errors.target_audience"
                                class="mt-1"
                            />
                        </div>

                        <div class="sm:col-span-2">
                            <p class="mb-1 text-xs font-semibold text-sm-navy">
                                Kategori event yang dicari
                                <span class="text-sm-red">*</span>
                            </p>
                            <div class="flex flex-wrap gap-1.5">
                                <label
                                    v-for="option in taxonomyOptions"
                                    :key="option.key"
                                    class="inline-flex cursor-pointer items-center gap-1 rounded-full border px-2.5 py-1 text-[11px] transition-colors"
                                    :class="
                                        form.event_categories.includes(
                                            option.key,
                                        )
                                            ? 'border-sm-red bg-sm-red/10 font-semibold text-sm-red'
                                            : 'border-gray-200 bg-white text-gray-600 hover:border-sm-navy/30'
                                    "
                                >
                                    <input
                                        type="checkbox"
                                        class="sr-only"
                                        :checked="
                                            form.event_categories.includes(
                                                option.key,
                                            )
                                        "
                                        @change="
                                            toggleSelection(
                                                'event_categories',
                                                option.key,
                                            )
                                        "
                                    />
                                    {{ option.label }}
                                </label>
                            </div>
                            <InputError
                                :message="form.errors.event_categories"
                                class="mt-1"
                            />
                        </div>

                        <div class="sm:col-span-2">
                            <label
                                for="campaign-regions"
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                            >
                                Wilayah
                            </label>
                            <input
                                id="campaign-regions"
                                :value="form.regions.join(', ')"
                                type="text"
                                :class="inputClass"
                                placeholder="Jakarta, Bandung, atau Nasional"
                                @input="onRegionsInput"
                            />
                            <p class="mt-1 text-[10px] text-gray-400">
                                Pisahkan dengan koma. Maksimal 10 wilayah.
                            </p>
                            <InputError
                                :message="form.errors.regions"
                                class="mt-1"
                            />
                        </div>
                    </div>
                </section>

                <!-- =============== Anggaran & Periode ==================== -->
                <section :class="sectionClass">
                    <h3 :class="sectionTitleClass">Anggaran &amp; Periode</h3>
                    <p class="mt-1 text-[10px] text-gray-400">
                        Anggaran minimum/maksimum berlaku per sponsorship; total
                        anggaran campaign bersifat opsional.
                    </p>

                    <div class="mt-3 grid gap-3 sm:grid-cols-2">
                        <div>
                            <label
                                for="campaign-budget-min"
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                            >
                                Anggaran minimum
                                <span class="text-sm-red">*</span>
                            </label>
                            <input
                                id="campaign-budget-min"
                                :value="formatRupiahInput(form.budgetMin)"
                                type="text"
                                inputmode="numeric"
                                :class="inputClass"
                                placeholder="40.000.000"
                                @input="
                                    form.budgetMin = rupiahInputDigits(
                                        ($event.target as HTMLInputElement)
                                            .value,
                                    )
                                "
                            />
                            <InputError
                                :message="form.errors.budgetMin"
                                class="mt-1"
                            />
                        </div>

                        <div>
                            <label
                                for="campaign-budget-max"
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                            >
                                Anggaran maksimum
                                <span class="text-sm-red">*</span>
                            </label>
                            <input
                                id="campaign-budget-max"
                                :value="formatRupiahInput(form.budgetMax)"
                                type="text"
                                inputmode="numeric"
                                :class="inputClass"
                                placeholder="120.000.000"
                                @input="
                                    form.budgetMax = rupiahInputDigits(
                                        ($event.target as HTMLInputElement)
                                            .value,
                                    )
                                "
                            />
                            <InputError
                                :message="form.errors.budgetMax"
                                class="mt-1"
                            />
                        </div>

                        <div class="sm:col-span-2">
                            <label
                                for="campaign-total-budget"
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                            >
                                Total anggaran campaign (opsional)
                            </label>
                            <input
                                id="campaign-total-budget"
                                :value="formatRupiahInput(form.total_budget)"
                                type="text"
                                inputmode="numeric"
                                :class="inputClass"
                                placeholder="500.000.000"
                                @input="
                                    form.total_budget = rupiahInputDigits(
                                        ($event.target as HTMLInputElement)
                                            .value,
                                    )
                                "
                            />
                            <InputError
                                :message="form.errors.total_budget"
                                class="mt-1"
                            />
                        </div>

                        <div>
                            <label
                                for="campaign-start"
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                            >
                                Mulai pelaksanaan
                                <span class="text-sm-red">*</span>
                            </label>
                            <input
                                id="campaign-start"
                                v-model="form.periodStart"
                                type="date"
                                :class="inputClass"
                            />
                            <InputError
                                :message="form.errors.periodStart"
                                class="mt-1"
                            />
                        </div>

                        <div>
                            <label
                                for="campaign-end"
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                            >
                                Selesai pelaksanaan
                                <span class="text-sm-red">*</span>
                            </label>
                            <input
                                id="campaign-end"
                                v-model="form.periodEnd"
                                type="date"
                                :min="form.periodStart || undefined"
                                :class="inputClass"
                            />
                            <InputError
                                :message="form.errors.periodEnd"
                                class="mt-1"
                            />
                        </div>
                    </div>
                </section>

                <!-- =============== Preferensi & Dukungan ================= -->
                <section :class="sectionClass">
                    <h3 :class="sectionTitleClass">
                        Preferensi &amp; Dukungan
                    </h3>

                    <div class="mt-3 grid gap-3 sm:grid-cols-2">
                        <div>
                            <label
                                for="campaign-support"
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                            >
                                Jenis dukungan
                            </label>
                            <input
                                id="campaign-support"
                                v-model="form.supportType"
                                type="text"
                                maxlength="150"
                                :class="inputClass"
                                placeholder="Dana & sampling produk"
                            />
                            <InputError
                                :message="form.errors.supportType"
                                class="mt-1"
                            />
                        </div>

                        <div>
                            <label
                                for="campaign-participant"
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                            >
                                Perkiraan audiens minimal
                            </label>
                            <input
                                id="campaign-participant"
                                v-model="form.estimatedParticipant"
                                type="number"
                                min="0"
                                :class="inputClass"
                                placeholder="15000"
                            />
                            <InputError
                                :message="form.errors.estimatedParticipant"
                                class="mt-1"
                            />
                        </div>

                        <div class="sm:col-span-2">
                            <label
                                for="campaign-benefits"
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                            >
                                Dukungan yang bisa diberikan
                            </label>
                            <textarea
                                id="campaign-benefits"
                                v-model="form.benefits"
                                rows="2"
                                maxlength="2000"
                                :class="textareaClass"
                                placeholder="Apa yang didapat EO dari kolaborasi ini?"
                            ></textarea>
                            <InputError
                                :message="form.errors.benefits"
                                class="mt-1"
                            />
                        </div>

                        <div class="sm:col-span-2">
                            <label
                                for="campaign-desired-benefits"
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                            >
                                Benefit yang diinginkan
                            </label>
                            <textarea
                                id="campaign-desired-benefits"
                                v-model="form.desired_benefits"
                                rows="2"
                                maxlength="2000"
                                :class="textareaClass"
                                placeholder="Booth, logo, naming rights, pembicara, sampling, data leads, konten media sosial"
                            ></textarea>
                            <InputError
                                :message="form.errors.desired_benefits"
                                class="mt-1"
                            />
                        </div>

                        <div>
                            <label
                                for="campaign-status"
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                            >
                                Status
                            </label>
                            <select
                                id="campaign-status"
                                v-model="form.status"
                                :class="inputClass"
                            >
                                <option value="draft">Draft</option>
                                <option value="active">Aktif</option>
                                <option value="paused">Dijeda</option>
                            </select>
                            <p class="mt-1 text-[10px] text-sm-card/55">
                                Aktif butuh tujuan &amp; kategori, dan tanggal
                                belum lewat. Dijeda bisa diaktifkan lagi kapan
                                saja.
                            </p>
                            <InputError
                                :message="form.errors.status"
                                class="mt-1"
                            />
                        </div>

                        <div>
                            <label
                                class="mb-1 block text-xs font-semibold text-sm-navy"
                            >
                                Banner campaign
                            </label>
                            <label
                                class="flex h-[92px] cursor-pointer items-center justify-center overflow-hidden rounded-lg border border-dashed border-gray-300 bg-gray-50 transition-colors hover:border-sm-red/40"
                            >
                                <img
                                    v-if="bannerPreview"
                                    :src="bannerPreview"
                                    alt="Pratinjau banner campaign"
                                    class="h-full w-full object-cover"
                                />
                                <span
                                    v-else
                                    class="flex flex-col items-center gap-1 text-[10px] text-sm-card/55"
                                >
                                    <ImagePlus class="h-5 w-5" />
                                    Pilih gambar (maks.
                                    {{ bannerConfig.max_kb }} KB)
                                </span>
                                <input
                                    type="file"
                                    class="hidden"
                                    :accept="accept"
                                    @change="onBannerChange"
                                />
                            </label>
                            <p
                                v-if="bannerName"
                                class="mt-1 truncate text-[10px] text-sm-card/60"
                            >
                                {{ bannerName }}
                            </p>
                            <p v-else class="mt-1 text-[10px] text-sm-card/50">
                                Format:
                                {{ bannerConfig.extensions.join(', ') }}
                            </p>
                            <InputError
                                :message="form.errors.banner"
                                class="mt-1"
                            />
                        </div>
                    </div>
                </section>

                <!-- ================== Pengecualian ====================== -->
                <section :class="sectionClass">
                    <h3 :class="sectionTitleClass">Pengecualian</h3>
                    <p class="mt-1 text-[10px] text-gray-400">
                        Tulis kategori atau tema yang ingin dihindari, misalnya
                        politik. Proposal yang termasuk pengecualian akan
                        disembunyikan dari rekomendasi dengan alasan yang
                        terlihat.
                    </p>
                    <div class="mt-3">
                        <label
                            for="campaign-exclusions"
                            class="mb-1 block text-xs font-semibold text-sm-navy"
                        >
                            Kategori / tema yang dihindari
                        </label>
                        <textarea
                            id="campaign-exclusions"
                            v-model="form.exclusions"
                            rows="2"
                            maxlength="1000"
                            :class="textareaClass"
                            placeholder="Contoh: Politik, keagamaan"
                        ></textarea>
                        <InputError
                            :message="form.errors.exclusions"
                            class="mt-1"
                        />
                    </div>
                </section>

                <DialogFooter class="gap-2 border-t border-gray-100 pt-4">
                    <button
                        type="button"
                        class="h-9 rounded-lg border border-gray-300 bg-white px-4 text-xs font-semibold text-sm-navy transition-colors hover:bg-gray-50"
                        :disabled="form.processing"
                        @click="close"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        class="inline-flex h-9 items-center gap-2 rounded-lg bg-sm-red px-4 text-xs font-semibold text-white transition-colors hover:bg-sm-red-dark disabled:cursor-not-allowed disabled:opacity-60"
                        :disabled="form.processing"
                    >
                        <Loader2
                            v-if="form.processing"
                            class="h-4 w-4 animate-spin"
                        />
                        {{
                            form.processing
                                ? 'Menyimpan...'
                                : campaign
                                  ? 'Simpan Perubahan'
                                  : 'Buat Campaign'
                        }}
                    </button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
