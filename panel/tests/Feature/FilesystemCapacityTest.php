<?php

use App\Mcp\Scopes;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Machines\DiskUsage;
use App\Support\Machines\FilesystemCapacity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function () {
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    Http::fake();
});

function fsCapNow(): Carbon
{
    return Carbon::parse('2026-12-25 12:00:00', 'UTC');
}

/** @param  array<string, mixed>  $attributes */
function fsCapMachine(Workspace $workspace, string $name = 'web-1', array $attributes = []): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => $name, ...$attributes]);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'daemon_version' => 'v0.2.0',
    ])->save();

    return $machine;
}

/** @return array{mount: string, used_bytes: int, free_bytes: int} */
function fsCapDisk(string $mount, int $used, int $free): array
{
    return ['mount' => $mount, 'used_bytes' => $used, 'free_bytes' => $free];
}

/** @param  list<array<string, mixed>>  $envelopes */
function fsCapIngest(Machine $machine, array $envelopes): void
{
    test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', ['envelopes' => $envelopes], ['X-Gateway-Secret' => 'test-gateway-secret'])
        ->assertOk();
}

test('telemetry stores a timestamped snapshot and a later sample without disks does not relabel it', function () {
    $this->travelTo(fsCapNow());
    $workspace = Workspace::factory()->create();
    $machine = fsCapMachine($workspace);
    $sampleAt = fsCapNow()->subMinute();
    $gb = 1 << 30;

    fsCapIngest($machine, [
        ['v' => 1, 'kind' => 'facts', 'payload' => ['hostname' => 'box', 'disks' => [
            ['mount' => '/', 'device' => '/dev/vda1', 'fs_type' => 'ext4', 'total_bytes' => 100 * $gb],
        ]]],
        ['v' => 1, 'kind' => 'telemetry', 'payload' => ['samples' => [[
            'ts' => $sampleAt->getTimestamp(), 'cpu_percent' => 5, 'mem_used' => $gb,
            'disks' => [fsCapDisk('/', 40 * $gb, 60 * $gb)],
        ]]]],
    ]);

    $machine->refresh();
    expect($machine->filesystem_snapshot_at?->toIso8601String())->toBe('2026-12-25T11:59:00+00:00');
    $projection = FilesystemCapacity::of($machine);
    expect($projection)->toBe([
        'observedAt' => '2026-12-25T11:59:00+00:00',
        'ageSeconds' => 60,
        'freshness' => 'fresh',
        'filesystems' => [[
            'mount' => '/',
            'device' => '/dev/vda1',
            'fsType' => 'ext4',
            'totalBytes' => 100 * $gb,
            'usedBytes' => 40 * $gb,
            'availableBytes' => 60 * $gb,
            'percent' => 40,
            'observedAt' => '2026-12-25T11:59:00+00:00',
        ]],
    ]);

    fsCapIngest($machine, [
        ['v' => 1, 'kind' => 'telemetry', 'payload' => ['samples' => [[
            'ts' => fsCapNow()->getTimestamp(), 'cpu_percent' => 7, 'mem_used' => $gb,
        ]]]],
    ]);

    $machine->refresh();
    expect($machine->filesystem_snapshot_at?->toIso8601String())->toBe('2026-12-25T11:59:00+00:00')
        ->and(FilesystemCapacity::of($machine))->toBe($projection)
        ->and($machine->telemetry_ts)->toBe(fsCapNow()->getTimestamp());
});

test('older telemetry cannot overwrite a newer filesystem snapshot', function () {
    $this->travelTo(fsCapNow());
    $workspace = Workspace::factory()->create();
    $machine = fsCapMachine($workspace);
    $gb = 1 << 30;

    fsCapIngest($machine, [
        ['v' => 1, 'kind' => 'telemetry', 'payload' => ['samples' => [[
            'ts' => fsCapNow()->subSeconds(30)->getTimestamp(), 'cpu_percent' => 5,
            'disks' => [fsCapDisk('/', 20 * $gb, 80 * $gb)],
        ]]]],
    ]);
    fsCapIngest($machine, [
        ['v' => 1, 'kind' => 'telemetry', 'payload' => ['samples' => [[
            'ts' => fsCapNow()->subMinute()->getTimestamp(), 'cpu_percent' => 6,
            'disks' => [fsCapDisk('/', 90 * $gb, 10 * $gb)],
        ]]]],
    ]);

    $machine->refresh();
    expect($machine->filesystem_snapshot[0]['used'])->toBe(20 * $gb)
        ->and($machine->filesystem_snapshot_at?->toIso8601String())->toBe('2026-12-25T11:59:30+00:00');

    fsCapIngest($machine, [
        ['v' => 1, 'kind' => 'telemetry', 'payload' => ['samples' => [
            ['ts' => fsCapNow()->subSeconds(20)->getTimestamp(), 'cpu_percent' => 5, 'disks' => [fsCapDisk('/', 10 * $gb, 90 * $gb)]],
            ['ts' => fsCapNow()->subSeconds(10)->getTimestamp(), 'cpu_percent' => 5, 'disks' => [fsCapDisk('/', 25 * $gb, 75 * $gb)]],
            ['ts' => fsCapNow()->subSeconds(15)->getTimestamp(), 'cpu_percent' => 5, 'disks' => [fsCapDisk('/', 95 * $gb, 5 * $gb)]],
        ]]],
    ]);

    $machine->refresh();
    expect($machine->filesystem_snapshot[0]['used'])->toBe(25 * $gb)
        ->and($machine->filesystem_snapshot_at?->toIso8601String())->toBe('2026-12-25T11:59:50+00:00');
});

test('facts alone never become measured filesystems and passive reads create nothing', function () {
    $this->travelTo(fsCapNow());
    $workspace = Workspace::factory()->create();
    $machine = fsCapMachine($workspace, 'facts-only', ['facts' => ['hostname' => 'box', 'disks' => [
        ['mount' => '/', 'device' => '/dev/vda1', 'fs_type' => 'ext4', 'total_bytes' => 100 << 30],
    ]]]);
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);

    $this->actingAs($viewer)
        ->getJson($workspace->url().'/machines/'.$machine->id.'/filesystems')
        ->assertOk()
        ->assertExactJson([
            'observedAt' => null,
            'ageSeconds' => null,
            'freshness' => 'unknown',
            'filesystems' => [],
        ]);

    [, $apiKey] = McpToken::issueKey($workspace, $viewer, 'Read', [Scopes::READ], McpToken::API);
    $this->withHeader('Authorization', 'Bearer '.$apiKey)
        ->getJson('/api/v1/machines/'.$machine->id.'/filesystems')
        ->assertOk()
        ->assertExactJson([
            'data' => [
                'machine' => ['id' => $machine->id, 'name' => 'facts-only'],
                'observedAt' => null,
                'ageSeconds' => null,
                'freshness' => 'unknown',
                'filesystems' => [],
            ],
        ]);

    $otherWorkspace = Workspace::factory()->create();
    $other = fsCapMachine($otherWorkspace, 'theirs');
    $this->actingAs($viewer)
        ->getJson($workspace->url().'/machines/'.$other->id.'/filesystems')
        ->assertNotFound();

    expect(DaemonJob::query()->count())->toBe(0);
    Http::assertNothingSent();
});

test('freshness is independent of connectivity and turns stale after fifteen minutes', function () {
    $this->travelTo(fsCapNow());
    $workspace = Workspace::factory()->create();
    $machine = fsCapMachine($workspace, 'offline-box');
    $machine->forceFill([
        'last_seen_at' => fsCapNow()->subDay(),
        'disconnected_at' => fsCapNow()->subDay(),
        'filesystem_snapshot' => [['mount' => '/', 'used' => 40 << 30, 'total' => 100 << 30]],
        'filesystem_snapshot_at' => fsCapNow()->subMinutes(5),
    ])->save();

    expect(FilesystemCapacity::of($machine))->toMatchArray([
        'observedAt' => '2026-12-25T11:55:00+00:00',
        'ageSeconds' => 300,
        'freshness' => 'fresh',
    ]);

    $machine->forceFill(['filesystem_snapshot_at' => fsCapNow()->subMinutes(16)])->save();
    expect(FilesystemCapacity::of($machine))->toMatchArray([
        'observedAt' => '2026-12-25T11:44:00+00:00',
        'ageSeconds' => 960,
        'freshness' => 'stale',
    ]);
});

test('viewers can read capacity and scan status but cannot dispatch a scan', function () {
    $this->travelTo(fsCapNow());
    $workspace = Workspace::factory()->create();
    $machine = fsCapMachine($workspace);
    $machine->forceFill([
        'filesystem_snapshot' => [['mount' => '/', 'used' => 40 << 30, 'total' => 100 << 30]],
        'filesystem_snapshot_at' => fsCapNow()->subMinute(),
    ])->save();
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $job = DaemonJob::query()->forceCreate([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'kind' => 'disk_usage',
        'state' => 'succeeded',
        'result' => ['path' => '/', 'total' => 100, 'used' => 90, 'available' => 10, 'seconds' => 3.5, 'partial' => false],
        'created_at' => fsCapNow()->subSeconds(64),
        'updated_at' => fsCapNow()->subSeconds(10),
        'finished_at' => fsCapNow()->subSeconds(10),
    ]);

    $this->actingAs($viewer)
        ->getJson($workspace->url().'/machines/'.$machine->id.'/filesystems')
        ->assertOk()
        ->assertJsonPath('freshness', 'fresh')
        ->assertJsonPath('filesystems.0.usedBytes', 40 << 30);

    $this->actingAs($viewer)
        ->getJson($workspace->url().'/machines/'.$machine->id.'/disk-usage/'.$job->id)
        ->assertOk()
        ->assertJson([
            'state' => 'succeeded',
            'finished' => true,
            'requestedAt' => '2026-12-25T11:58:56+00:00',
            'finishedAt' => '2026-12-25T11:59:50+00:00',
            'activeAgeSeconds' => null,
            'resultAgeSeconds' => 10,
            'durationSeconds' => 3.5,
            'partial' => false,
        ]);

    $this->actingAs($viewer)
        ->postJson($workspace->url().'/machines/'.$machine->id.'/disk-usage')
        ->assertForbidden();

    expect(DaemonJob::query()->count())->toBe(1);
    Http::assertNothingSent();
});

test('scan jobs keep distinct active, result, duration and partial fields', function () {
    $this->travelTo(fsCapNow());
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $job = fn (array $attributes) => DaemonJob::query()->forceCreate([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'kind' => 'disk_usage',
        ...$attributes,
    ]);

    $active = $job([
        'state' => 'running',
        'created_at' => fsCapNow()->subSeconds(30),
        'updated_at' => fsCapNow()->subSeconds(5),
    ]);
    expect(DiskUsage::present($active))->toMatchArray([
        'state' => 'running',
        'finished' => false,
        'requestedAt' => '2026-12-25T11:59:30+00:00',
        'finishedAt' => null,
        'activeAgeSeconds' => 30,
        'resultAgeSeconds' => null,
        'durationSeconds' => null,
        'partial' => null,
        'total' => null,
        'used' => null,
        'available' => null,
    ]);

    $succeeded = $job([
        'state' => 'succeeded',
        'result' => ['path' => '/', 'total' => 100, 'used' => 60, 'available' => 40, 'seconds' => 4.5, 'partial' => false],
        'created_at' => fsCapNow()->subSeconds(100),
        'updated_at' => fsCapNow()->subSeconds(10),
        'finished_at' => fsCapNow()->subSeconds(10),
    ]);
    expect(DiskUsage::present($succeeded))->toMatchArray([
        'state' => 'succeeded',
        'finished' => true,
        'requestedAt' => '2026-12-25T11:58:20+00:00',
        'finishedAt' => '2026-12-25T11:59:50+00:00',
        'activeAgeSeconds' => null,
        'resultAgeSeconds' => 10,
        'durationSeconds' => 4.5,
        'partial' => false,
        'total' => 100,
        'used' => 60,
        'available' => 40,
    ]);

    $partial = $job([
        'state' => 'succeeded',
        'result' => ['path' => '/', 'total' => 100, 'used' => 90, 'available' => 10, 'complete' => false, 'seconds' => 45],
        'created_at' => fsCapNow()->subSeconds(60),
        'updated_at' => fsCapNow()->subSeconds(5),
        'finished_at' => fsCapNow()->subSeconds(5),
    ]);
    expect(DiskUsage::present($partial))->toMatchArray([
        'state' => 'succeeded',
        'resultAgeSeconds' => 5,
        'durationSeconds' => 45,
        'partial' => true,
    ]);

    $durationless = $job([
        'state' => 'succeeded',
        'result' => ['path' => '/', 'total' => 100, 'used' => 20, 'available' => 80],
        'created_at' => fsCapNow()->subSeconds(40),
        'updated_at' => fsCapNow()->subSeconds(3),
        'finished_at' => fsCapNow()->subSeconds(3),
    ]);
    expect(DiskUsage::present($durationless))->toMatchArray([
        'state' => 'succeeded',
        'resultAgeSeconds' => 3,
        'durationSeconds' => null,
        'partial' => false,
    ]);

    $failed = $job([
        'state' => 'failed',
        'error' => ['message' => 'disk failed'],
        'created_at' => fsCapNow()->subSeconds(30),
        'updated_at' => fsCapNow()->subSeconds(20),
        'finished_at' => fsCapNow()->subSeconds(20),
    ]);
    expect(DiskUsage::present($failed))->toMatchArray([
        'state' => 'failed',
        'finished' => true,
        'activeAgeSeconds' => null,
        'resultAgeSeconds' => null,
        'durationSeconds' => null,
        'partial' => null,
    ]);

    $stale = $job([
        'state' => 'running',
        'created_at' => fsCapNow()->subMinutes(20),
        'updated_at' => fsCapNow()->subMinutes(15),
    ]);
    expect(DiskUsage::present($stale))->toMatchArray([
        'state' => 'stale',
        'finished' => false,
        'activeAgeSeconds' => null,
        'resultAgeSeconds' => null,
        'durationSeconds' => null,
    ]);
});
