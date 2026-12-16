<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import ProfileSettings from '@/components/settings/ProfileSettings.vue';
import type { ProfileSettingsProps } from '@/components/settings/types';

const props = defineProps<ProfileSettingsProps>();
</script>

<template>
    <Head :title="$t('Profile')" />

    <ProfileSettings v-bind="props" />
</template>
