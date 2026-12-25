<?php

use App\Models\DaemonJob;
use App\Models\DiscoveredSystemdService;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Machines\DiscoveredSystemdServices;
use App\Support\Machines\InventoryShape;
use App\Support\Machines\MachineDataEraser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** @return array{0: Workspace, 1: Machine} */
function disc02Machine(): array
{
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'disconnected_at' => null,
    ])->save();

    return [$workspace, $machine];
}

/** @param array<string, mixed> $inventory */
function disc02Send(Machine $machine, array $inventory): TestResponse
{
    return test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'inventory', 'payload' => $inventory]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret']);
}

/** @return array<string, mixed> */
function disc02Service(string $key, string $name = 'unit', bool $managed = false): array
{
    return [
        'key' => $key,
        'name' => $name,
        'kind' => 'other',
        'manager' => 'systemd',
        'status' => 'running',
        'ports' => [],
        'confidence' => 90,
        'details' => $managed ? ['managed' => 'true'] : [],
    ];
}

/**
 * @param  list<string>  $unitKeys
 * @param  list<array<string, mixed>>  $services
 * @return array<string, mixed>
 */
function disc02Inventory(int $scannedAt, array $services = [], ?array $unitKeys = null): array
{
    $payload = [
        'scanned_at' => $scannedAt,
        'complete' => true,
        'listeners' => [],
        'services' => $services,
    ];
    if ($unitKeys !== null) {
        $payload['systemd_membership'] = ['unit_keys' => $unitKeys];
    }

    return $payload;
}

function disc02Row(Machine $machine, string $key): DiscoveredSystemdService
{
    return DiscoveredSystemdService::query()->where('machine_id', $machine->id)->where('service_key', $key)->sole();
}

function disc02Key(string $unit): string
{
    return 'systemd:'.$unit.'.service';
}

test('systemd membership shape accepts only a bounded valid list and never shrinks it', function () {
    expect(InventoryShape::systemdMembership(['complete' => true]))->toBeNull()
        ->and(InventoryShape::systemdMembership(['systemd_membership' => null]))->toBeNull()
        ->and(InventoryShape::systemdMembership(['systemd_membership' => ['unit_keys' => []]]))->toBe([])
        ->and(InventoryShape::systemdMembership(['systemd_membership' => ['unit_keys' => [
            disc02Key('nginx'), disc02Key('nginx'), 'systemd:foo\\x2dbar.service', 'systemd:postgresql@16-main.service',
        ]]]))->toBe([disc02Key('nginx'), 'systemd:foo\\x2dbar.service', 'systemd:postgresql@16-main.service'])
        ->and(InventoryShape::systemdMembership(['systemd_membership' => ['unit_keys' => [
            disc02Key('nginx'), 'systemd:bad unit', disc02Key('cron'),
        ]]]))->toBeNull()
        ->and(InventoryShape::systemdMembership(['systemd_membership' => ['unit_keys' => [
            disc02Key('nginx'), 'systemd:bad\\xZZ.service',
        ]]]))->toBeNull()
        ->and(InventoryShape::systemdMembership(['systemd_membership' => ['unit_keys' => 'nope']]))->toBeNull();

    $tooMany = array_map(fn (int $i) => 'systemd:unit'.$i.'.service', range(1, InventoryShape::MAX_SYSTEMD_UNITS + 1));
    expect(InventoryShape::systemdMembership(['systemd_membership' => ['unit_keys' => $tooMany]]))->toBeNull();

    $cleaned = InventoryShape::clean([
        'scanned_at' => 100,
        'services' => [disc02Service(disc02Key('nginx'), 'nginx')],
        'listeners' => [],
        'systemd_membership' => ['unit_keys' => [disc02Key('nginx')]],
    ]);
    expect($cleaned)->not->toHaveKey('systemd_membership')
        ->and($cleaned['services'])->toHaveCount(1);
});

test('an authoritative report observes unclassified units, marks absent ones removed and restores them safely', function () {
    $this->travelTo('2026-12-25 10:00:00');
    [, $machine] = disc02Machine();

    disc02Send($machine, disc02Inventory(100, [
        disc02Service(disc02Key('nginx'), 'nginx'),
        disc02Service('docker:abc123def456', 'shop'),
    ], [disc02Key('nginx'), disc02Key('cron')]))->assertOk();

    $nginx = disc02Row($machine, disc02Key('nginx'));
    $cron = disc02Row($machine, disc02Key('cron'));
    $firstSeen = $nginx->first_seen_at?->toIso8601String();

    expect($nginx->state)->toBe(DiscoveredSystemdService::OBSERVED)
        ->and($cron->state)->toBe(DiscoveredSystemdService::OBSERVED)
        ->and(DiscoveredSystemdService::query()->where('machine_id', $machine->id)->count())->toBe(2)
        ->and(DiscoveredSystemdService::query()->where('service_key', 'docker:abc123def456')->exists())->toBeFalse();

    $removedAt = now()->addSeconds(10);
    $this->travelTo($removedAt);
    disc02Send($machine, disc02Inventory(200, [], [disc02Key('nginx')]))->assertOk();

    $cron = disc02Row($machine, disc02Key('cron'));
    expect(disc02Row($machine, disc02Key('nginx'))->state)->toBe(DiscoveredSystemdService::OBSERVED)
        ->and($cron->state)->toBe(DiscoveredSystemdService::REMOVED)
        ->and($cron->last_removed_at?->toIso8601String())->toBe($removedAt->toIso8601String());

    $this->travelTo($removedAt->addSeconds(10));
    disc02Send($machine, disc02Inventory(300, [], [disc02Key('nginx'), disc02Key('cron')]))->assertOk();

    $cron = disc02Row($machine, disc02Key('cron'));
    expect($cron->state)->toBe(DiscoveredSystemdService::OBSERVED)
        ->and($cron->first_seen_at?->toIso8601String())->toBe($firstSeen)
        ->and($cron->last_removed_at?->toIso8601String())->toBe($removedAt->toIso8601String())
        ->and($cron->last_seen_at?->toIso8601String())->toBe($removedAt->addSeconds(10)->toIso8601String());
});

test('absent, malformed and disagreeing membership preserve history and never mark units missing', function () {
    [, $machine] = disc02Machine();

    disc02Send($machine, disc02Inventory(100, [], [disc02Key('nginx'), disc02Key('cron')]))->assertOk();

    $this->travel(10)->seconds();
    disc02Send($machine, disc02Inventory(200, [disc02Service(disc02Key('nginx'), 'nginx')]))->assertOk();

    expect(disc02Row($machine, disc02Key('nginx'))->state)->toBe(DiscoveredSystemdService::OBSERVED)
        ->and(disc02Row($machine, disc02Key('cron'))->state)->toBe(DiscoveredSystemdService::UNKNOWN)
        ->and(disc02Row($machine, disc02Key('cron'))->last_removed_at)->toBeNull();

    $this->travel(10)->seconds();
    disc02Send($machine, disc02Inventory(300, [], [disc02Key('nginx'), 42]))->assertOk();

    expect(disc02Row($machine, disc02Key('nginx'))->state)->toBe(DiscoveredSystemdService::UNKNOWN)
        ->and(disc02Row($machine, disc02Key('cron'))->state)->toBe(DiscoveredSystemdService::UNKNOWN);

    $this->travel(10)->seconds();
    disc02Send($machine, disc02Inventory(400, [], []))->assertOk();
    expect(disc02Row($machine, disc02Key('nginx'))->state)->toBe(DiscoveredSystemdService::REMOVED)
        ->and(disc02Row($machine, disc02Key('cron'))->state)->toBe(DiscoveredSystemdService::REMOVED);

    $this->travel(10)->seconds();
    disc02Send($machine, disc02Inventory(500, [], [disc02Key('nginx'), null]))->assertOk();
    expect(disc02Row($machine, disc02Key('nginx'))->state)->toBe(DiscoveredSystemdService::REMOVED)
        ->and(disc02Row($machine, disc02Key('cron'))->state)->toBe(DiscoveredSystemdService::REMOVED);

    $this->travel(10)->seconds();
    disc02Send($machine, disc02Inventory(600, [
        disc02Service(disc02Key('cron'), 'cron'),
    ], [disc02Key('nginx')]))->assertOk();
    expect(disc02Row($machine, disc02Key('nginx'))->state)->toBe(DiscoveredSystemdService::REMOVED)
        ->and(disc02Row($machine, disc02Key('cron'))->state)->toBe(DiscoveredSystemdService::OBSERVED);
});

test('old and equal replays are ignored while newer reports order the catalogue', function () {
    $this->travelTo('2026-12-25 10:00:00');
    [, $machine] = disc02Machine();

    disc02Send($machine, disc02Inventory(100, [], [disc02Key('nginx')]))->assertOk();
    $seen = disc02Row($machine, disc02Key('nginx'))->last_seen_at?->toIso8601String();

    $this->travel(10)->seconds();
    disc02Send($machine, disc02Inventory(50, [], []))->assertOk();
    expect(disc02Row($machine, disc02Key('nginx'))->state)->toBe(DiscoveredSystemdService::OBSERVED)
        ->and(disc02Row($machine, disc02Key('nginx'))->last_seen_at?->toIso8601String())->toBe($seen);

    $this->travel(10)->seconds();
    disc02Send($machine, disc02Inventory(100, [], []))->assertOk();
    expect(disc02Row($machine, disc02Key('nginx'))->state)->toBe(DiscoveredSystemdService::OBSERVED)
        ->and(disc02Row($machine, disc02Key('nginx'))->last_seen_at?->toIso8601String())->toBe($seen);

    $this->travel(10)->seconds();
    disc02Send($machine, disc02Inventory(200, [], []))->assertOk();
    $this->travel(10)->seconds();
    disc02Send($machine, disc02Inventory(200, [], [disc02Key('nginx')]))->assertOk();
    expect(disc02Row($machine, disc02Key('nginx'))->state)->toBe(DiscoveredSystemdService::REMOVED);

    $this->travel(10)->seconds();
    disc02Send($machine, disc02Inventory(150, [], [disc02Key('nginx')]))->assertOk();
    expect(disc02Row($machine, disc02Key('nginx'))->state)->toBe(DiscoveredSystemdService::REMOVED);

    $this->travel(10)->seconds();
    disc02Send($machine, disc02Inventory(300, [], [disc02Key('nginx')]))->assertOk();
    expect(disc02Row($machine, disc02Key('nginx'))->state)->toBe(DiscoveredSystemdService::OBSERVED)
        ->and(disc02Row($machine, disc02Key('nginx'))->first_seen_at?->toIso8601String())->toBe($seen);
});

test('out of order inventory envelopes in one batch do not let an older report change the catalogue', function () {
    [, $machine] = disc02Machine();

    test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => [
            ['v' => 1, 'kind' => 'inventory', 'payload' => disc02Inventory(300, [], [])],
            ['v' => 1, 'kind' => 'inventory', 'payload' => disc02Inventory(250, [], [disc02Key('nginx')])],
        ],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();

    expect(DiscoveredSystemdService::query()->where('machine_id', $machine->id)->count())->toBe(0);
});

test('an invalid inventory report preserves the catalogue, and previous inventory seeds a legacy machine once', function () {
    [, $machine] = disc02Machine();
    $machine->forceFill([
        'inventory' => disc02Inventory(50, [disc02Service(disc02Key('legacy'), 'legacy')]),
    ])->save();

    disc02Send($machine, disc02Inventory(100))->assertOk();
    expect(disc02Row($machine, disc02Key('legacy'))->state)->toBe(DiscoveredSystemdService::UNKNOWN)
        ->and(disc02Row($machine, disc02Key('legacy'))->last_removed_at)->toBeNull();

    disc02Send($machine, disc02Inventory(150, [disc02Service(disc02Key('legacy'), 'legacy')]))->assertOk();
    expect(disc02Row($machine, disc02Key('legacy'))->state)->toBe(DiscoveredSystemdService::OBSERVED);

    $response = test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'inventory', 'payload' => ['scanned_at' => 200, 'services' => 'not-a-list']]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret']);
    $response->assertUnprocessable();

    expect(disc02Row($machine, disc02Key('legacy'))->state)->toBe(DiscoveredSystemdService::OBSERVED)
        ->and(DiscoveredSystemdService::query()->where('machine_id', $machine->id)->count())->toBe(1);
});

test('read separates offline, failed source, aged and removed without lying about unclassified units', function () {
    $this->travelTo('2026-12-25 10:00:00');
    [, $machine] = disc02Machine();

    disc02Send($machine, disc02Inventory(100, [], [disc02Key('nginx'), disc02Key('cron')]))->assertOk();

    $online = DiscoveredSystemdServices::read($machine);
    expect($online['online'])->toBeTrue()
        ->and($online['fresh'])->toBeTrue()
        ->and($online['services'])->toHaveCount(2)
        ->and($online['services'][0]['status'])->toBe('observed')
        ->and($online['services'][0]['unit'])->toBe('cron.service');

    $machine->forceFill(['last_seen_at' => now()->subMinutes(5)])->save();
    $offline = DiscoveredSystemdServices::read($machine->fresh());
    expect($offline['online'])->toBeFalse()
        ->and($offline['fresh'])->toBeFalse()
        ->and($offline['services'][0]['status'])->toBe('offline')
        ->and($offline['services'][0]['state'])->toBe('observed');

    $machine->forceFill(['last_seen_at' => now()->addHour()])->save();
    $this->travelTo(now()->addSeconds(DiscoveredSystemdServices::FRESH_SECONDS + 1));
    $aged = DiscoveredSystemdServices::read($machine->fresh());
    expect($aged['online'])->toBeTrue()
        ->and($aged['fresh'])->toBeFalse()
        ->and($aged['services'][0]['status'])->toBe('aged');

    disc02Send($machine, disc02Inventory(200))->assertOk();
    $unknown = DiscoveredSystemdServices::read($machine->fresh());
    expect($unknown['services'][0]['state'])->toBe('unknown')
        ->and($unknown['services'][0]['status'])->toBe('unknown');

    disc02Send($machine, disc02Inventory(300, [], []))->assertOk();
    $removed = DiscoveredSystemdServices::read($machine->fresh());
    expect($removed['services'][0]['state'])->toBe('removed')
        ->and($removed['services'][0]['status'])->toBe('removed')
        ->and($removed['services'][0]['last_removed_at'])->not->toBeNull();

    $limited = DiscoveredSystemdServices::read($machine->fresh(), 1);
    expect($limited['services'])->toHaveCount(1)
        ->and($limited['truncated'])->toBeTrue();
});

test('catalogue stays machine scoped, cascades, cleans on data reset and touches no lifecycle state', function () {
    [$workspace, $machine] = disc02Machine();
    [, $other] = disc02Machine();

    $managedRow = disc02Service(disc02Key('nginx'), 'nginx', managed: true);
    disc02Send($machine, disc02Inventory(100, [$managedRow], [disc02Key('nginx'), disc02Key('cron')]))->assertOk();
    disc02Send($other, disc02Inventory(100, [], [disc02Key('other')]))->assertOk();

    $fresh = $machine->fresh();
    expect($fresh->inventory['services'])->toHaveCount(1)
        ->and($fresh->inventory['services'][0]['key'])->toBe(disc02Key('nginx'))
        ->and($fresh->inventory['services'][0]['details'])->toBe(['managed' => 'true'])
        ->and($fresh->inventory)->not->toHaveKey('systemd_membership')
        ->and(DaemonJob::query()->count())->toBe(0)
        ->and(DiscoveredSystemdService::query()->where('machine_id', $other->id)->pluck('service_key')->all())->toBe([disc02Key('other')]);

    $duplicate = new DiscoveredSystemdService;
    $duplicate->forceFill([
        'machine_id' => $machine->id,
        'service_key' => disc02Key('nginx'),
        'state' => DiscoveredSystemdService::OBSERVED,
    ]);
    expect(fn () => $duplicate->save())->toThrow(QueryException::class);

    app(MachineDataEraser::class)->clear($machine, ['services'], rescan: false);
    expect(DiscoveredSystemdService::query()->where('machine_id', $machine->id)->count())->toBe(0)
        ->and(DiscoveredSystemdService::query()->where('machine_id', $other->id)->count())->toBe(1);

    disc02Send($machine, disc02Inventory(200, [], [disc02Key('nginx')]))->assertOk();
    expect(DiscoveredSystemdService::query()->where('machine_id', $machine->id)->count())->toBe(1);
    $machine->delete();
    expect(DiscoveredSystemdService::query()->where('machine_id', $machine->id)->count())->toBe(0);
    expect($workspace->fresh())->not->toBeNull();
});
