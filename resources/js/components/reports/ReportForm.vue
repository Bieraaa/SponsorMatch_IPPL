<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Flag } from '@lucide/vue';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';

const props = defineProps<{
    action: string;
}>();

const emit = defineEmits<{
    submitted: [];
}>();

const categories = [
    'Dugaan penipuan',
    'Mengingkari kesepakatan yang dibuat melalui platform',
    'Informasi atau dokumen palsu',
    'Penyalahgunaan platform',
    'Perilaku tidak pantas',
    'Lainnya',
];

const showForm = ref(false);
const evidenceInput = ref<HTMLInputElement | null>(null);

const form = useForm<{
    category: string;
    chronology: string;
    evidences: File[];
    confirmed: boolean;
}>({
    category: '',
    chronology: '',
    evidences: [],
    confirmed: false,
});

function toggle(): void {
    showForm.value = !showForm.value;

    if (!showForm.value) {
        form.clearErrors();
    }
}

function onFiles(event: Event): void {
    const input = event.target as HTMLInputElement;
    const files = Array.from(input.files ?? []).slice(0, 5);
    form.evidences = files;
}

function removeFile(index: number): void {
    form.evidences = form.evidences.filter((_, i) => i !== index);

    if (evidenceInput.value) {
        evidenceInput.value.value = '';
    }
}

function submit(): void {
    form.post(props.action, {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            form.reset();
            showForm.value = false;
            emit('submitted');
        },
    });
}
</script>

<template>
    <div class="border-b border-gray-100 px-6 py-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <p class="text-sm font-semibold text-sm-navy">Laporkan akun</p>
                <p class="text-[11px] text-sm-card/60">
                    Laporkan dugaan pelanggaran aturan platform. Admin akan
                    meninjau laporan dan bukti yang dilampirkan.
                </p>
            </div>
            <button
                type="button"
                class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-red-200 bg-red-50 px-3 text-xs font-semibold text-red-700 hover:bg-red-100"
                @click="toggle"
            >
                <Flag class="h-3.5 w-3.5" />
                {{ showForm ? 'Tutup' : 'Laporkan' }}
            </button>
        </div>

        <form v-if="showForm" class="mt-3 space-y-3" @submit.prevent="submit">
            <div>
                <label class="mb-1 block text-xs font-semibold text-sm-navy">
                    Kategori <span class="text-sm-red">*</span>
                </label>
                <select
                    v-model="form.category"
                    class="h-10 w-full rounded-lg border border-gray-300 px-3 text-sm outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                >
                    <option value="">Pilih kategori</option>
                    <option
                        v-for="category in categories"
                        :key="category"
                        :value="category"
                    >
                        {{ category }}
                    </option>
                </select>
                <InputError :message="form.errors.category" />
            </div>

            <div>
                <label class="mb-1 block text-xs font-semibold text-sm-navy">
                    Kronologi <span class="text-sm-red">*</span>
                </label>
                <textarea
                    v-model="form.chronology"
                    rows="5"
                    maxlength="3000"
                    class="w-full resize-y rounded-lg border border-gray-300 px-3 py-2 text-sm outline-none focus:border-sm-red focus:ring-2 focus:ring-sm-red/15"
                    placeholder="Ceritakan kejadian secara berurutan: apa yang terjadi, kapan, dan dampaknya (minimal 30 karakter)."
                ></textarea>
                <div class="mt-1 flex items-center justify-between text-[11px]">
                    <span class="text-sm-card/60">
                        Minimal 30 karakter, maksimal 3000 karakter.
                    </span>
                    <span class="text-sm-card/60">
                        {{ form.chronology.length }}/3000
                    </span>
                </div>
                <InputError :message="form.errors.chronology" />
            </div>

            <div>
                <label class="mb-1 block text-xs font-semibold text-sm-navy">
                    Bukti (opsional)
                </label>
                <input
                    ref="evidenceInput"
                    type="file"
                    accept=".pdf,.jpg,.jpeg,.png"
                    multiple
                    class="block w-full text-xs text-sm-card/70 file:mr-3 file:rounded-lg file:border-0 file:bg-gray-100 file:px-3 file:py-2 file:text-xs file:font-semibold file:text-sm-navy hover:file:bg-gray-200"
                    @change="onFiles"
                />
                <p class="mt-1 text-[11px] text-sm-card/60">
                    Maksimal 5 berkas PDF/JPG/PNG, masing-masing maksimal 5 MB.
                </p>
                <ul
                    v-if="form.evidences.length"
                    class="mt-2 space-y-1 text-xs text-sm-card/80"
                >
                    <li
                        v-for="(file, index) in form.evidences"
                        :key="`${file.name}-${index}`"
                        class="flex items-center justify-between gap-2 rounded bg-gray-50 px-2 py-1"
                    >
                        <span class="truncate">{{ file.name }}</span>
                        <button
                            type="button"
                            class="shrink-0 font-semibold text-red-600 hover:underline"
                            @click="removeFile(index)"
                        >
                            Hapus
                        </button>
                    </li>
                </ul>
                <InputError :message="form.errors.evidences" />
                <InputError
                    v-for="(error, key) in form.errors"
                    v-show="String(key).startsWith('evidences.')"
                    :key="`ev-${key}`"
                    :message="error"
                />
            </div>

            <label class="flex items-start gap-2 text-xs text-sm-card/80">
                <input
                    v-model="form.confirmed"
                    type="checkbox"
                    class="mt-0.5 size-4 rounded border-gray-300 text-sm-red focus:ring-sm-red"
                />
                <span>
                    Saya menyatakan laporan ini benar dan dibuat dengan iktikad
                    baik. Laporan palsu dapat dikenai sanksi.
                </span>
            </label>
            <InputError :message="form.errors.confirmed" />

            <p
                class="rounded-lg bg-amber-50 px-3 py-2 text-[11px] text-amber-800"
            >
                Admin menilai pelanggaran aturan platform. Kami tidak
                memfasilitasi pengembalian dana atau penyelesaian sengketa di
                luar platform.
            </p>

            <button
                type="submit"
                :disabled="form.processing"
                class="inline-flex h-10 items-center justify-center rounded-lg bg-red-600 px-4 text-xs font-semibold text-white hover:bg-red-700 disabled:opacity-60"
            >
                Kirim Laporan
            </button>
        </form>
    </div>
</template>
