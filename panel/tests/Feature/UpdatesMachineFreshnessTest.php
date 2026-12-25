<?php

use App\Mcp\Tools\Machine\ListPackageUpdates;
use App\Mcp\Tools\MachineTools;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\MachinePackageUpdate;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Machines\PackageUpdates;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => config()->set('mcp.groups', [MachineTools::class]));

function fleetUpdatesWorkspace(): Workspace
{
    return Workspace::factory()->create();
}

/** @param  array<string, mixed>  $attributes */
function fleetUpdatesMachine(Workspace $workspace, string $name, array $attributes = []): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => $name]);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'connected_at' => now()->subDay(),
        'daemon_version' => 'v0.1.1-pre.26',
        'updates_complete' => true,
        ...$attributes,
    ])->save();

    return $machine;
}

/**
 * @param  list<array{name: string, installed: string, candidate: string, security?: bool}>  $packages
 * @param  array<string, mixed>  $extra
 */
function fleetUpdatesCheck(Machine $machine, array $packages, ?CarbonImmutable $at = null, array $extra = []): DaemonJob
{
    $job = DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'kind' => 'package_updates',
        'state' => 'succeeded',
        'log' => [],
        'command' => ['job' => ['type' => 'package_updates', 'apply' => false, 'security_only' => false]],
        'result' => [
            'manager' => 'apt',
            'applied' => false,
            'held' => [],
            'reboot_required' => false,
            'packages' => array_map(fn (array $package) => [
                'name' => $package['name'],
                'installed' => $package['installed'],
                'candidate' => $package['candidate'],
                'security' => $package['security'] ?? false,
                'arch' => 'amd64',
            ], $packages),
            ...$extra,
        ],
        'finished_at' => $at ?? now()->subMinutes(5),
    ]);
    PackageUpdates::ingest($job);

    return $job;
}

function fleetUpdatesLegacyCheck(Machine $machine, string $name, CarbonImmutable $at): DaemonJob
{
    $line = "{$name}/noble-updates 2.0-1 amd64 [upgradable from: 1.0-1]";
    $job = DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'kind' => 'package_updates',
        'state' => 'succeeded',
        'log' => [],
        'command' => ['job' => ['type' => 'package_updates', 'apply' => false, 'security_only' => false]],
        'result' => [
            'manager' => 'apt',
            'applied' => false,
            'held' => [],
            'reboot_required' => false,
            'upgradable' => [$line],
            'security' => [$line],
        ],
        'finished_at' => $at,
    ]);
    PackageUpdates::ingest($job);

    return $job;
}

function fleetUpdatesFailedRefresh(Machine $machine, CarbonImmutable $at, string $secret): DaemonJob
{
    return DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'kind' => 'package_updates',
        'state' => 'failed',
        'log' => ["target {$secret} refused the connection"],
        'command' => ['job' => ['type' => 'package_updates', 'apply' => false, 'security_only' => false]],
        'error' => ['message' => "target {$secret} refused the connection", 'output_tail' => [$secret]],
        'finished_at' => $at,
    ]);
}

test('the workspace Updates page counts only current snapshots and keeps stale history labelled', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00', 'UTC'));
    $workspace = fleetUpdatesWorkspace();
    $current = fleetUpdatesMachine($workspace, 'a-current');
    $stale = fleetUpdatesMachine($workspace, 'b-stale');
    $unknown = fleetUpdatesMachine($workspace, 'c-unknown');
    $never = fleetUpdatesMachine($workspace, 'd-never', [
        'updates_count' => 1,
        'security_updates_count' => 1,
        'reboot_required' => true,
    ]);

    $currentCheck = fleetUpdatesCheck($current, [
        ['name' => 'openssl', 'installed' => '3.0.13-3.4', 'candidate' => '3.0.13-3.5', 'security' => true],
        ['name' => 'vim', 'installed' => '9.1.0-1', 'candidate' => '9.1.0-2'],
    ], now()->subMinutes(5));
    fleetUpdatesCheck($stale, [
        ['name' => 'curl', 'installed' => '8.5.0-1', 'candidate' => '8.5.0-2', 'security' => true],
        ['name' => 'nginx', 'installed' => '1.24-1', 'candidate' => '1.24-2'],
    ], now()->subHours(2), ['reboot_required' => true]);
    $failed = fleetUpdatesFailedRefresh($stale, now()->subMinutes(5), 'SUPER_SECRET_REFRESH_TOKEN');
    fleetUpdatesLegacyCheck($unknown, 'wget', now()->subMinutes(10));
    MachinePackageUpdate::query()->create([
        'machine_id' => $never->id,
        'name' => 'zsh',
        'installed' => '5.9-1',
        'candidate' => '5.9-2',
        'security' => true,
    ]);

    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);

    $this->actingAs($viewer)->get($workspace->url().'/updates')->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/Updates')
            ->where('summary.updates', 2)
            ->where('summary.packages', 2)
            ->where('summary.security', 1)
            ->where('summary.machines', 1)
            ->where('summary.total', 4)
            ->where('summary.unchecked', 1)
            ->where('summary.rebootRequired', 0)
            ->where('summary.restartNeeded', 0)
            ->where('summary.checkedAt', $currentCheck->finished_at->toIso8601String())
            ->where('summary.newestCheck', $currentCheck->finished_at->toIso8601String())
            ->where('summary.oldestCurrentCheck', $currentCheck->finished_at->toIso8601String())
            ->where('summary.newestCurrentCheck', $currentCheck->finished_at->toIso8601String())
            ->where('summary.freshness', ['current' => 1, 'stale' => 1, 'unknown' => 1, 'never' => 1])
            ->where('security.updates', 1)
            ->where('security.packages', 1)
            ->where('packages', fn ($packages) => collect($packages)->pluck('name')->all() === ['openssl', 'vim'])
            ->where('machines.0.name', 'a-current')
            ->where('machines.0.updates', 2)
            ->where('machines.0.security', 1)
            ->where('machines.0.rebootRequired', false)
            ->where('machines.0.freshness.state', 'current')
            ->where('machines.0.refresh', ['state' => 'idle', 'reason' => null, 'jobId' => null])
            ->where('machines.1.name', 'b-stale')
            ->where('machines.1.updates', 2)
            ->where('machines.1.security', 1)
            ->where('machines.1.rebootRequired', true)
            ->where('machines.1.checkedAt', now()->subHours(2)->toIso8601String())
            ->where('machines.1.freshness.state', 'stale')
            ->where('machines.1.freshness.reason', 'refresh_failed')
            ->where('machines.1.refresh', ['state' => 'failed', 'reason' => 'failed', 'jobId' => $failed->id])
            ->where('machines.2.name', 'c-unknown')
            ->where('machines.2.updates', 1)
            ->where('machines.2.freshness.state', 'unknown')
            ->where('machines.2.freshness.reason', 'incomplete_result')
            ->where('machines.3.name', 'd-never')
            ->where('machines.3.updates', 1)
            ->where('machines.3.security', 1)
            ->where('machines.3.rebootRequired', true)
            ->where('machines.3.freshness.state', 'never')
            ->where('machines.3.freshness.reason', 'never_checked')
            ->where('machines.3.refresh', ['state' => 'idle', 'reason' => null, 'jobId' => null])
            ->where('machines', fn ($machines) => ! str_contains(json_encode($machines), 'SUPER_SECRET_REFRESH_TOKEN'))
            ->etc());
});

test('the Updates page and MCP stay inside the workspace and keep viewers read-only', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00', 'UTC'));
    $workspace = fleetUpdatesWorkspace();
    $other = fleetUpdatesWorkspace();
    $machine = fleetUpdatesMachine($workspace, 'a-web');
    $foreign = fleetUpdatesMachine($other, 'b-web');
    fleetUpdatesCheck($machine, [
        ['name' => 'openssl', 'installed' => '3.0.13-3.4', 'candidate' => '3.0.13-3.5', 'security' => true],
    ], now()->subMinutes(5));
    fleetUpdatesCheck($foreign, [
        ['name' => 'nginx', 'installed' => '1.24-1', 'candidate' => '1.24-2'],
    ], now()->subMinutes(5));

    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);

    $this->actingAs($viewer)->get($workspace->url().'/updates')->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/Updates')
            ->where('summary.total', 1)
            ->where('summary.freshness', ['current' => 1, 'stale' => 0, 'unknown' => 0, 'never' => 0])
            ->where('machines.0.name', 'a-web')
            ->has('machines', 1)
            ->where('packages.0.name', 'openssl')
            ->has('packages', 1)
            ->etc());
    $this->actingAs($viewer)->postJson($workspace->url().'/updates/check')->assertForbidden();

    $data = mcpCall($workspace, mcpKey($workspace, $viewer), 'list_package_updates')['data'];
    expect(collect($data['machines'])->pluck('name')->all())->toBe(['a-web'])
        ->and(collect($data['packages'])->pluck('name')->all())->toBe(['openssl'])
        ->and($data['summary']['machines'])->toBe(1);
});

test('list_package_updates exposes freshness counts, keeps stale history out of active totals and uses safe reasons', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00', 'UTC'));
    $workspace = fleetUpdatesWorkspace();
    $current = fleetUpdatesMachine($workspace, 'a-current');
    $stale = fleetUpdatesMachine($workspace, 'b-stale');
    $never = fleetUpdatesMachine($workspace, 'c-never', [
        'updates_count' => 1,
        'security_updates_count' => 1,
        'reboot_required' => true,
    ]);

    $currentCheck = fleetUpdatesCheck($current, [
        ['name' => 'openssl', 'installed' => '3.0.13-3.4', 'candidate' => '3.0.13-3.5', 'security' => true],
        ['name' => 'curl', 'installed' => '8.5.0-1', 'candidate' => '8.5.0-2'],
    ], now()->subMinutes(5));
    fleetUpdatesCheck($stale, [
        ['name' => 'nginx', 'installed' => '1.24-1', 'candidate' => '1.24-2', 'security' => true],
        ['name' => 'redis', 'installed' => '7.0-1', 'candidate' => '7.0-2'],
    ], now()->subHours(2), ['reboot_required' => true]);
    $failed = fleetUpdatesFailedRefresh($stale, now()->subMinutes(5), 'SUPER_SECRET_TARGET_CREDENTIAL');
    MachinePackageUpdate::query()->create([
        'machine_id' => $never->id,
        'name' => 'zsh',
        'installed' => '5.9-1',
        'candidate' => '5.9-2',
        'security' => true,
    ]);

    $result = mcpCall($workspace, mcpKey($workspace), 'list_package_updates');
    expect($result['error'])->toBeFalse();
    $data = $result['data'];
    expect($data['summary'])->toMatchArray([
        'updates' => 2,
        'packages' => 2,
        'security' => 1,
        'machinesWithUpdates' => 1,
        'machines' => 3,
        'neverChecked' => 1,
        'rebootRequired' => 0,
        'oldestCheck' => $currentCheck->finished_at->toIso8601String(),
        'oldestCurrentCheck' => $currentCheck->finished_at->toIso8601String(),
        'newestCurrentCheck' => $currentCheck->finished_at->toIso8601String(),
        'freshness' => ['current' => 1, 'stale' => 1, 'unknown' => 0, 'never' => 1],
    ])
        ->and(collect($data['packages'])->pluck('name')->all())->toBe(['openssl', 'curl']);

    $rows = collect($data['machines'])->keyBy('name');
    expect($rows['a-current']['freshness']['state'])->toBe('current')
        ->and($rows['a-current']['refresh'])->toBe(['state' => 'idle', 'reason' => null, 'jobId' => null])
        ->and($rows['b-stale']['freshness'])->toMatchArray([
            'state' => 'stale',
            'reason' => 'refresh_failed',
            'estimated' => false,
        ])
        ->and($rows['b-stale']['refresh'])->toBe(['state' => 'failed', 'reason' => 'failed', 'jobId' => $failed->id])
        ->and($rows['b-stale'])->toMatchArray([
            'waiting' => 2,
            'security' => 1,
            'rebootRequired' => true,
        ])
        ->and($rows['c-never']['freshness'])->toMatchArray([
            'state' => 'never',
            'reason' => 'never_checked',
        ])
        ->and($rows['c-never'])->toMatchArray([
            'waiting' => null,
            'security' => null,
            'rebootRequired' => true,
        ])
        ->and(json_encode($data))->not->toContain('SUPER_SECRET_TARGET_CREDENTIAL');

    $filtered = mcpCall($workspace, mcpKey($workspace), 'list_package_updates', ['machine' => 'b-stale'])['data'];
    expect($filtered['packages'])->toBe([])
        ->and($filtered['summary']['updates'])->toBe(0)
        ->and($filtered['summary']['machines'])->toBe(1)
        ->and($filtered['summary']['freshness'])->toBe(['current' => 0, 'stale' => 1, 'unknown' => 0, 'never' => 0])
        ->and($filtered['machines'][0]['freshness']['state'])->toBe('stale');

    $description = (new ListPackageUpdates)->description();
    expect($description)
        ->toContain('freshness')
        ->toContain('current')
        ->toContain('stale')
        ->toContain('never')
        ->toContain('limit')
        ->toContain('safe codes');
});
