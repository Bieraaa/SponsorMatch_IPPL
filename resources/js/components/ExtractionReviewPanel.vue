<script setup lang="ts">
import { CircleAlert, LoaderCircle, Quote } from '@lucide/vue';
import { computed } from 'vue';
import {
    EXTRACTION_ERROR_GUIDANCE,
    EXTRACTION_FIELD_LABELS,
    EXTRACTION_SECTION_LABELS,
    type ExtractionErrorCode,
    type ExtractionFieldResult,
    type ExtractionSectionKey,
} from '@/types/extraction';

/**
 * Panel peninjauan hasil ekstraksi dokumen.
 *
 * BERSIFAT USULAN: komponen ini hanya menampilkan data dan tidak menyimpan,
 * mempublikasi, atau memakai token apa pun. Field kontak sengaja tidak ada
 * dalam `field_results` yang dikirim backend.
 *
 * Panel juga menampilkan kondisi sedang membaca, kegagalan ekstraksi, bagian
 * dokumen yang dibaca/dilewati, dan alasan hasil kosong. Isian manual selalu
 * tetap tersedia di form induk.
 */
const props = withDefaults(
    defineProps<{
        results: Record<string, ExtractionFieldResult>;
        filled: string[];
        warnings: string[];
        unmapped: string[];
        scanned: boolean;
        source?: 'gemini' | 'regex';
        loading?: boolean;
        errorCode?: ExtractionErrorCode;
        errorMessage?: string | null;
        readSections?: ExtractionSectionKey[];
        skippedSections?: ExtractionSectionKey[];
    }>(),
    {
        loading: false,
        errorMessage: null,
        readSections: () => [],
        skippedSections: () => [],
    },
);

const rows = computed(() =>
    Object.entries(props.results)
        .filter(([, field]) => field.status !== 'not_found')
        .map(([key, field]) => ({
            key,
            label: EXTRACTION_FIELD_LABELS[key] ?? key,
            ...field,
        })),
);

const needsAttention = computed(() =>
    rows.value.filter(
        (row) =>
            row.status === 'ambiguous' ||
            row.confidence === 'rendah' ||
            row.confidence === 'sedang',
    ),
);

const hasContent = computed(
    () =>
        rows.value.length > 0 ||
        props.warnings.length > 0 ||
        props.unmapped.length > 0,
);

const hasError = computed(() => Boolean(props.errorMessage));
const showEmpty = computed(
    () =>
        !props.loading &&
        !hasError.value &&
        !hasContent.value &&
        (props.readSections.length > 0 || props.skippedSections.length > 0),
);

const sectionSummary = computed(() => {
    const read = props.readSections
        .map((key) => EXTRACTION_SECTION_LABELS[key])
        .filter(Boolean);
    const skipped = props.skippedSections
        .map((key) => EXTRACTION_SECTION_LABELS[key])
        .filter(Boolean);

    if (props.scanned && props.readSections.includes('scanned_pdf')) {
        return 'Berkas pindai tidak mengandung lapisan teks yang bisa dibaca pembaca lokal.';
    }

    if (read.length && skipped.length) {
        return `Bagian dibaca: ${read.join(', ')}. Tidak ikut dibaca: ${skipped.join(', ')}.`;
    }

    if (skipped.length) {
        return `Bagian tidak ikut dibaca: ${skipped.join(', ')}.`;
    }

    if (read.length) {
        return `Bagian dibaca: ${read.join(', ')}.`;
    }

    return 'Tidak ada bagian dokumen yang bisa dikenali sebagai isian form.';
});

const errorGuidance = computed(() =>
    props.errorCode ? EXTRACTION_ERROR_GUIDANCE[props.errorCode] : null,
);

function displayValue(value: ExtractionFieldResult['value']): string {
    if (value === null || value === '') {
        return '—';
    }

    if (Array.isArray(value)) {
        return `${value.length} butir (lihat form)`;
    }

    return String(value);
}

const statusClass = (status: string): string =>
    status === 'found'
        ? 'bg-emerald-50 text-emerald-700 ring-emerald-200'
        : status === 'ambiguous'
          ? 'bg-amber-50 text-amber-700 ring-amber-200'
          : 'bg-gray-50 text-gray-500 ring-gray-200';

const confidenceClass = (confidence: string): string =>
    confidence === 'tinggi'
        ? 'bg-emerald-50 text-emerald-700 ring-emerald-200'
        : confidence === 'sedang'
          ? 'bg-sky-50 text-sky-700 ring-sky-200'
          : 'bg-amber-50 text-amber-700 ring-amber-200';
</script>

<template>
    <div
        v-if="
            loading ||
            hasError ||
            showEmpty ||
            rows.length ||
            warnings.length ||
            unmapped.length
        "
        class="mt-2 rounded-lg border border-sm-navy/15 bg-white px-2.5 py-2"
    >
        <div class="flex flex-wrap items-center gap-1.5">
            <p class="text-[11px] font-semibold text-sm-navy">
                Peninjauan hasil ekstraksi
            </p>
            <span
                v-if="!loading && !hasError"
                class="rounded px-1.5 py-0.5 text-[10px] font-medium text-gray-500 ring-1 ring-gray-200"
            >
                {{ source === 'gemini' ? 'Gemini' : 'Pembaca lokal' }}
            </span>
            <span
                v-if="scanned && !loading"
                class="rounded bg-amber-50 px-1.5 py-0.5 text-[10px] font-medium text-amber-700 ring-1 ring-amber-200"
            >
                PDF pindai
            </span>
            <span v-if="filled.length" class="text-[10px] text-gray-400">
                {{ filled.length }} bagian terisi · usulan, belum disimpan
            </span>
        </div>

        <p
            v-if="loading"
            class="mt-1.5 flex items-start gap-1.5 rounded border border-sky-200 bg-sky-50 px-2 py-1.5 text-[10px] leading-relaxed text-sky-700"
            role="status"
        >
            <LoaderCircle class="mt-px size-3 shrink-0 animate-spin" />
            Membaca dokumen bisa memakan puluhan detik. Mohon tunggu dan jangan
            tutup dialog ini.
        </p>

        <div
            v-if="hasError"
            class="mt-1.5 rounded border border-red-200 bg-red-50 px-2 py-1.5 text-[10px] leading-relaxed text-red-700"
            role="alert"
        >
            <p class="flex items-start gap-1 font-medium">
                <CircleAlert class="mt-px size-3 shrink-0" />
                {{ errorMessage }}
            </p>
            <p v-if="errorGuidance" class="mt-0.5 pl-4">
                {{ errorGuidance }}
            </p>
        </div>

        <p
            v-if="showEmpty"
            class="mt-1.5 rounded border border-gray-200 bg-gray-50 px-2 py-1.5 text-[10px] leading-relaxed text-gray-600"
        >
            {{ sectionSummary }}
        </p>

        <p
            v-if="!showEmpty && (readSections.length || skippedSections.length)"
            class="mt-1.5 text-[10px] leading-relaxed text-gray-500"
        >
            {{ sectionSummary }}
        </p>

        <p
            v-if="needsAttention.length"
            class="mt-1.5 rounded border border-amber-200 bg-amber-50 px-2 py-1 text-[10px] leading-relaxed text-amber-700"
        >
            {{ needsAttention.length }} field perlu diperiksa: nilai belum
            memiliki dasar kuat di dokumen atau kepercayaannya rendah/sedang.
        </p>

        <ul v-if="rows.length" class="mt-1.5 space-y-1.5">
            <li
                v-for="row in rows"
                :key="row.key"
                class="rounded border border-gray-100 bg-gray-50/60 px-2 py-1.5"
                :class="
                    row.status === 'ambiguous' || row.confidence === 'rendah'
                        ? 'border-amber-200 bg-amber-50/70'
                        : ''
                "
            >
                <div class="flex flex-wrap items-center gap-1">
                    <span class="text-[11px] font-medium text-sm-navy">
                        {{ row.label }}
                    </span>
                    <span
                        class="rounded px-1 py-px text-[9px] font-medium uppercase ring-1"
                        :class="statusClass(row.status)"
                    >
                        {{ row.status }}
                    </span>
                    <span
                        class="rounded px-1 py-px text-[9px] font-medium ring-1"
                        :class="confidenceClass(row.confidence)"
                    >
                        {{ row.confidence }}
                    </span>
                    <span
                        v-if="row.source.page"
                        class="text-[9px] text-gray-400"
                    >
                        hlm. {{ row.source.page }}
                    </span>
                </div>
                <p class="mt-0.5 truncate text-[11px] text-sm-navy/80">
                    {{ displayValue(row.value) }}
                </p>
                <p
                    v-if="row.source.snippet"
                    class="mt-0.5 flex items-start gap-1 text-[10px] leading-relaxed text-gray-500 italic"
                >
                    <Quote class="mt-px size-2.5 shrink-0" />
                    {{ row.source.snippet }}
                </p>
            </li>
        </ul>

        <ul v-if="warnings.length" class="mt-1.5 space-y-1">
            <li
                v-for="(warning, index) in warnings"
                :key="`warning-${index}`"
                class="flex items-start gap-1 rounded border border-amber-200 bg-amber-50 px-2 py-1 text-[10px] leading-relaxed text-amber-700"
            >
                <CircleAlert class="mt-px size-3 shrink-0" />
                {{ warning }}
            </li>
        </ul>

        <p
            v-if="unmapped.length"
            class="mt-1 text-[10px] leading-relaxed text-gray-500"
        >
            Tidak dipetakan ke taksonomi: {{ unmapped.join(', ') }}.
        </p>

        <p
            class="mt-1.5 border-t border-gray-100 pt-1 text-[10px] text-gray-400"
        >
            Kamu tetap bisa mengisi form manual di bawah.
        </p>
    </div>
</template>
