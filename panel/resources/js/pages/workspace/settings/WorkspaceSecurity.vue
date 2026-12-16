<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import type { Component } from 'vue';
import ExtensionSlot from '@/components/ExtensionSlot.vue';
import InputError from '@/components/InputError.vue';
import PickerMenu from '@/components/workspace/PickerMenu.vue';
import type { PickerOption } from '@/components/workspace/PickerMenu.vue';
import SettingsRow from '@/components/workspace/SettingsRow.vue';
import SingleSignOn from '@/components/workspace/SingleSignOn.vue';
import Tile from '@/components/workspace/Tile.vue';
import ToggleSwitch from '@/components/workspace/ToggleSwitch.vue';
import VerifiedDomains from '@/components/workspace/VerifiedDomains.vue';
import type { WorkspaceSecurityProps } from '@/components/settings/types';
import { SolarShieldCheck as ShieldCheck } from '@/lib/solarIcons';
import { onWorkspace } from '@/lib/workspaceRoute';
import settings from '@/routes/workspace/settings';

defineOptions({ inheritAttrs: false });

const props = defineProps<WorkspaceSecurityProps>();

const slotParts = import.meta.glob<Component>(
    '../../../../../vendor/athelnos/*/resources/js/slots/workspace/settings/Security/**/*.vue',
    { eager: true, import: 'default' },
);

const requireOn = ref(props.requireTwoFactor);
const requireError = ref<string | null>(null);

function saveRequirement(value: boolean): void {
    requireError.value = null;
    router.put(
        onWorkspace(settings.twoFactor(props.workspace.slug)).url,
        { require: value },
        {
            preserveScroll: true,
            onError: (errors) => {
                requireError.value = errors.require ?? null;
                requireOn.value = props.requireTwoFactor;
            },
        },
    );
}

const google = computed(() => props.googleSignIn);
const verifiedDomains = computed(() => google.value?.verifiedDomains ?? []);

const joinMode = ref(props.googleSignIn?.join ?? 'off');
const joinRole = ref<string>(props.googleSignIn?.joinRole ?? 'member');
const requireGoogle = ref(props.googleSignIn?.requireGoogle ?? false);
watch(
    () => props.googleSignIn,
    (value) => {
        joinMode.value = value?.join ?? 'off';
        joinRole.value = value?.joinRole ?? 'member';
        requireGoogle.value = value?.requireGoogle ?? false;
    },
);

const joinOptions = computed<PickerOption<'off' | 'auto' | 'request'>[]>(() => [
    { value: 'off', label: trans('Only people you invite') },
    { value: 'auto', label: trans('Anyone on these domains joins') },
    {
        value: 'request',
        label: trans('Anyone on these domains can ask to join'),
    },
]);

const roleOptions = computed<PickerOption<string>[]>(() => {
    const staff = google.value?.hasStaffRoles ?? false;
    return [
        { value: 'admin', label: trans('Admin') },
        ...(staff
            ? [
                  { value: 'member', label: trans('Member') },
                  { value: 'viewer', label: trans('Viewer') },
              ]
            : []),
        ...(google.value?.hasCustomRoles
            ? google.value.customRoles.map((role) => ({
                  value: `custom:${role.id}`,
                  label: role.name,
                  hint: trans('Your role'),
              }))
            : []),
    ];
});

const joinError = ref<string | null>(null);
function saveJoin(): void {
    joinError.value = null;
    router.put(
        onWorkspace(settings.domainJoin(props.workspace.slug)).url,
        { mode: joinMode.value, role: joinRole.value },
        {
            preserveScroll: true,
            onError: (errors) => {
                joinError.value = errors.mode ?? errors.role ?? null;
                joinMode.value = props.googleSignIn?.join ?? 'off';
                joinRole.value = props.googleSignIn?.joinRole ?? 'member';
            },
        },
    );
}

const requireGoogleError = ref<string | null>(null);
function saveRequireGoogle(value: boolean): void {
    requireGoogleError.value = null;
    router.put(
        onWorkspace(settings.requireGoogle(props.workspace.slug)).url,
        { require: value },
        {
            preserveScroll: true,
            onError: (errors) => {
                requireGoogleError.value = errors.require ?? null;
                requireGoogle.value =
                    props.googleSignIn?.requireGoogle ?? false;
            },
        },
    );
}
</script>

<template>
    <Head :title="$t('Workspace security')" />

    <div class="flex flex-col">
        <template v-if="props.canManageSettings">
            <Tile
                id="workspace-security"
                :title="$t('Workspace security')"
                :description="
                    $t('Rules for everyone in :name.', {
                        name: String(props.workspace.name),
                    })
                "
                :icon="ShieldCheck"
            >
                <div class="flex flex-col gap-5">
                    <div class="flex items-start justify-between gap-6">
                        <div class="flex flex-col gap-1">
                            <span class="text-sm font-medium">
                                {{ $t('Require two-factor sign-in') }}
                            </span>
                            <span class="text-[13px]/5 text-(--ds-text-muted)">
                                {{
                                    ' ' +
                                    $t(
                                        'Members need an authenticator app or a passkey to open this workspace. Anyone without one is asked to set it up first, owners included.',
                                    ) +
                                    ' '
                                }}
                            </span>
                        </div>
                        <ToggleSwitch
                            v-model="requireOn"
                            :label="$t('Require two-factor sign-in')"
                            @update:model-value="saveRequirement"
                        />
                    </div>
                    <InputError :message="requireError ?? undefined" />

                    <div
                        v-if="props.withoutTwoFactor.length > 0"
                        class="flex flex-col gap-2 border-t border-(--ds-divider) pt-4"
                    >
                        <span class="text-[13px]/5 text-(--ds-text-muted)">
                            {{
                                props.withoutTwoFactor.length === 1
                                    ? $t('1 person without two-factor sign-in')
                                    : $t(
                                          ':count people without two-factor sign-in',
                                          {
                                              count: String(
                                                  props.withoutTwoFactor.length,
                                              ),
                                          },
                                      )
                            }}
                            <template v-if="requireOn">
                                {{
                                    ' ' +
                                    $t('(they can’t open the workspace yet)')
                                }}
                            </template>
                        </span>
                        <ul class="flex flex-wrap gap-1.5">
                            <li
                                v-for="member in props.withoutTwoFactor"
                                :key="member.id"
                                class="rounded-md bg-(--ds-hover) px-2 py-0.5 text-[12.5px]/5"
                                :title="member.email"
                            >
                                {{ member.name }}
                            </li>
                        </ul>
                    </div>
                    <p
                        v-else
                        class="border-t border-(--ds-divider) pt-4 text-[13px]/5 text-(--ds-green)"
                    >
                        {{
                            ' ' +
                            $t(
                                'Everyone in this workspace has two-factor sign-in.',
                            ) +
                            ' '
                        }}
                    </p>
                </div>
            </Tile>

            <VerifiedDomains
                v-if="props.emailDomains"
                :email-domains="props.emailDomains"
            />

            <section
                v-if="google"
                id="google-sign-in"
                class="flex flex-col gap-3"
                aria-labelledby="google-sign-in-heading"
            >
                <div class="flex flex-col gap-0.5">
                    <h2
                        id="google-sign-in-heading"
                        class="text-[15px]/6 font-semibold tracking-[-0.01em]"
                    >
                        {{ $t('Sign in with Google') }}
                    </h2>
                    <p class="text-[13px]/5 text-(--ds-text-muted)">
                        {{
                            $t(
                                'Let people with a Google account on your verified domains join :name, and require Google sign-in.',
                                { name: String(props.workspace.name) },
                            ) + ' '
                        }}
                        <a
                            v-if="props.emailDomains"
                            href="#verified-domains"
                            class="underline underline-offset-2 hover:text-(--ds-text)"
                            >{{ $t('Manage domains') }}</a
                        >
                    </p>
                </div>

                <div class="flex flex-col gap-3">
                    <div class="ds-tile ds-tile-rows flex flex-col">
                        <div
                            class="ds-tile-row flex flex-wrap items-center justify-between gap-x-6 gap-y-3 px-5 py-3.5"
                        >
                            <div class="flex min-w-0 flex-col gap-0.5">
                                <span class="text-[13.5px]/5 font-medium">{{
                                    $t('Who can join')
                                }}</span>
                                <span
                                    class="text-[13px]/5 text-(--ds-text-muted)"
                                >
                                    {{
                                        verifiedDomains.length
                                            ? $t(
                                                  'For people who sign in with a Google account on a verified domain.',
                                              )
                                            : $t(
                                                  'Starts working once a domain is verified.',
                                              )
                                    }}
                                </span>
                            </div>
                            <div class="flex w-full flex-wrap gap-2 sm:w-auto">
                                <div class="w-full sm:w-72">
                                    <PickerMenu
                                        id="domain-join"
                                        v-model="joinMode"
                                        :options="joinOptions"
                                        @update:model-value="saveJoin"
                                    />
                                </div>
                                <div
                                    v-if="joinMode !== 'off'"
                                    class="w-full sm:w-40"
                                >
                                    <PickerMenu
                                        id="domain-join-role"
                                        v-model="joinRole"
                                        :options="roleOptions"
                                        @update:model-value="saveJoin"
                                    />
                                </div>
                            </div>
                            <InputError
                                class="w-full"
                                :message="joinError ?? undefined"
                            />
                        </div>

                        <div
                            class="ds-tile-row flex flex-col gap-2 px-5 py-3.5"
                        >
                            <div class="flex items-start justify-between gap-6">
                                <div class="flex min-w-0 flex-col gap-0.5">
                                    <span class="text-[13.5px]/5 font-medium">
                                        {{ $t('Require Google sign-in') }}
                                    </span>
                                    <span
                                        class="text-[13px]/5 text-(--ds-text-muted)"
                                    >
                                        {{
                                            $t(
                                                'Members get in only after signing in with Google on one of your domains. The owner can always get in.',
                                            )
                                        }}
                                    </span>
                                </div>
                                <ToggleSwitch
                                    v-model="requireGoogle"
                                    :label="$t('Require Google sign-in')"
                                    :disabled="
                                        !requireGoogle &&
                                        !verifiedDomains.length
                                    "
                                    @update:model-value="saveRequireGoogle"
                                />
                            </div>
                            <p
                                v-if="
                                    !requireGoogle &&
                                    verifiedDomains.length &&
                                    !google.isOwner &&
                                    !google.signedInWithDomain
                                "
                                class="text-[12.5px]/5 text-(--ds-text-faint)"
                            >
                                {{
                                    $t(
                                        'To turn it on, sign in with Google on :domains first, so you can still get in.',
                                        {
                                            domains: verifiedDomains.join(', '),
                                        },
                                    )
                                }}
                            </p>
                            <InputError
                                :message="requireGoogleError ?? undefined"
                            />
                        </div>
                    </div>
                </div>
            </section>

            <SingleSignOn
                v-if="props.sso"
                :sso="props.sso"
                :workspace-name="String(props.workspace.name)"
            />

            <ExtensionSlot
                :parts="slotParts"
                name="workspace/settings/Security/after-google-sign-in"
                :workspace-name="String(props.workspace.name)"
            />
        </template>

        <Tile
            v-else
            id="workspace-security"
            :title="$t('Workspace security')"
            :description="
                $t('Rules for everyone in :name.', {
                    name: String(props.workspace.name),
                })
            "
            :icon="ShieldCheck"
        >
            <div class="flex flex-col gap-3">
                <p class="text-[13px]/5 text-(--ds-text-muted)">
                    {{
                        $t(
                            'Only workspace owners and admins can change these policies.',
                        )
                    }}
                </p>
                <SettingsRow :label="$t('Your account security')" wide>
                    <Link
                        :href="
                            onWorkspace(settings.security(props.workspace.slug))
                                .url
                        "
                        class="text-[13px]/5 underline underline-offset-2 hover:text-(--ds-text)"
                    >
                        {{
                            $t('Manage your password, two-factor and passkeys')
                        }}
                    </Link>
                </SettingsRow>
            </div>
        </Tile>
    </div>
</template>
