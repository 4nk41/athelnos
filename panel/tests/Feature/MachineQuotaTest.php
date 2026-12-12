<?php

use App\Actions\Machines\CreateJoinCommand;
use App\Enums\Plan;
use App\Exceptions\MachineLimitReached;
use App\Models\DaemonEnrolment;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use App\Support\Licensing\LicenseKeyring;
use App\Support\Licensing\LicenseRepository;
use App\Support\Licensing\MachineQuota;
use Illuminate\Support\Facades\DB;

function machineQuotaSelfHosted(int $seats = MachineQuota::FREE_SEATS): void
{
    config(['athelnos.edition' => 'self-hosted']);
    app()->forgetInstance(Entitlements::class);
    app()->singleton(Entitlements::class, fn () => new SelfHostedEntitlements);
    app()->forgetInstance(MachineQuota::class);

    if ($seats === 2) {
        app(LicenseRepository::class)->remove();

        return;
    }
    $keys = sodium_crypto_sign_keypair();
    app()->instance(LicenseKeyring::class, new LicenseKeyring(['test' => bin2hex(sodium_crypto_sign_publickey($keys))]));
    $encode = fn (string $bytes) => sodium_bin2base64($bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    $message = 'ATHELNOS1.test.'.$encode(json_encode([
        'v' => 1, 'product' => 'athelnos', 'license_id' => fake()->uuid(), 'seats' => $seats,
        'install_id' => DB::table('install_identity')->value('install_id'), 'iat' => now()->timestamp,
    ], JSON_THROW_ON_ERROR));
    app(LicenseRepository::class)->replace($message.'.'.$encode(sodium_crypto_sign_detached($message, sodium_crypto_sign_secretkey($keys))));
}

function machineQuotaJoin(): CreateJoinCommand
{
    config()->set('daemon.install_ready', true);
    config()->set('daemon.install_url', 'https://athelnos.test/install.sh');
    config()->set('daemon.panel_url', 'https://athelnos.test');
    config()->set('daemon.releases_url', 'https://athelnos.test/releases/daemon');

    return app(CreateJoinCommand::class);
}

function machineQuotaConnectUrl(Workspace $workspace): string
{
    return $workspace->url().'/machines/connect';
}

test('a self-hosted install has two managed servers, and a license raises the total', function () {
    machineQuotaSelfHosted();
    $workspace = Workspace::factory()->create();

    expect(app(MachineQuota::class)->limit())->toBe(2)
        ->and($workspace->machineLimit())->toBe(2)
        ->and($workspace->canAddMachine())->toBeTrue();

    machineQuotaSelfHosted(7);

    expect(app(MachineQuota::class)->limit())->toBe(7)
        ->and($workspace->machineLimit())->toBe(7);
});

test('the quota counts managed servers and waiting commands across every workspace', function () {
    machineQuotaSelfHosted(10);
    $first = Workspace::factory()->create();
    $second = Workspace::factory()->create();

    Machine::factory()->for($first)->create(['last_seen_at' => null, 'disconnected_at' => now()]);
    Machine::factory()->for($second)->create();
    Machine::factory()->for($second)->create(['hosted_by' => 'athelnos-agents']);

    DaemonEnrolment::query()->create([
        'workspace_id' => $first->id,
        'token_hash' => str_repeat('a', 64),
        'expires_at' => now()->addMinutes(15),
    ]);
    DaemonEnrolment::query()->create([
        'workspace_id' => $first->id,
        'token_hash' => str_repeat('b', 64),
        'expires_at' => now()->subMinute(),
    ]);
    DaemonEnrolment::query()->create([
        'workspace_id' => $first->id,
        'token_hash' => str_repeat('c', 64),
        'expires_at' => now()->addMinutes(15),
        'used_at' => now(),
    ]);
    DaemonEnrolment::query()->create([
        'workspace_id' => $second->id,
        'token_hash' => str_repeat('d', 64),
        'expires_at' => now()->addMinutes(15),
        'hosted_by' => 'athelnos-agents',
    ]);

    $quota = app(MachineQuota::class);

    // Both connected machines count, however long they have been offline.
    expect($quota->used())->toBe(2)
        // Only the one unused, unexpired, non-package command reserves.
        ->and($quota->reserved())->toBe(1)
        ->and($quota->limit())->toBe(10)
        ->and($quota->canReserve())->toBeTrue();
});

test('waiting commands hold places, so the quota is full before the machines are', function () {
    machineQuotaSelfHosted(2);
    $workspace = Workspace::factory()->create();
    Machine::factory()->for($workspace)->create();

    expect(app(MachineQuota::class)->canReserve())->toBeTrue();

    DaemonEnrolment::query()->create([
        'workspace_id' => $workspace->id,
        'token_hash' => str_repeat('a', 64),
        'expires_at' => now()->addMinutes(15),
    ]);

    expect(app(MachineQuota::class)->canReserve())->toBeFalse()
        ->and(app(MachineQuota::class)->canRedeem())->toBeTrue();
});

test('connecting is refused with 409 machine_limit when the installation is full', function () {
    machineQuotaSelfHosted(2);
    machineQuotaJoin();

    $one = Workspace::factory()->create();
    $two = Workspace::factory()->create();
    Machine::factory()->for($one)->create();
    Machine::factory()->for($two)->create();

    $this->actingAs($one->owner)
        ->postJson(machineQuotaConnectUrl($one))
        ->assertStatus(409)
        ->assertJsonPath('code', 'machine_limit')
        ->assertJsonPath('error', fn ($error) => str_contains((string) $error, 'license'));
});

test('a waiting command only gives its place back to the person who made it', function () {
    machineQuotaSelfHosted(2);
    machineQuotaJoin();
    $workspace = Workspace::factory()->create();
    Machine::factory()->for($workspace)->create();

    $first = $this->actingAs($workspace->owner)
        ->postJson(machineQuotaConnectUrl($workspace))
        ->assertOk()
        ->json('enrolmentId');

    $teammate = User::factory()->create();
    $workspace->members()->attach($teammate, ['role' => 'admin']);

    $this->actingAs($teammate)
        ->postJson(machineQuotaConnectUrl($workspace))
        ->assertStatus(409)
        ->assertJsonPath('code', 'machine_limit');

    expect(DaemonEnrolment::query()->find($first)->expires_at->isFuture())->toBeTrue();

    $second = $this->actingAs($workspace->owner)
        ->postJson(machineQuotaConnectUrl($workspace))
        ->assertOk()
        ->json('enrolmentId');

    expect(DaemonEnrolment::query()->find($first)->expires_at->isFuture())->toBeFalse()
        ->and(DaemonEnrolment::query()->find($second)->expires_at->isFuture())->toBeTrue();
});

test('replacing a command cannot steal a cloud reservation or one in another workspace', function () {
    machineQuotaSelfHosted();
    $join = machineQuotaJoin();
    $first = Workspace::factory()->create();
    $second = Workspace::factory()->create(['owner_id' => $first->owner_id]);
    $cloud = $join->create($first, $first->owner, minutes: 60, reuseOwn: false);
    $other = $join->create($second, $first->owner);
    expect($join->create($first, $first->owner, replace: true))->toBeNull()
        ->and($cloud['enrolment']->refresh()->expires_at->isFuture())->toBeTrue()
        ->and($other['enrolment']->refresh()->expires_at->isFuture())->toBeTrue();
    $this->travel(16)->minutes();
    expect(app(MachineQuota::class)->reserved())->toBe(1)
        ->and($join->create($first, $first->owner))->not->toBeNull();
});

test('another model creation path cannot go past the installation limit', function () {
    machineQuotaSelfHosted(2);
    $workspace = Workspace::factory()->create();
    Machine::factory()->for($workspace)->count(2)->create();

    expect(fn () => Machine::factory()->for($workspace)->create())
        ->toThrow(MachineLimitReached::class);
});

test('a package machine does not use a place and can still join when the install is full', function () {
    machineQuotaSelfHosted(2);
    $workspace = Workspace::factory()->create();
    Machine::factory()->for($workspace)->count(2)->create();

    expect(app(MachineQuota::class)->canReserve())->toBeFalse();

    $hosted = Machine::factory()->for($workspace)->create(['hosted_by' => 'athelnos-agents']);

    expect($hosted->hosted_by)->toBe('athelnos-agents')
        ->and(app(MachineQuota::class)->used())->toBe(2);
});

test('lowering the license never removes machines that are already connected', function () {
    machineQuotaSelfHosted(5);
    $workspace = Workspace::factory()->create();
    Machine::factory()->for($workspace)->count(4)->create();

    machineQuotaSelfHosted(2);

    expect(Machine::query()->count())->toBe(4)
        ->and(app(MachineQuota::class)->used())->toBe(4)
        ->and(app(MachineQuota::class)->canReserve())->toBeFalse();
});

test('billing shows the installation limit only to the install admin, and the local count to everyone', function () {
    machineQuotaSelfHosted(5);
    $admin = Workspace::factory()->create();
    $other = Workspace::factory()->create();
    Machine::factory()->for($other)->create();
    Machine::factory()->for($admin)->create();

    $this->actingAs($admin->owner);
    $summary = $admin->billingSummary();

    expect($summary['selfHosted'])->toBeTrue()
        ->and($summary['machineLimit'])->toBe(5)
        ->and($summary['machineCount'])->toBe(1)
        ->and($summary['canAddMachine'])->toBeTrue();

    $this->actingAs($other->owner);
    $summary = $other->billingSummary();

    // Not the install admin: the installation total isn't this workspace's.
    expect($summary['machineLimit'])->toBeNull()
        ->and($summary['machineCount'])->toBe(1);

    $this->actingAs($admin->owner);
    Machine::factory()->for($admin)->count(3)->create();

    expect($admin->billingSummary()['canAddMachine'])->toBeFalse()
        ->and($admin->billingSummary()['machineCount'])->toBe(4);
});

test('billing counts a waiting command as a place in use', function () {
    machineQuotaSelfHosted(2);
    $workspace = Workspace::factory()->create();
    Machine::factory()->for($workspace)->create();
    DaemonEnrolment::query()->create([
        'workspace_id' => $workspace->id,
        'token_hash' => str_repeat('e', 64),
        'expires_at' => now()->addMinutes(15),
    ]);

    $summary = $workspace->billingSummary($workspace->owner);

    expect($summary['canAddMachine'])->toBeFalse();
});

test('MCP keeps the workspace count local and never exposes the installation limit', function () {
    machineQuotaSelfHosted(7);
    $mine = Workspace::factory()->create();
    $theirs = Workspace::factory()->create();
    Machine::factory()->for($mine)->create();
    Machine::factory()->for($theirs)->create();

    $key = mcpKey($mine);
    $result = mcpCall($mine, $key, 'get_workspace');

    expect($result['error'])->toBeFalse()
        ->and($result['data']['workspace']['machineLimit'])->toBeNull()
        ->and($result['data']['counts']['machines'])->toBe(1);
});

test('the cloud edition keeps its per-workspace plan limit', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    Machine::factory()->for($workspace)->count(Plan::Pro->machineLimit())->create();

    expect($workspace->canAddMachine())->toBeFalse()
        ->and($workspace->billingSummary()['machineLimit'])->toBe(Plan::Pro->machineLimit())
        ->and($workspace->billingSummary()['machineCount'])->toBe(Plan::Pro->machineLimit());
});
