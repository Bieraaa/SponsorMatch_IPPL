<script setup lang="ts">
const isItem = true;
</script>

<template>
    <!-- Komentar demo yang tidak terlihat pengguna (allowlist) -->
    <div :title="'Demo'" v-bind:label="'Dummy'">
        <span>{{ 'Data uji' }}</span>
        <button
            type="button"
            data-test="fixture-button"
            :aria-label="'Contoh tombol'"
        >
            Kirim
        </button>
        <input
            type="text"
            placeholder="Contoh: 25.000.000"
            :placeholder="isItem ? 'Contoh: 50 unit' : 'Contoh: diskon 10%'"
        />
    </div>
</template>
