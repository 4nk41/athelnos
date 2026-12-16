<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

type DocsPage = { slug: string; title: string; url: string };
type DocsSection = { key: string; label: string; pages: DocsPage[] };
type DocsDocument = {
    section: string;
    slug: string;
    title: string;
    url: string;
    html: string;
};

const props = defineProps<{
    sections: DocsSection[];
    doc: DocsDocument | null;
}>();

const appName = computed(() => String(usePage().props.name ?? 'AthelnOS'));
const title = computed(() => props.doc?.title ?? 'Docs');
</script>

<template>
    <Head :title="title" />

    <div
        class="ds-root workspace-panel min-h-dvh bg-(--ds-panel) font-ui text-(--ds-text) antialiased"
    >
        <header class="border-b border-(--ds-divider)">
            <div
                class="mx-auto flex max-w-[1120px] items-center justify-between gap-4 px-5 py-4 sm:px-8"
            >
                <a
                    href="/"
                    class="flex items-center gap-2 rounded-[6px] text-[14px] font-semibold focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                >
                    <img
                        src="/images/landing/athelnos-logo.svg"
                        alt=""
                        class="size-[18px] object-contain invert dark:invert-0"
                    />
                    {{ appName }}
                </a>
                <span class="text-[13px]/5 text-(--ds-text-muted)">{{
                    $t('Docs')
                }}</span>
            </div>
        </header>

        <div
            class="mx-auto flex max-w-[1120px] flex-col gap-8 px-5 py-8 sm:px-8 lg:flex-row lg:gap-12"
        >
            <nav
                class="flex shrink-0 flex-col gap-6 lg:w-56"
                :aria-label="$t('Docs')"
            >
                <div
                    v-for="section in sections"
                    :key="section.key"
                    class="flex flex-col gap-1"
                >
                    <p
                        class="px-2 text-[12px]/5 font-medium tracking-[0.04em] text-(--ds-text-faint) uppercase"
                    >
                        {{ $t(section.label) }}
                    </p>
                    <a
                        v-for="page in section.pages"
                        :key="page.url"
                        :href="page.url"
                        class="rounded-[6px] px-2 py-1.5 text-[13px]/5 transition-colors"
                        :class="
                            doc?.url === page.url
                                ? 'bg-(--ds-hover) font-medium text-(--ds-text)'
                                : 'text-(--ds-text-secondary) hover:bg-(--ds-hover) hover:text-(--ds-text)'
                        "
                        :aria-current="
                            doc?.url === page.url ? 'page' : undefined
                        "
                    >
                        {{ page.title }}
                    </a>
                </div>
            </nav>

            <main class="min-w-0 flex-1">
                <!-- eslint-disable-next-line vue/no-v-html -- DocsMarkdown strips raw HTML -->
                <article
                    v-if="doc"
                    class="docs-prose max-w-[720px]"
                    v-html="doc.html"
                />
                <div v-else class="flex max-w-[720px] flex-col gap-6">
                    <div class="flex flex-col gap-1">
                        <h1
                            class="text-[24px]/8 font-medium tracking-[-0.015em] text-(--ds-text)"
                        >
                            {{ $t('Documentation') }}
                        </h1>
                        <p class="text-[13px]/5 text-(--ds-text-muted)">
                            {{
                                $t(
                                    'Guides for running and extending this AthelnOS install.',
                                )
                            }}
                        </p>
                    </div>

                    <section
                        v-for="section in sections"
                        :key="section.key"
                        class="flex flex-col gap-2"
                    >
                        <h2 class="text-[14px]/5 font-medium text-(--ds-text)">
                            {{ $t(section.label) }}
                        </h2>
                        <ul class="flex flex-col gap-1.5">
                            <li v-for="page in section.pages" :key="page.url">
                                <a
                                    :href="page.url"
                                    class="text-[14px]/5 font-medium text-(--ds-text) underline decoration-(--ds-border-hover) underline-offset-4 hover:decoration-(--ds-text)"
                                >
                                    {{ page.title }}
                                </a>
                            </li>
                        </ul>
                    </section>
                </div>
            </main>
        </div>
    </div>
</template>
