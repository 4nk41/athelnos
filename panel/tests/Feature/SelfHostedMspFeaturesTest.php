<?php

use App\Models\Workspace;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->withoutVite();
    config(['athelnos.edition' => 'self-hosted']);
    app()->forgetInstance(Entitlements::class);
    app()->singleton(Entitlements::class, fn () => new SelfHostedEntitlements);
});

test('a self-hosted workspace can use client domains, a fleet status page and its own log storage', function () {
    $workspace = Workspace::factory()->create();
    $base = rtrim($workspace->url(), '/');

    $this->actingAs($workspace->owner)->get($base.'/settings/domains')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/settings/Domains')
            ->where('allowed', true));

    $this->actingAs($workspace->owner)->get($base.'/settings/status-page')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/settings/StatusPage')
            ->where('planAllows', true));

    $this->actingAs($workspace->owner)->get($base.'/settings/log-storage')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/settings/LogStorage')
            ->where('planAllows', true));
});
