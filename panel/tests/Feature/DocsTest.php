<?php

use App\Models\Workspace;
use App\Support\Docs\DocsLibrary;
use Inertia\Testing\AssertableInertia as Assert;

test('docs renders the local documentation index', function () {
    $this->get(route('docs.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('docs/Show')
            ->where('doc', null)
            ->where('sections', fn ($sections) => collect($sections)->pluck('key')->all() === ['guides', 'reference', 'daemon']
                && collect($sections)->firstWhere('key', 'guides')['pages'] !== []
                && collect($sections)->firstWhere('key', 'reference')['pages'] !== []
                && collect(collect($sections)->firstWhere('key', 'guides')['pages'])->contains(
                    fn ($page) => $page['slug'] === 'self-hosting'
                        && $page['title'] === 'Self-hosting AthelnOS'
                        && $page['url'] === '/docs/guides/self-hosting',
                )
                && collect(collect($sections)->firstWhere('key', 'reference')['pages'])->contains(
                    fn ($page) => $page['slug'] === 'api-reference'
                        && $page['title'] === 'API reference'
                        && $page['url'] === '/docs/reference/api-reference',
                )));
});

test('a docs page renders its markdown and keeps links inside the local docs', function () {
    $this->get(route('docs.show', ['guides', 'self-hosting']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('docs/Show')
            ->where('doc.section', 'guides')
            ->where('doc.slug', 'self-hosting')
            ->where('doc.title', 'Self-hosting AthelnOS')
            ->where('doc.url', '/docs/guides/self-hosting')
            ->where('doc.html', fn (string $html) => str_contains($html, 'Self-hosting AthelnOS')
                && str_contains($html, 'Run the AthelnOS control plane on your own server')
                && str_contains($html, '<h2')));

    $this->get(route('docs.show', ['guides', 'openbao']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('doc.html', fn (string $html) => str_contains($html, 'href="/docs/guides/integrations#secrets-openbao"')
                && ! str_contains($html, 'href="integrations.md')));
});

test('daemon docs are available beside the panel docs', function () {
    $this->get(route('docs.show', ['daemon', 'deploys']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('docs/Show')
            ->where('doc.title', "Deploys: how an app's image is made")
            ->where('doc.url', '/docs/daemon/deploys'));
});

test('documented panel guides and the API reference are available', function (string $section, string $page) {
    $this->get("/docs/{$section}/{$page}")
        ->assertOk()
        ->assertInertia(fn (Assert $inertia) => $inertia
            ->component('docs/Show')
            ->where('doc.section', $section)
            ->where('doc.slug', $page)
            ->where('doc.url', "/docs/{$section}/{$page}")
            ->where('doc.html', fn (string $html) => trim(strip_tags($html)) !== ''));
})->with([
    ['guides', 'api'],
    ['guides', 'custom-domains'],
    ['guides', 'agents'],
    ['guides', 'ai-apps'],
    ['guides', 'ai-apps-setup'],
    ['guides', 'domains-and-https'],
    ['reference', 'api-reference'],
]);

test('no docs page links to a missing page or a raw markdown file', function () {
    $index = app(DocsLibrary::class)->index();
    $visited = [];

    foreach ($index as $section) {
        foreach ($section['pages'] as $page) {
            $html = '';
            $response = $this->get($page['url'])->assertOk();
            $response->assertInertia(function (Assert $inertia) use (&$html) {
                $inertia->component('docs/Show')->where('doc.html', function (string $value) use (&$html) {
                    $html = $value;

                    return true;
                });
            });

            preg_match_all('/href="([^"]+)"/', $html, $matches);

            foreach ($matches[1] as $href) {
                if (str_starts_with($href, '#')) {
                    continue;
                }

                expect($href)->not->toStartWith('../')
                    ->and($href)->not->toStartWith('./')
                    ->and($href)->not->toMatch('/\.md(?:#|$)/');

                if (! str_starts_with($href, '/')) {
                    continue;
                }

                $path = parse_url($href, PHP_URL_PATH) ?: '/';

                if ($path === '/' || $path === route('docs.index', absolute: false)) {
                    continue;
                }

                expect($path)->toStartWith('/docs/');
                $visited[$path] = true;
            }
        }
    }

    foreach (array_unique(array_keys($visited)) as $path) {
        $this->get($path)->assertOk();
    }

    expect(array_keys($visited))->toContain('/docs/guides/self-hosting', '/docs/reference/api-reference');
});

test('missing docs pages return 404', function (string $section, string $page) {
    $this->get("/docs/{$section}/{$page}")->assertNotFound();
})->with([
    ['guides', 'no-such-page'],
    ['reference', 'no-such-page'],
]);

test('the Help page points at the local docs and the canonical issues repository', function () {
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)
        ->get(route('workspace.help', $workspace))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/Help')
            ->where('docsUrl', route('docs.index'))
            ->where('brand.source', 'https://github.com/4nk41/athelnos'));
});
