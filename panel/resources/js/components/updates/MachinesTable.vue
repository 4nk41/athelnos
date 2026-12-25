<script setup lang="ts">
import { Lock, RotateCw } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import SpinnerArc from '@/components/summary/SpinnerArc.vue';
import {
    freshnessLabel,
    freshnessReasonLabel,
    machineOnline,
    shortAgo,
} from './updates';
import type { UpdatesMachine } from './updates';

const { machines, checking } = defineProps<{
    machines: UpdatesMachine[];
    checking: number[];
}>();

defineEmits<{ open: [machine: UpdatesMachine] }>();

function isCurrent(machine: UpdatesMachine): boolean {
    return machine.freshness.state === 'current';
}

function updateCount(count: number): string {
    return count === 1
        ? trans('1 update')
        : trans(':count updates', { count: String(count) });
}
</script>

<template>
    <DashTable>
        <template #head>
            <DashTh icon="machines-fill" :width="250" first>{{
                $t('Machine')
            }}</DashTh>
            <DashTh icon="layers-fill" :width="200">{{ $t('System') }}</DashTh>
            <DashTh icon="update-fill" :width="160">{{ $t('Updates') }}</DashTh>
            <DashTh icon="monitors-fill" :width="140">{{
                $t('Security')
            }}</DashTh>
            <DashTh icon="lock-fill" :width="120">{{ $t('Held') }}</DashTh>
            <DashTh icon="activity-fill" fill class="border-r-0!">{{
                $t('Status')
            }}</DashTh>
        </template>
        <DashTr
            v-for="machine in machines"
            :key="machine.id"
            clickable
            @click="$emit('open', machine)"
        >
            <DashTd first>
                <BrandLogo :name="machine.provider" />
                <span
                    class="truncate font-medium tracking-[-0.01em] text-fg-primary"
                    >{{ machine.name }}</span
                >
                <span
                    v-if="machine.ip"
                    class="truncate font-ui-mono text-[11.5px]/4 text-fg-faint"
                    >{{ machine.ip }}</span
                >
            </DashTd>
            <DashTd>
                <span class="truncate">{{ machine.os ?? '–' }}</span>
            </DashTd>
            <DashTd>
                <template v-if="isCurrent(machine)">
                    <span v-if="machine.updates === 0" class="text-fg-muted">{{
                        $t('Up to date')
                    }}</span>
                    <span
                        v-else
                        class="font-medium tracking-[-0.01em] tabular-nums"
                        >{{ updateCount(machine.updates) }}</span
                    >
                </template>
                <template v-else-if="machine.freshness.state === 'never'">
                    <span class="text-fg-faint">{{
                        $t('Not checked yet')
                    }}</span>
                </template>
                <template v-else>
                    <span class="block text-fg-tertiary">{{
                        freshnessLabel(machine.freshness.state)
                    }}</span>
                    <span
                        v-if="machine.checkedAt"
                        class="block text-[11.5px]/4 text-fg-faint"
                        >{{ $t('last list') }}:
                        {{ updateCount(machine.updates) }}</span
                    >
                </template>
            </DashTd>
            <DashTd>
                <span
                    v-if="isCurrent(machine) && machine.security"
                    class="flex items-center gap-2 font-medium text-fg-primary tabular-nums"
                >
                    <span
                        class="size-1.5 rounded-full bg-status-down"
                        aria-hidden="true"
                    />
                    {{ machine.security }}
                </span>
                <span
                    v-else-if="
                        machine.freshness.state !== 'never' && machine.security
                    "
                    class="flex items-center gap-1.5 text-fg-muted tabular-nums"
                    :title="$t('From the last check, not current')"
                >
                    {{ machine.security }}
                    <span class="text-[11px] text-fg-faint">{{
                        $t('last')
                    }}</span>
                </span>
                <span v-else class="font-medium text-fg-faint">–</span>
            </DashTd>
            <DashTd>
                <span
                    v-if="machine.held.length"
                    class="flex items-center gap-1.5 text-fg-tertiary"
                    :title="machine.held.join(', ')"
                >
                    <Lock
                        class="size-3"
                        :stroke-width="2.2"
                        aria-hidden="true"
                    />
                    {{ machine.held.length }}
                </span>
                <span v-else class="font-medium text-fg-faint">–</span>
            </DashTd>
            <DashTd class="border-r-0!">
                <template v-if="checking.includes(machine.id)">
                    <SpinnerArc />
                    <span class="text-fg-tertiary">{{ $t('Checking…') }}</span>
                </template>
                <template v-else-if="!isCurrent(machine)">
                    <span
                        class="size-1.5 shrink-0 rounded-full"
                        :class="
                            machine.freshness.state === 'never'
                                ? 'bg-fg-muted'
                                : 'bg-(--ds-amber)'
                        "
                        aria-hidden="true"
                    />
                    <span
                        class="font-medium"
                        :class="
                            machine.freshness.state === 'never'
                                ? 'text-fg-tertiary'
                                : 'text-status-pending'
                        "
                        >{{ freshnessLabel(machine.freshness.state) }}</span
                    >
                    <span
                        v-if="freshnessReasonLabel(machine.freshness)"
                        class="truncate text-[12px]/4 text-fg-muted"
                        >{{ freshnessReasonLabel(machine.freshness) }}</span
                    >
                </template>
                <template v-else-if="machine.rebootRequired">
                    <RotateCw
                        class="size-[13px] text-status-pending"
                        :stroke-width="2.2"
                        aria-hidden="true"
                    />
                    <span class="font-medium text-status-pending">{{
                        $t('Restart needed')
                    }}</span>
                </template>
                <template v-else-if="machine.staleServices">
                    <RotateCw
                        class="size-[13px] text-status-pending"
                        :stroke-width="2.2"
                        aria-hidden="true"
                    />
                    <span class="font-medium text-status-pending">{{
                        machine.staleServices === 1
                            ? $t('1 service to restart')
                            : $t(':count services to restart', {
                                  count: String(machine.staleServices),
                              })
                    }}</span>
                </template>
                <template v-else>
                    <span
                        class="size-1.5 shrink-0 rounded-full"
                        :class="
                            machineOnline(machine)
                                ? 'bg-status-live'
                                : 'bg-fg-muted'
                        "
                        aria-hidden="true"
                    />
                    <span class="text-fg-tertiary">{{
                        machineOnline(machine) ? $t('Online') : $t('Offline')
                    }}</span>
                </template>
                <span
                    v-if="machine.checkedAt"
                    class="ml-auto text-[12px]/4 text-fg-muted"
                    :title="new Date(machine.checkedAt).toLocaleString()"
                    >{{
                        isCurrent(machine)
                            ? $t('checked :when', {
                                  when: shortAgo(machine.checkedAt),
                              })
                            : $t('last check :when', {
                                  when: shortAgo(machine.checkedAt),
                              })
                    }}</span
                >
            </DashTd>
        </DashTr>
    </DashTable>
</template>
