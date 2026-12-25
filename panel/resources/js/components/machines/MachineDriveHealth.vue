<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import DashTray from '@/components/dash/DashTray.vue';
import type {
    DriveHealthDrive,
    DriveHealthView,
} from '@/components/machines/machines';

const props = defineProps<{
    health: DriveHealthView | null;
}>();

const overall = computed(() => props.health?.status ?? 'unknown');

const overallLabel = computed(() => statusLabel(overall.value, overall.value));

const overallTone = computed(() => {
    if (overall.value === 'failing' || overall.value === 'error') {
        return 'border-(--ds-red)/40 bg-(--ds-red-bg) text-(--ds-red)';
    }
    if (overall.value === 'permission_denied') {
        return 'border-(--ds-amber-border) bg-(--ds-amber-bg) text-(--ds-amber-strong)';
    }

    return 'border-edge-control bg-surface-well text-fg-secondary';
});

const freshnessLabel = computed(() => {
    switch (props.health?.freshness ?? 'never') {
        case 'current':
            return trans('Current');
        case 'stale':
            return trans('Stale');
        case 'unknown':
            return trans('Unknown');
        default:
            return trans('Never reported');
    }
});

function statusLabel(status: string, health: string): string {
    switch (status) {
        case 'unsupported':
            return trans('Unsupported');
        case 'permission_denied':
            return trans('Permission denied');
        case 'error':
            return trans('Read error');
        case 'failing':
            return trans('Failing');
        case 'supported':
            if (health === 'ok') return trans('Healthy');
            if (health === 'failing') return trans('Failing');
            return trans('Unknown');
        default:
            return trans('Unknown');
    }
}

function tone(drive: { status: string; health?: string }): string {
    if (drive.status === 'supported') {
        if (drive.health === 'failing') {
            return 'border-(--ds-red)/40 bg-(--ds-red-bg) text-(--ds-red)';
        }
        if (drive.health === 'ok') {
            return 'border-edge-control bg-surface-well text-fg-primary';
        }

        return 'border-edge-control text-fg-tertiary';
    }
    if (drive.status === 'permission_denied') {
        return 'border-(--ds-amber-border) bg-(--ds-amber-bg) text-(--ds-amber-strong)';
    }
    if (drive.status === 'unsupported') {
        return 'border-edge-control bg-surface-well text-fg-tertiary';
    }

    return 'border-(--ds-red)/40 bg-(--ds-red-bg) text-(--ds-red)';
}

function errors(drive: DriveHealthDrive): string {
    const parts: string[] = [];
    if (drive.kind === 'nvme') {
        if (drive.mediaErrors !== null) {
            parts.push(
                trans('Media errors :count', {
                    count: String(drive.mediaErrors),
                }),
            );
        }
        if (drive.criticalWarning) {
            parts.push(
                trans('Critical warning :bits', {
                    bits: String(drive.criticalWarning),
                }),
            );
        }
    } else {
        if (drive.reallocatedSectors !== null) {
            parts.push(
                trans('Reallocated :count', {
                    count: String(drive.reallocatedSectors),
                }),
            );
        }
        if (drive.pendingSectors !== null) {
            parts.push(
                trans('Pending :count', {
                    count: String(drive.pendingSectors),
                }),
            );
        }
        if (drive.uncorrectableSectors !== null) {
            parts.push(
                trans('Uncorrectable :count', {
                    count: String(drive.uncorrectableSectors),
                }),
            );
        }
    }

    return parts.join(' · ');
}

function observedLabel(iso: string | null): string {
    if (!iso) return trans('not observed yet');
    const at = new Date(iso);

    return at.toLocaleString([], {
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
        hour12: false,
    });
}
</script>

<template>
    <DashTray
        icon="database-fill"
        :title="$t('Drive health')"
        panel-class="px-[18px] pt-3 pb-3.5"
    >
        <template #meta>
            <span class="flex items-center gap-2 text-fg-tertiary">
                <span>{{ freshnessLabel }}</span>
                <span v-if="health?.observedAt"
                    >· {{ observedLabel(health.observedAt) }}</span
                >
            </span>
        </template>
        <template #actions>
            <span
                class="inline-flex items-center rounded-[6px] border-[0.5px] px-[7px] py-[2px] font-ui-mono text-[10.5px]/3.5 tracking-[0.04em] uppercase"
                :class="overallTone"
            >
                {{ overallLabel }}
            </span>
        </template>

        <div v-if="health?.drives.length" class="flex flex-col">
            <div
                v-for="drive in health.drives"
                :key="drive.name"
                class="flex flex-wrap items-center gap-x-3 gap-y-1 border-b-[0.5px] border-edge-row py-2 first:pt-0 last:border-b-0 last:pb-0"
            >
                <span class="flex min-w-0 flex-1 flex-col">
                    <span class="flex items-center gap-1.5">
                        <span
                            class="truncate font-ui-mono text-[12px]/4 text-fg-primary"
                            >{{ drive.name }}</span
                        >
                        <span
                            class="shrink-0 rounded-[4px] border-[0.5px] border-edge-row px-1 font-ui-mono text-[10px]/3 text-fg-tertiary uppercase"
                            >{{ drive.kind }}</span
                        >
                    </span>
                    <span
                        v-if="drive.model || drive.serial"
                        class="truncate text-[11.5px]/4 text-fg-tertiary"
                    >
                        {{
                            [drive.model, drive.serial]
                                .filter(Boolean)
                                .join(' · ')
                        }}
                    </span>
                </span>
                <span
                    class="flex shrink-0 items-center gap-1.5 font-ui-mono text-[11px]/4 text-fg-secondary tabular-nums"
                >
                    <span>{{
                        drive.temperatureC === null
                            ? '–'
                            : `${drive.temperatureC}°C`
                    }}</span>
                    <span v-if="errors(drive)" class="text-fg-tertiary">{{
                        errors(drive)
                    }}</span>
                </span>
                <span
                    class="inline-flex shrink-0 items-center rounded-[6px] border-[0.5px] px-[7px] py-[2px] font-ui-mono text-[10.5px]/3.5 tracking-[0.04em] uppercase"
                    :class="tone(drive)"
                    :title="drive.detail ?? undefined"
                >
                    {{
                        drive.status === 'supported'
                            ? statusLabel('supported', drive.health)
                            : statusLabel(drive.status, drive.health)
                    }}
                </span>
                <span
                    v-if="drive.status !== 'supported' && drive.detail"
                    class="w-full truncate text-[11.5px]/4 text-fg-tertiary"
                >
                    {{ drive.detail }}
                </span>
            </div>
        </div>
        <p v-else class="text-[12px]/4 text-fg-muted">
            {{
                health?.freshness === 'unknown' || !health
                    ? $t(
                          'Drive health hasn’t been reported by this daemon yet.',
                      )
                    : $t('No physical drives were reported.')
            }}
        </p>
    </DashTray>
</template>
