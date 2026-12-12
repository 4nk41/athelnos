<?php

use App\Models\Activity;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Entitlements\Entitlements;
use App\Support\Extensions\Extensions;
use App\Support\Licensing\CommunityLicense;
use App\Support\Licensing\LicenseKeyring;
use App\Support\Licensing\LicenseRepository;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config()->set('athelnos.coming_soon', false);
});

function licenseInstall(string $edition = 'self-hosted'): void
{
    config(['athelnos.edition' => $edition]);
    app()->forgetInstance(Entitlements::class);

    app()->instance(Extensions::class, $extensions = new Extensions);
    CommunityLicense::register($extensions);

    $router = app('router');
    $router->setRoutes(new RouteCollection);
    Route::middleware('web')->group(base_path('routes/web.php'));
    Route::middleware('api')->prefix('api')->group(base_path('routes/api.php'));
    $router->getRoutes()->refreshNameLookups();
    $router->getRoutes()->refreshActionLookups();
    app('url')->setRoutes($router->getRoutes());
}

/** @return array{0: LicenseRepository, 1: string, 2: string} */
function licenseFixture(): array
{
    $keypair = sodium_crypto_sign_keypair();
    $kid = 'test-1';

    app()->instance(LicenseKeyring::class, new LicenseKeyring([
        $kid => bin2hex(sodium_crypto_sign_publickey($keypair)),
    ]));
    app()->forgetInstance(LicenseRepository::class);

    $licenses = app(LicenseRepository::class);
    $licenses->remove();

    return [$licenses, $kid, sodium_crypto_sign_secretkey($keypair)];
}

/** @param  array<string, mixed>  $overrides */
function licenseToken(string $installId, string $kid, string $secret, array $overrides = []): string
{
    $payload = [
        'v' => 1,
        'product' => 'athelnos',
        'license_id' => (string) Str::uuid(),
        'install_id' => $installId,
        'seats' => 8,
        'iat' => now()->subMinute()->timestamp,
        'exp' => now()->addDays(30)->timestamp,
        'customer' => 'Ada Lovelace',
        ...$overrides,
    ];
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $encoded = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    $signing = "ATHELNOS1.{$kid}.{$encoded}";
    $signature = sodium_crypto_sign_detached($signing, $secret);

    return $signing.'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
}

function licenseUrl(Workspace $workspace): string
{
    return $workspace->url().'/settings/license';
}

/** @return list<string> */
function licenseSettingsKeys(Workspace $workspace, User $user): array
{
    return array_column(app(Extensions::class)->settingsFor($workspace, $user), 'key');
}

test('the license page belongs to the install admin on a self-hosted install', function () {
    licenseInstall();
    [$licenses] = licenseFixture();

    $workspace = Workspace::factory()->create();
    $workspace->owner->forceFill(['is_admin' => true])->save();
    $member = User::factory()->create();
    $workspace->members()->attach($member, ['role' => 'admin']);

    expect(CommunityLicense::shown())->toBeTrue()
        ->and(Route::has('workspace.settings.license'))->toBeTrue()
        ->and(licenseSettingsKeys($workspace, $workspace->owner))->toContain('license')
        ->and(licenseSettingsKeys($workspace, $member))->not->toContain('license');

    $this->actingAs($workspace->owner)
        ->get(licenseUrl($workspace))
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/settings/License')
            ->where('license.installId', $licenses->status()->installId)
            ->where('license.state', 'free')
            ->where('quota.limit', 2));

    $this->actingAs($member)->get(licenseUrl($workspace))->assertNotFound();
});

test('a client owner cannot see or change the installation license', function () {
    licenseInstall();
    User::factory()->create();
    $workspace = Workspace::factory()->create();
    expect(licenseSettingsKeys($workspace, $workspace->owner))->not->toContain('license');
    $this->actingAs($workspace->owner)->get(licenseUrl($workspace))->assertNotFound();
    $this->put(licenseUrl($workspace), ['token' => 'invalid'])->assertNotFound();
    $this->delete(licenseUrl($workspace))->assertNotFound();
});

test('athelnos.com keeps the license page out of sight', function () {
    licenseInstall('cloud');

    $workspace = Workspace::factory()->create();
    $workspace->owner->forceFill(['is_admin' => true])->save();

    expect(CommunityLicense::shown())->toBeFalse()
        ->and(Route::has('workspace.settings.license'))->toBeFalse()
        ->and(licenseSettingsKeys($workspace, $workspace->owner))->not->toContain('license');

    $this->actingAs($workspace->owner)->get(licenseUrl($workspace))->assertNotFound();
});

test('an install admin viewing as someone cannot open or change the license', function () {
    licenseInstall();
    [$licenses, $kid, $secret] = licenseFixture();

    $workspace = Workspace::factory()->create();
    $workspace->owner->forceFill(['is_admin' => true])->save();
    $boss = User::factory()->admin()->create();
    $token = licenseToken($licenses->status()->installId, $kid, $secret);

    $this->actingAs($boss)
        ->post(viewAsUrl($workspace->owner), ['reason' => 'Checking their license'])
        ->assertRedirect();

    $this->get(licenseUrl($workspace))->assertNotFound();
    $this->put(licenseUrl($workspace), ['token' => $token])->assertNotFound();
    $this->delete(licenseUrl($workspace))->assertNotFound();

    expect($licenses->status()->state)->toBe('free')
        ->and(Activity::query()->count())->toBe(0);
});

test('a signed license replaces the key, raises the quota and is audited without the token', function () {
    licenseInstall();
    [$licenses, $kid, $secret] = licenseFixture();

    $workspace = Workspace::factory()->create();
    $workspace->owner->forceFill(['is_admin' => true])->save();
    $token = licenseToken($licenses->status()->installId, $kid, $secret);

    $this->actingAs($workspace->owner)
        ->put(licenseUrl($workspace), ['token' => $token])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $status = $licenses->status();
    expect($status->state)->toBe('valid')
        ->and($status->seats)->toBe(8)
        ->and($status->customer)->toBe('Ada Lovelace')
        ->and($status->licenseId)->not->toBeNull()
        ->and($status->expiresAt)->not->toBeNull();

    $entry = Activity::query()->where('action', 'workspace.license_add')->sole();
    expect($entry->user_id)->toBe($workspace->owner->id)
        ->and($entry->subject)->toBe('Ada Lovelace')
        ->and(json_encode($entry->toArray()))->not->toContain($token)
        ->and(json_encode(session()->all()))->not->toContain($token);

    $this->actingAs($workspace->owner)
        ->get(licenseUrl($workspace))
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/settings/License')
            ->where('license.state', 'valid')
            ->where('license.seats', 8)
            ->where('license.customer', 'Ada Lovelace')
            ->where('quota.limit', 8)
            ->where('quota.over', false));
});

test('an invalid or expired key is refused without echoing or recording it', function () {
    licenseInstall();
    [$licenses, $kid, $secret] = licenseFixture();

    $workspace = Workspace::factory()->create();
    $workspace->owner->forceFill(['is_admin' => true])->save();

    foreach ([
        'not-a-license-key',
        licenseToken($licenses->status()->installId, $kid, $secret, [
            'iat' => now()->subDays(2)->timestamp,
            'exp' => now()->subDay()->timestamp,
        ]),
    ] as $token) {
        $this->actingAs($workspace->owner)
            ->put(licenseUrl($workspace), ['token' => $token])
            ->assertRedirect()
            ->assertSessionHasErrors('token');

        expect(session('errors')->first('token'))->not->toContain($token)
            ->and(session()->getOldInput('token'))->toBeNull()
            ->and($licenses->status()->state)->toBe('free');
    }

    expect(Activity::query()->where('action', 'workspace.license_add')->exists())->toBeFalse();
});

test('removing a license is audited and returns the install to the free allowance', function () {
    licenseInstall();
    [$licenses, $kid, $secret] = licenseFixture();

    $workspace = Workspace::factory()->create();
    $workspace->owner->forceFill(['is_admin' => true])->save();
    $token = licenseToken($licenses->status()->installId, $kid, $secret);
    $this->actingAs($workspace->owner)->put(licenseUrl($workspace), ['token' => $token]);

    $this->actingAs($workspace->owner)
        ->delete(licenseUrl($workspace))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $status = $licenses->status();
    expect($status->state)->toBe('free')
        ->and($status->seats)->toBe(2)
        ->and($status->licenseId)->toBeNull();

    $entry = Activity::query()->where('action', 'workspace.license_remove')->sole();
    expect($entry->user_id)->toBe($workspace->owner->id)
        ->and($entry->subject)->toBe('Ada Lovelace')
        ->and(json_encode($entry->toArray()))->not->toContain($token);
});

test('the page shows the quota and warns when more machines are connected than it allows', function () {
    licenseInstall();
    licenseFixture();

    $workspace = Workspace::factory()->create();
    $workspace->owner->forceFill(['is_admin' => true])->save();
    Machine::factory()->for($workspace)->count(3)->createQuietly();

    $this->actingAs($workspace->owner)
        ->get(licenseUrl($workspace))
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/settings/License')
            ->where('license.state', 'free')
            ->where('quota.used', 3)
            ->where('quota.reserved', 0)
            ->where('quota.limit', 2)
            ->where('quota.canReserve', false)
            ->where('quota.over', true));
});
