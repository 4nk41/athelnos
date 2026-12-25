<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import DashTray from '@/components/dash/DashTray.vue';
import type { MountHealthView } from '@/components/machines/machines';

const props = defineProps<{
    health: MountHealthView | null;
}>();

const mounts = computed(() => props.health?.mounts ?? []);

function stateLabel(state: string): string {
    switch (state) {
        case 'ok':
            return trans('Healthy');
        case 'missing':
            return trans('Missing');
        case 'unreachable':
            return trans('Unreachable');
        case 'hung':
            return trans('Hung');
        case 'low-space':
            return trans('Low space');
        case 'inode-low':
            return trans('Low inodes');
        default:
            return trans('Unknown');
    }
}

function tone(state: string): string {
    if (state === 'ok') {
        return 'border-edge-control bg-surface-well text-fg-primary';
    }
    if (state === 'low-space' || state === 'inode-low') {
        return 'border-(--ds-amber-border) bg-(--ds-amber-bg) text-(--ds-amber-strong)';
    }
    if (state === 'unknown') {
        return 'border-edge-control bg-surface-well text-fg-tertiary';
    }

    return 'border-(--ds-red)/40 bg-(--ds-red-bg) text-(--ds-red)';
}

function usage(mount: {
    percent: number | null;
    inodePercent: number | null;
}): string {
    const parts: string[] = [];
    if (mount.percent !== null) parts.push(`${mount.percent}%`);
    if (mount.inodePercent !== null)
        parts.push(
            trans('inodes :percent%', { percent: String(mount.inodePercent) }),
        );
    return parts.join(' · ');
}
</script>

<template>
    <DashTray
        icon="folder-fill"
        :title="$t('Expected mounts')"
        panel-class="px-[18px] pt-3 pb-3.5"
    >
        <template #meta>
            <span class="flex items-center gap-2 text-fg-tertiary">
                <span>{{
                    health?.freshness === 'unknown' || !health
                        ? $t('Not reported yet')
                        : $t('Bounded daemon probe')
                }}</span>
                <span
                    v-if="
                        health?.ageSeconds !== null &&
                        health?.ageSeconds !== undefined
                    "
                    >· {{ health.ageSeconds }}s</span
                >
            </span>
        </template>
        <template #actions>
            <span
                v-if="health"
                class="inline-flex items-center rounded-[6px] border-[0.5px] border-edge-control bg-surface-well px-[7px] py-[2px] font-ui-mono text-[10.5px]/3.5 tracking-[0.04em] text-fg-secondary uppercase"
            >
                {{ health.counts.ok }}/{{ health.counts.total }} {{ $t('ok') }}
            </span>
        </template>

        <div v-if="mounts.length" class="flex flex-col">
            <div
                v-for="mount in mounts"
                :key="mount.id"
                class="flex flex-wrap items-center gap-x-3 gap-y-1 border-b-[0.5px] border-edge-row py-2 first:pt-0 last:border-b-0 last:pb-0"
            >
                <span class="flex min-w-0 flex-1 flex-col">
                    <span
                        class="truncate font-ui-mono text-[12px]/4 text-fg-primary"
                        >{{ mount.mount }}</span
                    >
                    <span class="truncate text-[11.5px]/4 text-fg-tertiary">
                        {{
                            [mount.fsType, mount.source, mount.reason]
                                .filter(Boolean)
                                .join(' · ')
                        }}
                    </span>
                </span>
                <span
                    v-if="usage(mount)"
                    class="shrink-0 font-ui-mono text-[11px]/4 text-fg-secondary tabular-nums"
                >
                    {{ usage(mount) }}
                </span>
                <span
                    class="inline-flex shrink-0 items-center rounded-[6px] border-[0.5px] px-[7px] py-[2px] font-ui-mono text-[10.5px]/3.5 tracking-[0.04em] uppercase"
                    :class="tone(mount.state)"
                >
                    {{ stateLabel(mount.state) }}
                </span>
            </div>
        </div>
        <p v-else class="text-[12px]/4 text-fg-muted">
            {{ $t('No expected mounts are configured for this machine.') }}
        </p>
    </DashTray>
</template>
