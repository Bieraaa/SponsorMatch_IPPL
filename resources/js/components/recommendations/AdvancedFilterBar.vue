<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import {
    BookmarkCheck,
    Crown,
    Filter,
    Lock,
    RotateCcw,
    Save,
    Trash2,
} from '@lucide/vue';
import { computed, reactive, ref, watch } from 'vue';
import type { SavedFilterEntry } from '@/types/recommendation';

type FilterCategory = {
    id: number;
    name: string;
};

const props = defineProps<{
    context: 'recommendations_eo' | 'recommendations_company';
    baseUrl: string;
    extraParams?: Record<string, string | number | null | undefined>;
    categories: FilterCategory[];
    savedFilters: SavedFilterEntry[];
    activeFilters: Record<string, string | number>;
    activeSavedFilterId?: number | null;
    locked: boolean;
}>();

const form = reactive<{
    category_id: string;
    budget_min: string;
    budget_max: string;
    industry: string;
    location: string;
    date_from: string;
    date_to: string;
    audience: string;
    source: string;
}>({
    category_id: '',
    budget_min: '',
    budget_max: '',
    industry: '',
    location: '',
    date_from: '',
    date_to: '',
    audience: '',
    source: '',
});

function syncFromProps(filters: Record<string, string | number>): void {
    form.category_id = filters.category_id ? String(filters.category_id) : '';
    form.budget_min = filters.budget_min ? String(filters.budget_min) : '';
    form.budget_max = filters.budget_max ? String(filters.budget_max) : '';
    form.industry = filters.industry ? String(filters.industry) : '';
    form.location = filters.location ? String(filters.location) : '';
    form.date_from = filters.date_from ? String(filters.date_from) : '';
    form.date_to = filters.date_to ? String(filters.date_to) : '';
    form.audience = filters.audience ? String(filters.audience) : '';
    form.source = filters.source ? String(filters.source) : '';
}

watch(
    () => props.activeFilters,
    (value) => syncFromProps(value ?? {}),
    { immediate: true, deep: true },
);

const presetName = ref('');
const saving = ref(false);
const saveError = ref<string | null>(null);

const currentPayload = computed<Record<string, string | number>>(() => {
    const out: Record<string, string | number> = {};

    if (form.category_id !== '') {
        out.category_id = Number(form.category_id);
    }
    if (form.budget_min !== '') {
        out.budget_min = Number(form.budget_min);
    }
    if (form.budget_max !== '') {
        out.budget_max = Number(form.budget_max);
    }
    if (form.audience.trim() !== '') {
        out.audience = form.audience.trim();
    }

    if (props.context === 'recommendations_eo') {
        if (form.industry.trim() !== '') {
            out.industry = form.industry.trim();
        }
        if (form.source !== '') {
            out.source = form.source;
        }
    } else {
        if (form.location.trim() !== '') {
            out.location = form.location.trim();
        }
        if (form.date_from !== '') {
            out.date_from = form.date_from;
        }
        if (form.date_to !== '') {
            out.date_to = form.date_to;
        }
    }

    return out;
});

const hasActiveFilter = computed(
    () => Object.keys(currentPayload.value).length > 0,
);

function mergedQuery(
    extra: Record<string, string | number | null | undefined>,
): Record<string, string | number> {
    const merged: Record<string, string | number> = {};

    for (const [key, value] of Object.entries(props.extraParams ?? {})) {
        if (value !== null && value !== undefined && value !== '') {
            merged[key] = value;
        }
    }

    for (const [key, value] of Object.entries(extra)) {
        if (value !== null && value !== undefined && value !== '') {
            merged[key] = value;
        }
    }

    return merged;
}

function applyFilters(): void {
    if (props.locked) {
        return;
    }

    router.get(props.baseUrl, mergedQuery(currentPayload.value), {
        preserveState: true,
        preserveScroll: true,
    });
}

function resetFilters(): void {
    syncFromProps({});
    router.get(props.baseUrl, mergedQuery({}), {
        preserveState: true,
        preserveScroll: true,
    });
}

function loadPreset(preset: SavedFilterEntry): void {
    if (props.locked) {
        return;
    }

    router.get(props.baseUrl, mergedQuery({ saved_filter: preset.id }), {
        preserveState: true,
        preserveScroll: true,
    });
}

function savePreset(): void {
    if (props.locked || saving.value) {
        return;
    }

    saveError.value = null;

    if (!presetName.value.trim()) {
        saveError.value = 'Isi nama filter terlebih dahulu.';

        return;
    }

    if (!hasActiveFilter.value) {
        saveError.value =
            'Pilih minimal satu kriteria filter sebelum menyimpan.';

        return;
    }

    saving.value = true;
    router.post(
        '/saved-filters',
        {
            name: presetName.value.trim(),
            context: props.context,
            filters: currentPayload.value,
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                presetName.value = '';
            },
            onError: (errors) => {
                saveError.value =
                    Object.values(errors)[0] ?? 'Gagal menyimpan filter.';
            },
            onFinish: () => {
                saving.value = false;
            },
        },
    );
}

function deletePreset(id: number): void {
    router.delete(`/saved-filters/${id}`, {
        preserveScroll: true,
    });
}
</script>

<template>
    <section
        class="mt-4 rounded-2xl border border-gray-200 bg-white p-4 shadow-sm"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <p
                class="flex items-center gap-1.5 text-xs font-semibold text-sm-navy"
            >
                <Filter class="size-3.5 text-sm-red" />
                Filter Lanjutan &amp; Filter Tersimpan
            </p>
            <span
                v-if="locked"
                class="inline-flex items-center gap-1 rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 text-[10px] font-semibold text-amber-800"
            >
                <Crown class="size-3 text-amber-600" />
                Khusus Premium
            </span>
        </div>

        <!-- Reguler / pasca-Premium berakhir -->
        <div
            v-if="locked"
            class="mt-3 rounded-xl border border-amber-200 bg-amber-50/80 p-3.5"
        >
            <div
                class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between"
            >
                <div class="min-w-0">
                    <p
                        class="flex items-center gap-1.5 text-xs font-semibold text-amber-950"
                    >
                        <Lock class="size-3.5 shrink-0 text-amber-700" />
                        Filter multi-kriteria &amp; preset tersimpan khusus
                        Premium
                    </p>
                    <p
                        class="mt-1 text-[11px] leading-relaxed text-amber-900/80"
                    >
                        <template v-if="savedFilters.length > 0">
                            Filter yang pernah Anda simpan tetap tersimpan,
                            namun perlu paket Premium aktif untuk digunakan atau
                            ditambah kembali.
                        </template>
                        <template v-else>
                            Saring rekomendasi berdasarkan kategori, rentang
                            anggaran,
                            {{
                                context === 'recommendations_company'
                                    ? 'lokasi, tanggal acara,'
                                    : 'industri,'
                            }}
                            dan audiens lalu simpan hingga 10 preset filter.
                        </template>
                    </p>
                </div>
                <Link
                    href="/billing"
                    class="inline-flex shrink-0 items-center justify-center gap-1.5 rounded-lg bg-sm-navy px-3.5 py-2 text-[11px] font-semibold text-white transition-colors hover:bg-sm-card"
                >
                    <Crown class="size-3.5 text-sm-amber" />
                    Upgrade ke Premium
                </Link>
            </div>

            <div
                v-if="savedFilters.length > 0"
                class="mt-3 flex flex-wrap gap-2"
            >
                <span
                    v-for="preset in savedFilters"
                    :key="preset.id"
                    class="inline-flex items-center gap-1.5 rounded-full border border-amber-200 bg-white px-2.5 py-1 text-[11px] font-medium text-amber-900/80"
                >
                    <Lock class="size-3 text-amber-600" />
                    {{ preset.name }}
                    <button
                        type="button"
                        class="ml-0.5 text-gray-400 hover:text-sm-red"
                        title="Hapus preset tersimpan"
                        @click="deletePreset(preset.id)"
                    >
                        <Trash2 class="size-3" />
                    </button>
                </span>
            </div>
        </div>

        <!-- Premium: form filter lanjutan + simpan/muat preset -->
        <div v-else class="mt-3 space-y-3">
            <div
                v-if="savedFilters.length > 0"
                class="flex flex-wrap items-center gap-2"
            >
                <span class="text-[11px] font-medium text-sm-card/65">
                    Filter tersimpan:
                </span>
                <div
                    v-for="preset in savedFilters"
                    :key="preset.id"
                    class="inline-flex items-center overflow-hidden rounded-full border text-[11px]"
                    :class="
                        activeSavedFilterId === preset.id
                            ? 'border-sm-red bg-red-50 text-sm-red'
                            : 'border-gray-200 bg-gray-50 text-sm-navy'
                    "
                >
                    <button
                        type="button"
                        class="inline-flex items-center gap-1 px-2.5 py-1 font-semibold hover:bg-white/70"
                        @click="loadPreset(preset)"
                    >
                        <BookmarkCheck class="size-3" />
                        {{ preset.name }}
                    </button>
                    <button
                        type="button"
                        class="border-l border-gray-200 px-1.5 py-1 text-gray-400 hover:bg-red-50 hover:text-sm-red"
                        title="Hapus filter tersimpan"
                        @click="deletePreset(preset.id)"
                    >
                        <Trash2 class="size-3" />
                    </button>
                </div>
            </div>

            <div class="grid gap-2.5 sm:grid-cols-2 lg:grid-cols-3">
                <div>
                    <label
                        class="block text-[11px] font-medium text-sm-card/75"
                    >
                        Kategori
                    </label>
                    <select
                        v-model="form.category_id"
                        class="mt-1 h-9 w-full rounded-lg border border-gray-200 bg-white px-2.5 text-xs text-sm-navy"
                    >
                        <option value="">Semua kategori</option>
                        <option
                            v-for="cat in categories"
                            :key="cat.id"
                            :value="String(cat.id)"
                        >
                            {{ cat.name }}
                        </option>
                    </select>
                </div>

                <div>
                    <label
                        class="block text-[11px] font-medium text-sm-card/75"
                    >
                        Anggaran minimum (Rp)
                    </label>
                    <input
                        v-model="form.budget_min"
                        type="number"
                        min="0"
                        placeholder="0"
                        class="mt-1 h-9 w-full rounded-lg border border-gray-200 bg-white px-2.5 text-xs text-sm-navy"
                    />
                </div>

                <div>
                    <label
                        class="block text-[11px] font-medium text-sm-card/75"
                    >
                        Anggaran maksimum (Rp)
                    </label>
                    <input
                        v-model="form.budget_max"
                        type="number"
                        min="0"
                        placeholder="Tanpa batas atas"
                        class="mt-1 h-9 w-full rounded-lg border border-gray-200 bg-white px-2.5 text-xs text-sm-navy"
                    />
                </div>

                <template v-if="context === 'recommendations_eo'">
                    <div>
                        <label
                            class="block text-[11px] font-medium text-sm-card/75"
                        >
                            Industri perusahaan
                        </label>
                        <input
                            v-model="form.industry"
                            type="text"
                            maxlength="100"
                            placeholder="Ketik bidang industri"
                            class="mt-1 h-9 w-full rounded-lg border border-gray-200 bg-white px-2.5 text-xs text-sm-navy"
                        />
                    </div>
                    <div>
                        <label
                            class="block text-[11px] font-medium text-sm-card/75"
                        >
                            Sumber pencocokan
                        </label>
                        <select
                            v-model="form.source"
                            class="mt-1 h-9 w-full rounded-lg border border-gray-200 bg-white px-2.5 text-xs text-sm-navy"
                        >
                            <option value="">Semua sumber</option>
                            <option value="campaign">
                                Berdasarkan Campaign
                            </option>
                            <option value="profile">Berdasarkan Profil</option>
                        </select>
                    </div>
                </template>

                <template v-else>
                    <div>
                        <label
                            class="block text-[11px] font-medium text-sm-card/75"
                        >
                            Lokasi acara
                        </label>
                        <input
                            v-model="form.location"
                            type="text"
                            maxlength="100"
                            placeholder="Ketik kota atau wilayah"
                            class="mt-1 h-9 w-full rounded-lg border border-gray-200 bg-white px-2.5 text-xs text-sm-navy"
                        />
                    </div>
                    <div>
                        <label
                            class="block text-[11px] font-medium text-sm-card/75"
                        >
                            Tanggal mulai (dari)
                        </label>
                        <input
                            v-model="form.date_from"
                            type="date"
                            class="mt-1 h-9 w-full rounded-lg border border-gray-200 bg-white px-2.5 text-xs text-sm-navy"
                        />
                    </div>
                    <div>
                        <label
                            class="block text-[11px] font-medium text-sm-card/75"
                        >
                            Tanggal mulai (sampai)
                        </label>
                        <input
                            v-model="form.date_to"
                            type="date"
                            class="mt-1 h-9 w-full rounded-lg border border-gray-200 bg-white px-2.5 text-xs text-sm-navy"
                        />
                    </div>
                </template>

                <div>
                    <label
                        class="block text-[11px] font-medium text-sm-card/75"
                    >
                        Target audiens
                    </label>
                    <input
                        v-model="form.audience"
                        type="text"
                        maxlength="100"
                        placeholder="Ketik segmen audiens"
                        class="mt-1 h-9 w-full rounded-lg border border-gray-200 bg-white px-2.5 text-xs text-sm-navy"
                    />
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
                <div class="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        class="inline-flex h-8 items-center gap-1.5 rounded-lg bg-sm-navy px-3 text-xs font-semibold text-white hover:bg-sm-card"
                        @click="applyFilters"
                    >
                        <Filter class="size-3.5" />
                        Terapkan Filter
                    </button>
                    <button
                        v-if="hasActiveFilter || activeSavedFilterId"
                        type="button"
                        class="inline-flex h-8 items-center gap-1 rounded-lg border border-gray-200 bg-white px-3 text-xs font-semibold text-sm-card/75 hover:bg-gray-50"
                        @click="resetFilters"
                    >
                        <RotateCcw class="size-3.5" />
                        Reset
                    </button>
                </div>

                <div class="flex w-full items-center gap-2 sm:w-auto">
                    <input
                        v-model="presetName"
                        type="text"
                        maxlength="80"
                        placeholder="Nama preset filter..."
                        class="h-8 min-w-0 flex-1 rounded-lg border border-gray-200 bg-white px-2.5 text-xs text-sm-navy sm:w-44 sm:flex-none"
                    />
                    <button
                        type="button"
                        :disabled="saving"
                        class="inline-flex h-8 shrink-0 items-center gap-1 rounded-lg border border-sm-red/30 bg-red-50 px-3 text-xs font-semibold text-sm-red hover:bg-red-100 disabled:opacity-60"
                        @click="savePreset"
                    >
                        <Save class="size-3.5" />
                        Simpan Filter
                    </button>
                </div>
            </div>

            <p v-if="saveError" class="text-[11px] font-medium text-sm-red">
                {{ saveError }}
            </p>
        </div>
    </section>
</template>
