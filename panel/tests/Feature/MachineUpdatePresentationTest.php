<?php

use App\Mcp\Tools\MachineTools;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Machines\PackageUpdates;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => config()->set('mcp.groups', [MachineTools::class]));

function updatePresentationMachine(Workspace $workspace, string $name = 'web-1'): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => $name]);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'connected_at' => now()->subDay(),
        'disconnected_at' => null,
        'daemon_version' => 'v0.1.1-pre.26',
        'updates_complete' => true,
    ])->save();

    return $machine;
}

/** @param list<array{name: string, installed: string, candidate: string, security?: bool}> $packages */
function updatePresentationRead(Machine $machine, array $packages, bool $reboot = false, ?CarbonImmutable $finishedAt = null): DaemonJob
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
            'packages' => array_map(fn (array $package) => [
                'name' => $package['name'],
                'installed' => $package['installed'],
                'candidate' => $package['candidate'],
                'security' => $package['security'] ?? false,
                'arch' => 'amd64',
            ], $packages),
            'reboot_required' => $reboot,
            'held' => [],
        ],
        'finished_at' => $finishedAt ?? now()->subMinutes(5),
    ]);
    PackageUpdates::ingest($job);

    return $job;
}

test('machine detail and get_machine show a missing update check without calling it current', function () {
    $workspace = Workspace::factory()->create();
    $machine = updatePresentationMachine($workspace);
    $key = mcpKey($workspace);

    $this->actingAs($workspace->owner)
        ->get($workspace->url().'/machines/'.$machine->id)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/MachineShow')
            ->where('overview.updates.count', 0)
            ->where('overview.updates.security', 0)
            ->where('overview.updates.checkedAt', null)
            ->where('overview.updates.rebootRequired', false)
            ->where('overview.updates.freshness', [
                'state' => 'never',
                'reason' => 'never_checked',
                'ageSeconds' => null,
                'estimated' => false,
            ])
            ->where('overview.updates.refresh', [
                'state' => 'idle',
                'reason' => null,
                'jobId' => null,
            ])
            ->etc());

    $result = mcpCall($workspace, $key, 'get_machine', ['machine' => $machine->name]);
    expect($result['error'])->toBeFalse();

    $updates = $result['data']['osUpdates'];
    expect($updates['freshness'])->toBe([
        'state' => 'never',
        'reason' => 'never_checked',
        'ageSeconds' => null,
        'estimated' => false,
    ])
        ->and($updates['refresh'])->toBe([
            'state' => 'idle',
            'reason' => null,
            'jobId' => null,
        ])
        ->and($updates)->toMatchArray([
            'checkedAt' => null,
            'waiting' => null,
            'security' => null,
            'rebootRequired' => false,
            'servicesToRestart' => [],
            'held' => [],
            'complete' => true,
        ]);
});

test('stale cached updates stay stale with historical counts and reboot on machine detail and get_machine', function () {
    $workspace = Workspace::factory()->create();
    $machine = updatePresentationMachine($workspace);
    $key = mcpKey($workspace);

    updatePresentationRead($machine, [
        ['name' => 'openssl', 'installed' => '3.0.13-0ubuntu3.4', 'candidate' => '3.0.13-0ubuntu3.5', 'security' => true],
        ['name' => 'curl', 'installed' => '8.5.0-2ubuntu10.5', 'candidate' => '8.5.0-2ubuntu10.6'],
    ], reboot: true, finishedAt: now()->subHours(2));

    $install = DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'kind' => 'package_install',
        'state' => 'succeeded',
        'log' => [],
        'command' => ['job' => ['type' => 'package_install', 'packages' => ['curl']]],
        'result' => ['manager' => 'apt', 'applied' => true, 'reboot_required' => true, 'packages' => [], 'held' => []],
        'finished_at' => now()->subMinutes(10),
    ]);
    PackageUpdates::ingest($install, followUp: false);

    $this->actingAs($workspace->owner)
        ->get($workspace->url().'/machines/'.$machine->id)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/MachineShow')
            ->where('overview.updates.count', 1)
            ->where('overview.updates.security', 1)
            ->where('overview.updates.rebootRequired', true)
            ->where('overview.updates.freshness', function ($freshness) {
                $freshness = $freshness instanceof Collection ? $freshness->all() : $freshness;

                return is_array($freshness)
                    && array_keys($freshness) === ['state', 'reason', 'ageSeconds', 'estimated']
                    && $freshness['state'] === 'stale'
                    && $freshness['reason'] === 'install_completed'
                    && $freshness['estimated'] === true
                    && is_int($freshness['ageSeconds'])
                    && $freshness['ageSeconds'] >= 7100
                    && $freshness['ageSeconds'] < 7400;
            })
            ->where('overview.updates.refresh', [
                'state' => 'idle',
                'reason' => null,
                'jobId' => null,
            ])
            ->etc());

    $result = mcpCall($workspace, $key, 'get_machine', ['machine' => $machine->name]);
    expect($result['error'])->toBeFalse();

    $updates = $result['data']['osUpdates'];
    expect($updates['freshness']['state'])->toBe('stale')
        ->and($updates['freshness']['reason'])->toBe('install_completed')
        ->and($updates['freshness']['estimated'])->toBeTrue()
        ->and($updates['freshness']['ageSeconds'])->toBeInt()
        ->and($updates['refresh'])->toBe([
            'state' => 'idle',
            'reason' => null,
            'jobId' => null,
        ])
        ->and($updates)->toMatchArray([
            'waiting' => 1,
            'security' => 1,
            'rebootRequired' => true,
            'complete' => true,
        ]);
    expect($updates['checkedAt'])->not->toBeNull();
});

test('failed refresh exposes safe code reasons without raw job errors on machine detail and get_machine', function () {
    $workspace = Workspace::factory()->create();
    $machine = updatePresentationMachine($workspace);
    $key = mcpKey($workspace);
    $secret = 'SUPER_SECRET_TARGET_CREDENTIAL';

    updatePresentationRead($machine, [
        ['name' => 'openssl', 'installed' => '3.0.13-0ubuntu3.4', 'candidate' => '3.0.13-0ubuntu3.5', 'security' => true],
    ], finishedAt: now()->subHours(2));

    $failed = DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'kind' => 'package_updates',
        'state' => 'failed',
        'log' => ["target {$secret} refused the connection"],
        'command' => ['job' => ['type' => 'package_updates', 'apply' => false, 'security_only' => false]],
        'error' => ['message' => "target {$secret} refused the connection", 'output_tail' => [$secret]],
        'finished_at' => now()->subMinutes(5),
    ]);

    $this->actingAs($workspace->owner)
        ->get($workspace->url().'/machines/'.$machine->id)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/MachineShow')
            ->where('overview.updates', function ($updates) use ($failed, $secret): bool {
                $updates = $updates instanceof Collection ? $updates->all() : $updates;

                return is_array($updates)
                    && $updates['freshness']['state'] === 'stale'
                    && $updates['freshness']['reason'] === 'refresh_failed'
                    && $updates['freshness']['estimated'] === false
                    && $updates['refresh'] === [
                        'state' => 'failed',
                        'reason' => 'failed',
                        'jobId' => $failed->id,
                    ]
                    && ! str_contains(json_encode($updates), $secret);
            })
            ->etc());

    $result = mcpCall($workspace, $key, 'get_machine', ['machine' => $machine->name]);
    expect($result['error'])->toBeFalse();

    $updates = $result['data']['osUpdates'];
    expect($updates['freshness']['state'])->toBe('stale')
        ->and($updates['freshness']['reason'])->toBe('refresh_failed')
        ->and($updates['freshness']['estimated'])->toBeFalse()
        ->and($updates['refresh'])->toBe([
            'state' => 'failed',
            'reason' => 'failed',
            'jobId' => $failed->id,
        ])
        ->and(str_contains(json_encode($updates), $secret))->toBeFalse();
});

test('a valid fresh zero-update check is current on detail while list_machines keeps its legacy row and skips jobs', function () {
    $workspace = Workspace::factory()->create();
    $machine = updatePresentationMachine($workspace);
    $key = mcpKey($workspace);

    $job = updatePresentationRead($machine, [], finishedAt: now()->subMinutes(5));

    $this->actingAs($workspace->owner)
        ->get($workspace->url().'/machines/'.$machine->id)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/MachineShow')
            ->where('overview.updates.count', 0)
            ->where('overview.updates.security', 0)
            ->where('overview.updates.rebootRequired', false)
            ->where('overview.updates.freshness.state', 'current')
            ->where('overview.updates.freshness.reason', 'checked_recently')
            ->where('overview.updates.freshness.estimated', false)
            ->where('overview.updates.freshness.ageSeconds', fn (int $age) => $age >= 0 && $age < 600)
            ->where('overview.updates.refresh', [
                'state' => 'idle',
                'reason' => null,
                'jobId' => null,
            ])
            ->etc());

    $result = mcpCall($workspace, $key, 'get_machine', ['machine' => $machine->name]);
    expect($result['error'])->toBeFalse();

    $updates = $result['data']['osUpdates'];
    expect($updates['freshness']['state'])->toBe('current')
        ->and($updates['freshness']['reason'])->toBe('checked_recently')
        ->and($updates['freshness']['estimated'])->toBeFalse()
        ->and($updates['refresh'])->toBe([
            'state' => 'idle',
            'reason' => null,
            'jobId' => null,
        ])
        ->and($updates)->toMatchArray([
            'waiting' => 0,
            'security' => 0,
            'rebootRequired' => false,
            'servicesToRestart' => [],
            'held' => [],
            'complete' => true,
        ]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $list = mcpCall($workspace, $key, 'list_machines');
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    expect($list['error'])->toBeFalse();
    $row = collect($list['data']['machines'])->firstWhere('name', $machine->name);
    expect($row['osUpdates'])->toMatchArray([
        'checkedAt' => $job->finished_at->toIso8601String(),
        'waiting' => 0,
        'security' => 0,
        'rebootRequired' => false,
        'servicesToRestart' => [],
        'held' => [],
        'complete' => true,
    ])
        ->and(array_key_exists('freshness', $row['osUpdates']))->toBeFalse()
        ->and(array_key_exists('refresh', $row['osUpdates']))->toBeFalse()
        ->and($queries->filter(fn (string $query) => str_contains($query, 'daemon_jobs'))->all())->toBe([]);
});
