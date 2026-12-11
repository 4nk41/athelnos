<?php

use App\Http\Middleware\AllowWorkspacePasskeys;
use App\Models\Workspace;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

test('passkeys work on a workspace address, not on other domains', function () {
    config()->set('app.domain', 'athelnos.test');
    config()->set('passkeys.allowed_origins', ['https://athelnos.test']);
    $pass = fn () => new Response;

    (new AllowWorkspacePasskeys)->handle(Request::create('https://cloud.athelnos.test/acme/settings/security'), $pass);
    expect(config('passkeys.allowed_origins'))->toBe(['https://athelnos.test', 'https://cloud.athelnos.test']);

    config()->set('passkeys.allowed_origins', ['https://athelnos.test']);
    (new AllowWorkspacePasskeys)->handle(Request::create('https://athelnos.test.evil.com/'), $pass);
    (new AllowWorkspacePasskeys)->handle(Request::create('https://evilathelnos.test/'), $pass);
    expect(config('passkeys.allowed_origins'))->toBe(['https://athelnos.test']);
});

test('a workspace page allows its own address for passkeys', function () {
    $workspace = Workspace::factory()->create();

    $this->actingAs($workspace->owner)->get($workspace->url())->assertOk();

    expect(config('passkeys.allowed_origins'))->toContain('https://'.$workspace->host());
});
