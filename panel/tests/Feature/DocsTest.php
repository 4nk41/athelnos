<?php

use App\Models\Workspace;
use Inertia\Testing\AssertableInertia as Assert;

test('docs renders the local documentation index', function () {
    $this->get(route('docs.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('docs/Show')
            ->where('doc', null)
            ->where('sections', fn ($sections) => collect($sections)->pluck('key')->all() === ['guides', 'daemon']
                && collect($sections)->firstWhere('key', 'guides')['pages'] !== []
                && collect(collect($sections)->firstWhere('key', 'guides')['pages'])->contains(
                    fn ($page) => $page['slug'] === 'self-hosting'
                        && $page['title'] === 'Self-hosting AthelnOS'
                        && $page['url'] === '/docs/guides/self-hosting',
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

test('missing docs pages return 404', function (string $section, string $page) {
    $this->get("/docs/{$section}/{$page}")->assertNotFound();
})->with([
    ['guides', 'no-such-page'],
    ['reference', 'api-reference'],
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
