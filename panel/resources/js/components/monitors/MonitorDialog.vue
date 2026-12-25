<script setup lang="ts">
import { useSelfHosted } from '@/composables/useSelfHosted';
import { useForm } from '@inertiajs/vue3';
import { ChevronRight } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { every, intervals } from '@/components/monitors/monitors';
import { workspacePath } from '@/lib/workspaceRoute';
import type {
    DnsRecordType,
    MachineOption,
    Monitor,
    MonitorType,
} from '@/components/monitors/monitors';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { SelectMenu } from '@/components/ui/select';
import type { SelectMenuOption } from '@/components/ui/select';
import AppButton from '@/components/workspace/AppButton.vue';
import SubmitButton from '@/components/workspace/SubmitButton.vue';
import ToggleSwitch from '@/components/workspace/ToggleSwitch.vue';

const selfHosted = useSelfHosted();
const props = defineProps<{
    monitor?: Monitor | null;
    machines: MachineOption[];
    minInterval: number;
}>();

const open = defineModel<boolean>('open', { default: false });

const form = useForm({
    name: '',
    type: 'http' as MonitorType,
    url: '',
    host: '',
    port: undefined as number | undefined,
    interval: 60,
    cadence: 300,
    grace: 60,
    timeout: 10,
    expected_status: undefined as number | undefined,
    keyword: '',
    expected_header_name: '',
    expected_header_value: '',
    follow_redirects: false,
    expected_redirect_location: '',
    expected_final_url: '',
    expected_final_origin: '',
    dns_record_type: 'A' as DnsRecordType,
    expected_dns_value: '',
    machine_id: null as number | null,
    alerts: true,
});

const dnsRecordTypes = (
    ['A', 'AAAA', 'CNAME', 'MX', 'TXT'] as DnsRecordType[]
).map((value) => ({ value, label: value }));

const more = ref(false);
const nameTouched = ref(false);

watch(open, (isOpen) => {
    if (!isOpen) return;

    const m = props.monitor;
    form.clearErrors();
    form.defaults({
        name: m?.name ?? '',
        type: m?.type ?? 'http',
        url: m?.url ?? '',
        host: m?.host ?? '',
        port: m?.port ?? undefined,
        interval: m?.interval ?? Math.max(60, props.minInterval),
        cadence: m?.cadence ?? 300,
        grace: m?.grace ?? 60,
        timeout: m?.timeout ?? 10,
        expected_status: m?.expectedStatus ?? undefined,
        keyword: m?.keyword ?? '',
        expected_header_name: m?.expectedHeaderName ?? '',
        expected_header_value: m?.expectedHeaderValue ?? '',
        follow_redirects: m?.followRedirects ?? false,
        expected_redirect_location: m?.expectedRedirectLocation ?? '',
        expected_final_url: m?.expectedFinalUrl ?? '',
        expected_final_origin: m?.expectedFinalOrigin ?? '',
        dns_record_type: m?.dnsRecordType ?? 'A',
        expected_dns_value: m?.expectedDnsValue ?? '',
        machine_id: m?.machineId ?? null,
        alerts: m?.alerts ?? true,
    });
    form.reset();
    nameTouched.value = !!m;
    more.value = !!(
        m &&
        (m.expectedStatus ||
            m.keyword ||
            m.machineId ||
            m.expectedHeaderName ||
            m.followRedirects ||
            m.expectedRedirectLocation ||
            m.expectedFinalUrl ||
            m.expectedFinalOrigin)
    );
});

function suggestName(): void {
    if (nameTouched.value) return;

    if (form.type === 'heartbeat') {
        form.name = 'Heartbeat';

        return;
    }
    if (form.type === 'dns') {
        form.name = form.host ? form.host.replace(/^www\./, '') : '';

        return;
    }
    if (form.type === 'tcp') {
        form.name = form.host && form.port ? `${form.host}:${form.port}` : '';

        return;
    }
    try {
        form.name = new URL(form.url).hostname.replace(/^www\./, '');
    } catch {
        form.name = '';
    }
}

watch(() => [form.url, form.host, form.port, form.type], suggestName);

const expectExact = computed({
    get: () => form.expected_status !== undefined,
    set: (on: boolean) => (form.expected_status = on ? 200 : undefined),
});

function pickMachine(machine: MachineOption): void {
    form.machine_id = machine.id;
    if (form.type === 'tcp' && machine.ip && !form.host) form.host = machine.ip;
}

const machineOptions = computed<SelectMenuOption<number | null>[]>(() => [
    { value: null, label: trans('No machine') },
    ...props.machines.map((machine) => ({
        value: machine.id,
        label: machine.name,
    })),
]);

function chooseMachine(id: number | null): void {
    const machine = props.machines.find((m) => m.id === id);
    if (machine) pickMachine(machine);
    else form.machine_id = null;
}

function submit(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };

    if (props.monitor) {
        form.put(workspacePath(`/monitors/${props.monitor.id}`), options);
    } else {
        form.post(workspacePath('/monitors'), options);
    }
}

const labelClass = 'text-[13px]/5 font-medium text-(--ds-text-muted)';
const focusRing =
    'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)';
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal max-h-[90dvh] gap-0 overflow-y-auto p-0 font-ui text-foreground sm:max-w-lg"
        >
            <form class="flex flex-col" @submit.prevent="submit">
                <div class="flex flex-col gap-1 px-5 pt-5">
                    <DialogTitle class="text-base/6 font-semibold">
                        {{ monitor ? $t('Edit monitor') : $t('New monitor') }}
                    </DialogTitle>
                    <DialogDescription
                        class="text-[13px]/5 text-(--ds-text-muted)"
                    >
                        {{
                            ' ' +
                            $t(
                                'Checked from AthelnOS outside your machines, or received as an authenticated heartbeat from your service. ',
                            ) +
                            ' '
                        }}
                    </DialogDescription>
                </div>

                <div class="flex flex-col gap-4 p-5">
                    <div
                        class="ds-segments self-start"
                        role="group"
                        :aria-label="$t('What to check')"
                    >
                        <button
                            type="button"
                            class="cursor-pointer"
                            :class="focusRing"
                            :aria-pressed="form.type === 'http'"
                            @click="form.type = 'http'"
                        >
                            {{ ' ' + $t('Website or API') + ' ' }}
                        </button>
                        <button
                            type="button"
                            class="cursor-pointer"
                            :class="focusRing"
                            :aria-pressed="form.type === 'tcp'"
                            @click="form.type = 'tcp'"
                        >
                            {{ ' ' + $t('Port') + ' ' }}
                        </button>
                        <button
                            type="button"
                            class="cursor-pointer"
                            :class="focusRing"
                            :aria-pressed="form.type === 'dns'"
                            @click="form.type = 'dns'"
                        >
                            {{ ' ' + $t('DNS record') + ' ' }}
                        </button>
                        <button
                            type="button"
                            class="cursor-pointer"
                            :class="focusRing"
                            :aria-pressed="form.type === 'heartbeat'"
                            @click="form.type = 'heartbeat'"
                        >
                            {{ ' ' + $t('Heartbeat') + ' ' }}
                        </button>
                    </div>

                    <div
                        v-if="form.type === 'http'"
                        class="flex flex-col gap-1.5"
                    >
                        <label for="monitor-url" :class="labelClass">{{
                            $t('URL')
                        }}</label>
                        <Input
                            id="monitor-url"
                            v-model="form.url"
                            type="url"
                            inputmode="url"
                            :placeholder="$t('https://shop.example.com/health')"
                            autocomplete="off"
                            spellcheck="false"
                            class="font-ui-mono text-[13px]"
                            required
                        />
                        <InputError :message="form.errors.url" />
                    </div>

                    <div
                        v-else-if="form.type === 'tcp'"
                        class="grid grid-cols-[minmax(0,1fr)_7rem] gap-3"
                    >
                        <div class="flex flex-col gap-1.5">
                            <label for="monitor-host" :class="labelClass">
                                {{ ' ' + $t('Host') + ' ' }}
                            </label>
                            <Input
                                id="monitor-host"
                                v-model="form.host"
                                :placeholder="$t('db.example.com')"
                                autocomplete="off"
                                spellcheck="false"
                                class="font-ui-mono text-[13px]"
                                required
                            />
                        </div>
                        <div class="flex flex-col gap-1.5">
                            <label for="monitor-port" :class="labelClass">
                                {{ ' ' + $t('Port') + ' ' }}
                            </label>
                            <Input
                                id="monitor-port"
                                v-model.number="form.port"
                                type="number"
                                min="1"
                                max="65535"
                                placeholder="5432"
                                class="font-ui-mono text-[13px]"
                                required
                            />
                        </div>
                        <InputError
                            class="col-span-2"
                            :message="form.errors.host ?? form.errors.port"
                        />
                    </div>

                    <div
                        v-else-if="form.type === 'dns'"
                        class="flex flex-col gap-3"
                    >
                        <div class="grid grid-cols-[minmax(0,1fr)_7rem] gap-3">
                            <div class="flex flex-col gap-1.5">
                                <label
                                    for="monitor-dns-host"
                                    :class="labelClass"
                                >
                                    {{ ' ' + $t('Hostname') + ' ' }}
                                </label>
                                <Input
                                    id="monitor-dns-host"
                                    v-model="form.host"
                                    :placeholder="$t('example.com')"
                                    autocomplete="off"
                                    spellcheck="false"
                                    class="font-ui-mono text-[13px]"
                                    required
                                />
                            </div>
                            <div class="flex flex-col gap-1.5">
                                <label
                                    for="monitor-dns-type"
                                    :class="labelClass"
                                >
                                    {{ ' ' + $t('Record') + ' ' }}
                                </label>
                                <SelectMenu
                                    id="monitor-dns-type"
                                    v-model="form.dns_record_type"
                                    :options="dnsRecordTypes"
                                    class="ds-raised-button h-8 text-[13px]"
                                />
                            </div>
                        </div>
                        <div class="flex flex-col gap-1.5">
                            <label for="monitor-dns-value" :class="labelClass">
                                {{
                                    ' ' + $t('Expected value (optional)') + ' '
                                }}
                            </label>
                            <Input
                                id="monitor-dns-value"
                                v-model="form.expected_dns_value"
                                maxlength="500"
                                placeholder="mail.example.com"
                                autocomplete="off"
                                spellcheck="false"
                                class="font-ui-mono text-[13px]"
                            />
                            <span class="text-xs/4 text-(--ds-text-muted)">
                                {{
                                    ' ' +
                                    $t(
                                        'At least one record must match this value when set.',
                                    ) +
                                    ' '
                                }}
                            </span>
                        </div>
                        <InputError
                            :message="
                                form.errors.host ??
                                form.errors.dns_record_type ??
                                form.errors.expected_dns_value
                            "
                        />
                    </div>

                    <div
                        v-else
                        class="flex flex-col gap-3 rounded-[10px] border border-(--ds-border) px-4 py-3"
                    >
                        <div class="grid grid-cols-2 gap-3">
                            <div class="flex flex-col gap-1.5">
                                <label
                                    for="monitor-cadence"
                                    :class="labelClass"
                                >
                                    {{
                                        ' ' +
                                        $t('Expected every (seconds)') +
                                        ' '
                                    }}
                                </label>
                                <Input
                                    id="monitor-cadence"
                                    v-model.number="form.cadence"
                                    type="number"
                                    min="30"
                                    max="86400"
                                    class="font-ui-mono text-[13px]"
                                    required
                                />
                            </div>
                            <div class="flex flex-col gap-1.5">
                                <label for="monitor-grace" :class="labelClass">
                                    {{ ' ' + $t('Grace (seconds)') + ' ' }}
                                </label>
                                <Input
                                    id="monitor-grace"
                                    v-model.number="form.grace"
                                    type="number"
                                    min="0"
                                    max="86400"
                                    class="font-ui-mono text-[13px]"
                                    required
                                />
                            </div>
                        </div>
                        <span class="text-xs/4 text-(--ds-text-muted)">
                            {{
                                ' ' +
                                $t(
                                    'A missing heartbeat alerts after cadence plus grace. If the panel itself is down, no missing-heartbeat alert can fire; use an independent observer for that.',
                                ) +
                                ' '
                            }}
                        </span>
                        <InputError
                            :message="form.errors.cadence ?? form.errors.grace"
                        />
                    </div>

                    <div class="flex flex-col gap-1.5">
                        <label for="monitor-name" :class="labelClass">
                            {{ ' ' + $t('Name') + ' ' }}
                        </label>
                        <Input
                            id="monitor-name"
                            v-model="form.name"
                            maxlength="80"
                            :placeholder="$t('Shop')"
                            autocomplete="off"
                            required
                            @input="nameTouched = true"
                        />
                        <InputError :message="form.errors.name" />
                    </div>

                    <div
                        v-if="form.type !== 'heartbeat'"
                        class="flex flex-col gap-1.5"
                    >
                        <span :class="labelClass">{{ $t('Check every') }}</span>
                        <div class="max-w-full overflow-x-auto">
                            <div
                                class="ds-segments"
                                role="group"
                                :aria-label="$t('Check every')"
                            >
                                <button
                                    v-for="seconds in intervals"
                                    :key="seconds"
                                    type="button"
                                    class="cursor-pointer disabled:cursor-not-allowed disabled:opacity-40"
                                    :class="focusRing"
                                    :aria-pressed="form.interval === seconds"
                                    :disabled="seconds < minInterval"
                                    :title="
                                        seconds < minInterval
                                            ? selfHosted
                                                ? $t('Not on this install')
                                                : $t('Not on your plan')
                                            : undefined
                                    "
                                    @click="form.interval = seconds"
                                >
                                    {{ every(seconds) }}
                                </button>
                            </div>
                        </div>
                        <InputError :message="form.errors.interval" />
                    </div>

                    <button
                        type="button"
                        class="flex cursor-pointer items-center gap-1 self-start text-[13px]/5 font-medium text-(--ds-text-secondary) hover:text-(--ds-text)"
                        :class="focusRing"
                        :aria-expanded="more"
                        @click="more = !more"
                    >
                        <ChevronRight
                            class="size-3.5 transition-transform"
                            :class="{ 'rotate-90': more }"
                        />
                        {{ $t('More options') + ' ' }}
                    </button>

                    <div
                        v-if="more"
                        class="flex flex-col divide-y divide-(--ds-divider) rounded-[10px] border border-(--ds-border)"
                    >
                        <template v-if="form.type === 'http'">
                            <div class="flex flex-col gap-2 px-4 py-3">
                                <div
                                    class="flex items-center justify-between gap-4"
                                >
                                    <span class="flex flex-col">
                                        <span class="text-[13px]/5 font-medium">
                                            {{
                                                ' ' +
                                                $t('Exact status code') +
                                                ' '
                                            }}
                                        </span>
                                        <span
                                            class="text-xs/4 text-(--ds-text-muted)"
                                        >
                                            {{
                                                ' ' +
                                                $t(
                                                    'Otherwise any 2xx or 3xx is up.',
                                                ) +
                                                ' '
                                            }}
                                        </span>
                                    </span>
                                    <ToggleSwitch
                                        v-model="expectExact"
                                        :label="
                                            $t('Expect an exact status code')
                                        "
                                    />
                                </div>
                                <Input
                                    v-if="expectExact"
                                    v-model.number="form.expected_status"
                                    type="number"
                                    min="100"
                                    max="599"
                                    :aria-label="$t('Status code')"
                                    class="w-28 font-ui-mono text-[13px]"
                                />
                                <InputError
                                    :message="form.errors.expected_status"
                                />
                            </div>
                            <div class="flex flex-col gap-1.5 px-4 py-3">
                                <label
                                    for="monitor-keyword"
                                    class="text-[13px]/5 font-medium"
                                >
                                    {{ ' ' + $t('Page must contain') + ' ' }}
                                </label>
                                <Input
                                    id="monitor-keyword"
                                    v-model="form.keyword"
                                    maxlength="200"
                                    :placeholder="$t('Add to cart')"
                                    autocomplete="off"
                                />
                                <span class="text-xs/4 text-(--ds-text-muted)">
                                    {{
                                        ' ' +
                                        $t(
                                            'Catches a page that loads but shows an error. Not case-sensitive.',
                                        ) +
                                        ' '
                                    }}
                                </span>
                                <InputError :message="form.errors.keyword" />
                            </div>
                            <div class="flex flex-col gap-1.5 px-4 py-3">
                                <label
                                    for="monitor-header-name"
                                    class="text-[13px]/5 font-medium"
                                >
                                    {{ ' ' + $t('Header must match') + ' ' }}
                                </label>
                                <div class="grid grid-cols-2 gap-2">
                                    <Input
                                        id="monitor-header-name"
                                        v-model="form.expected_header_name"
                                        maxlength="100"
                                        :placeholder="$t('X-Version')"
                                        autocomplete="off"
                                        spellcheck="false"
                                        class="font-ui-mono text-[13px]"
                                        :aria-label="$t('Header name')"
                                    />
                                    <Input
                                        v-model="form.expected_header_value"
                                        maxlength="200"
                                        :placeholder="$t('1.2.3')"
                                        autocomplete="off"
                                        spellcheck="false"
                                        class="font-ui-mono text-[13px]"
                                        :aria-label="$t('Header value')"
                                    />
                                </div>
                                <span class="text-xs/4 text-(--ds-text-muted)">
                                    {{
                                        ' ' +
                                        $t(
                                            'Name is matched without case; value must match exactly.',
                                        ) +
                                        ' '
                                    }}
                                </span>
                                <InputError
                                    :message="
                                        form.errors.expected_header_name ??
                                        form.errors.expected_header_value
                                    "
                                />
                            </div>
                            <div
                                class="flex items-center justify-between gap-4 px-4 py-3"
                            >
                                <span class="flex flex-col">
                                    <span class="text-[13px]/5 font-medium">
                                        {{ ' ' + $t('Follow redirects') + ' ' }}
                                    </span>
                                    <span
                                        class="text-xs/4 text-(--ds-text-muted)"
                                    >
                                        {{
                                            ' ' +
                                            $t(
                                                'At most 3 hops, each checked and pinned to a public address.',
                                            ) +
                                            ' '
                                        }}
                                    </span>
                                </span>
                                <ToggleSwitch
                                    v-model="form.follow_redirects"
                                    :label="$t('Follow redirects')"
                                />
                            </div>
                            <div class="flex flex-col gap-2 px-4 py-3">
                                <label
                                    class="text-[13px]/5 font-medium"
                                    for="monitor-redirect-location"
                                >
                                    {{
                                        ' ' +
                                        $t('Expected redirect Location') +
                                        ' '
                                    }}
                                </label>
                                <Input
                                    id="monitor-redirect-location"
                                    v-model="form.expected_redirect_location"
                                    maxlength="2048"
                                    :placeholder="$t('/new-home')"
                                    autocomplete="off"
                                    spellcheck="false"
                                    class="font-ui-mono text-[13px]"
                                />
                                <InputError
                                    :message="
                                        form.errors.expected_redirect_location
                                    "
                                />
                                <label
                                    class="text-[13px]/5 font-medium"
                                    for="monitor-final-url"
                                >
                                    {{ ' ' + $t('Expected final URL') + ' ' }}
                                </label>
                                <Input
                                    id="monitor-final-url"
                                    v-model="form.expected_final_url"
                                    maxlength="2048"
                                    :placeholder="
                                        $t('https://example.com/new-home')
                                    "
                                    autocomplete="off"
                                    spellcheck="false"
                                    class="font-ui-mono text-[13px]"
                                />
                                <InputError
                                    :message="form.errors.expected_final_url"
                                />
                                <label
                                    class="text-[13px]/5 font-medium"
                                    for="monitor-final-origin"
                                >
                                    {{
                                        ' ' + $t('Expected final origin') + ' '
                                    }}
                                </label>
                                <Input
                                    id="monitor-final-origin"
                                    v-model="form.expected_final_origin"
                                    maxlength="255"
                                    :placeholder="$t('https://example.com')"
                                    autocomplete="off"
                                    spellcheck="false"
                                    class="font-ui-mono text-[13px]"
                                />
                                <InputError
                                    :message="form.errors.expected_final_origin"
                                />
                            </div>
                        </template>

                        <div
                            v-if="form.type !== 'heartbeat'"
                            class="flex items-center justify-between gap-4 px-4 py-3"
                        >
                            <label
                                for="monitor-timeout"
                                class="text-[13px]/5 font-medium"
                            >
                                {{ ' ' + $t('Time out after') + ' ' }}
                            </label>
                            <SelectMenu
                                id="monitor-timeout"
                                v-model="form.timeout"
                                :options="[
                                    { value: 5, label: $t('5 seconds') },
                                    { value: 10, label: $t('10 seconds') },
                                    { value: 15, label: $t('15 seconds') },
                                    { value: 30, label: $t('30 seconds') },
                                ]"
                                class="ds-raised-button h-8 text-[13px]"
                            />
                        </div>

                        <div
                            v-if="machines.length"
                            class="flex items-center justify-between gap-4 px-4 py-3"
                        >
                            <span class="flex flex-col">
                                <label
                                    for="monitor-machine"
                                    class="text-[13px]/5 font-medium"
                                >
                                    {{ ' ' + $t('Runs on') + ' ' }}
                                </label>
                                <span class="text-xs/4 text-(--ds-text-muted)">
                                    {{
                                        ' ' +
                                        $t(
                                            'Lists it on that machine’s status page.',
                                        ) +
                                        ' '
                                    }}
                                </span>
                            </span>
                            <SelectMenu
                                id="monitor-machine"
                                :model-value="form.machine_id"
                                :options="machineOptions"
                                class="ds-raised-button h-8 max-w-44 text-[13px]"
                                @update:model-value="chooseMachine"
                            />
                        </div>

                        <div
                            class="flex items-center justify-between gap-4 px-4 py-3"
                        >
                            <span class="flex flex-col">
                                <span class="text-[13px]/5 font-medium">
                                    {{ ' ' + $t('Alerts') + ' ' }}
                                </span>
                                <span class="text-xs/4 text-(--ds-text-muted)">
                                    {{
                                        $t(
                                            "When it goes down and when it's back.",
                                        )
                                    }}
                                </span>
                            </span>
                            <ToggleSwitch
                                v-model="form.alerts"
                                :label="$t('Send alerts for this monitor')"
                            />
                        </div>
                    </div>
                </div>

                <div
                    class="flex items-center gap-2 border-t border-(--ds-border) px-4 py-3"
                >
                    <span class="grow" />
                    <AppButton size="sm" variant="quiet" @click="open = false">
                        {{ ' ' + $t('Cancel') + ' ' }}
                    </AppButton>
                    <SubmitButton
                        :label="monitor ? $t('Save') : $t('Add monitor')"
                        busy-label="Saving…"
                        :processing="form.processing"
                    />
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
