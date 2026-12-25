<?php

use App\Enums\Plan;
use App\Mcp\Tools\LogTools;
use App\Models\LogEntry;
use App\Models\LogSourceStatus;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Logs\LogAdmission;
use App\Support\Logs\LogCollectionStatus;
use App\Support\Logs\LogStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
});

/** @return array{0: Workspace, 1: Machine} */
function lcsSetup(Plan $plan = Plan::Pro, string $name = 'Web One'): array
{
    $workspace = Workspace::factory()->onPlan($plan)->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => $name]);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now()])->save();

    return [$workspace, $machine];
}

/** @param  list<array<string, mixed>>  $lines */
function lcsShip(Machine $machine, array $lines): void
{
    test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'logs', 'payload' => ['lines' => $lines, 'dropped' => 0]]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
}

/** @param  array<string, mixed>  $overrides */
function lcsLine(string $message, array $overrides = []): array
{
    return ['service' => 'docker:aaa', 'name' => 'web', 'ts' => now()->getTimestampMs(), 'stream' => 'stdout', 'line' => $message, ...$overrides];
}

test('durable usage stays in collection status across a cache flush', function () {
    [$workspace, $machine] = lcsSetup();
    lcsShip($machine, [lcsLine('one'), lcsLine('two')]);

    Cache::flush();
    LogStore::flush();

    $status = LogCollectionStatus::summary($workspace);

    expect($status['quota'])->toMatchArray([
        'kept' => 2,
        'dropped' => 0,
        'rowLimit' => $workspace->logLinesPerDay(),
        'byteLimit' => LogAdmission::byteLimit($workspace),
        'headroom' => 'ok',
        'exempt' => false,
    ])
        ->and($status['quota']['admittedBytes'])->toBeGreaterThan(0)
        ->and($status['quota']['droppedBytes'])->toBe(0)
        ->and($status['quota']['resetsAt'])->not->toBeEmpty()
        ->and($status['captureWindow']['ms'])->toBe(LogAdmission::captureWindowMs())
        ->and($status['captureWindow']['seconds'])->toBeGreaterThan(0)
        ->and($status['sources'])->toHaveCount(1)
        ->and($status['sources'][0]['machineId'])->toBe($machine->id)
        ->and($status['sources'][0]['lastReceiptAt'])->not->toBeNull()
        ->and($status['sources'][0]['lastAcceptedAt'])->not->toBeNull()
        ->and($status['sources'][0]['state'])->toBe('accepted');
});

test('source status separates never, dropped and accepted machines with safe reasons', function () {
    [$workspace, $accepted] = lcsSetup(name: 'Accepted');
    $dropped = Machine::factory()->for($workspace)->create(['name' => 'Dropped']);
    $never = Machine::factory()->for($workspace)->create(['name' => 'Never']);
    $unsafe = Machine::factory()->for($workspace)->create(['name' => 'Unsafe']);

    foreach ([$dropped, $never, $unsafe] as $machine) {
        $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now()])->save();
    }

    lcsShip($accepted, [lcsLine('good')]);
    lcsShip($dropped, [lcsLine('expired', ['ts' => now()->subDays(2)->getTimestampMs()])]);

    $at = CarbonImmutable::now();
    LogSourceStatus::query()->create([
        'workspace_id' => $workspace->id,
        'machine_id' => $unsafe->id,
        'last_receipt_at' => $at,
        'last_drop_reason' => 'raw-secret=abc',
        'last_dropped_at' => $at,
    ]);

    $status = LogCollectionStatus::summary($workspace);
    $sources = collect($status['sources'])->keyBy('machineName');

    expect($sources['Never']['state'])->toBe('never')
        ->and($sources['Never']['lastReceiptAt'])->toBeNull()
        ->and($sources['Never']['lastAcceptedAt'])->toBeNull()
        ->and($sources['Never']['lastDroppedAt'])->toBeNull()
        ->and($sources['Dropped']['state'])->toBe('dropped')
        ->and($sources['Dropped']['lastReceiptAt'])->not->toBeNull()
        ->and($sources['Dropped']['lastAcceptedAt'])->toBeNull()
        ->and($sources['Dropped']['lastDropReason'])->toBe(LogAdmission::OUTSIDE_WINDOW)
        ->and($sources['Dropped']['lastDroppedAt'])->not->toBeNull()
        ->and($sources['Accepted']['state'])->toBe('accepted')
        ->and($sources['Accepted']['lastAcceptedAt'])->not->toBeNull()
        ->and($sources['Accepted']['lastDropReason'])->toBeNull()
        ->and($sources['Unsafe']['state'])->toBe('dropped')
        ->and($sources['Unsafe']['lastDropReason'])->toBe('other')
        ->and(json_encode($status))->not->toContain('raw-secret=abc');
});

test('collection status only includes machines and source rows from its workspace', function () {
    [$workspace, $machine] = lcsSetup(name: 'Own Machine');
    [$other, $theirs] = lcsSetup(name: 'Their Machine');

    LogSourceStatus::query()->create([
        'workspace_id' => $other->id,
        'machine_id' => $theirs->id,
        'last_receipt_at' => now(),
        'last_accepted_at' => now(),
    ]);
    LogSourceStatus::query()->create([
        'workspace_id' => $workspace->id,
        'machine_id' => $theirs->id,
        'last_receipt_at' => now(),
        'last_drop_reason' => LogAdmission::STORAGE_FULL,
        'last_dropped_at' => now(),
    ]);

    $own = LogCollectionStatus::summary($workspace);
    $theirsStatus = LogCollectionStatus::summary($other);

    expect($own['sources'])->toHaveCount(1)
        ->and($own['sources'][0])->toMatchArray([
            'machineId' => $machine->id,
            'machineName' => 'Own Machine',
            'state' => 'never',
        ])
        ->and($own['sources'][0]['lastReceiptAt'])->toBeNull()
        ->and(json_encode($own))->not->toContain('Their Machine')
        ->and($theirsStatus['sources'])->toHaveCount(1)
        ->and($theirsStatus['sources'][0])->toMatchArray([
            'machineId' => $theirs->id,
            'machineName' => 'Their Machine',
            'state' => 'accepted',
        ]);
});

test('a workspace with log lines but no source status shows no receipt yet, not healthy', function () {
    [$workspace, $machine] = lcsSetup();

    LogEntry::query()->insert([
        'machine_id' => $machine->id,
        'service_key' => 'docker:aaa',
        'service' => 'web',
        'logged_at' => now()->getTimestampMs(),
        'level' => 'info',
        'stream' => 'stdout',
        'message' => 'line without a source record',
    ]);

    $status = LogCollectionStatus::summary($workspace);

    expect($status['quota']['kept'])->toBe(0)
        ->and($status['quota']['dropped'])->toBe(0)
        ->and($status['quota']['admittedBytes'])->toBe(0)
        ->and($status['sources'])->toHaveCount(1)
        ->and($status['sources'][0])->toMatchArray([
            'machineId' => $machine->id,
            'machineName' => 'Web One',
            'lastReceiptAt' => null,
            'lastAcceptedAt' => null,
            'lastDropReason' => null,
            'lastDroppedAt' => null,
            'state' => 'never',
        ]);

    $this->actingAs($workspace->owner)->get($workspace->url().'/logs')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/Logs')
            ->has('lines', 1)
            ->where('collection.quota.kept', 0)
            ->where('collection.quota.rowLimit', $workspace->logLinesPerDay())
            ->where('collection.quota.byteLimit', LogAdmission::byteLimit($workspace))
            ->where('collection.captureWindow.ms', LogAdmission::captureWindowMs())
            ->has('collection.captureWindow.seconds')
            ->where('collection.sources.0.machineId', $machine->id)
            ->where('collection.sources.0.state', 'never')
            ->where('collection.sources.0.lastReceiptAt', null));
});

test('get_log_stats adds collection status without exposing content or unsafe reasons', function () {
    config()->set('mcp.groups', [LogTools::class]);

    [$workspace, $accepted] = lcsSetup(name: 'Accepted');
    $never = Machine::factory()->for($workspace)->create(['name' => 'Never']);
    $unsafe = Machine::factory()->for($workspace)->create(['name' => 'Unsafe']);
    foreach ([$never, $unsafe] as $machine) {
        $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now()])->save();
    }

    lcsShip($accepted, [lcsLine('do-not-expose-log-content')]);
    LogSourceStatus::query()->create([
        'workspace_id' => $workspace->id,
        'machine_id' => $unsafe->id,
        'last_receipt_at' => now(),
        'last_drop_reason' => 'token=super-secret',
        'last_dropped_at' => now(),
    ]);

    $result = mcpCall($workspace, mcpKey($workspace), 'get_log_stats');

    expect($result['error'])->toBeFalse()
        ->and($result['data'])->toHaveKeys(['window', 'filters', 'total', 'byLevel', 'machines', 'services', 'servicesTotal', 'timeline', 'retentionDays', 'collection', 'url'])
        ->and($result['data']['total'])->toBe(1)
        ->and($result['data']['collection']['quota']['kept'])->toBe(1)
        ->and($result['data']['collection']['captureWindow']['ms'])->toBe(LogAdmission::captureWindowMs());

    $sources = collect($result['data']['collection']['sources'])->keyBy('machineName');
    expect($sources['Never']['state'])->toBe('never')
        ->and($sources['Never']['lastReceiptAt'])->toBeNull()
        ->and($sources['Accepted']['state'])->toBe('accepted')
        ->and($sources['Unsafe']['state'])->toBe('dropped')
        ->and($sources['Unsafe']['lastDropReason'])->toBe('other')
        ->and(json_encode($result['data']))->not->toContain('do-not-expose-log-content')
        ->and(json_encode($result['data']))->not->toContain('token=super-secret');

    $tools = collect(mcpRequest($workspace, mcpKey($workspace), 'tools/list')->json('result.tools'))->keyBy('name');
    expect($tools['get_log_stats']['description'])
        ->toContain('durable daily usage')
        ->toContain('no receipt yet');
});
