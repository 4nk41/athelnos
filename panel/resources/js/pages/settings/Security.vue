<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Head } from '@inertiajs/vue3';
import SecuritySettings from '@/components/settings/SecuritySettings.vue';
import type { SecuritySettingsProps } from '@/components/settings/types';
import { edit } from '@/routes/security';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: trans('Security settings'),
                href: edit(),
            },
        ],
    },
});

const props = defineProps<SecuritySettingsProps>();
</script>

<template>
    <Head :title="$t('Security settings')" />

    <h1 class="sr-only">{{ $t('Security settings') }}</h1>

    <SecuritySettings v-bind="props" />
</template>
