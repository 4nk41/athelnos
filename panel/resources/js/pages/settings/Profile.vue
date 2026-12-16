<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Head } from '@inertiajs/vue3';
import ProfileSettings from '@/components/settings/ProfileSettings.vue';
import type { ProfileSettingsProps } from '@/components/settings/types';
import { edit } from '@/routes/profile';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: trans('Profile settings'),
                href: edit(),
            },
        ],
    },
});

const props = defineProps<ProfileSettingsProps>();
</script>

<template>
    <Head :title="$t('Profile settings')" />

    <h1 class="sr-only">{{ $t('Profile settings') }}</h1>

    <ProfileSettings v-bind="props" />
</template>
