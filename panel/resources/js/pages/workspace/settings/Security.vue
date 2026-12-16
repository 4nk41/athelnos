<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { onMounted } from 'vue';
import SecuritySettings from '@/components/settings/SecuritySettings.vue';
import type { SecuritySettingsProps } from '@/components/settings/types';
import { onWorkspace } from '@/lib/workspaceRoute';
import settings from '@/routes/workspace/settings';

const props = defineProps<
    SecuritySettingsProps & { workspace?: { slug: string } | null }
>();

const page = usePage<{ workspace?: { slug: string } | null }>();

// Old links pointed at the workspace policy anchors on this page before the
// workspace policies moved to their own page. Keep those deep links working.
const legacyWorkspaceSections = [
    'workspace-security',
    'verified-domains',
    'google-sign-in',
    'single-sign-on',
];

onMounted(() => {
    const hash = window.location.hash.replace(/^#/, '');
    const workspace = page.props.workspace ?? props.workspace;

    if (workspace && legacyWorkspaceSections.includes(hash)) {
        router.visit(
            onWorkspace(settings.workspaceSecurity(workspace.slug)).url +
                '#' +
                hash,
            { replace: true },
        );
    }
});
</script>

<template>
    <Head :title="$t('Security')" />

    <SecuritySettings v-bind="props" />
</template>
