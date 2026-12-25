<?php

use App\Enums\Plan;
use App\Mcp\Scopes;
use App\Mcp\Tools\MachineTools;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\ExpectedMount;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\Workspace;
use App\Notifications\MonitorAlert;
use App\Support\Health\MachineWatcher;
use App\Support\Health\WorkspaceHealth;
use App\Support\Machines\ExpectedMountSettings;
use App\Support\Machines\MachineDataEraser;
use App\Support\Machines\MountHealth;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    config()->set('mcp.groups', [MachineTools::class]);
    Http::fake();
});

function mountHealthNow(): Carbon
{
    return Carbon::parse('2026-12-25 12:00:00', 'UTC');
}

/** @param  array<string, mixed>  $attributes */
function mountHealthMachine(Workspace $workspace, string $name = 'web-1', array $attributes = []): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => $name, ...$attributes]);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'daemon_version' => 'v0.2.0',
    ])->save();

    return $machine;
}

/** @param  list<array<string, mixed>>  $envelopes */
function mountHealthIngest(Machine $machine, array $envelopes): void
{
    test()->postJson(
        '/api/gateway/machines/'.$machine->uid.'/ingest',
        ['envelopes' => $envelopes],
        ['X-Gateway-Secret' => 'test-gateway-secret'],
    )->assertOk();
}

/** @param  list<array<string, mixed>>  $disks */
function mountHealthTelemetry(Machine $machine, array $disks, ?int $ts = null, array $sample = []): void
{
    mountHealthIngest($machine, [[
        'v' => 1,
        'kind' => 'telemetry',
        'payload' => ['samples' => [[
            'ts' => $ts ?? now()->getTimestamp(),
            'cpu_percent' => 1,
            'mem_used' => 1,
            'disks' => $disks,
            ...$sample,
        ]]],
    ]]);
}

/** @param  array<string, mixed>  $overrides */
function mountHealthExpected(Workspace $workspace, string $path, array $overrides = []): ExpectedMount
{
    return ExpectedMountSettings::save($workspace, array_replace([
        'mountPath' => $path,
        'fsType' => 'local',
    ], $overrides));
}

/** @return array<string, int|string> */
function mountHealthDisk(string $path, int $usedBytes, int $freeBytes, ?int $inodesUsed = null, ?int $inodesFree = null): array
{
    $disk = ['mount' => $path, 'used_bytes' => $usedBytes, 'free_bytes' => $freeBytes];
    if ($inodesUsed !== null && $inodesFree !== null) {
        $disk['inodes_used'] = $inodesUsed;
        $disk['inodes_free'] = $inodesFree;
    }

    return $disk;
}

test('mount probe ingestion projects distinct missing, unreachable, hung, low-space and inode-low states', function () {
    $this->travelTo(mountHealthNow());
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Acme']);
    $machine = mountHealthMachine($workspace);
    $now = mountHealthNow()->getTimestamp();

    foreach (['/mnt/missing', '/mnt/unreachable', '/mnt/hung', '/mnt/space', '/mnt/inode', '/mnt/ok'] as $path) {
        mountHealthExpected($workspace, $path, $path === '/mnt/unreachable' ? ['fsType' => 'cifs', 'source' => '//nas/share'] : []);
    }

    mountHealthIngest($machine, [
        [
            'v' => 1,
            'kind' => 'mount_probes',
            'payload' => ['probes' => [
                ['mount' => '/mnt/missing', 'state' => 'missing', 'observed_at' => $now],
                ['mount' => '/mnt/unreachable', 'state' => 'unreachable', 'observed_at' => $now, 'error' => 'No route to host'],
                ['mount' => '/mnt/hung', 'state' => 'hung', 'observed_at' => $now, 'timeout_seconds' => 5, 'error' => 'mount probe timed out after 5s'],
                ['mount' => '/mnt/ok', 'state' => 'ok', 'observed_at' => $now, 'latency_ms' => 3],
            ]],
        ],
        [
            'v' => 1,
            'kind' => 'telemetry',
            'payload' => ['samples' => [[
                'ts' => $now,
                'cpu_percent' => 2,
                'mem_used' => 1,
                'disks' => [
                    mountHealthDisk('/mnt/space', 88 << 30, 12 << 30),
                    mountHealthDisk('/mnt/inode', 40 << 30, 60 << 30, 96, 4),
                    mountHealthDisk('/mnt/ok', 50 << 30, 50 << 30),
                ],
            ]]],
        ],
    ]);

    $machine->refresh();
    expect($machine->mount_snapshot_at?->toIso8601String())->toBe('2026-12-25T12:00:00+00:00')
        ->and($machine->mount_probe_snapshot_at?->toIso8601String())->toBe('2026-12-25T12:00:00+00:00');

    $health = MountHealth::of($machine);
    expect($health['checkMethod'])->toBe('bounded_mount_probe')
        ->and($health['usesTcp445'])->toBeFalse()
        ->and($health['timeoutSeconds'])->toBe(5)
        ->and($health['freshness'])->toBe('fresh')
        ->and($health['counts'])->toBe(['total' => 6, 'ok' => 1, 'problems' => 5])
        ->and($health['ageSeconds'])->toBe(0)
        ->and(array_column($health['mounts'], 'state', 'mount'))->toBe([
            '/mnt/hung' => 'hung',
            '/mnt/inode' => 'inode-low',
            '/mnt/missing' => 'missing',
            '/mnt/ok' => 'ok',
            '/mnt/space' => 'low-space',
            '/mnt/unreachable' => 'unreachable',
        ]);

    $mounts = collect($health['mounts'])->keyBy('mount');
    expect($mounts['/mnt/missing']['severity'])->toBe('critical')
        ->and($mounts['/mnt/missing']['probeState'])->toBe('missing')
        ->and($mounts['/mnt/unreachable']['severity'])->toBe('critical')
        ->and($mounts['/mnt/unreachable']['source'])->toBe('//nas/share')
        ->and($mounts['/mnt/unreachable']['reason'])->toBe('No route to host')
        ->and($mounts['/mnt/hung']['severity'])->toBe('critical')
        ->and($mounts['/mnt/hung']['reason'])->toBe('mount probe timed out after 5s')
        ->and($mounts['/mnt/space']['severity'])->toBe('warning')
        ->and($mounts['/mnt/space']['percent'])->toBe(88)
        ->and($mounts['/mnt/inode']['severity'])->toBe('critical')
        ->and($mounts['/mnt/inode']['inodePercent'])->toBe(96)
        ->and($mounts['/mnt/ok']['severity'])->toBe('ok')
        ->and($mounts['/mnt/ok']['reason'])->toBeNull();

    $this->actingAs($workspace->owner)
        ->get($workspace->url().'/machines/'.$machine->id)
        ->assertInertia(fn (Assert $page) => $page
            ->where('machine.mountHealth.counts.total', 6)
            ->where('machine.mountHealth.counts.problems', 5)
            ->where('machine.mountHealth.freshness', 'fresh')
            ->where('machine.mountHealth.mounts.0.state', 'hung')
            ->where('machine.mountHealth.mounts.3.state', 'ok'));

    $this->actingAs($workspace->owner)
        ->getJson($workspace->url().'/machines/'.$machine->id.'/mounts')
        ->assertOk()
        ->assertJsonPath('counts.total', 6)
        ->assertJsonPath('mounts.4.state', 'low-space')
        ->assertJsonPath('usesTcp445', false);

    $key = mcpKey($workspace);
    $mcp = mcpCall($workspace, $key, 'get_mount_health', ['machine' => 'web-1']);
    expect($mcp['error'])->toBeFalse()
        ->and($mcp['data']['machine'])->toBe(['id' => $machine->id, 'name' => 'web-1'])
        ->and($mcp['data']['counts'])->toBe(['total' => 6, 'ok' => 1, 'problems' => 5])
        ->and($mcp['data']['mounts'][2]['state'])->toBe('missing');

    $detail = mcpCall($workspace, $key, 'get_machine', ['machine' => 'web-1']);
    expect($detail['error'])->toBeFalse()
        ->and($detail['data']['mountHealth']['counts']['total'])->toBe(6)
        ->and($detail['data']['mountHealth']['mounts'][1]['state'])->toBe('inode-low');

    [, $apiKey] = McpToken::issueKey($workspace, $workspace->owner, 'CI', Scopes::ALL, McpToken::API);
    $this->withHeader('Authorization', 'Bearer '.$apiKey)
        ->getJson('/api/v1/machines/'.$machine->id)
        ->assertOk()
        ->assertJsonPath('data.mountHealth.counts.total', 6)
        ->assertJsonPath('data.mountHealth.mounts.2.state', 'missing');

    $issues = collect(app(WorkspaceHealth::class)->forMachine($machine))->keyBy('id');
    $mountIssue = $issues->get('machine-'.$machine->id.'-mount-'.substr(sha1('/mnt/unreachable'), 0, 12));
    expect($mountIssue)->not->toBeNull()
        ->and($mountIssue['severity'])->toBe(WorkspaceHealth::CRITICAL)
        ->and($mountIssue['title'])->toContain('mount /mnt/unreachable is unreachable')
        ->and($mountIssue['detail'])->toContain('No route to host');
});

test('per-mount thresholds and hysteresis drive watcher alerts and recovery', function () {
    Notification::fake();
    $this->travelTo(mountHealthNow());
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Acme']);
    $machine = mountHealthMachine($workspace);
    mountHealthExpected($workspace, '/srv/data', [
        'warningPercent' => 70,
        'criticalPercent' => 80,
        'clearPercent' => 65,
    ]);

    $watch = fn () => app(MachineWatcher::class)->run();
    $sample = function (int $percent) use ($machine): void {
        $used = $percent << 20;
        $total = 100 << 20;
        mountHealthTelemetry($machine, [mountHealthDisk('/srv/data', $used, $total - $used)]);
    };

    $sample(72);
    expect($watch())->toBe(1);
    $machine->refresh();
    expect($machine->alert_state['expected_mounts']['/srv/data']['state'])->toBe('low-space')
        ->and($machine->alert_state['expected_mounts']['/srv/data']['severity'])->toBe('warning')
        ->and(Activity::query()->where('action', 'machine.mount')->count())->toBe(1);
    Notification::assertSentTo($workspace->owner, MonitorAlert::class, fn (MonitorAlert $n) => $n->subject === 'web-1’s mount /srv/data is low on space');

    $this->travel(1)->seconds();
    $sample(85);
    expect($watch())->toBe(1);
    $machine->refresh();
    expect($machine->alert_state['expected_mounts']['/srv/data']['severity'])->toBe('critical')
        ->and(Activity::query()->where('action', 'machine.mount')->count())->toBe(2);

    $this->travel(1)->seconds();
    $sample(72);
    expect($watch())->toBe(0);
    $machine->refresh();
    expect($machine->alert_state['expected_mounts']['/srv/data']['state'])->toBe('low-space');

    $this->travel(1)->seconds();
    $sample(64);
    expect($watch())->toBe(1);
    $machine->refresh();
    expect($machine->alert_state['expected_mounts']['/srv/data']['state'])->toBe('ok')
        ->and(Activity::query()->where('action', 'machine.mount_ok')->count())->toBe(1);
    Notification::assertSentTo($workspace->owner, MonitorAlert::class, fn (MonitorAlert $n) => $n->subject === 'web-1’s mount /srv/data is ok again');

    $this->travel(1)->seconds();
    $sample(72);
    expect($watch())->toBe(1)
        ->and($machine->fresh()->alert_state['expected_mounts']['/srv/data']['state'])->toBe('low-space');

    $inodeWorkspace = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Inode']);
    $inodeMachine = mountHealthMachine($inodeWorkspace, 'inode-1');
    mountHealthExpected($inodeWorkspace, '/srv/inodes', [
        'inodeWarningPercent' => 60,
        'inodeCriticalPercent' => 70,
        'inodeClearPercent' => 50,
    ]);
    mountHealthTelemetry($inodeMachine, [mountHealthDisk('/srv/inodes', 10 << 20, 90 << 20, 75, 25)]);
    expect(MountHealth::of($inodeMachine->refresh())['mounts'][0])->toMatchArray([
        'state' => 'inode-low',
        'severity' => 'critical',
        'inodePercent' => 75,
    ]);
});

test('mount probes are bounded, stale observations become hung and telemetry ingestion is never blocked', function () {
    $this->travelTo(mountHealthNow());
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Acme']);
    $machine = mountHealthMachine($workspace);
    $now = mountHealthNow()->getTimestamp();

    mountHealthExpected($workspace, '/mnt/bounded', ['timeoutSeconds' => 7, 'staleAfterSeconds' => 120]);
    mountHealthExpected($workspace, '/mnt/stale', ['fsType' => 'nfs', 'timeoutSeconds' => 2, 'staleAfterSeconds' => 30]);

    mountHealthIngest($machine, [
        [
            'v' => 1,
            'kind' => 'telemetry',
            'payload' => ['samples' => [[
                'ts' => $now,
                'cpu_percent' => 33,
                'mem_used' => 1,
                'disks' => [
                    mountHealthDisk('/mnt/bounded', 50 << 20, 50 << 20),
                    mountHealthDisk('/mnt/stale', 50 << 20, 50 << 20),
                ],
            ]]],
        ],
        [
            'v' => 1,
            'kind' => 'mount_probes',
            'payload' => ['probes' => [
                ['mount' => '/mnt/bounded', 'state' => 'hung', 'observed_at' => $now, 'timeout_seconds' => 999, 'latency_ms' => 999999, 'error' => "timed out\n\0".str_repeat('e', 300)],
                ['mount' => '/mnt/stale', 'state' => 'ok', 'observed_at' => $now],
                ['mount' => 'relative', 'state' => 'missing', 'observed_at' => $now],
                ['mount' => '/mnt/bounded', 'state' => 'not-a-state', 'observed_at' => $now],
            ]],
        ],
    ]);

    $machine->refresh();
    expect($machine->cpu_percent)->toBe(33);
    $stored = $machine->mount_probe_snapshot['probes'];
    expect($stored)->toHaveCount(2)
        ->and(collect($stored)->keyBy('mount')['/mnt/bounded'])->toMatchArray([
            'state' => 'hung',
            'timeout_seconds' => 30,
            'latency_ms' => 60000,
        ])
        ->and(strlen(collect($stored)->keyBy('mount')['/mnt/bounded']['error']))->toBeLessThanOrEqual(200)
        ->and(collect($stored)->keyBy('mount')['/mnt/bounded']['error'])->not->toContain("\n");

    $health = MountHealth::of($machine);
    expect($health['timeoutSeconds'])->toBe(7)
        ->and($health['usesTcp445'])->toBeFalse()
        ->and($health['checkMethod'])->toBe('bounded_mount_probe')
        ->and($health['mounts'][0])->toMatchArray([
            'mount' => '/mnt/bounded',
            'state' => 'hung',
            'severity' => 'critical',
            'staleAfterSeconds' => 120,
            'timeoutSeconds' => 7,
            'probeState' => 'hung',
        ])
        ->and($health['mounts'][1])->toMatchArray([
            'mount' => '/mnt/stale',
            'state' => 'ok',
            'staleAfterSeconds' => 30,
            'timeoutSeconds' => 2,
        ]);

    $this->travel(31)->seconds();
    $stale = collect(MountHealth::of($machine->refresh())['mounts'])->keyBy('mount');
    expect($stale['/mnt/stale']['state'])->toBe('hung')
        ->and($stale['/mnt/stale']['severity'])->toBe('critical')
        ->and($stale['/mnt/stale']['reason'])->toContain('stale');

    expect(DaemonJob::query()->count())->toBe(0);
    Http::assertNothingSent();

    $sanitized = MountHealth::storedProbes([
        ['mount' => 'relative', 'state' => 'missing'],
        ['mount' => '/mnt/bounded', 'state' => 'unknown'],
        ['mount' => '/mnt/bounded', 'state' => 'unreachable', 'observed_at' => $now + 99999, 'latency_ms' => -5, 'timeout_seconds' => 0, 'error' => $now],
    ], $now);
    expect($sanitized['probes'])->toHaveCount(1)
        ->and($sanitized['probes'][0])->toMatchArray([
            'mount' => '/mnt/bounded',
            'state' => 'unreachable',
            'observed_at' => $now,
            'latency_ms' => 0,
            'timeout_seconds' => 1,
            'error' => null,
        ])
        ->and($sanitized['observed_at'])->toBe($now);

    app(MachineDataEraser::class)->clear($machine, [MachineDataEraser::METRICS]);
    $machine->refresh();
    expect($machine->mount_snapshot)->toBeNull()
        ->and($machine->mount_snapshot_at)->toBeNull()
        ->and($machine->mount_probe_snapshot)->toBeNull()
        ->and($machine->mount_probe_snapshot_at)->toBeNull();
});

test('expected mounts and mount health are isolated by workspace and machine scope', function () {
    $this->travelTo(mountHealthNow());
    $mine = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Mine']);
    $theirs = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Theirs']);
    $myMachine = mountHealthMachine($mine, 'mine-box');
    $theirMachine = mountHealthMachine($theirs, 'theirs-box');

    $shared = mountHealthExpected($mine, '/mnt/ws', [
        'warningPercent' => 80,
        'criticalPercent' => 90,
        'clearPercent' => 70,
    ]);
    $specific = mountHealthExpected($mine, '/mnt/ws', [
        'machineId' => $myMachine->id,
        'warningPercent' => 75,
        'criticalPercent' => 90,
        'clearPercent' => 60,
    ]);
    $theirsMount = mountHealthExpected($theirs, '/mnt/other', ['fsType' => 'cifs']);

    mountHealthTelemetry($myMachine, [mountHealthDisk('/mnt/ws', 78 << 20, 22 << 20)]);
    mountHealthTelemetry($theirMachine, [mountHealthDisk('/mnt/other', 50 << 20, 50 << 20)]);

    $myHealth = MountHealth::of($myMachine->refresh());
    $theirHealth = MountHealth::of($theirMachine->refresh());
    expect($myHealth['mounts'])->toHaveCount(1)
        ->and($myHealth['mounts'][0])->toMatchArray([
            'id' => $specific->id,
            'mount' => '/mnt/ws',
            'scope' => 'machine',
            'machineId' => $myMachine->id,
            'state' => 'low-space',
            'severity' => 'warning',
            'thresholds' => [
                'warningPercent' => 75,
                'criticalPercent' => 90,
                'clearPercent' => 60,
                'inodeWarningPercent' => 85,
                'inodeCriticalPercent' => 95,
                'inodeClearPercent' => 80,
                'timeoutSeconds' => ExpectedMount::DEFAULT_TIMEOUT_SECONDS,
                'staleAfterSeconds' => ExpectedMount::DEFAULT_STALE_SECONDS,
            ],
        ])
        ->and($theirHealth['mounts'])->toHaveCount(1)
        ->and($theirHealth['mounts'][0])->toMatchArray([
            'id' => $theirsMount->id,
            'mount' => '/mnt/other',
            'state' => 'ok',
        ]);

    $key = mcpKey($mine);
    $list = mcpCall($mine, $key, 'list_expected_mounts');
    expect($list['error'])->toBeFalse()
        ->and($list['data']['count'])->toBe(2)
        ->and(array_column($list['data']['mounts'], 'mount'))->toBe(['/mnt/ws', '/mnt/ws']);

    expect(mcpCall($mine, $key, 'get_mount_health', ['machine' => (string) $theirMachine->id])['error'])->toBeTrue()
        ->and(mcpCall($mine, $key, 'get_mount_health', ['machine' => 'theirs-box'])['error'])->toBeTrue()
        ->and(mcpCall($mine, $key, 'save_expected_mount', [
            'mountPath' => '/mnt/stolen',
            'fsType' => 'local',
            'machine' => (string) $theirMachine->id,
        ])['error'])->toBeTrue()
        ->and(mcpCall($mine, $key, 'remove_expected_mount', ['id' => $theirsMount->id])['error'])->toBeTrue()
        ->and(ExpectedMount::query()->find($theirsMount->id))->not->toBeNull();

    expect(fn () => ExpectedMountSettings::save($mine, [
        'mountPath' => '/mnt/stolen',
        'fsType' => 'local',
        'machine_id' => $theirMachine->id,
    ]))->toThrow(ValidationException::class);

    $this->actingAs($mine->owner)
        ->get($mine->url().'/machines/'.$theirMachine->id.'/mounts')
        ->assertNotFound();
});

test('expected mount configuration validates input and supports create, update, list and remove tools', function () {
    $this->travelTo(mountHealthNow());
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Acme']);
    $machine = mountHealthMachine($workspace);
    $key = mcpKey($workspace);

    $all = collect(mcpRequest($workspace, $key, 'tools/list')->json('result.tools'))->keyBy('name');
    expect($all)->toHaveKeys(['get_mount_health', 'list_expected_mounts', 'save_expected_mount', 'remove_expected_mount'])
        ->and($all['get_mount_health']['annotations']['readOnlyHint'])->toBeTrue()
        ->and($all['list_expected_mounts']['annotations']['readOnlyHint'])->toBeTrue()
        ->and($all['save_expected_mount']['annotations']['readOnlyHint'])->toBeFalse()
        ->and($all['save_expected_mount']['annotations']['idempotentHint'])->toBeTrue()
        ->and($all['remove_expected_mount']['annotations']['readOnlyHint'])->toBeFalse();

    $created = mcpCall($workspace, $key, 'save_expected_mount', [
        'mountPath' => '/mnt//Data/',
        'fsType' => 'smb',
        'source' => ' //nas/share ',
        'machine' => 'web-1',
        'warningPercent' => 70,
        'criticalPercent' => 85,
        'clearPercent' => 65,
        'inodeWarningPercent' => 75,
        'inodeCriticalPercent' => 90,
        'inodeClearPercent' => 60,
        'timeoutSeconds' => 10,
        'staleAfterSeconds' => 90,
    ]);
    expect($created['error'])->toBeFalse()
        ->and($created['data']['mount'])->toMatchArray([
            'mountPath' => '/mnt/Data',
            'fsType' => 'cifs',
            'source' => '//nas/share',
            'machineId' => $machine->id,
            'enabled' => true,
        ])
        ->and($created['data']['mount']['thresholds'])->toBe([
            'warningPercent' => 70,
            'criticalPercent' => 85,
            'clearPercent' => 65,
            'inodeWarningPercent' => 75,
            'inodeCriticalPercent' => 90,
            'inodeClearPercent' => 60,
            'timeoutSeconds' => 10,
            'staleAfterSeconds' => 90,
        ]);
    $id = $created['data']['mount']['id'];
    expect(Activity::query()->where('action', 'expected_mount.create')->exists())->toBeTrue();

    $nfs = mcpCall($workspace, $key, 'save_expected_mount', [
        'mountPath' => '/mnt/archive',
        'fsType' => 'nfs4',
    ]);
    expect($nfs['error'])->toBeFalse()
        ->and($nfs['data']['mount']['fsType'])->toBe('nfs')
        ->and($nfs['data']['mount']['thresholds']['warningPercent'])->toBe(85);

    $duplicate = mcpCall($workspace, $key, 'save_expected_mount', [
        'mountPath' => '/mnt/Data/',
        'fsType' => 'cifs',
        'machine' => 'web-1',
    ]);
    expect($duplicate['error'])->toBeTrue()
        ->and($duplicate['text'])->toContain('already expects that mount');

    $invalid = [
        [['mountPath' => 'mnt/relative', 'fsType' => 'local'], 'absolute path'],
        [['mountPath' => '/mnt/../etc', 'fsType' => 'local'], '..'],
        [['mountPath' => "/mnt/bad\npath", 'fsType' => 'local'], 'control characters'],
        [['mountPath' => '/mnt/x', 'fsType' => 'ext4'], 'filesystem type'],
        [['mountPath' => '/mnt/x', 'fsType' => 'local', 'warningPercent' => 70, 'criticalPercent' => 80, 'clearPercent' => 70], 'clear < warning'],
        [['mountPath' => '/mnt/x', 'fsType' => 'local', 'warningPercent' => 90, 'criticalPercent' => 85, 'clearPercent' => 70], 'clear < warning <= critical'],
        [['mountPath' => '/mnt/x', 'fsType' => 'local', 'timeoutSeconds' => 0], 'Invalid arguments'],
        [['mountPath' => '/mnt/x', 'fsType' => 'local', 'timeoutSeconds' => 31], 'Invalid arguments'],
        [['mountPath' => '/mnt/x', 'fsType' => 'local', 'staleAfterSeconds' => 29], 'Invalid arguments'],
        [['mountPath' => '/mnt/x', 'fsType' => 'local', 'staleAfterSeconds' => 3601], 'Invalid arguments'],
    ];
    foreach ($invalid as [$arguments, $message]) {
        $result = mcpCall($workspace, $key, 'save_expected_mount', $arguments);
        expect($result['error'])->toBeTrue()
            ->and($result['text'])->toContain($message);
    }

    $updated = mcpCall($workspace, $key, 'save_expected_mount', [
        'id' => $id,
        'warningPercent' => null,
        'machine' => '',
    ]);
    expect($updated['error'])->toBeFalse()
        ->and($updated['data']['mount']['machineId'])->toBeNull()
        ->and($updated['data']['mount']['overrides']['warningPercent'])->toBeNull()
        ->and($updated['data']['mount']['thresholds']['warningPercent'])->toBe(85)
        ->and(Activity::query()->where('action', 'expected_mount.update')->exists())->toBeTrue();

    $listed = mcpCall($workspace, $key, 'list_expected_mounts');
    expect($listed['error'])->toBeFalse()
        ->and($listed['data']['count'])->toBe(2)
        ->and($listed['data']['limits']['maxPerWorkspace'])->toBe(ExpectedMount::MAX_PER_WORKSPACE)
        ->and(array_column($listed['data']['mounts'], 'mountPath'))->toBe(['/mnt/Data', '/mnt/archive']);

    $removed = mcpCall($workspace, $key, 'remove_expected_mount', ['id' => $id]);
    expect($removed['error'])->toBeFalse()
        ->and($removed['data'])->toBe(['removed' => true, 'mount' => '/mnt/Data'])
        ->and(ExpectedMount::query()->find($id))->toBeNull()
        ->and(Activity::query()->where('action', 'expected_mount.remove')->exists())->toBeTrue()
        ->and(mcpCall($workspace, $key, 'remove_expected_mount', ['id' => $id])['error'])->toBeTrue();
});

test('the expected mounts and mount probe columns can be rolled back and migrated again', function () {
    $migration = require database_path('migrations/2026_12_31_020200_create_expected_mounts_and_mount_probes.php');
    expect(Schema::hasTable('expected_mounts'))->toBeTrue()
        ->and(Schema::hasColumn('machines', 'mount_snapshot'))->toBeTrue()
        ->and(Schema::hasColumn('machines', 'mount_probe_snapshot_at'))->toBeTrue();

    $migration->down();

    expect(Schema::hasTable('expected_mounts'))->toBeFalse()
        ->and(Schema::hasColumn('machines', 'mount_snapshot'))->toBeFalse()
        ->and(Schema::hasColumn('machines', 'mount_snapshot_at'))->toBeFalse()
        ->and(Schema::hasColumn('machines', 'mount_probe_snapshot'))->toBeFalse()
        ->and(Schema::hasColumn('machines', 'mount_probe_snapshot_at'))->toBeFalse();

    $migration->up();

    expect(Schema::hasTable('expected_mounts'))->toBeTrue()
        ->and(Schema::hasColumn('machines', 'mount_snapshot'))->toBeTrue()
        ->and(Schema::hasColumn('machines', 'mount_probe_snapshot'))->toBeTrue();
});
