<script setup lang="ts">
/**
 * Hero sapaan dashboard (EO, perusahaan, dan admin).
 *
 * Gradient, radius, dan tipografi disamakan agar perpindahan antar-dashboard
 * terasa konsisten. Konten tambahan bisa diletakkan lewat slot `actions`.
 */
withDefaults(
    defineProps<{
        title: string;
        subtitle?: string;
        description?: string;
    }>(),
    {
        subtitle: '',
        description: '',
    },
);
</script>

<template>
    <section
        class="relative overflow-hidden rounded-2xl bg-gradient-to-r from-sm-red to-[#630E1E] px-5 py-6 text-white shadow-sm sm:px-7 sm:py-7 lg:px-8"
    >
        <div
            class="pointer-events-none absolute -top-20 -right-10 h-64 w-64 rounded-full bg-white/5"
            aria-hidden="true"
        />
        <div
            class="pointer-events-none absolute right-40 -bottom-24 h-56 w-56 rounded-full bg-white/5"
            aria-hidden="true"
        />

        <div class="relative">
            <div
                class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between"
            >
                <div class="min-w-0">
                    <h1
                        class="text-2xl leading-tight font-bold sm:text-3xl lg:text-4xl"
                    >
                        {{ title }}
                    </h1>
                    <p
                        v-if="subtitle"
                        class="mt-2 text-base font-semibold sm:text-lg lg:text-xl"
                    >
                        {{ subtitle }}
                    </p>
                    <p
                        v-if="description"
                        class="mt-3 max-w-xl text-sm leading-relaxed text-white/90"
                    >
                        {{ description }}
                    </p>
                </div>

                <div
                    v-if="$slots.actions"
                    class="flex shrink-0 flex-wrap items-center gap-2"
                >
                    <slot name="actions" />
                </div>
            </div>
        </div>
    </section>
</template>
