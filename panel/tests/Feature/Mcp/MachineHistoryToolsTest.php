<?php

use App\Api\ApiRoutes;
use App\Mcp\Scopes;
use App\Mcp\Tools\MachineTools;
use App\Models\Machine;
use App\Models\MachineSample;
use App\Models\McpToken;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;

beforeEach(fn () => config()->set('mcp.groups', [MachineTools::class]));

function machineHistoryMcpNow(): CarbonImmutable
{
    return CarbonImmutable::parse('2026-10-05 12:00:30', 'UTC');
}

function machineHistoryMcpSample(Machine $machine, int $ts, array $attributes = []): MachineSample
{
    return MachineSample::query()->create([
        'machine_id' => $machine->id,
        'ts' => $ts,
        'samples' => 1,
        'cpu' => 10,
        'cpu_max' => 20,
        'mem_used' => 100,
        'mem_max' => 200,
        'disk_percent' => 30,
        'load_1' => 0.5,
        'load_5' => 0.4,
        'load_15' => 0.3,
        'processes' => 5,
        'net_rx' => 1000,
        'net_tx' => 2000,
        ...$attributes,
    ]);
}

/** @return array{0: Workspace, 1: Machine, 2: string} */
function machineHistoryMcpSetup(): array
{
    $workspace = Workspace::factory()->create(['name' => 'Acme']);
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);

    return [$workspace, $machine, mcpKey($workspace)];
}

function machineHistoryMcpRange(): array
{
    return [
        'from' => machineHistoryMcpNow()->subHour()->toIso8601String(),
        'to' => machineHistoryMcpNow()->toIso8601String(),
    ];
}

test('get_machine_history is listed for read scopes and viewers with read-only annotations', function () {
    [$workspace, , $key] = machineHistoryMcpSetup();
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);

    foreach ([$key, mcpKey($workspace, scopes: [Scopes::READ]), mcpKey($workspace, $viewer)] as $connection) {
        $tools = collect(mcpRequest($workspace, $connection, 'tools/list')->assertOk()->json('result.tools'))->keyBy('name');
        expect($tools->has('get_machine_history'))->toBeTrue()
            ->and($tools['get_machine_history']['annotations']['readOnlyHint'])->toBeTrue()
            ->and($tools['get_machine_history']['inputSchema']['required'])->toContain('machine', 'from', 'to');
    }
});

test('get_machine_history returns bounded unit labeled points for viewers', function () {
    $this->travelTo(machineHistoryMcpNow());
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $key = mcpKey($workspace, $viewer);
    $minute = machineHistoryMcpNow()->startOfMinute();
    machineHistoryMcpSample($machine, $minute->getTimestamp(), ['samples' => 3, 'cpu' => 25, 'cpu_max' => 60]);
    machineHistoryMcpSample($machine, $minute->subMinute()->getTimestamp(), ['samples' => 2, 'cpu' => 15, 'cpu_max' => 30]);

    $result = mcpCall($workspace, $key, 'get_machine_history', [
        'machine' => 'web-1',
        ...machineHistoryMcpRange(),
        'bucket' => 'minute',
    ]);

    expect($result['error'])->toBeFalse()
        ->and($result['data']['machine'])->toBe(['id' => $machine->id, 'name' => 'web-1'])
        ->and($result['data']['bucket'])->toBe('minute')
        ->and($result['data']['bucketSeconds'])->toBe(60)
        ->and($result['data']['units']['cpuPercent'])->toBe('percent')
        ->and($result['data']['units']['memoryBytes'])->toBe('bytes')
        ->and($result['data']['points'])->toHaveCount(2)
        ->and(array_column($result['data']['points'], 'ts'))->toBe([$minute->subMinute()->getTimestamp(), $minute->getTimestamp()])
        ->and($result['data']['points'][1])->toMatchArray([
            'at' => CarbonImmutable::createFromTimestampUTC($minute->getTimestamp())->toIso8601String(),
            'cpuPercent' => 25,
            'cpuMaxPercent' => 60,
            'memoryBytes' => ['used' => 100, 'max' => 200],
            'diskPercent' => 30,
            'samples' => 3,
        ]);
});

test('get_machine_history bounds auto mode and reports range and limit errors', function () {
    $this->travelTo(machineHistoryMcpNow());
    [$workspace, $machine, $key] = machineHistoryMcpSetup();
    $now = machineHistoryMcpNow();
    $call = fn (array $arguments) => mcpCall($workspace, $key, 'get_machine_history', $arguments);
    $minute = $now->startOfMinute();
    foreach ([1, 2, 3] as $offset) {
        machineHistoryMcpSample($machine, $minute->subMinutes($offset)->getTimestamp());
    }

    $auto = $call([
        'machine' => 'web-1',
        'from' => $now->subDay()->toIso8601String(),
        'to' => $now->toIso8601String(),
    ]);
    expect($auto['error'])->toBeFalse()
        ->and($auto['data']['bucket'])->toBe('auto')
        ->and($auto['data']['bucketSeconds'])->toBe(720)
        ->and($auto['data']['points'])->toHaveCount(120);

    expect($call(['machine' => 'web-1', ...machineHistoryMcpRange(), 'bucket' => 'minute', 'limit' => 2])['error'])->toBeTrue()
        ->and($call(['machine' => 'web-1', 'from' => 'bad', 'to' => $now->toIso8601String()])['error'])->toBeTrue()
        ->and($call(['machine' => 'web-1', 'from' => $now->toIso8601String(), 'to' => $now->subHour()->toIso8601String()])['error'])->toBeTrue()
        ->and($call(['machine' => 'web-1', 'from' => $now->subDays(30)->subSecond()->toIso8601String(), 'to' => $now->toIso8601String()])['error'])->toBeTrue()
        ->and($call(['machine' => 'web-1', 'from' => $now->subDays(20)->toIso8601String(), 'to' => $now->addDays(11)->toIso8601String()])['error'])->toBeTrue()
        ->and($call(['machine' => 'web-1', ...machineHistoryMcpRange(), 'bucket' => 'hour'])['error'])->toBeTrue()
        ->and($call(['machine' => 'web-1', ...machineHistoryMcpRange(), 'bucket' => 'minute', 'limit' => 2001])['error'])->toBeTrue()
        ->and($call(['machine' => 'web-1', 'to' => $now->toIso8601String()])['error'])->toBeTrue();

    $other = Workspace::factory()->create();
    $theirs = Machine::factory()->for($other)->create(['name' => 'theirs']);
    $cross = $call(['machine' => (string) $theirs->id, ...machineHistoryMcpRange()]);
    expect($cross['error'])->toBeTrue()
        ->and($cross['text'])->toContain('No machine');
});

test('the REST route exposes get_machine_history with workspace scope and validation', function () {
    $this->travelTo(machineHistoryMcpNow());
    [$workspace, $machine] = machineHistoryMcpSetup();
    $minute = machineHistoryMcpNow()->startOfMinute();
    machineHistoryMcpSample($machine, $minute->getTimestamp(), ['samples' => 2, 'cpu' => 35]);
    $apiKey = McpToken::issueKey($workspace, $workspace->owner, 'API', [Scopes::READ], McpToken::API)[1];
    $query = ['from' => machineHistoryMcpNow()->subHour()->toIso8601String(), 'to' => machineHistoryMcpNow()->toIso8601String(), 'bucket' => 'minute'];

    $this->withToken($apiKey)
        ->getJson("/api/v1/machines/{$machine->id}/history?".http_build_query($query))
        ->assertOk()
        ->assertJsonPath('data.bucket', 'minute')
        ->assertJsonPath('data.points.0.cpuPercent', 35)
        ->assertJsonPath('data.units.cpuPercent', 'percent');

    $this->withToken($apiKey)
        ->getJson("/api/v1/machines/{$machine->id}/history?from=bad&to=bad")
        ->assertStatus(422)
        ->assertJsonPath('error.type', 'invalid_arguments');

    expect(collect(ApiRoutes::all())->contains(fn (array $route) => $route['method'] === 'GET' && $route['path'] === 'machines/{machine}/history' && $route['tool'] === 'get_machine_history'))->toBeTrue();

    $spec = $this->getJson('/api/v1/openapi.json')->assertOk()->json();
    expect($spec['paths']['/machines/{machine}/history']['get']['x-tool'])->toBe('get_machine_history')
        ->and($spec['paths']['/machines/{machine}/history']['get']['x-scope'])->toBe(Scopes::READ);
});
