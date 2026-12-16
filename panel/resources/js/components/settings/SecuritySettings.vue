<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Form } from '@inertiajs/vue3';
import { SolarKeyRound as KeyRound } from '@/lib/solarIcons';
import { ref } from 'vue';
import SecurityController from '@/actions/App/Http/Controllers/Settings/SecurityController';
import ConnectedAccounts from '@/components/ConnectedAccounts.vue';
import InputError from '@/components/InputError.vue';
import ManagePasskeys from '@/components/ManagePasskeys.vue';
import ManageTwoFactor from '@/components/ManageTwoFactor.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import PasswordStrength from '@/components/PasswordStrength.vue';
import SecurityActivity from '@/components/SecurityActivity.vue';
import SignedInDevices from '@/components/SignedInDevices.vue';
import SettingsRow from '@/components/workspace/SettingsRow.vue';
import SubmitButton from '@/components/workspace/SubmitButton.vue';
import Tile from '@/components/workspace/Tile.vue';
import type { SecuritySettingsProps } from './types';

defineOptions({ inheritAttrs: false });

const props = defineProps<SecuritySettingsProps>();

const password = ref('');
function onPassword(event: Event): void {
    password.value = (event.target as HTMLInputElement).value;
}
</script>

<template>
    <div class="flex flex-col gap-5">
        <Tile
            id="password"
            :title="props.hasPassword ? $t('Password') : $t('Set a password')"
            :description="
                props.hasPassword
                    ? $t('Your password for every workspace you’re in.')
                    : $t(
                          'You signed up with Google or GitHub, so you don’t have a password yet. Set one to sign in with your email too.',
                      )
            "
            :icon="KeyRound"
        >
            <Form
                v-bind="SecurityController.update.form()"
                :options="{ preserveScroll: true }"
                reset-on-success
                :reset-on-error="[
                    'password',
                    'password_confirmation',
                    'current_password',
                ]"
                v-slot="{ errors, processing, recentlySuccessful }"
                class="grid gap-x-8 gap-y-6 md:grid-cols-2"
            >
                <SettingsRow
                    v-if="props.hasPassword"
                    :label="$t('Current password')"
                    input-id="current_password"
                    wide
                >
                    <PasswordInput
                        id="current_password"
                        name="current_password"
                        autocomplete="current-password"
                    />
                    <InputError :message="errors.current_password" />
                </SettingsRow>
                <SettingsRow :label="$t('New password')" input-id="password">
                    <PasswordInput
                        id="password"
                        name="password"
                        autocomplete="new-password"
                        :passwordrules="props.passwordRules"
                        @input="onPassword"
                    />
                    <InputError :message="errors.password" />
                    <PasswordStrength
                        :password="password"
                        :rules="props.passwordRules"
                    />
                </SettingsRow>
                <SettingsRow
                    :label="$t('Confirm password')"
                    input-id="password_confirmation"
                >
                    <PasswordInput
                        id="password_confirmation"
                        name="password_confirmation"
                        autocomplete="new-password"
                        :passwordrules="props.passwordRules"
                    />
                    <InputError :message="errors.password_confirmation" />
                </SettingsRow>
                <div class="flex justify-end md:col-span-2">
                    <SubmitButton
                        :processing="processing"
                        :done="recentlySuccessful"
                    />
                </div>
            </Form>
        </Tile>

        <ConnectedAccounts
            id="connected-accounts"
            :accounts="props.connectedAccounts"
            :has-password="props.hasPassword"
        />

        <ManageTwoFactor
            id="two-factor"
            :can-manage-two-factor="props.canManageTwoFactor"
            :requires-confirmation="props.requiresConfirmation"
            :two-factor-enabled="props.twoFactorEnabled"
        />

        <ManagePasskeys
            id="passkeys"
            :can-manage-passkeys="props.canManagePasskeys"
            :passkeys="props.passkeys"
        />

        <SignedInDevices
            id="devices"
            v-if="props.devices"
            :devices="props.devices"
        />

        <SecurityActivity
            id="security-activity"
            :events="props.securityEvents"
        />
    </div>
</template>
