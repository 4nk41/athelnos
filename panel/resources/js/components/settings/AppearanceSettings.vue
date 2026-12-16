<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { PanelLeft } from '@lucide/vue';
import { SolarLayoutDashboard as LayoutDashboard } from '@/lib/solarIcons';
import Tile from '@/components/workspace/Tile.vue';
import { useAppearance } from '@/composables/useAppearance';
import { useNavLayout } from '@/composables/useNavLayout';
import { forcedAppearance } from '@/lib/workspaceTheme';
import type { WorkspaceTheme } from '@/lib/workspaceTheme';

defineOptions({ inheritAttrs: false });

const { appearance, updateAppearance } = useAppearance();
const { layout, setLayout } = useNavLayout();
const page = usePage<{ workspaceTheme?: WorkspaceTheme | null }>();
const forced = computed(() =>
    forcedAppearance(page.props.workspaceTheme?.css ?? null),
);

const colorModes = [
    ['light', 'Light'],
    ['dark', 'Dark'],
    ['system', 'System'],
] as const;

const navigationLayouts = [
    ['sidebar', 'Sidebar'],
    ['top', 'Top'],
] as const;
</script>

<template>
    <div class="flex flex-col gap-5">
        <span id="appearance" class="sr-only" aria-hidden="true" />

        <Tile
            id="color-mode"
            :title="$t('Color mode')"
            :description="
                $t('How the dashboard looks for you, on this device.')
            "
            :icon="LayoutDashboard"
        >
            <div class="flex flex-col gap-2">
                <div
                    class="ds-segments self-start"
                    role="group"
                    :aria-label="$t('Color mode')"
                >
                    <button
                        v-for="[value, label] in colorModes"
                        :key="value"
                        type="button"
                        class="cursor-pointer"
                        :aria-pressed="appearance === value"
                        @click="updateAppearance(value)"
                    >
                        {{ $t(label) }}
                    </button>
                </div>
                <span v-if="forced" class="text-xs/4 text-(--ds-text-muted)">
                    {{
                        forced === 'dark'
                            ? $t(
                                  'This workspace’s custom theme is made for dark mode, so the dashboard stays dark here.',
                              )
                            : $t(
                                  'This workspace’s custom theme is made for light mode, so the dashboard stays light here.',
                              )
                    }}
                </span>
            </div>
        </Tile>

        <Tile
            id="navigation-layout"
            :title="$t('Navigation layout')"
            :description="
                $t(
                    'Where the dashboard’s sections go: tabs along the top, or a sidebar down the left. Phones always use the menu.',
                )
            "
            :icon="PanelLeft"
        >
            <div
                class="ds-segments self-start"
                role="radiogroup"
                :aria-label="$t('Navigation layout')"
            >
                <button
                    v-for="[value, label] in navigationLayouts"
                    :key="value"
                    type="button"
                    role="radio"
                    class="cursor-pointer"
                    :aria-checked="layout === value"
                    @click="setLayout(value)"
                >
                    {{ $t(label) }}
                </button>
            </div>
        </Tile>
    </div>
</template>
