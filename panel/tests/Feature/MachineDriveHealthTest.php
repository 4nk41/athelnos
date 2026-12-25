<?php

use App\Enums\Plan;
use App\Mcp\Scopes;
use App\Mcp\Tools\MachineTools;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\Workspace;
use App\Support\Machines\MachineDataEraser;
use App\Support\Machines\MachineDriveHealth;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

function driveHealthMachine(Workspace $workspace, string $name = 'web-1'): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => $name]);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'certificate_serial' => 'serial-'.Str::random(8),
        'daemon_version' => 'v0.2.0',
        'last_seen_at' => now(),
    ])->save();

    return $machine;
}

/** @param array<string, mixed> $payload */
function sendDriveHealthTelemetry(Machine $machine, array $payload): void
{
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    test()->postJson(
        '/api/gateway/machines/'.$machine->uid.'/ingest',
        ['envelopes' => [['v' => 1, 'kind' => 'telemetry', 'payload' => $payload]]],
        ['X-Gateway-Secret' => 'test-gateway-secret'],
    )->assertOk();
}

/** @return array<string, mixed> */
function driveFixture(array $overrides = []): array
{
    return [
        'name' => '/dev/nvme0n1',
        'model' => 'Example NVMe',
        'serial' => 'S123',
        'kind' => 'nvme',
        'health' => 'ok',
        'temperature_c' => 38,
        'media_errors' => 0,
        'critical_warning' => 0,
        'status' => 'supported',
        'observed_at' => now()->getTimestamp(),
        ...$overrides,
    ];
}

test('telemetry keeps the latest per-drive snapshot and exposes it on the page, MCP and API', function () {
    $this->travelTo('2026-12-25 12:00:00');
    config()->set('mcp.groups', [MachineTools::class]);
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Acme']);
    $machine = driveHealthMachine($workspace);
    $now = now()->getTimestamp();

    sendDriveHealthTelemetry($machine, ['samples' => [], 'drives' => [
        driveFixture(['name' => '/dev/nvme0n1', 'observed_at' => $now]),
        [
            'name' => '/dev/sda', 'model' => 'Example SATA', 'serial' => 'S456', 'kind' => 'sata',
            'health' => 'ok', 'temperature_c' => 32,
            'reallocated_sectors' => 0, 'pending_sectors' => 0, 'uncorrectable_sectors' => 0,
            'status' => 'supported', 'observed_at' => $now,
        ],
    ]]);

    $stored = $machine->refresh()->drive_health;
    expect($stored['observed_at'])->toBe($now)
        ->and($stored['drives'])->toHaveCount(2)
        ->and($stored['drives'][0]['name'])->toBe('/dev/nvme0n1')
        ->and($stored['drives'][0]['temperatureC'])->toBe(38)
        ->and($stored['drives'][1]['name'])->toBe('/dev/sda')
        ->and($stored['drives'][1]['reallocatedSectors'])->toBe(0);

    $view = MachineDriveHealth::view($machine->refresh());
    expect($view['status'])->toBe('ok')
        ->and($view['overall'])->toBe('ok')
        ->and($view['freshness'])->toBe('current')
        ->and($view['drives'])->toHaveCount(2);

    $this->actingAs($workspace->owner)
        ->get($workspace->url().'/machines/'.$machine->id)
        ->assertInertia(fn (Assert $page) => $page
            ->where('machine.driveHealth.status', 'ok')
            ->where('machine.driveHealth.freshness', 'current')
            ->where('machine.driveHealth.drives.0.name', '/dev/nvme0n1')
            ->where('machine.driveHealth.drives.0.temperatureC', 38)
            ->where('machine.driveHealth.drives.1.kind', 'sata'));

    $mcp = mcpCall($workspace, mcpKey($workspace), 'get_machine', ['machine' => 'web-1']);
    expect($mcp['error'])->toBeFalse()
        ->and($mcp['data']['driveHealth']['status'])->toBe('ok')
        ->and($mcp['data']['driveHealth']['freshness'])->toBe('current')
        ->and($mcp['data']['driveHealth']['drives'])->toHaveCount(2);

    [, $apiKey] = McpToken::issueKey($workspace, $workspace->owner, 'CI', Scopes::ALL, McpToken::API);
    $this->withHeader('Authorization', 'Bearer '.$apiKey)
        ->getJson('/api/v1/machines/'.$machine->id)
        ->assertOk()
        ->assertJsonPath('data.driveHealth.status', 'ok')
        ->assertJsonPath('data.driveHealth.freshness', 'current')
        ->assertJsonPath('data.driveHealth.drives.0.name', '/dev/nvme0n1');
});

test('an old snapshot with no drives field is unknown, never healthy', function () {
    $this->travelTo('2026-12-25 12:00:00');
    $workspace = Workspace::factory()->create();
    $machine = driveHealthMachine($workspace);

    sendDriveHealthTelemetry($machine, ['samples' => []]);
    expect($machine->refresh()->drive_health)->toBeNull();
    $view = MachineDriveHealth::view($machine);
    expect($view['status'])->toBe('unknown')
        ->and($view['freshness'])->toBe('never')
        ->and($view['drives'])->toBe([]);

    // A stored old-shaped snapshot with no drives field.
    $machine->forceFill(['drive_health' => ['observed_at' => now()->getTimestamp()]])->save();
    $view = MachineDriveHealth::view($machine->refresh());
    expect($view['status'])->toBe('unknown')
        ->and($view['freshness'])->toBe('unknown')
        ->and($view['drives'])->toBe([]);
});

test('permission denied, unsupported and healthy are kept separate', function () {
    $this->travelTo('2026-12-25 12:00:00');
    $workspace = Workspace::factory()->create();
    $machine = driveHealthMachine($workspace);
    $now = now()->getTimestamp();

    sendDriveHealthTelemetry($machine, ['samples' => [], 'drives' => [
        driveFixture(['name' => '/dev/nvme0n1', 'status' => 'supported', 'health' => 'ok', 'observed_at' => $now]),
        driveFixture(['name' => '/dev/nvme1n1', 'status' => 'permission_denied', 'health' => 'ok', 'detail' => 'NVMe health read: permission denied (os error 13)', 'observed_at' => $now]),
        driveFixture(['name' => '/dev/sda', 'kind' => 'sata', 'status' => 'unsupported', 'health' => 'ok', 'detail' => 'SMART is not supported by this device', 'temperature_c' => null, 'observed_at' => $now]),
    ]]);

    $view = MachineDriveHealth::view($machine->refresh());
    expect($view['status'])->toBe('permission_denied')
        ->and($view['drives'][0]['status'])->toBe('supported')
        ->and($view['drives'][0]['health'])->toBe('ok')
        ->and($view['drives'][1]['status'])->toBe('permission_denied')
        ->and($view['drives'][1]['health'])->toBe('unknown')
        ->and($view['drives'][2]['status'])->toBe('unsupported')
        ->and($view['drives'][2]['health'])->toBe('unknown');

    sendDriveHealthTelemetry($machine, ['samples' => [], 'drives' => [
        driveFixture(['name' => '/dev/sda', 'kind' => 'sata', 'status' => 'unsupported', 'health' => 'unknown', 'observed_at' => $now]),
    ]]);
    expect(MachineDriveHealth::view($machine->refresh())['status'])->toBe('unsupported');

    sendDriveHealthTelemetry($machine, ['samples' => [], 'drives' => [
        driveFixture(['name' => '/dev/sda', 'kind' => 'sata', 'status' => 'supported', 'health' => 'failing', 'pending_sectors' => 2, 'observed_at' => $now]),
    ]]);
    $view = MachineDriveHealth::view($machine->refresh());
    expect($view['status'])->toBe('failing')
        ->and($view['drives'][0]['pendingSectors'])->toBe(2);
});

test('a drive observation becomes stale with time', function () {
    $this->travelTo('2026-12-25 12:00:00');
    $workspace = Workspace::factory()->create();
    $machine = driveHealthMachine($workspace);
    sendDriveHealthTelemetry($machine, ['samples' => [], 'drives' => [driveFixture()]]);

    expect(MachineDriveHealth::view($machine->refresh())['freshness'])->toBe('current');
    $this->travel(MachineDriveHealth::FRESH_SECS + 1)->seconds();
    expect(MachineDriveHealth::view($machine->refresh())['freshness'])->toBe('stale');
});

test('drive health is scoped to its machine and workspace', function () {
    $this->travelTo('2026-12-25 12:00:00');
    config()->set('mcp.groups', [MachineTools::class]);
    $mine = Workspace::factory()->create(['name' => 'Mine']);
    $theirs = Workspace::factory()->create(['name' => 'Theirs']);
    $myMachine = driveHealthMachine($mine, 'web-1');
    $theirMachine = driveHealthMachine($theirs, 'theirs-1');

    sendDriveHealthTelemetry($myMachine, ['samples' => [], 'drives' => [driveFixture(['name' => '/dev/nvme0n1'])]]);
    sendDriveHealthTelemetry($theirMachine, ['samples' => [], 'drives' => [driveFixture(['name' => '/dev/nvme9n1', 'status' => 'error', 'health' => 'unknown'])]]);

    expect(MachineDriveHealth::view($myMachine->refresh())['drives'][0]['name'])->toBe('/dev/nvme0n1')
        ->and(MachineDriveHealth::view($theirMachine->refresh())['drives'][0]['name'])->toBe('/dev/nvme9n1');

    $key = mcpKey($mine);
    expect(mcpCall($mine, $key, 'get_machine', ['machine' => (string) $theirMachine->id])['error'])->toBeTrue()
        ->and(mcpCall($mine, $key, 'get_machine', ['machine' => 'web-1'])['data']['driveHealth']['drives'][0]['name'])->toBe('/dev/nvme0n1');
});

test('clearing metrics erases the drive health snapshot', function () {
    $workspace = Workspace::factory()->create();
    $machine = driveHealthMachine($workspace);
    $other = driveHealthMachine($workspace, 'db-1');
    sendDriveHealthTelemetry($machine, ['samples' => [], 'drives' => [driveFixture()]]);
    sendDriveHealthTelemetry($other, ['samples' => [], 'drives' => [driveFixture(['name' => '/dev/sda', 'kind' => 'sata'])]]);

    app(MachineDataEraser::class)->clear($machine, [MachineDataEraser::METRICS]);

    expect($machine->refresh()->drive_health)->toBeNull()
        ->and(MachineDriveHealth::view($machine)['status'])->toBe('unknown')
        ->and(MachineDriveHealth::view($machine)['freshness'])->toBe('never')
        ->and($other->refresh()->drive_health)->not->toBeNull();
});
