<?php

use App\Api\ApiRoutes;
use App\Enums\Plan;
use App\Mcp\Scopes;
use App\Mcp\Tools\MachineTools;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\MachineKernelEvent;
use App\Models\McpToken;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Machines\MachinePolicies;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    config()->set('mcp.groups', [MachineTools::class]);
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
});

function kmtMachine(Workspace $workspace, string $name = 'web-1'): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => $name]);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'certificate_serial' => bin2hex(random_bytes(6)),
        'daemon_version' => 'v0.2.0',
        'last_seen_at' => now(),
        'disconnected_at' => null,
    ])->save();

    return $machine->fresh();
}

function kmtSend(Machine $machine, array $events): TestResponse
{
    return test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'kernel_events', 'payload' => ['events' => $events]]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret']);
}

function kmtApiKey(Workspace $workspace, array $scopes = Scopes::ALL, ?User $user = null): string
{
    [, $secret] = McpToken::issueKey($workspace, $user ?? $workspace->owner, 'CI', $scopes, McpToken::API);

    return $secret;
}

function kmtApi(string $method, string $path, string $key): TestResponse
{
    return test()->withHeader('Authorization', 'Bearer '.$key)->json($method, '/api/v1/'.$path);
}

test('list_kernel_events is a read-only MCP tool available to read keys and viewers', function () {
    $this->travelTo('2026-12-25 12:00:00');
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Acme']);
    MachinePolicies::defaultFor($workspace)->update(['kernel_events' => true]);
    $machine = kmtMachine($workspace);
    kmtSend($machine, [[
        'kind' => 'oom_kill',
        'source' => 'kernel.oom',
        'ts' => now()->getTimestamp() - 30,
        'data' => ['process' => 'worker', 'pid' => '7'],
    ]])->assertOk();

    $all = collect(mcpRequest($workspace, mcpKey($workspace), 'tools/list')->json('result.tools'))->keyBy('name');
    expect($all)->toHaveKey('list_kernel_events');
    $tool = $all['list_kernel_events'];
    expect($tool['name'])->toBe('list_kernel_events')
        ->and($tool['title'])->toBe('List kernel events')
        ->and($tool['inputSchema']['properties'])->toHaveKeys(['machine', 'kind', 'maintenance', 'source', 'since', 'until', 'query', 'limit', 'offset'])
        ->and($tool['inputSchema']['additionalProperties'])->toBeFalse()
        ->and($tool['annotations'])->toMatchArray([
            'readOnlyHint' => true,
            'destructiveHint' => false,
            'idempotentHint' => true,
            'openWorldHint' => false,
        ])
        ->and($tool['description'])->toContain('opt-in')
        ->and($tool['description'])->toContain('maintenance');

    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    foreach ([mcpKey($workspace, scopes: [Scopes::READ]), mcpKey($workspace, $viewer)] as $key) {
        $result = mcpCall($workspace, $key, 'list_kernel_events', ['machine' => 'web-1']);
        expect($result['error'])->toBeFalse()
            ->and($result['data']['total'])->toBe(1)
            ->and($result['data']['events'][0]['kind'])->toBe('oom_kill')
            ->and($result['data']['events'][0]['source'])->toBe('kernel.oom')
            ->and($result['data']['events'][0]['timestamp'])->toBe(now()->getTimestamp() - 30)
            ->and($result['data']['events'][0]['maintenance'])->toBeFalse()
            ->and($result['data']['events'][0]['unexpected'])->toBeTrue();
    }
});

test('the REST routes expose kernel events through API auth and stay bounded', function () {
    $this->travelTo('2026-12-25 12:00:00');
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Acme']);
    MachinePolicies::defaultFor($workspace)->update(['kernel_events' => true]);
    $machine = kmtMachine($workspace);
    $now = now()->getTimestamp();
    kmtSend($machine, [
        ['kind' => 'boot', 'source' => '/proc/boot', 'ts' => $now - 60],
        ['kind' => 'reboot_required', 'source' => '/run/reboot-required', 'ts' => $now - 10],
    ])->assertOk();

    expect(collect(ApiRoutes::all())->where('tool', 'list_kernel_events')->values()->all())->toBe([
        ['method' => 'GET', 'path' => 'kernel-events', 'tool' => 'list_kernel_events', 'tag' => 'Machines'],
        ['method' => 'GET', 'path' => 'machines/{machine}/kernel-events', 'tool' => 'list_kernel_events', 'tag' => 'Machines'],
    ]);

    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    foreach ([kmtApiKey($workspace), kmtApiKey($workspace, Scopes::ALL, $viewer)] as $secret) {
        kmtApi('GET', 'kernel-events?limit=1', $secret)
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.more', true)
            ->assertJsonPath('data.events.0.kind', 'reboot_required')
            ->assertJsonPath('data.events.0.source', '/run/reboot-required');

        kmtApi('GET', 'machines/'.$machine->id.'/kernel-events?kind=boot', $secret)
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.events.0.machine.id', $machine->id)
            ->assertJsonPath('data.events.0.kind', 'boot');
    }

    $readKey = kmtApiKey($workspace);
    kmtApi('GET', 'kernel-events?limit=0', $readKey)
        ->assertStatus(422)
        ->assertJsonPath('error.type', 'invalid_arguments');
    kmtApi('GET', 'kernel-events?kind=panic', $readKey)
        ->assertStatus(422)
        ->assertJsonPath('error.type', 'invalid_arguments');
    kmtApi('GET', 'kernel-events?offset=10001', $readKey)
        ->assertStatus(422)
        ->assertJsonPath('error.type', 'invalid_arguments');

    $spec = $this->getJson('/api/v1/openapi.json')->assertOk()->json();
    expect($spec['paths']['/kernel-events']['get'])->toMatchArray([
        'operationId' => 'list_kernel_events',
        'x-scope' => Scopes::READ,
        'x-tool' => 'list_kernel_events',
        'x-destructive' => false,
    ]);
    expect($spec['paths']['/machines/{machine}/kernel-events']['get']['x-tool'])->toBe('list_kernel_events');
});

test('listing kernel events is passive and changes nothing', function () {
    Queue::fake();
    $this->travelTo('2026-12-25 12:00:00');
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    MachinePolicies::defaultFor($workspace)->update(['kernel_events' => true]);
    $machine = kmtMachine($workspace);
    kmtSend($machine, [['kind' => 'boot', 'ts' => now()->getTimestamp() - 5]])->assertOk();

    $snapshot = fn () => [
        MachineKernelEvent::query()->count(),
        DaemonJob::query()->count(),
        Activity::query()->count(),
        $machine->fresh()->getAttributes(),
    ];
    $before = $snapshot();
    $apiKey = kmtApiKey($workspace);

    $mcp = mcpCall($workspace, mcpKey($workspace), 'list_kernel_events', ['machine' => $machine->id]);
    expect($mcp['error'])->toBeFalse()
        ->and($mcp['data']['total'])->toBe(1);
    kmtApi('GET', 'kernel-events?machine='.$machine->id, $apiKey)->assertOk()->assertJsonPath('data.total', 1);

    expect($snapshot())->toBe($before);
    Http::assertNothingSent();
    Queue::assertNothingPushed();
});
