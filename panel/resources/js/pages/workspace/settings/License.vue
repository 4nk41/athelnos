<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import AppButton from '@/components/workspace/AppButton.vue';
import SettingsLine from '@/components/workspace/SettingsLine.vue';
import SubmitButton from '@/components/workspace/SubmitButton.vue';
import Tile from '@/components/workspace/Tile.vue';
import { workspacePath } from '@/lib/workspaceRoute';
import { SolarKey as Key } from '@/lib/solarIcons';
import type { Workspace } from '@/types';

type LicenseState = 'free' | 'valid' | 'expired' | 'invalid';

const props = defineProps<{
    workspace: Workspace;
    license: {
        state: LicenseState;
        seats: number;
        installId: string;
        licenseId: string | null;
        customer: string | null;
        expiresAt: number | null;
    };
    quota: {
        used: number;
        reserved: number;
        limit: number;
        canReserve: boolean;
        over: boolean;
    };
}>();

const form = useForm({ token: '' });
const confirmingRemove = ref(false);
const removing = ref(false);

const status = computed(() => {
    switch (props.license.state) {
        case 'valid':
            return {
                label: trans('Valid'),
                tone: 'bg-(--ds-green-bg) text-(--ds-green)',
                hint: trans('This install has a signed license.'),
                detail: trans(
                    'It allows :count managed servers and is checked on every request.',
                    { count: String(props.license.seats) },
                ),
            };
        case 'expired':
            return {
                label: trans('Expired'),
                tone: 'bg-(--ds-amber-bg) text-(--ds-amber)',
                hint: trans('The license has expired.'),
                detail: trans(
                    'Existing machines keep running. Add a current license to allow more than :count.',
                    { count: String(props.license.seats) },
                ),
            };
        case 'invalid':
            return {
                label: trans('Invalid'),
                tone: 'bg-(--ds-red-bg) text-(--ds-red)',
                hint: trans('The saved license cannot be used.'),
                detail: trans(
                    'Existing machines keep running. Replace the key below to use a signed license again.',
                ),
            };
        default:
            return {
                label: trans('Free'),
                tone: 'bg-(--ds-active) text-(--ds-text-muted)',
                hint: trans('No license key is saved on this install.'),
                detail: trans(
                    'It allows :count managed servers. Add a signed license below to raise the total.',
                    { count: String(props.license.seats) },
                ),
            };
    }
});

const expires = computed(() => {
    if (props.license.expiresAt === null) {
        return null;
    }

    return new Date(props.license.expiresAt * 1000)
        .toISOString()
        .replace('T', ' ')
        .replace('.000Z', ' UTC');
});

function submit(): void {
    form.put(workspacePath('/settings/license'), {
        preserveScroll: true,
        onSuccess: () => form.reset('token'),
    });
}

function remove(): void {
    router.delete(workspacePath('/settings/license'), {
        preserveScroll: true,
        onStart: () => (removing.value = true),
        onFinish: () => {
            removing.value = false;
            confirmingRemove.value = false;
        },
    });
}

const code =
    'break-all rounded-md border border-(--ds-border) bg-(--ds-field) px-2.5 py-1.5 font-ui-mono text-[12px]/5 text-(--ds-text-secondary)';
</script>

<template>
    <Head :title="$t('License')" />

    <div class="flex flex-col gap-5">
        <Tile
            :title="$t('License')"
            :description="
                $t('Seats, status and the key saved on this install.')
            "
            :icon="Key"
            :padded="false"
        >
            <template #actions>
                <span
                    class="rounded-full px-2 py-px text-[11.5px]/4 font-medium"
                    :class="status.tone"
                    >{{ status.label }}</span
                >
            </template>

            <div class="ds-tile-rows">
                <SettingsLine :label="$t('Status')" :hint="status.hint">
                    <p class="text-[13px]/5 text-(--ds-text-secondary)">
                        {{ status.detail }}
                    </p>
                    <div
                        v-if="quota.over"
                        role="alert"
                        class="mt-1 rounded-[9px] border border-(--ds-amber-border) bg-(--ds-amber-bg) px-3.5 py-2.5 text-[12.5px]/5 text-(--ds-amber-strong)"
                    >
                        <p class="font-medium">
                            {{ $t('This install is over its machine quota.') }}
                        </p>
                        <p>
                            {{
                                $t(
                                    'Existing machines keep running. Remove machines, or add a license with more seats below.',
                                )
                            }}
                        </p>
                    </div>
                </SettingsLine>

                <SettingsLine
                    :label="$t('Machines')"
                    :hint="$t('Managed servers on this install.')"
                >
                    <div class="flex items-baseline gap-2">
                        <span
                            class="text-[24px]/8 tracking-[-0.02em] text-(--ds-text)"
                            >{{ quota.used }}</span
                        >
                        <span class="text-[13px]/5 text-(--ds-text-muted)">{{
                            $t('of :limit', { limit: String(quota.limit) })
                        }}</span>
                    </div>
                    <p
                        v-if="quota.reserved > 0"
                        class="text-[12.5px]/4 text-(--ds-text-muted)"
                    >
                        {{
                            $t(':count reserved for pending connections.', {
                                count: String(quota.reserved),
                            })
                        }}
                    </p>
                    <p
                        v-if="!quota.canReserve"
                        class="text-[12.5px]/4 text-(--ds-amber)"
                    >
                        {{
                            $t(
                                'New machines need a free seat or a license with more seats.',
                            )
                        }}
                    </p>
                </SettingsLine>

                <SettingsLine
                    :label="$t('Install UUID')"
                    :hint="$t('Use this when you ask for a license.')"
                >
                    <code :class="code">{{ license.installId }}</code>
                </SettingsLine>

                <SettingsLine v-if="license.customer" :label="$t('Customer')">
                    <p class="text-[13px]/5 text-(--ds-text-secondary)">
                        {{ license.customer }}
                    </p>
                </SettingsLine>

                <SettingsLine
                    v-if="license.licenseId"
                    :label="$t('License ID')"
                >
                    <code :class="code">{{ license.licenseId }}</code>
                </SettingsLine>

                <SettingsLine
                    :label="$t('Expires')"
                    :hint="
                        expires
                            ? $t(
                                  'The allowance returns to two servers at this time.',
                              )
                            : $t('This license has no expiry date.')
                    "
                >
                    <p class="text-[13px]/5 text-(--ds-text-secondary)">
                        {{ expires ?? $t('No expiry') }}
                    </p>
                </SettingsLine>
            </div>
        </Tile>

        <Tile
            :title="
                license.state === 'free'
                    ? $t('Add a license')
                    : $t('Replace license')
            "
            :description="
                $t(
                    'Paste a signed AthelnOS license. It is checked on this install and is not sent anywhere.',
                )
            "
            :icon="Key"
            :padded="false"
        >
            <form @submit.prevent="submit">
                <div class="ds-tile-rows">
                    <SettingsLine
                        :label="$t('License key')"
                        :hint="
                            $t(
                                'The key starts with ATHELNOS1. It is verified locally and stored encrypted.',
                            )
                        "
                        input-id="license-token"
                    >
                        <textarea
                            id="license-token"
                            v-model="form.token"
                            rows="3"
                            maxlength="4096"
                            spellcheck="false"
                            autocomplete="off"
                            class="min-h-[84px] w-full rounded-[7px] border-[0.5px] border-edge-field bg-surface-field px-2.5 py-1.5 font-ui-mono text-[12px]/[18px] text-fg-primary shadow-field outline-none placeholder:text-fg-faint focus:border-[rgba(51,97,255,0.7)]"
                            :placeholder="$t('Paste the signed license key')"
                        />
                        <InputError :message="form.errors.token" />
                    </SettingsLine>
                </div>

                <div class="ds-tile-divider" />

                <div
                    class="flex flex-wrap items-center justify-between gap-2 px-4 py-3"
                >
                    <AppButton
                        v-if="license.state !== 'free'"
                        type="button"
                        variant="danger"
                        size="sm"
                        @click="confirmingRemove = true"
                    >
                        {{ $t('Remove license') }}
                    </AppButton>
                    <span v-else />
                    <SubmitButton
                        :label="
                            license.state === 'free'
                                ? $t('Add license')
                                : $t('Replace license')
                        "
                        :processing="form.processing"
                        :disabled="!form.token.trim()"
                    />
                </div>
            </form>
        </Tile>
    </div>

    <Dialog v-model:open="confirmingRemove">
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-md"
        >
            <div class="flex flex-col gap-1 p-5">
                <DialogTitle class="text-base/6 font-semibold">
                    {{ $t('Remove license?') }}
                </DialogTitle>
                <DialogDescription class="text-[13px]/5 text-(--ds-text-muted)">
                    {{
                        $t(
                            'Existing machines keep running. The allowance returns to two managed servers.',
                        )
                    }}
                </DialogDescription>
            </div>
            <div
                class="flex items-center justify-end gap-2 border-t border-(--ds-border) px-4 py-3"
            >
                <AppButton
                    size="sm"
                    variant="quiet"
                    @click="confirmingRemove = false"
                >
                    {{ $t('Cancel') }}
                </AppButton>
                <AppButton
                    size="sm"
                    variant="danger"
                    :disabled="removing"
                    @click="remove"
                >
                    {{ removing ? $t('Removing…') : $t('Remove license') }}
                </AppButton>
            </div>
        </DialogContent>
    </Dialog>
</template>
