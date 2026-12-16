<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import AppearanceSettings from '@/components/settings/AppearanceSettings.vue';
</script>

<template>
    <Head :title="$t('Appearance')" />

    <AppearanceSettings />
</template>
