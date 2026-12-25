<?php

use App\Api\ApiRoutes;
use App\Mcp\Scopes;
use App\Mcp\Tools\MachineTools;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\DiscoveredSystemdService;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Machines\DiscoveredSystemdServices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    config()->set('mcp.groups', [MachineTools::class]);
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
});

function discToolKey(string $unit): string
{
    return 'systemd:'.$unit.'.service';
}

/** @return array<string, mixed> */
function discToolService(string $key, string $name = 'unit'): array
{
    return [
        'key' => $key,
        'name' => $name,
        'kind' => 'other',
        'manager' => 'systemd',
        'status' => 'running',
        'ports' => [],
        'confidence' => 90,
        'details' => [],
    ];
}

/**
 * @param  list<string>  $unitKeys
 * @param  list<array<string, mixed>>  $services
 * @return array<string, mixed>
 */
function discToolInventory(int $scannedAt, array $services = [], ?array $unitKeys = null): array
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

function discToolSend(Machine $machine, array $inventory): TestResponse
{
    return test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'inventory', 'payload' => $inventory]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret']);
}

function discToolMachine(Workspace $workspace, string $name = 'web-1'): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => $name]);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'disconnected_at' => null,
    ])->save();

    return $machine;
}

/** @return array{0: Workspace, 1: Machine, 2: string} */
function discToolSetup(string $name = 'web-1'): array
{
    $workspace = Workspace::factory()->create(['name' => 'Acme']);
    $machine = discToolMachine($workspace, $name);

    return [$workspace, $machine, mcpKey($workspace)];
}

function discToolViewer(Workspace $workspace): string
{
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);

    return mcpKey($workspace, $viewer);
}

/** @param  list<string>  $scopes */
function discToolApiKey(Workspace $workspace, array $scopes = Scopes::ALL, ?User $user = null): string
{
    [, $secret] = McpToken::issueKey($workspace, $user ?? $workspace->owner, 'CI', $scopes, McpToken::API);

    return $secret;
}

function discToolApi(string $method, string $path, string $key): TestResponse
{
    return test()->withHeader('Authorization', 'Bearer '.$key)->json($method, '/api/v1/'.$path);
}

test('list_discovered_systemd_services is a read-only MCP tool that read keys and viewers can call', function () {
    [$workspace, $machine] = discToolSetup();
    discToolSend($machine, discToolInventory(100, [], [discToolKey('nginx')]))->assertOk();

    $all = collect(mcpRequest($workspace, mcpKey($workspace), 'tools/list')->json('result.tools'))->keyBy('name');
    expect($all)->toHaveKey('list_discovered_systemd_services');
    $tool = $all['list_discovered_systemd_services'];
    expect($tool['name'])->toBe('list_discovered_systemd_services')
        ->and($tool['title'])->toBe('List discovered systemd services')
        ->and($tool['inputSchema']['properties'])->toHaveKeys(['machine', 'limit', 'offset'])
        ->and($tool['inputSchema']['additionalProperties'])->toBeFalse()
        ->and($tool['annotations'])->toMatchArray([
            'readOnlyHint' => true,
            'destructiveHint' => false,
            'idempotentHint' => true,
            'openWorldHint' => false,
        ])
        ->and($tool['description'])->toContain('passive')
        ->and($tool['description'])->toContain('inventory scan')
        ->and($tool['description'])->toContain('removed')
        ->and($tool['description'])->toContain('unknown')
        ->and($tool['description'])->toContain('aged')
        ->and($tool['description'])->toContain('No raw daemon errors');

    foreach ([mcpKey($workspace, scopes: [Scopes::READ]), discToolViewer($workspace)] as $key) {
        $result = mcpCall($workspace, $key, 'list_discovered_systemd_services');
        expect($result['error'])->toBeFalse()
            ->and($result['data']['machines'][0]['services'][0]['service_key'])->toBe(discToolKey('nginx'))
            ->and($result['data']['refreshHint'])->toBe('rescan_machine');
    }
});

test('machine filter, name and id resolution and bounded pagination work without crossing workspaces', function () {
    $this->travelTo('2026-12-25 10:00:00');
    [$workspace, $web, $key] = discToolSetup('web-1');
    $db = discToolMachine($workspace, 'db-1');
    discToolSend($web, discToolInventory(100, [], [discToolKey('nginx'), discToolKey('cron'), discToolKey('redis')]))->assertOk();
    discToolSend($db, discToolInventory(100, [], [discToolKey('postgres')]))->assertOk();

    $all = mcpCall($workspace, $key, 'list_discovered_systemd_services');
    expect($all['error'])->toBeFalse()
        ->and($all['data'])->toMatchArray([
            'limit' => 50,
            'total' => 2,
            'count' => 2,
            'offset' => 0,
            'more' => false,
            'fresh_seconds' => DiscoveredSystemdServices::FRESH_SECONDS,
            'refreshHint' => 'rescan_machine',
        ])
        ->and(collect($all['data']['machines'])->pluck('name')->all())->toBe(['db-1', 'web-1'])
        ->and($all['data']['machines'][1])->toMatchArray([
            'machine_id' => $web->id,
            'machine' => ['id' => $web->id, 'name' => 'web-1'],
            'online' => true,
            'fresh' => true,
            'truncated' => false,
        ]);

    foreach (['WEB-1', (string) $web->id] as $reference) {
        $one = mcpCall($workspace, $key, 'list_discovered_systemd_services', ['machine' => $reference]);
        expect($one['error'])->toBeFalse()
            ->and($one['data']['total'])->toBe(3)
            ->and($one['data']['count'])->toBe(3)
            ->and($one['data']['machines'])->toHaveCount(1)
            ->and($one['data']['machines'][0]['machine_id'])->toBe($web->id);
    }

    $first = mcpCall($workspace, $key, 'list_discovered_systemd_services', ['machine' => 'web-1', 'limit' => 2]);
    expect($first['data'])->toMatchArray(['limit' => 2, 'total' => 3, 'count' => 2, 'offset' => 0, 'more' => true])
        ->and($first['data']['machines'][0])->toMatchArray(['truncated' => true, 'total' => 3, 'count' => 2, 'offset' => 0, 'more' => true])
        ->and(array_column($first['data']['machines'][0]['services'], 'service_key'))->toBe([discToolKey('cron'), discToolKey('nginx')]);

    $next = mcpCall($workspace, $key, 'list_discovered_systemd_services', ['machine' => (string) $web->id, 'limit' => 2, 'offset' => 2]);
    expect($next['data'])->toMatchArray(['total' => 3, 'count' => 1, 'offset' => 2, 'more' => false])
        ->and($next['data']['machines'][0]['truncated'])->toBeFalse()
        ->and($next['data']['machines'][0]['services'][0]['service_key'])->toBe(discToolKey('redis'));

    $machinePage = mcpCall($workspace, $key, 'list_discovered_systemd_services', ['limit' => 1]);
    expect($machinePage['data'])->toMatchArray(['total' => 2, 'count' => 1, 'offset' => 0, 'more' => true])
        ->and($machinePage['data']['machines'][0]['name'])->toBe('db-1');
    $machineNext = mcpCall($workspace, $key, 'list_discovered_systemd_services', ['limit' => 1, 'offset' => 1]);
    expect($machineNext['data'])->toMatchArray(['total' => 2, 'count' => 1, 'offset' => 1, 'more' => false])
        ->and($machineNext['data']['machines'][0]['name'])->toBe('web-1');

    $foreignWorkspace = Workspace::factory()->create(['name' => 'Other']);
    $theirs = discToolMachine($foreignWorkspace, 'theirs');
    discToolSend($theirs, discToolInventory(100, [], [discToolKey('secret')]))->assertOk();

    foreach ([(string) $theirs->id, 'theirs'] as $reference) {
        $denied = mcpCall($workspace, $key, 'list_discovered_systemd_services', ['machine' => $reference]);
        expect($denied['error'])->toBeTrue()
            ->and($denied['text'])->toContain('No machine');
    }
    discToolApi('GET', 'discovered-systemd-services?machine='.$theirs->id, discToolApiKey($workspace, [Scopes::READ]))
        ->assertStatus(422)
        ->assertJsonPath('error.type', 'unprocessable');

    foreach ([
        ['limit' => 0],
        ['limit' => 201],
        ['offset' => -1],
        ['offset' => 10001],
        ['machine' => ['web-1']],
        ['machine' => '   '],
    ] as $bad) {
        $invalid = mcpCall($workspace, $key, 'list_discovered_systemd_services', $bad);
        expect($invalid['error'])->toBeTrue()
            ->and($invalid['text'])->toContain('Invalid arguments');
    }
});

test('observed, removed, restored and unknown systemd history stays labelled', function () {
    $this->travelTo('2026-12-25 10:00:00');
    [$workspace, $machine, $key] = discToolSetup();
    $nginx = discToolKey('nginx');
    $cron = discToolKey('cron');

    discToolSend($machine, discToolInventory(100, [], [$nginx, $cron]))->assertOk();
    $row = function (string $serviceKey) use ($workspace, $key, $machine): array {
        $result = mcpCall($workspace, $key, 'list_discovered_systemd_services', ['machine' => $machine->id]);

        return collect($result['data']['machines'][0]['services'])->firstWhere('service_key', $serviceKey);
    };

    $firstCron = $row($cron);
    expect($row($nginx))->toMatchArray(['unit' => 'nginx.service', 'state' => 'observed', 'status' => 'observed'])
        ->and($firstCron)->toMatchArray(['unit' => 'cron.service', 'state' => 'observed', 'status' => 'observed'])
        ->and($firstCron['last_removed_at'])->toBeNull()
        ->and($firstCron['last_report_at'])->not->toBeNull();

    $this->travel(10)->seconds();
    discToolSend($machine, discToolInventory(200, [], [$nginx]))->assertOk();
    $removedCron = $row($cron);
    $removedAt = $removedCron['last_removed_at'];
    expect($removedCron)->toMatchArray(['state' => 'removed', 'status' => 'removed'])
        ->and($removedAt)->not->toBeNull()
        ->and($row($nginx))->toMatchArray(['state' => 'observed', 'status' => 'observed']);

    $this->travel(10)->seconds();
    discToolSend($machine, discToolInventory(300, [], [$nginx, $cron]))->assertOk();
    $restoredCron = $row($cron);
    expect($restoredCron)->toMatchArray(['state' => 'observed', 'status' => 'observed'])
        ->and($restoredCron['first_seen_at'])->toBe($firstCron['first_seen_at'])
        ->and($restoredCron['last_removed_at'])->toBe($removedAt)
        ->and($restoredCron['last_seen_at'])->not->toBe($firstCron['last_seen_at']);

    $this->travel(10)->seconds();
    discToolSend($machine, discToolInventory(400, [discToolService($nginx, 'nginx')], [$nginx, 42]))->assertOk();
    expect($row($nginx))->toMatchArray(['state' => 'observed', 'status' => 'observed'])
        ->and($row($cron))->toMatchArray(['state' => 'unknown', 'status' => 'unknown']);

    $this->travel(10)->seconds();
    discToolSend($machine, discToolInventory(500))->assertOk();
    expect($row($nginx))->toMatchArray(['state' => 'unknown', 'status' => 'unknown'])
        ->and($row($cron))->toMatchArray(['state' => 'unknown', 'status' => 'unknown'])
        ->and($row($cron)['last_removed_at'])->toBe($removedAt);
});

test('freshness, age and offline status use server timestamps and server as_of', function () {
    $this->travelTo('2026-12-25 10:00:00');
    [$workspace, $machine, $key] = discToolSetup();
    discToolSend($machine, discToolInventory(100, [], [discToolKey('nginx')]))->assertOk();

    $fresh = mcpCall($workspace, $key, 'list_discovered_systemd_services', ['machine' => 'web-1'])['data'];
    expect($fresh['as_of'])->toBe('2026-12-25T10:00:00+00:00')
        ->and($fresh['fresh_seconds'])->toBe(DiscoveredSystemdServices::FRESH_SECONDS)
        ->and($fresh['machines'][0])->toMatchArray([
            'online' => true,
            'fresh' => true,
            'fresh_seconds' => DiscoveredSystemdServices::FRESH_SECONDS,
            'as_of' => '2026-12-25T10:00:00+00:00',
        ])
        ->and($fresh['machines'][0]['services'][0])->toMatchArray([
            'state' => 'observed',
            'status' => 'observed',
            'last_report_at' => '2026-12-25T10:00:00+00:00',
        ]);

    $machine->forceFill(['last_seen_at' => now()->addHour()])->save();
    $this->travel(DiscoveredSystemdServices::FRESH_SECONDS + 1)->seconds();
    $aged = mcpCall($workspace, $key, 'list_discovered_systemd_services', ['machine' => 'web-1'])['data']['machines'][0];
    expect($aged['online'])->toBeTrue()
        ->and($aged['fresh'])->toBeFalse()
        ->and($aged['services'][0])->toMatchArray(['state' => 'observed', 'status' => 'aged']);

    $machine->forceFill(['last_seen_at' => now()->subMinutes(5)])->save();
    $offline = mcpCall($workspace, $key, 'list_discovered_systemd_services', ['machine' => 'web-1'])['data']['machines'][0];
    expect($offline['online'])->toBeFalse()
        ->and($offline['fresh'])->toBeFalse()
        ->and($offline['services'][0])->toMatchArray(['state' => 'observed', 'status' => 'offline']);
});

test('reading through MCP or REST changes no catalogue rows, machine timestamps, jobs or HTTP calls', function () {
    $this->travelTo('2026-12-25 10:00:00');
    [$workspace, $machine, $key] = discToolSetup();
    discToolSend($machine, discToolInventory(100, [], [discToolKey('nginx'), discToolKey('cron')]))->assertOk();
    $apiKey = discToolApiKey($workspace, [Scopes::READ]);

    Http::fake();
    Queue::fake();

    $snapshot = function () use ($machine): array {
        $fresh = $machine->fresh();

        return [
            'count' => DiscoveredSystemdService::query()->count(),
            'rows' => DB::table('discovered_systemd_services')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'machine' => [
                $fresh->name,
                $fresh->inventory_scanned_at?->toIso8601String(),
                $fresh->last_seen_at?->toIso8601String(),
                $fresh->updated_at?->toIso8601String(),
            ],
        ];
    };
    $before = $snapshot();
    $jobs = DaemonJob::query()->count();
    $activity = Activity::query()->count();

    $mcp = mcpCall($workspace, $key, 'list_discovered_systemd_services', ['machine' => $machine->id]);
    expect($mcp['error'])->toBeFalse()
        ->and($mcp['data']['refreshHint'])->toBe('rescan_machine');

    discToolApi('GET', 'discovered-systemd-services?machine='.$machine->id.'&limit=1', $apiKey)
        ->assertOk()
        ->assertJsonPath('data.refreshHint', 'rescan_machine')
        ->assertJsonPath('data.count', 1)
        ->assertJsonPath('data.machines.0.machine_id', $machine->id);

    expect($snapshot())->toBe($before)
        ->and(DiscoveredSystemdService::query()->count())->toBe(2)
        ->and(DaemonJob::query()->count())->toBe($jobs)
        ->and(Activity::query()->count())->toBe($activity);
    Http::assertNothingSent();
    Queue::assertNothingPushed();
});

test('the REST route exposes the read-only tool through the API auth and scope path', function () {
    [$workspace, $machine] = discToolSetup();
    discToolSend($machine, discToolInventory(100, [], [discToolKey('nginx')]))->assertOk();

    expect(collect(ApiRoutes::all())->where('tool', 'list_discovered_systemd_services')->values()->all())
        ->toBe([[
            'method' => 'GET',
            'path' => 'discovered-systemd-services',
            'tool' => 'list_discovered_systemd_services',
            'tag' => 'Machines',
        ]]);

    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $keys = [
        discToolApiKey($workspace, [Scopes::READ]),
        discToolApiKey($workspace, Scopes::ALL, $viewer),
    ];

    foreach ($keys as $secret) {
        discToolApi('GET', 'discovered-systemd-services', $secret)
            ->assertOk()
            ->assertHeader('RateLimit-Limit')
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.machines.0.machine.id', $machine->id)
            ->assertJsonPath('data.machines.0.services.0.service_key', discToolKey('nginx'));
    }

    $readKey = $keys[0];
    discToolApi('GET', 'discovered-systemd-services?limit=0', $readKey)
        ->assertStatus(422)
        ->assertJsonPath('error.type', 'invalid_arguments');
    discToolApi('GET', 'discovered-systemd-services?offset=10001', $readKey)
        ->assertStatus(422)
        ->assertJsonPath('error.type', 'invalid_arguments');

    $spec = $this->getJson('/api/v1/openapi.json')->assertOk()->json();
    expect($spec['paths']['/discovered-systemd-services']['get'])->toMatchArray([
        'operationId' => 'list_discovered_systemd_services',
        'x-scope' => Scopes::READ,
        'x-tool' => 'list_discovered_systemd_services',
        'x-destructive' => false,
    ]);
});
