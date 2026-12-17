<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import axios from 'axios';
import {
    ArrowDown,
    ArrowUp,
    CalendarDays,
    CheckCircle2,
    CircleAlert,
    FileUp,
    History,
    ListChecks,
    LoaderCircle,
    Plus,
    ScanText,
    Trash2,
} from '@lucide/vue';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    reactive,
    ref,
    watch,
} from 'vue';
import ProposalController from '@/actions/App/Http/Controllers/ProposalController';
import ExtractionReviewPanel from '@/components/ExtractionReviewPanel.vue';
import InputError from '@/components/InputError.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import type {
    ExtractionErrorCode,
    ExtractionErrorResponse,
    ExtractionFieldResult,
    ExtractionSectionKey,
} from '@/types/extraction';
import { formatTokenReset, type TokenUsage } from '@/lib/subscription';
import type { ProposalDetail, ProposalKategori } from '@/types/proposal';

/**
 * Dialog "+ Tambah Proposal".
 *
 * Form ini benar-benar menyimpan proposal baru ke tabel `proposal`
 * dengan status `draft` (lihat ProposalController::store).
 *
 * ALUR
 * ----
 * 1. User mengunggah PDF proposal (paling atas).
 * 2. Tombol "Ekstrak dari PDF" memanggil endpoint `proposals.ekstrak`
 *    (ProposalController::extract) yang membaca teks PDF lalu mengembalikan
 *    isian yang dikenali: judul, kategori, lokasi, anggaran, tanggal, dst.
 * 3. Nilai hasil ekstraksi ditempel ke state form (`form`), jadi user tinggal
 *    memeriksa/mengoreksi sebelum menyimpan.
 * 4. Field yang tidak dikenali tetap kosong dan bisa diisi manual.
 *
 * Form memakai `v-model` (bukan input tak terkontrol) supaya hasil ekstraksi
 * bisa langsung mengisi field, tapi tetap dikirim lewat <Form> Inertia yang
 * menyerialkan elemen form berdasarkan atribut `name`.
 */
const props = withDefaults(
    defineProps<{
        kategori: ProposalKategori[];
        open: boolean;
        proposal?: ProposalDetail | null;
        pdfMaxKb?: number;
        usage?: TokenUsage;
    }>(),
    {
        proposal: null,
        pdfMaxKb: 30720,
    },
);

const isEditing = computed(() => props.proposal !== null);

const pdfMaxMb = computed(() => Math.max(1, Math.round(props.pdfMaxKb / 1024)));

/**
 * Peringatan token mingguan sebelum submit. Akun Premium / tanpa batas atau
 * mode edit draft tidak memakai kuota baru.
 */
const tokenWarning = computed<string | null>(() => {
    if (isEditing.value) {
        return null;
    }

    const usage = props.usage;

    if (!usage || usage.is_premium || usage.unlimited) {
        return null;
    }

    const resetLabel = formatTokenReset(usage.resets_at);
    const resetNote = resetLabel ? ` Terisi ulang ${resetLabel}.` : '';

    if ((usage.remaining ?? 0) <= 0) {
        return `Kuota token proposal minggu ini habis.${resetNote} Perbarui ke Premium untuk unggah tanpa batas.`;
    }

    return `Menyimpan proposal ini memakai 1 dari ${usage.remaining} token mingguan yang tersisa.${resetNote}`;
});

const emit = defineEmits<{
    'update:open': [value: boolean];
}>();

/** Satu baris rangkaian acara (semua nilai disimpan sebagai string digit). */
type EventDraft = {
    id?: number | null;
    title: string;
    type: string;
    description: string;
    starts_at: string;
    ends_at: string;
    location: string;
    expected_participants: string;
    budget_needed: string;
};

type ProposalForm = {
    title: string;
    tema: string;
    idKategori: string;
    needType: string;
    budgetMin: string;
    budgetMax: string;
    start_date: string;
    end_date: string;
    location: string;
    target_audience: string;
    desctiption: string;
    benefits: string;
    events: EventDraft[];
};

const MAX_EVENTS = 20;
const eventTypes = [
    'opening',
    'kompetisi',
    'seminar/talkshow',
    'pameran/bazar',
    'hiburan',
    'workshop',
    'penutupan',
    'lainnya',
];

function emptyEvent(): EventDraft {
    return {
        id: null,
        title: '',
        type: '',
        description: '',
        starts_at: '',
        ends_at: '',
        location: '',
        expected_participants: '',
        budget_needed: '',
    };
}

/** Bentuk respons ProposalController::extract. */
type ExtractFieldValue =
    | string
    | number
    | null
    | Array<Record<string, unknown>>;

type ExtractResponse = {
    fields: Record<string, ExtractFieldValue>;
    field_results?: Record<string, ExtractionFieldResult>;
    filled: string[];
    textLength?: number;
    source?: 'gemini' | 'regex';
    scanned?: boolean;
    warnings?: string[];
    unmapped?: string[];
    read_sections?: ExtractionSectionKey[];
    skipped_sections?: ExtractionSectionKey[];
};

type ExtractPayload = ExtractResponse &
    Partial<ExtractionErrorResponse> & {
        allow_scanned_upload?: boolean;
        temp_file_token?: string | null;
    };

const inputClass =
    'h-9 w-full rounded-lg border border-gray-200 bg-white px-3 text-[13px] text-sm-navy placeholder:text-gray-400 focus:border-sm-navy focus:outline-none focus:ring-1 focus:ring-sm-navy';

const textareaClass =
    'w-full resize-y rounded-lg border border-gray-200 bg-white px-3 py-2 text-[13px] leading-relaxed text-sm-navy placeholder:text-gray-400 focus:border-sm-navy focus:outline-none focus:ring-1 focus:ring-sm-navy';

const needTypes = ['Dana', 'Produk', 'Dana & produk', 'Jasa'];

/** Nilai awal form; dipakai juga untuk mereset dialog. */
function emptyForm(): ProposalForm {
    return {
        title: '',
        tema: '',
        idKategori: '',
        needType: 'Dana',
        budgetMin: '',
        budgetMax: '',
        start_date: '',
        end_date: '',
        location: '',
        target_audience: '',
        desctiption: '',
        benefits: '',
        events: [],
    };
}

const form = reactive<ProposalForm>(emptyForm());

/** Reset form setiap dialog dibuka kembali. */
const formKey = ref(0);

const DRAFT_KEY = 'sponsormatch:proposal-create-draft:v1';
const draftSavedAt = ref<string | null>(null);
const draftRestored = ref(false);
let draftSaveTimer: ReturnType<typeof setTimeout> | null = null;

const draftSavedAtLabel = computed<string | null>(() => {
    if (!draftSavedAt.value) {
        return null;
    }

    const date = new Date(draftSavedAt.value);

    if (Number.isNaN(date.getTime())) {
        return null;
    }

    return date.toLocaleString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
});

function hasMeaningfulDraft(value: ProposalForm): boolean {
    return (
        value.title.trim() !== '' ||
        value.tema.trim() !== '' ||
        value.location.trim() !== '' ||
        value.desctiption.trim() !== '' ||
        value.target_audience.trim() !== '' ||
        value.benefits.trim() !== '' ||
        value.budgetMin.trim() !== '' ||
        value.budgetMax.trim() !== '' ||
        value.start_date !== '' ||
        value.end_date !== '' ||
        value.events.some((event) =>
            Object.values(event).some((item) => String(item).trim() !== ''),
        )
    );
}

function populateFromProposal(proposal: ProposalDetail): ProposalForm {
    return {
        title: proposal.title ?? '',
        tema: proposal.tema ?? '',
        idKategori: proposal.idKategori ? String(proposal.idKategori) : '',
        needType: proposal.needType || 'Dana',
        budgetMin: proposal.offer.budgetMin
            ? String(Math.round(proposal.offer.budgetMin))
            : '',
        budgetMax: proposal.offer.budgetMax
            ? String(Math.round(proposal.offer.budgetMax))
            : '',
        start_date: proposal.startDate ? proposal.startDate.slice(0, 10) : '',
        end_date: proposal.endDate ? proposal.endDate.slice(0, 10) : '',
        location: proposal.event.location ?? '',
        target_audience: proposal.event.targetAudience ?? '',
        desctiption: proposal.description ?? '',
        benefits: proposal.benefitsText ?? '',
        events: (proposal.events?.events ?? [])
            .slice(0, MAX_EVENTS)
            .map((item) => ({
                id: item.id ?? null,
                title: item.title ?? '',
                type: item.type ?? '',
                description: item.description ?? '',
                starts_at: item.starts_at ? item.starts_at.slice(0, 10) : '',
                ends_at: item.ends_at ? item.ends_at.slice(0, 10) : '',
                location: item.location ?? '',
                expected_participants:
                    item.expected_participants != null
                        ? String(item.expected_participants)
                        : '',
                budget_needed:
                    item.budget_needed != null
                        ? String(Math.round(item.budget_needed))
                        : '',
            })),
    };
}

function saveDraft(): void {
    if (isEditing.value) {
        return;
    }

    if (!hasMeaningfulDraft(form)) {
        localStorage.removeItem(DRAFT_KEY);
        draftSavedAt.value = null;
        return;
    }

    const payload = {
        savedAt: new Date().toISOString(),
        form: JSON.parse(JSON.stringify(form)) as ProposalForm,
    };
    localStorage.setItem(DRAFT_KEY, JSON.stringify(payload));
    draftSavedAt.value = payload.savedAt;
}

function scheduleSaveDraft(): void {
    if (isEditing.value) {
        return;
    }

    if (draftSaveTimer) {
        clearTimeout(draftSaveTimer);
    }
    draftSaveTimer = setTimeout(saveDraft, 400);
}

function loadDraft(): ProposalForm | null {
    try {
        const raw = localStorage.getItem(DRAFT_KEY);
        if (!raw) {
            return null;
        }
        const parsed = JSON.parse(raw) as {
            savedAt?: string;
            form?: Partial<ProposalForm>;
        };
        if (!parsed.form || typeof parsed.form !== 'object') {
            return null;
        }

        const base = emptyForm();
        const merged: ProposalForm = {
            ...base,
            ...parsed.form,
            events: Array.isArray(parsed.form.events)
                ? parsed.form.events
                      .filter((item) => item && typeof item === 'object')
                      .slice(0, MAX_EVENTS)
                      .map((item) => ({
                          ...emptyEvent(),
                          ...(item as Partial<EventDraft>),
                      }))
                : [],
        };

        if (!hasMeaningfulDraft(merged)) {
            return null;
        }

        draftSavedAt.value = parsed.savedAt ?? null;
        return merged;
    } catch {
        return null;
    }
}

function clearDraft(): void {
    if (draftSaveTimer) {
        clearTimeout(draftSaveTimer);
        draftSaveTimer = null;
    }
    localStorage.removeItem(DRAFT_KEY);
    draftSavedAt.value = null;
    draftRestored.value = false;
}

/** Buang draft lama dan mulai form kosong tanpa menutup dialog. */
function discardDraft(): void {
    clearDraft();
    Object.assign(form, emptyForm());
    selectedFile.value = null;
    tempFileToken.value = null;
    fileError.value = null;
    extractError.value = null;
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
    aiExtractionConsent.value = false;
    scannedPdfConsent.value = false;
    formKey.value++;
}

/** Simpan segera, misalnya saat halaman ditutup/ditinggalkan. */
function saveDraftNow(): void {
    if (draftSaveTimer) {
        clearTimeout(draftSaveTimer);
        draftSaveTimer = null;
    }
    saveDraft();
}

onMounted(() => {
    if (typeof window !== 'undefined') {
        window.addEventListener('beforeunload', saveDraftNow);
    }
});

onBeforeUnmount(() => {
    if (typeof window !== 'undefined') {
        window.removeEventListener('beforeunload', saveDraftNow);
    }
    saveDraftNow();
});

/** Berkas yang sedang dipilih (untuk menampilkan nama + ukuran). */
const selectedFile = ref<{ name: string; size: number } | null>(null);
const tempFileToken = ref<string | null>(null);
const fileError = ref<string | null>(null);
const errorBannerRef = ref<HTMLElement | null>(null);

/** Status tombol ekstrak. */
const extracting = ref(false);
const extractUploadPct = ref<number | null>(null);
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

/**
 * Persetujuan KHUSUS untuk mengirim berkas PDF pindai penuh. Tidak termasuk
 * dalam persetujuan ekstraksi biasa dan tidak pernah dicentang otomatis.
 */
const scannedPdfConsent = ref(false);

const fileInvalid = computed(() => fileError.value !== null);

watch(
    () => props.open,
    (isOpen) => {
        if (!isOpen) {
            if (!isEditing.value) {
                scheduleSaveDraft();
            }
            return;
        }

        draftSavedAt.value = null;
        if (props.proposal) {
            Object.assign(form, populateFromProposal(props.proposal));
            draftRestored.value = false;
        } else {
            const draft = loadDraft();
            Object.assign(form, draft ?? emptyForm());
            draftRestored.value = draft !== null;
        }
        selectedFile.value = null;
        tempFileToken.value = null;
        fileError.value = null;
        extractError.value = null;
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
        aiExtractionConsent.value = false;
        scannedPdfConsent.value = false;
        formKey.value++;
    },
);

watch(
    form,
    () => {
        if (props.open && !isEditing.value) {
            scheduleSaveDraft();
        }
    },
    { deep: true },
);

function onFileChange(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0] ?? null;

    selectedFile.value = file ? { name: file.name, size: file.size } : null;
    tempFileToken.value = null;
    fileError.value = null;
    extractError.value = null;
    extractErrorCode.value = null;
    extractReadSections.value = [];
    extractSkippedSections.value = [];
    scannedUploadAllowed.value = false;
    extractedLabels.value = [];

    if (!file) {
        return;
    }

    if (file.type && file.type !== 'application/pdf') {
        fileError.value = 'File harus berupa PDF.';
        return;
    }

    if (file.size > props.pdfMaxKb * 1024) {
        fileError.value = `Ukuran file ${formatBytes(file.size)} melebihi batas ${pdfMaxMb.value} MB.`;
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

/**
 * Input anggaran disimpan sebagai digit mentah ("100000000") di state,
 * tapi ditampilkan dengan pemisah ribuan ("100.000.000").
 */
function formatRupiah(digits: string): string {
    if (digits === '') {
        return '';
    }

    const number = Number(digits);

    return Number.isFinite(number) ? number.toLocaleString('id-ID') : '';
}

function onBudgetInput(field: 'budgetMin' | 'budgetMax', event: Event): void {
    const input = event.target as HTMLInputElement;

    // Hanya angka; batasi 15 digit supaya tidak melebihi batas integer DB.
    const digits = input.value.replace(/\D/g, '').slice(0, 15);

    form[field] = digits;
    input.value = formatRupiah(digits);
}

/** Total dana yang dialokasikan ke rangkaian acara. */
const eventBudgetUsed = computed(() =>
    form.events.reduce((sum, item) => sum + Number(item.budget_needed || 0), 0),
);

const eventBudgetTotal = computed(() => Number(form.budgetMax || 0));

/** Peringatan saja — nilai tidak dikoreksi otomatis. */
const eventBudgetWarning = computed<string | null>(() => {
    if (
        eventBudgetTotal.value <= 0 ||
        eventBudgetUsed.value <= eventBudgetTotal.value
    ) {
        return null;
    }

    return `Alokasi rangkaian (${formatRupiah(String(eventBudgetUsed.value))}) melebihi total dana proposal (${formatRupiah(form.budgetMax)}). Kurangi dana rangkaian atau naikkan total dana.`;
});

function addEvent(): void {
    if (form.events.length >= MAX_EVENTS) {
        return;
    }

    form.events.push(emptyEvent());
}

function removeEvent(index: number): void {
    form.events.splice(index, 1);
}

function moveEvent(index: number, direction: -1 | 1): void {
    const target = index + direction;

    if (target < 0 || target >= form.events.length) {
        return;
    }

    [form.events[index], form.events[target]] = [
        form.events[target],
        form.events[index],
    ];
}

function onEventDigitInput(
    event: Event,
    field: 'expected_participants' | 'budget_needed',
    index: number,
): void {
    const input = event.target as HTMLInputElement;
    const digits = input.value.replace(/\D/g, '').slice(0, 15);

    form.events[index][field] = digits;
    input.value = digits === '' ? '' : formatRupiah(digits);
}

/**
 * Buka kalender bawaan browser saat field tanggal diklik.
 * `showPicker()` didukung Chrome/Edge; browser lain tetap bisa mengetik
 * tanggal seperti biasa, jadi tidak ada fitur yang rusak.
 */
function openDatePicker(id: string): void {
    const input = document.getElementById(id) as HTMLInputElement | null;

    if (input && typeof input.showPicker === 'function') {
        try {
            input.showPicker();
        } catch {
            // Sebagian browser menolak showPicker() di luar gesture pengguna.
        }
    }
}

/** Token CSRF untuk request fetch (Laravel menaruhnya di cookie). */
function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/** Tempel hasil ekstraksi ke state form (hanya field yang ditemukan). */
function applyExtracted(fields: ExtractResponse['fields']): void {
    if (typeof fields.title === 'string') {
        form.title = fields.title;
    }

    if (typeof fields.tema === 'string') {
        form.tema = fields.tema;
    }

    if (fields.idKategori !== null && fields.idKategori !== undefined) {
        form.idKategori = String(fields.idKategori);
    }

    if (typeof fields.location === 'string') {
        form.location = fields.location;
    }

    if (typeof fields.needType === 'string') {
        form.needType = fields.needType;
    }

    if (typeof fields.target_audience === 'string') {
        form.target_audience = fields.target_audience;
    }

    if (typeof fields.desctiption === 'string') {
        form.desctiption = fields.desctiption;
    }

    if (typeof fields.benefits === 'string') {
        form.benefits = fields.benefits;
    }

    if (fields.budgetMin !== null && fields.budgetMin !== undefined) {
        form.budgetMin = String(fields.budgetMin);
    }

    if (fields.budgetMax !== null && fields.budgetMax !== undefined) {
        form.budgetMax = String(fields.budgetMax);
    }

    if (typeof fields.start_date === 'string') {
        form.start_date = fields.start_date;
    }

    if (typeof fields.end_date === 'string') {
        form.end_date = fields.end_date;
    }

    // Usulan rangkaian acara (bila layanan ekstraksi menyediakannya).
    // Tetap perlu ditinjau pengguna sebelum disimpan.
    const incoming = fields.events;

    if (Array.isArray(incoming)) {
        form.events = incoming.slice(0, MAX_EVENTS).map((raw) => {
            const item =
                raw && typeof raw === 'object'
                    ? (raw as Record<string, unknown>)
                    : {};
            const text = (key: string): string =>
                typeof item[key] === 'string' || typeof item[key] === 'number'
                    ? String(item[key])
                    : '';

            return {
                ...emptyEvent(),
                title: text('title').slice(0, 120),
                type: text('type'),
                description: text('description').slice(0, 500),
                starts_at: text('starts_at'),
                ends_at: text('ends_at'),
                location: text('location').slice(0, 150),
                expected_participants: text('expected_participants').replace(
                    /\D/g,
                    '',
                ),
                budget_needed: text('budget_needed').replace(/\D/g, ''),
            };
        });
    }
}

/**
 * Minta server membaca PDF dan mengembalikan isian yang dikenali.
 * File TIDAK disimpan di sini — penyimpanan tetap lewat submit form.
 */
async function extractFromPdf(): Promise<void> {
    const file = (document.getElementById('file') as HTMLInputElement | null)
        ?.files?.[0];

    if (!file) {
        extractError.value = 'Pilih dokumen PDF terlebih dahulu.';
        return;
    }

    if (file.type && file.type !== 'application/pdf') {
        extractError.value = 'File harus berupa PDF.';
        return;
    }

    if (file.size > props.pdfMaxKb * 1024) {
        extractError.value = `Ukuran file ${formatBytes(file.size)} melebihi batas ${pdfMaxMb.value} MB.`;
        return;
    }

    extracting.value = true;
    extractUploadPct.value = 0;
    extractError.value = null;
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

    try {
        const body = new FormData();
        body.append('file', file);
        body.append(
            'ai_extraction_consent',
            aiExtractionConsent.value ? '1' : '0',
        );
        body.append('scanned_pdf_consent', scannedPdfConsent.value ? '1' : '0');

        const response = await axios.post<ExtractPayload>(
            ProposalController.extract.url(),
            body,
            {
                headers: {
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                withCredentials: true,
                validateStatus: () => true,
                onUploadProgress: (progressEvent) => {
                    if (progressEvent.total && progressEvent.total > 0) {
                        extractUploadPct.value = Math.min(
                            100,
                            Math.round(
                                (progressEvent.loaded * 100) /
                                    progressEvent.total,
                            ),
                        );
                    }
                },
            },
        );

        if (response.status === 419) {
            extractErrorCode.value = 'SESSION_EXPIRED';
            extractError.value =
                'Sesi kamu sudah berakhir. Muat ulang halaman lalu coba lagi.';
            return;
        }

        const payload =
            response.data && typeof response.data === 'object'
                ? response.data
                : null;

        if (
            typeof payload?.temp_file_token === 'string' &&
            payload.temp_file_token !== ''
        ) {
            tempFileToken.value = payload.temp_file_token;
        }

        if (response.status < 200 || response.status >= 300) {
            extractErrorCode.value = payload?.code ?? null;
            extractError.value =
                payload?.message ??
                'Ekstraksi gagal. Coba lagi atau isi manual.';
            extractReadSections.value = payload?.read_sections ?? [];
            extractSkippedSections.value = payload?.skipped_sections ?? [];
            // Persetujuan khusus hanya ditawarkan bila server mengizinkan
            // pengiriman PDF pindai lewat konfigurasi.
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
        extractUploadPct.value = null;
    }
}

function handleFormError(errors: Record<string, string>): void {
    if (errors.file) {
        tempFileToken.value = null;
    }

    nextTick(() => {
        errorBannerRef.value?.scrollIntoView({
            behavior: 'smooth',
            block: 'nearest',
        });
    });
}
</script>

<template>
    <Dialog :open="open" @update:open="emit('update:open', $event)">
        <DialogContent
            class="max-h-[92vh] w-[calc(100%-1.5rem)] grid-cols-1 overflow-x-hidden overflow-y-auto bg-white p-5 text-sm-navy sm:max-w-3xl sm:p-6"
        >
            <DialogHeader class="min-w-0">
                <DialogTitle class="text-base font-semibold text-sm-navy">{{
                    isEditing ? 'Edit Draft Proposal' : 'Tambah Proposal'
                }}</DialogTitle>
                <DialogDescription class="text-xs text-gray-500">
                    <template v-if="isEditing">
                        Perbarui isi proposal yang masih berstatus
                        <strong>Draft</strong>. Perubahan tidak memakai kuota
                        token baru.
                    </template>
                    <template v-else>
                        Proposal baru disimpan sebagai <strong>Draft</strong>.
                        Kamu bisa mengirimnya ke sponsor setelah dokumennya
                        siap.
                    </template>
                </DialogDescription>
            </DialogHeader>

            <div
                v-if="draftRestored && !isEditing"
                class="flex min-w-0 flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-[11px] text-amber-800"
            >
                <span class="flex items-center gap-1.5">
                    <History class="size-3.5 shrink-0" />
                    <span>
                        Isian sebelumnya dipulihkan<template
                            v-if="draftSavedAtLabel"
                        >
                            · terakhir disimpan
                            {{ draftSavedAtLabel }}</template
                        >.
                    </span>
                </span>
                <button
                    type="button"
                    class="rounded-lg border border-amber-300 bg-white px-2 py-1 text-[11px] font-semibold text-amber-800 transition-colors hover:bg-amber-100"
                    @click="discardDraft"
                >
                    Mulai baru
                </button>
            </div>

            <Form
                :key="formKey"
                :action="
                    isEditing && proposal
                        ? ProposalController.update.url(proposal.id)
                        : ProposalController.store.url()
                "
                method="post"
                v-slot="{ errors, processing, progress }"
                class="min-w-0 space-y-4"
                :options="{ preserveScroll: true }"
                @error="handleFormError"
                @success="
                    () => {
                        const wasEditing = isEditing;
                        Object.assign(form, emptyForm());
                        tempFileToken = null;
                        if (!wasEditing) {
                            clearDraft();
                        }
                        emit('update:open', false);
                    }
                "
            >
                <input
                    v-if="isEditing"
                    type="hidden"
                    name="_method"
                    value="patch"
                />
                <input
                    v-if="isEditing"
                    type="hidden"
                    name="events_present"
                    value="1"
                />
                <input
                    v-if="tempFileToken"
                    type="hidden"
                    name="temp_file_token"
                    :value="tempFileToken"
                />

                <div
                    v-if="Object.keys(errors).length > 0"
                    ref="errorBannerRef"
                    class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-[12px] text-red-700"
                >
                    <p class="flex items-center gap-1.5 font-semibold">
                        <CircleAlert class="size-4 shrink-0" />
                        Proposal belum bisa disimpan
                    </p>
                    <ul class="mt-1 list-disc space-y-0.5 pl-5">
                        <li v-for="(message, field) in errors" :key="field">
                            {{ message }}
                        </li>
                    </ul>
                </div>

                <!-- ================= Unggah PDF + ekstraksi (paling atas) =================
                     Ditaruh pertama: PDF adalah sumber isian, form manual di bawah
                     hanya untuk melengkapi/mengoreksi hasil ekstraksi. -->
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
                                for="file"
                                class="block text-[13px] font-medium text-sm-navy"
                            >
                                Dokumen proposal (PDF)
                            </label>
                            <p
                                class="mt-0.5 text-[11px] leading-relaxed text-gray-500"
                            >
                                Unggah proposal, lalu klik
                                <strong>Ekstrak dari PDF</strong> — judul,
                                kategori, lokasi, anggaran, tanggal, dan
                                deskripsi akan terisi otomatis.
                            </p>

                            <input
                                id="file"
                                :name="tempFileToken ? undefined : 'file'"
                                type="file"
                                accept="application/pdf"
                                class="mt-2 block w-full text-[12px] text-gray-600 file:mr-3 file:rounded-lg file:border-0 file:bg-sm-navy file:px-3 file:py-1.5 file:text-xs file:font-medium file:text-white hover:file:bg-sm-card"
                                @change="onFileChange"
                            />

                            <div
                                v-if="
                                    isEditing &&
                                    proposal?.document.available &&
                                    !selectedFile &&
                                    !tempFileToken
                                "
                                class="mt-1.5 flex items-center gap-1 text-[11px] text-sm-navy/80"
                            >
                                <CheckCircle2
                                    class="size-3.5 shrink-0 text-emerald-600"
                                />
                                <span class="truncate">
                                    Dokumen saat ini:
                                    <strong>{{
                                        proposal.document.fileName
                                    }}</strong>
                                    <template v-if="proposal.document.size">
                                        ·
                                        {{
                                            formatBytes(proposal.document.size)
                                        }}
                                    </template>
                                    (biarkan kosong jika tidak ingin mengganti).
                                </span>
                            </div>

                            <div
                                v-if="selectedFile"
                                class="mt-1.5 flex items-center gap-1 text-[11px] text-emerald-600"
                            >
                                <FileUp class="size-3.5 shrink-0" />
                                <span class="truncate">{{
                                    selectedFile.name
                                }}</span>
                                <span class="shrink-0 text-emerald-600/70"
                                    >·
                                    {{ formatBytes(selectedFile.size) }}</span
                                >
                            </div>

                            <p
                                v-if="tempFileToken"
                                class="mt-1 flex items-center gap-1 text-[11px] font-medium text-emerald-700"
                            >
                                <CheckCircle2 class="size-3.5 shrink-0" />
                                PDF sudah tersimpan di server — klik Simpan
                                Draft tidak perlu unggah ulang.
                            </p>

                            <p
                                v-if="fileError"
                                class="mt-1.5 flex items-start gap-1 rounded-lg border border-red-200 bg-red-50 px-2 py-1.5 text-[11px] leading-relaxed text-red-700"
                            >
                                <CircleAlert class="mt-px size-3.5 shrink-0" />
                                {{ fileError }}
                            </p>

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
                                    terdeteksi. Tanpa persetujuan, hanya pembaca
                                    PDF lokal yang dipakai.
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
                                :disabled="
                                    !selectedFile || extracting || fileInvalid
                                "
                                class="mt-2 flex h-8 w-full items-center justify-center gap-1.5 rounded-lg border border-sm-navy/20 bg-white px-3 text-[12px] font-medium text-sm-navy transition-colors hover:border-sm-navy/40 hover:bg-sm-navy/5 disabled:cursor-not-allowed disabled:opacity-50"
                                @click="extractFromPdf"
                            >
                                <LoaderCircle
                                    v-if="extracting"
                                    class="size-3.5 animate-spin"
                                />
                                <ScanText v-else class="size-3.5" />
                                <template
                                    v-if="
                                        extracting &&
                                        extractUploadPct !== null &&
                                        extractUploadPct < 100
                                    "
                                    >Mengunggah PDF
                                    {{ extractUploadPct }}%...</template
                                >
                                <template v-else-if="extracting"
                                    >Membaca dokumen, bisa puluhan
                                    detik...</template
                                >
                                <template v-else-if="!selectedFile"
                                    >Pilih PDF dulu untuk ekstrak</template
                                >
                                <template v-else>Ekstrak dari PDF</template>
                            </button>

                            <!-- Hasil ekstraksi: daftar bagian yang berhasil diisi -->
                            <div
                                v-if="extractedLabels.length"
                                class="mt-2 rounded-lg border border-emerald-200 bg-emerald-50 px-2 py-1.5"
                            >
                                <p
                                    class="text-[11px] font-medium text-emerald-700"
                                >
                                    <template v-if="extractedByAi"
                                        >Hasil ekstraksi Gemini ·
                                    </template>
                                    {{ extractedLabels.length }} bagian terisi
                                    otomatis. Periksa lagi sebelum menyimpan.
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

                            <!-- Pesan gagal (mis. PDF hasil scan / sesi habis) -->
                            <p
                                v-if="extractError"
                                class="mt-2 flex items-start gap-1 rounded-lg border border-amber-200 bg-amber-50 px-2 py-1.5 text-[11px] leading-relaxed text-amber-700"
                            >
                                <CircleAlert class="mt-px size-3.5 shrink-0" />
                                {{ extractError }}
                            </p>

                            <p
                                class="mt-1.5 flex items-center gap-1 text-[10px] text-gray-400"
                            >
                                <ScanText class="size-3" />
                                Maks. {{ pdfMaxMb }} MB · PDF saja
                            </p>

                            <InputError :message="errors.file" class="mt-1" />
                        </div>
                    </div>
                </div>

                <!-- Pemisah: dokumen di atas, isian manual di bawah -->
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

                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <label
                            for="title"
                            class="mb-1 block text-xs font-medium text-gray-600"
                        >
                            Judul proposal <span class="text-sm-red">*</span>
                        </label>
                        <input
                            id="title"
                            v-model="form.title"
                            name="title"
                            type="text"
                            required
                            :class="inputClass"
                            placeholder="Sponsorship Festival Musik 2026"
                        />
                        <InputError :message="errors.title" class="mt-1" />
                    </div>

                    <div class="sm:col-span-2">
                        <label
                            for="tema"
                            class="mb-1 block text-xs font-medium text-gray-600"
                        >
                            Tema proposal
                        </label>
                        <input
                            id="tema"
                            v-model="form.tema"
                            name="tema"
                            type="text"
                            :class="inputClass"
                            placeholder="Sinergi Meraih Prestasi"
                        />
                        <InputError :message="errors.tema" class="mt-1" />
                    </div>

                    <div>
                        <label
                            for="idKategori"
                            class="mb-1 block text-xs font-medium text-gray-600"
                        >
                            Kategori event <span class="text-sm-red">*</span>
                        </label>
                        <select
                            id="idKategori"
                            v-model="form.idKategori"
                            name="idKategori"
                            required
                            :class="inputClass"
                        >
                            <option value="" disabled>Pilih kategori</option>
                            <option
                                v-for="item in kategori"
                                :key="item.id"
                                :value="String(item.id)"
                            >
                                {{ item.name }}
                            </option>
                        </select>
                        <InputError :message="errors.idKategori" class="mt-1" />
                    </div>

                    <div>
                        <label
                            for="needType"
                            class="mb-1 block text-xs font-medium text-gray-600"
                        >
                            Jenis kebutuhan <span class="text-sm-red">*</span>
                        </label>
                        <select
                            id="needType"
                            v-model="form.needType"
                            name="needType"
                            required
                            :class="inputClass"
                        >
                            <option
                                v-for="type in needTypes"
                                :key="type"
                                :value="type"
                            >
                                {{ type }}
                            </option>
                        </select>
                        <InputError :message="errors.needType" class="mt-1" />
                    </div>

                    <div>
                        <label
                            for="budgetMin"
                            class="mb-1 block text-xs font-medium text-gray-600"
                        >
                            Anggaran minimum (Rp)
                            <span class="text-sm-red">*</span>
                        </label>
                        <input
                            id="budgetMin"
                            :value="formatRupiah(form.budgetMin)"
                            name="budgetMin"
                            type="text"
                            inputmode="numeric"
                            autocomplete="off"
                            required
                            :class="inputClass"
                            placeholder="25.000.000"
                            @input="onBudgetInput('budgetMin', $event)"
                        />
                        <p class="mt-0.5 text-[10px] text-gray-400">
                            Pemisah ribuan otomatis, misalnya 25.000.000
                        </p>
                        <InputError :message="errors.budgetMin" class="mt-1" />
                    </div>

                    <div>
                        <label
                            for="budgetMax"
                            class="mb-1 block text-xs font-medium text-gray-600"
                        >
                            Anggaran maksimum (Rp)
                            <span class="text-sm-red">*</span>
                        </label>
                        <input
                            id="budgetMax"
                            :value="formatRupiah(form.budgetMax)"
                            name="budgetMax"
                            type="text"
                            inputmode="numeric"
                            autocomplete="off"
                            required
                            :class="inputClass"
                            placeholder="75.000.000"
                            @input="onBudgetInput('budgetMax', $event)"
                        />
                        <p class="mt-0.5 text-[10px] text-gray-400">
                            Tidak boleh lebih kecil dari anggaran minimum
                        </p>
                        <InputError :message="errors.budgetMax" class="mt-1" />
                    </div>

                    <div>
                        <label
                            for="start_date"
                            class="mb-1 block text-xs font-medium text-gray-600"
                        >
                            Tanggal mulai <span class="text-sm-red">*</span>
                        </label>
                        <div class="relative">
                            <input
                                id="start_date"
                                v-model="form.start_date"
                                name="start_date"
                                type="date"
                                required
                                :class="[
                                    inputClass,
                                    'cursor-pointer pr-9 [&::-webkit-calendar-picker-indicator]:hidden',
                                ]"
                                @click="openDatePicker('start_date')"
                            />
                            <button
                                type="button"
                                tabindex="-1"
                                aria-label="Buka kalender tanggal mulai"
                                class="absolute top-1/2 right-1 flex size-7 -translate-y-1/2 items-center justify-center rounded-md text-gray-400 transition-colors hover:bg-gray-100 hover:text-sm-navy"
                                @click="openDatePicker('start_date')"
                            >
                                <CalendarDays class="size-4" />
                            </button>
                        </div>
                        <InputError :message="errors.start_date" class="mt-1" />
                    </div>

                    <div>
                        <label
                            for="end_date"
                            class="mb-1 block text-xs font-medium text-gray-600"
                        >
                            Tanggal selesai <span class="text-sm-red">*</span>
                        </label>
                        <div class="relative">
                            <input
                                id="end_date"
                                v-model="form.end_date"
                                name="end_date"
                                type="date"
                                required
                                :min="form.start_date || undefined"
                                :class="[
                                    inputClass,
                                    'cursor-pointer pr-9 [&::-webkit-calendar-picker-indicator]:hidden',
                                ]"
                                @click="openDatePicker('end_date')"
                            />
                            <button
                                type="button"
                                tabindex="-1"
                                aria-label="Buka kalender tanggal selesai"
                                class="absolute top-1/2 right-1 flex size-7 -translate-y-1/2 items-center justify-center rounded-md text-gray-400 transition-colors hover:bg-gray-100 hover:text-sm-navy"
                                @click="openDatePicker('end_date')"
                            >
                                <CalendarDays class="size-4" />
                            </button>
                        </div>
                        <InputError :message="errors.end_date" class="mt-1" />
                    </div>

                    <div class="sm:col-span-2">
                        <label
                            for="location"
                            class="mb-1 block text-xs font-medium text-gray-600"
                        >
                            Lokasi event <span class="text-sm-red">*</span>
                        </label>
                        <input
                            id="location"
                            v-model="form.location"
                            name="location"
                            type="text"
                            required
                            :class="inputClass"
                            placeholder="Jakarta Convention Center"
                        />
                        <InputError :message="errors.location" class="mt-1" />
                    </div>

                    <div class="sm:col-span-2">
                        <label
                            for="target_audience"
                            class="mb-1 block text-xs font-medium text-gray-600"
                        >
                            Target audiens <span class="text-sm-red">*</span>
                        </label>
                        <textarea
                            id="target_audience"
                            v-model="form.target_audience"
                            name="target_audience"
                            rows="3"
                            required
                            :class="[textareaClass, 'min-h-[84px]']"
                            placeholder="Mahasiswa dan profesional muda 18-30 tahun"
                        ></textarea>
                        <InputError
                            :message="errors.target_audience"
                            class="mt-1"
                        />
                    </div>

                    <div class="sm:col-span-2">
                        <label
                            for="desctiption"
                            class="mb-1 block text-xs font-medium text-gray-600"
                        >
                            Deskripsi proposal
                            <span class="text-sm-red">*</span>
                        </label>
                        <textarea
                            id="desctiption"
                            v-model="form.desctiption"
                            name="desctiption"
                            rows="5"
                            required
                            :class="[textareaClass, 'min-h-[136px]']"
                            placeholder="Jelaskan konsep acara dan peluang sponsorship..."
                        ></textarea>
                        <InputError
                            :message="errors.desctiption"
                            class="mt-1"
                        />
                    </div>

                    <div class="sm:col-span-2">
                        <label
                            for="benefits"
                            class="mb-1 block text-xs font-medium text-gray-600"
                        >
                            Benefit untuk sponsor
                        </label>
                        <textarea
                            id="benefits"
                            v-model="form.benefits"
                            name="benefits"
                            rows="4"
                            :class="[textareaClass, 'min-h-[112px]']"
                            placeholder="Logo di panggung utama, booth eksklusif, publikasi media sosial"
                        ></textarea>
                        <InputError :message="errors.benefits" class="mt-1" />
                    </div>
                </div>

                <!-- ============ Rangkaian Acara (opsional, tanpa token) ============ -->
                <section
                    class="rounded-xl border border-gray-200 bg-gray-50/60 p-3"
                >
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h3
                                class="flex items-center gap-1.5 text-[13px] font-semibold text-sm-navy"
                            >
                                <ListChecks class="size-4 text-sm-red" />
                                Rangkaian Acara
                                <span
                                    class="text-[10px] font-normal text-gray-400"
                                    >(opsional)</span
                                >
                            </h3>
                            <p
                                class="mt-1 text-[11px] leading-relaxed text-gray-500"
                            >
                                Bila proposal berisi beberapa acara, pecah di
                                sini. Alokasi dana rangkaian tidak boleh
                                melebihi anggaran proposal. Tidak ada token
                                tambahan untuk rangkaian.
                            </p>
                        </div>
                        <button
                            type="button"
                            class="inline-flex h-8 shrink-0 items-center gap-1 rounded-lg border border-sm-navy/20 bg-white px-2.5 text-[11px] font-semibold text-sm-navy transition-colors hover:bg-sm-navy/5 disabled:cursor-not-allowed disabled:opacity-50"
                            :disabled="
                                form.events.length >= MAX_EVENTS || processing
                            "
                            @click="addEvent"
                        >
                            <Plus class="size-3.5" />
                            Tambah acara
                        </button>
                    </div>

                    <div v-if="form.events.length" class="mt-3 space-y-3">
                        <div
                            v-for="(item, index) in form.events"
                            :key="index"
                            class="rounded-lg border border-gray-200 bg-white p-2.5"
                        >
                            <input
                                v-if="item.id"
                                type="hidden"
                                :name="`events[${index}][id]`"
                                :value="item.id"
                            />
                            <div
                                class="flex items-center justify-between gap-2"
                            >
                                <span
                                    class="text-[11px] font-semibold tracking-wide text-sm-navy uppercase"
                                >
                                    Acara {{ index + 1 }}
                                </span>
                                <div class="flex items-center gap-1">
                                    <button
                                        type="button"
                                        class="inline-flex size-6 items-center justify-center rounded text-gray-400 transition-colors hover:bg-gray-100 hover:text-sm-navy disabled:opacity-30"
                                        :aria-label="`Naikkan acara ${index + 1}`"
                                        :disabled="index === 0"
                                        @click="moveEvent(index, -1)"
                                    >
                                        <ArrowUp class="size-3.5" />
                                    </button>
                                    <button
                                        type="button"
                                        class="inline-flex size-6 items-center justify-center rounded text-gray-400 transition-colors hover:bg-gray-100 hover:text-sm-navy disabled:opacity-30"
                                        :aria-label="`Turunkan acara ${index + 1}`"
                                        :disabled="
                                            index === form.events.length - 1
                                        "
                                        @click="moveEvent(index, 1)"
                                    >
                                        <ArrowDown class="size-3.5" />
                                    </button>
                                    <button
                                        type="button"
                                        class="inline-flex size-6 items-center justify-center rounded text-gray-400 transition-colors hover:bg-red-50 hover:text-sm-red"
                                        :aria-label="`Hapus acara ${index + 1}`"
                                        @click="removeEvent(index)"
                                    >
                                        <Trash2 class="size-3.5" />
                                    </button>
                                </div>
                            </div>

                            <div class="mt-2 grid gap-2 sm:grid-cols-2">
                                <div class="sm:col-span-2">
                                    <label
                                        :for="`event-${index}-title`"
                                        class="mb-0.5 block text-[11px] font-medium text-gray-600"
                                    >
                                        Nama rangkaian
                                        <span class="text-sm-red">*</span>
                                    </label>
                                    <input
                                        :id="`event-${index}-title`"
                                        v-model="item.title"
                                        :name="`events[${index}][title]`"
                                        type="text"
                                        maxlength="120"
                                        :class="inputClass"
                                        placeholder="Contoh: Opening ceremony"
                                    />
                                </div>

                                <div>
                                    <label
                                        :for="`event-${index}-type`"
                                        class="mb-0.5 block text-[11px] font-medium text-gray-600"
                                    >
                                        Jenis acara
                                    </label>
                                    <select
                                        :id="`event-${index}-type`"
                                        v-model="item.type"
                                        :name="`events[${index}][type]`"
                                        :class="inputClass"
                                    >
                                        <option value="">Pilih jenis</option>
                                        <option
                                            v-for="type in eventTypes"
                                            :key="type"
                                            :value="type"
                                        >
                                            {{ type }}
                                        </option>
                                    </select>
                                </div>

                                <div>
                                    <label
                                        :for="`event-${index}-location`"
                                        class="mb-0.5 block text-[11px] font-medium text-gray-600"
                                    >
                                        Lokasi
                                    </label>
                                    <input
                                        :id="`event-${index}-location`"
                                        v-model="item.location"
                                        :name="`events[${index}][location]`"
                                        type="text"
                                        maxlength="150"
                                        :class="inputClass"
                                        placeholder="Gedung A / Lapangan utama"
                                    />
                                </div>

                                <div>
                                    <label
                                        :for="`event-${index}-starts`"
                                        class="mb-0.5 block text-[11px] font-medium text-gray-600"
                                    >
                                        Tanggal mulai
                                    </label>
                                    <input
                                        :id="`event-${index}-starts`"
                                        v-model="item.starts_at"
                                        :name="`events[${index}][starts_at]`"
                                        type="date"
                                        :class="inputClass"
                                    />
                                </div>

                                <div>
                                    <label
                                        :for="`event-${index}-ends`"
                                        class="mb-0.5 block text-[11px] font-medium text-gray-600"
                                    >
                                        Tanggal selesai
                                    </label>
                                    <input
                                        :id="`event-${index}-ends`"
                                        v-model="item.ends_at"
                                        :name="`events[${index}][ends_at]`"
                                        type="date"
                                        :min="item.starts_at || undefined"
                                        :class="inputClass"
                                    />
                                </div>

                                <div>
                                    <label
                                        :for="`event-${index}-participants`"
                                        class="mb-0.5 block text-[11px] font-medium text-gray-600"
                                    >
                                        Perkiraan peserta
                                    </label>
                                    <input
                                        :id="`event-${index}-participants`"
                                        :value="
                                            formatRupiah(
                                                item.expected_participants,
                                            )
                                        "
                                        :name="`events[${index}][expected_participants]`"
                                        type="text"
                                        inputmode="numeric"
                                        :class="inputClass"
                                        placeholder="500"
                                        @input="
                                            onEventDigitInput(
                                                $event,
                                                'expected_participants',
                                                index,
                                            )
                                        "
                                    />
                                </div>

                                <div>
                                    <label
                                        :for="`event-${index}-budget`"
                                        class="mb-0.5 block text-[11px] font-medium text-gray-600"
                                    >
                                        Dana rangkaian (Rp)
                                    </label>
                                    <input
                                        :id="`event-${index}-budget`"
                                        :value="
                                            formatRupiah(item.budget_needed)
                                        "
                                        :name="`events[${index}][budget_needed]`"
                                        type="text"
                                        inputmode="numeric"
                                        :class="inputClass"
                                        placeholder="25.000.000"
                                        @input="
                                            onEventDigitInput(
                                                $event,
                                                'budget_needed',
                                                index,
                                            )
                                        "
                                    />
                                </div>

                                <div class="sm:col-span-2">
                                    <label
                                        :for="`event-${index}-description`"
                                        class="mb-0.5 block text-[11px] font-medium text-gray-600"
                                    >
                                        Ringkasan
                                    </label>
                                    <textarea
                                        :id="`event-${index}-description`"
                                        v-model="item.description"
                                        :name="`events[${index}][description]`"
                                        rows="2"
                                        maxlength="500"
                                        :class="textareaClass"
                                        placeholder="Apa yang terjadi di rangkaian ini?"
                                    ></textarea>
                                </div>

                                <!-- Benefit sponsor per rangkaian sengaja disembunyikan
                                     agar form lebih ringkas (permintaan produk). -->
                            </div>
                        </div>
                    </div>

                    <p
                        v-else
                        class="mt-2 rounded-lg border border-dashed border-gray-200 bg-white px-3 py-3 text-[11px] text-gray-400"
                    >
                        Belum ada rangkaian. Proposal tanpa rangkaian
                        diperlakukan sebagai satu acara tunggal.
                    </p>

                    <p
                        v-if="eventBudgetWarning"
                        class="mt-2 flex items-start gap-1.5 rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-2 text-[11px] leading-relaxed text-amber-800"
                    >
                        <CircleAlert class="mt-px size-3.5 shrink-0" />
                        {{ eventBudgetWarning }}
                    </p>
                </section>

                <div
                    v-if="tokenWarning"
                    class="flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-[11px] leading-relaxed text-amber-800"
                >
                    <CircleAlert class="mt-px size-3.5 shrink-0" />
                    <span>{{ tokenWarning }}</span>
                </div>

                <div
                    v-if="processing && !tempFileToken"
                    class="rounded-xl border border-gray-200 bg-gray-50 px-3 py-2"
                >
                    <div
                        class="flex items-center justify-between text-[11px] font-medium text-sm-navy"
                    >
                        <span>
                            {{
                                progress &&
                                typeof progress.percentage === 'number' &&
                                progress.percentage < 100
                                    ? 'Mengunggah dokumen PDF...'
                                    : 'Menyimpan draft proposal...'
                            }}
                        </span>
                        <span
                            v-if="
                                progress &&
                                typeof progress.percentage === 'number'
                            "
                        >
                            {{ progress.percentage }}%
                        </span>
                    </div>
                    <div
                        class="mt-1.5 h-1.5 w-full overflow-hidden rounded-full bg-gray-200"
                    >
                        <div
                            class="h-full rounded-full bg-sm-red transition-all duration-200"
                            :style="{
                                width: `${
                                    progress &&
                                    typeof progress.percentage === 'number'
                                        ? progress.percentage
                                        : 100
                                }%`,
                            }"
                        ></div>
                    </div>
                </div>

                <div
                    class="flex justify-end gap-2 border-t border-gray-100 pt-3"
                >
                    <button
                        type="button"
                        class="h-9 rounded-lg border border-gray-200 px-3 text-[13px] font-medium text-gray-600 transition-colors hover:bg-gray-50"
                        @click="emit('update:open', false)"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        :disabled="
                            processing ||
                            extracting ||
                            ((!isEditing || !proposal?.document.available) &&
                                !selectedFile &&
                                !tempFileToken) ||
                            fileInvalid
                        "
                        class="inline-flex h-9 items-center gap-1.5 rounded-lg bg-sm-red px-4 text-[13px] font-medium text-white transition-colors hover:bg-sm-red-dark disabled:opacity-60"
                    >
                        <LoaderCircle
                            v-if="processing"
                            class="size-3.5 animate-spin"
                        />
                        <template
                            v-if="
                                processing &&
                                !tempFileToken &&
                                progress &&
                                typeof progress.percentage === 'number' &&
                                progress.percentage < 100
                            "
                        >
                            Mengunggah {{ progress.percentage }}%...
                        </template>
                        <template v-else-if="processing">
                            Menyimpan...
                        </template>
                        <template v-else>
                            {{
                                isEditing ? 'Simpan Perubahan' : 'Simpan Draft'
                            }}
                        </template>
                    </button>
                </div>
            </Form>
        </DialogContent>
    </Dialog>
</template>
