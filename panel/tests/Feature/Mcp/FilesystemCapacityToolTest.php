<?php

use App\Enums\Plan;
use App\Mcp\Scopes;
use App\Mcp\Tools\MachineTools;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function () {
    config()->set('mcp.groups', [MachineTools::class]);
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
});

function fsCapacityMcpNow(): Carbon
{
    return Carbon::parse('2026-12-25 12:00:00', 'UTC');
}

function fsCapacityMcpMachine(Workspace $workspace, string $name = 'web-1', array $attributes = []): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => $name, ...$attributes]);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'daemon_version' => 'v0.2.0',
    ])->save();

    return $machine;
}

/** @return array{0: Workspace, 1: Machine, 2: string, 3: string, 4: string} */
function fsCapacityMcpSetup(): array
{
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Acme']);
    $machine = fsCapacityMcpMachine($workspace);
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);

    return [
        $workspace,
        $machine,
        mcpKey($workspace),
        mcpKey($workspace, $viewer),
        mcpKey($workspace, scopes: [Scopes::READ]),
    ];
}

function fsCapacitySent(): int
{
    return collect(Http::recorded())->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/commands'))->count();
}

test('get_filesystem_capacity is a read tool for connections and viewers', function () {
    [$workspace, $machine, $ownerKey, $viewerKey, $readKey] = fsCapacityMcpSetup();

    $all = collect(mcpRequest($workspace, $ownerKey, 'tools/list')->json('result.tools'))->keyBy('name');
    expect($all)->toHaveKey('get_filesystem_capacity')
        ->and($all['get_filesystem_capacity']['annotations']['readOnlyHint'])->toBeTrue()
        ->and($all['get_filesystem_capacity']['annotations']['idempotentHint'])->toBeTrue();

    foreach ([$readKey, $viewerKey] as $key) {
        expect(collect(mcpRequest($workspace, $key, 'tools/list')->json('result.tools'))->pluck('name')->all())
            ->toContain('get_filesystem_capacity');
    }
});

test('get_filesystem_capacity reads the projection passively without facts becoming measurements', function () {
    $this->travelTo(fsCapacityMcpNow());
    [$workspace, $machine, $key] = fsCapacityMcpSetup();
    $machine->forceFill([
        'facts' => ['hostname' => 'box', 'disks' => [
            ['mount' => '/', 'device' => '/dev/vda1', 'fs_type' => 'ext4', 'total_bytes' => 100 << 30],
        ]],
        'filesystem_snapshot' => [['mount' => '/', 'used' => 40 << 30, 'total' => 100 << 30]],
        'filesystem_snapshot_at' => fsCapacityMcpNow()->subMinutes(20),
    ])->save();

    $result = mcpCall($workspace, $key, 'get_filesystem_capacity', ['machine' => 'web-1']);
    expect($result['error'])->toBeFalse()
        ->and($result['data'])->toMatchArray([
            'machine' => ['id' => $machine->id, 'name' => 'web-1'],
            'observedAt' => '2026-12-25T11:40:00+00:00',
            'ageSeconds' => 1200,
            'freshness' => 'stale',
        ])
        ->and($result['data']['filesystems'])->toBe([[
            'mount' => '/',
            'device' => '/dev/vda1',
            'fsType' => 'ext4',
            'totalBytes' => 100 << 30,
            'usedBytes' => 40 << 30,
            'availableBytes' => 60 << 30,
            'percent' => 40,
            'observedAt' => '2026-12-25T11:40:00+00:00',
        ]]);

    $factsOnly = fsCapacityMcpMachine($workspace, 'facts-only', ['facts' => ['hostname' => 'box', 'disks' => [
        ['mount' => '/', 'device' => '/dev/vda1', 'fs_type' => 'ext4', 'total_bytes' => 100 << 30],
    ]]]);
    $unknown = mcpCall($workspace, $key, 'get_filesystem_capacity', ['machine' => 'facts-only']);
    expect($unknown['error'])->toBeFalse()
        ->and($unknown['data'])->toMatchArray([
            'observedAt' => null,
            'ageSeconds' => null,
            'freshness' => 'unknown',
            'filesystems' => [],
        ]);

    $otherWorkspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $theirs = fsCapacityMcpMachine($otherWorkspace, 'theirs');
    expect(mcpCall($workspace, $key, 'get_filesystem_capacity', ['machine' => 'theirs']))->error->toBeTrue()
        ->and(mcpCall($workspace, $key, 'get_filesystem_capacity', ['machine' => (string) $theirs->id]))->error->toBeTrue();

    expect(DaemonJob::query()->count())->toBe(0)
        ->and(fsCapacitySent())->toBe(0);
});

test('get_disk_usage reads status with workspace read and dispatches with write and manage permission', function () {
    $this->travelTo(fsCapacityMcpNow());
    [$workspace, $machine, $ownerKey, $viewerKey, $readKey] = fsCapacityMcpSetup();
    $job = DaemonJob::query()->forceCreate([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'kind' => 'disk_usage',
        'state' => 'succeeded',
        'result' => ['path' => '/', 'total' => 100, 'used' => 90, 'available' => 10, 'complete' => false, 'seconds' => 3.25],
        'created_at' => fsCapacityMcpNow()->subSeconds(70),
        'updated_at' => fsCapacityMcpNow()->subSeconds(10),
        'finished_at' => fsCapacityMcpNow()->subSeconds(10),
    ]);

    foreach ([$viewerKey, $readKey] as $key) {
        $status = mcpCall($workspace, $key, 'get_disk_usage', ['machine' => 'web-1', 'job' => $job->id]);
        expect($status['error'])->toBeFalse()
            ->and($status['data'])->toMatchArray([
                'mode' => 'status',
                'state' => 'succeeded',
                'finished' => true,
                'requestedAt' => '2026-12-25T11:58:50+00:00',
                'finishedAt' => '2026-12-25T11:59:50+00:00',
                'activeAgeSeconds' => null,
                'resultAgeSeconds' => 10,
                'durationSeconds' => 3.25,
                'partial' => true,
            ]);
    }

    $viewerDispatch = mcpCall($workspace, $viewerKey, 'get_disk_usage', ['machine' => 'web-1']);
    expect($viewerDispatch['error'])->toBeTrue()
        ->and($viewerDispatch['text'])->toContain('doesn’t allow that');

    $readDispatch = mcpCall($workspace, $readKey, 'get_disk_usage', ['machine' => 'web-1']);
    expect($readDispatch['error'])->toBeTrue()
        ->and($readDispatch['text'])->toContain('read-only');

    expect(DaemonJob::query()->count())->toBe(1)
        ->and(fsCapacitySent())->toBe(0);

    $dispatched = mcpCall($workspace, $ownerKey, 'get_disk_usage', ['machine' => 'web-1']);
    expect($dispatched['error'])->toBeFalse()
        ->and($dispatched['data'])->toMatchArray(['mode' => 'dispatch', 'state' => 'queued', 'finished' => false])
        ->and($dispatched['data'])->toHaveKeys(['jobId', 'requestedAt', 'activeAgeSeconds', 'resultAgeSeconds', 'durationSeconds', 'partial'])
        ->and($dispatched['data']['durationSeconds'])->toBeNull()
        ->and($dispatched['data']['partial'])->toBeNull()
        ->and(DaemonJob::query()->count())->toBe(2)
        ->and(fsCapacitySent())->toBe(1);
});
