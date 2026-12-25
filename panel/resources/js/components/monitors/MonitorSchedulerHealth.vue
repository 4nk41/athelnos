<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { dayAndTime } from '@/components/monitors/monitors';
import type {
    ProbeHealthState,
    SchedulerHealth,
    SchedulerHealthState,
} from '@/components/monitors/monitors';

const props = defineProps<{
    health: SchedulerHealth;
    now?: number;
}>();

const tones: Record<SchedulerHealthState | ProbeHealthState, string> = {
    healthy: 'text-status-live',
    stale: 'text-status-pending',
    unknown: 'text-fg-tertiary',
    failed: 'text-status-down',
};

const dots: Record<SchedulerHealthState | ProbeHealthState, string> = {
    healthy: 'bg-status-live',
    stale: 'bg-status-pending',
    unknown: 'bg-fg-faint',
    failed: 'bg-status-down',
};

const current = computed(() => props.now ?? Date.now());

const schedulerLabel = computed(() =>
    trans(
        props.health.scheduler === 'healthy'
            ? 'Healthy'
            : props.health.scheduler === 'stale'
              ? 'Stale'
              : 'Unknown',
    ),
);

const probeLabel = computed(() =>
    trans(
        props.health.probe === 'healthy'
            ? 'Healthy'
            : props.health.probe === 'stale'
              ? 'Stale'
              : props.health.probe === 'failed'
                ? 'Failed'
                : 'Unknown',
    ),
);

const schedulerDetail = computed(() =>
    props.health.lastTickAt
        ? trans('Last tick: :time', {
              time: dayAndTime(props.health.lastTickAt, current.value),
          })
        : trans('No tick recorded'),
);

const probeDetail = computed(() => {
    const parts: string[] = [
        props.health.lastSuccessfulRunAt
            ? trans('Last success: :time', {
                  time: dayAndTime(
                      props.health.lastSuccessfulRunAt,
                      current.value,
                  ),
              })
            : trans('No successful sweep yet'),
    ];

    if (props.health.lastStartedAt) {
        parts.push(
            trans('Last started: :time', {
                time: dayAndTime(props.health.lastStartedAt, current.value),
            }),
        );
    }
    if (props.health.lastFailedRunAt) {
        parts.push(
            trans('Last failure: :time', {
                time: dayAndTime(props.health.lastFailedRunAt, current.value),
            }),
        );
    }

    return parts.join(' · ');
});
</script>

<template>
    <div
        class="flex min-w-0 flex-wrap items-center gap-x-4 gap-y-1 rounded-[10px] border-[0.5px] border-edge-tray bg-surface-tray px-3.5 py-2 text-[12px]/4 tracking-[-0.005em] shadow-card"
        role="status"
    >
        <span class="flex min-w-0 flex-wrap items-center gap-x-1.5 gap-y-0.5">
            <span
                class="size-1.5 shrink-0 rounded-full"
                :class="dots[health.scheduler]"
                aria-hidden="true"
            />
            <span class="text-fg-tertiary">{{ trans('Scheduler') }}</span>
            <span class="font-medium" :class="tones[health.scheduler]">{{
                schedulerLabel
            }}</span>
            <span class="text-fg-faint" :title="health.lastTickAt ?? undefined"
                >· {{ schedulerDetail }}</span
            >
        </span>
        <span class="flex min-w-0 flex-wrap items-center gap-x-1.5 gap-y-0.5">
            <span
                class="size-1.5 shrink-0 rounded-full"
                :class="dots[health.probe]"
                aria-hidden="true"
            />
            <span class="text-fg-tertiary">{{
                trans('Scheduled probes')
            }}</span>
            <span class="font-medium" :class="tones[health.probe]">{{
                probeLabel
            }}</span>
            <span class="text-fg-faint">{{ probeDetail }}</span>
        </span>
    </div>
</template>
