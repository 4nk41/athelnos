<?php

use App\Enums\Plan;
use App\Models\LogEntry;
use App\Models\LogSourceStatus;
use App\Models\LogUsageDay;
use App\Models\Machine;
use App\Models\Workspace;
use App\Models\WorkspaceLogStore;
use App\Support\Logs\LogAdmission;
use App\Support\Logs\LogBuffer;
use App\Support\Logs\LogQuota;
use App\Support\Logs\LogStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
});

/** @return array{0: Workspace, 1: Machine, 2: WorkspaceLogStore|null} */
function lbMachine(Plan $plan = Plan::Pro, bool $ownStore = false, array $store = []): array
{
    $workspace = Workspace::factory()->onPlan($plan)->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'Web One']);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now()])->save();

    return [$workspace, $machine, $ownStore ? ownLogStore($workspace, $store) : null];
}

/** @param  list<array<string, mixed>>  $lines */
function lbShip(Machine $machine, array $lines): void
{
    test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => 'logs', 'payload' => ['lines' => $lines, 'dropped' => 0]]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();
}

/** @param  array<string, mixed>  $overrides */
function lbLine(string $message, array $overrides = []): array
{
    return ['service' => 'docker:aaa', 'name' => 'web', 'ts' => now()->getTimestampMs(), 'stream' => 'stdout', 'line' => $message, ...$overrides];
}

function lbUsage(Workspace $workspace, ?string $day = null): ?LogUsageDay
{
    return LogUsageDay::query()
        ->where('workspace_id', $workspace->id)
        ->where('day', $day ?? now('UTC')->toDateString())
        ->first();
}

function lbMoveStore(WorkspaceLogStore $store, string $path): void
{
    $store->forceFill(['database' => $path])->save();
    DB::purge('logs_ws_'.$store->workspace_id);
    LogStore::flush();
}

function lbBreakStore(WorkspaceLogStore $store): string
{
    $path = $store->database;
    lbMoveStore($store, sys_get_temp_dir().'/athelnos-missing-'.Str::random(8).'/logs.sqlite');

    return $path;
}

test('admitted log usage is durable across a cache flush', function () {
    [$workspace, $machine] = lbMachine();

    lbShip($machine, [lbLine('one'), lbLine('two')]);

    $usage = lbUsage($workspace);
    expect($usage)->not->toBeNull()
        ->and($usage->admitted_rows)->toBe(2)
        ->and($usage->admitted_bytes)->toBeGreaterThan(0);

    Cache::flush();
    LogStore::flush();

    expect(LogQuota::today($workspace)['kept'])->toBe(2)
        ->and(LogQuota::keptToday($workspace))->toBe(2)
        ->and(lbUsage($workspace)?->admitted_rows)->toBe(2);
});

test('expired backlog is rejected by wall clock without logging', function () {
    [$workspace, $machine] = lbMachine(Plan::Business);
    $old = now()->subDays(2)->getTimestampMs();

    lbShip($machine, [lbLine('expired', ['ts' => $old])]);
    Cache::flush();
    LogStore::flush();
    lbShip($machine, [lbLine('still expired', ['ts' => $old])]);

    expect(LogEntry::query()->count())->toBe(0)
        ->and(LogBuffer::size($workspace->id))->toBe(0);

    $usage = lbUsage($workspace);
    expect($usage)->not->toBeNull()
        ->and($usage->admitted_rows)->toBe(0)
        ->and($usage->dropped_rows)->toBe(2)
        ->and($usage->dropped_bytes)->toBeGreaterThan(0);

    $status = LogSourceStatus::query()
        ->where('workspace_id', $workspace->id)
        ->where('machine_id', $machine->id)
        ->sole();

    expect($status->last_receipt_at)->not->toBeNull()
        ->and($status->last_accepted_at)->toBeNull()
        ->and($status->last_drop_reason)->toBe(LogAdmission::OUTSIDE_WINDOW)
        ->and($status->last_dropped_at)->not->toBeNull();
});

test('the daily row quota rejects lines past the durable limit and records drops', function () {
    [$workspace, $machine] = lbMachine();
    $day = now('UTC')->toDateString();
    LogUsageDay::query()->create([
        'workspace_id' => $workspace->id,
        'day' => $day,
        'admitted_rows' => $workspace->logLinesPerDay() - 1,
    ]);

    lbShip($machine, [lbLine('one'), lbLine('two'), lbLine('three')]);

    $usage = lbUsage($workspace, $day);
    expect(LogEntry::query()->pluck('message')->all())->toBe(['one'])
        ->and($usage?->admitted_rows)->toBe($workspace->logLinesPerDay())
        ->and($usage?->dropped_rows)->toBe(2)
        ->and($usage?->full_at)->not->toBeNull();

    $status = LogSourceStatus::query()
        ->where('workspace_id', $workspace->id)
        ->where('machine_id', $machine->id)
        ->sole();
    expect($status->last_drop_reason)->toBe(LogAdmission::QUOTA_FULL)
        ->and($status->last_accepted_at)->not->toBeNull();
});

test('the byte ceiling rejects lines past capacity and records dropped bytes', function () {
    config()->set('athelnos.log_storage_bytes', 70);
    [$workspace, $machine] = lbMachine();

    lbShip($machine, [lbLine(str_repeat('a', 40)), lbLine(str_repeat('b', 40))]);

    $usage = lbUsage($workspace);
    expect(LogEntry::query()->count())->toBe(1)
        ->and($usage?->admitted_rows)->toBe(1)
        ->and($usage?->dropped_rows)->toBe(1)
        ->and($usage?->admitted_bytes)->toBeLessThanOrEqual(70)
        ->and($usage?->dropped_bytes)->toBeGreaterThan(0);

    $status = LogSourceStatus::query()
        ->where('workspace_id', $workspace->id)
        ->where('machine_id', $machine->id)
        ->sole();
    expect($status->last_drop_reason)->toBe(LogAdmission::STORAGE_FULL);
});

test('a successful purge releases only the capacity it physically deleted', function () {
    $start = now()->startOfDay()->addHours(12);
    $this->travelTo($start);
    config()->set('athelnos.log_storage_bytes', 70);
    [$workspace, $machine, $store] = lbMachine(Plan::Business, true, ['prune' => true]);

    lbShip($machine, [lbLine(str_repeat('x', 40))]);
    $usage = lbUsage($workspace, $start->toDateString());
    expect($usage?->admitted_rows)->toBe(1)
        ->and(LogStore::entries($workspace)->count())->toBe(1);

    $this->travelTo($start->copy()->addDays(31));
    $this->artisan('logs:prune')->assertSuccessful();
    LogStore::flush();

    $usage = LogUsageDay::query()
        ->where('workspace_id', $workspace->id)
        ->where('day', $start->toDateString())
        ->sole();
    expect($usage->admitted_rows)->toBe(0)
        ->and($usage->admitted_bytes)->toBe(0)
        ->and($usage->purged_at)->not->toBeNull()
        ->and(LogStore::entries($workspace)->count())->toBe(0);

    lbShip($machine, [lbLine(str_repeat('y', 40))]);
    expect(LogStore::entries($workspace)->count())->toBe(1);
});

test('disabled external pruning keeps entries and their charged capacity', function () {
    $start = now()->startOfDay()->addHours(12);
    $this->travelTo($start);
    config()->set('athelnos.log_storage_bytes', 70);
    [$workspace, $machine] = lbMachine(Plan::Business, true, ['prune' => false]);

    lbShip($machine, [lbLine(str_repeat('x', 40))]);

    $this->travelTo($start->copy()->addDays(31));
    $this->artisan('logs:prune')->assertSuccessful();
    LogStore::flush();

    $usage = lbUsage($workspace, $start->toDateString());
    expect($usage?->admitted_rows)->toBe(1)
        ->and($usage?->purged_at)->toBeNull()
        ->and(LogStore::entries($workspace)->count())->toBe(1);

    lbShip($machine, [lbLine(str_repeat('y', 40))]);
    $usage = lbUsage($workspace, $start->toDateString());
    $today = lbUsage($workspace);
    expect($usage?->admitted_rows)->toBe(1)
        ->and($usage?->dropped_rows)->toBe(0)
        ->and($today?->dropped_rows)->toBe(1)
        ->and(LogSourceStatus::query()->where('machine_id', $machine->id)->value('last_drop_reason'))->toBe(LogAdmission::STORAGE_FULL);
});

test('a failed external prune keeps entries and their charged capacity', function () {
    $start = now()->startOfDay()->addHours(12);
    $this->travelTo($start);
    [$workspace, $machine, $store] = lbMachine(Plan::Business, true, ['prune' => true]);

    lbShip($machine, [lbLine('old line')]);
    $path = lbBreakStore($store);

    $this->travelTo($start->copy()->addDays(31));
    $this->artisan('logs:prune')->assertSuccessful();

    $usage = lbUsage($workspace, $start->toDateString());
    expect($usage?->admitted_rows)->toBe(1)
        ->and($usage?->purged_at)->toBeNull();

    lbMoveStore($store, $path);
    expect(LogStore::entries($workspace)->pluck('message')->all())->toBe(['old line']);
});

test('buffered rows reuse their reservation instead of being charged twice on flush', function () {
    [$workspace, $machine, $store] = lbMachine(Plan::Business, true);
    $path = lbBreakStore($store);

    lbShip($machine, [lbLine('one'), lbLine('two')]);

    $usage = lbUsage($workspace);
    expect(LogBuffer::size($workspace->id))->toBe(2)
        ->and($usage?->admitted_rows)->toBe(2)
        ->and($usage?->admitted_bytes)->toBeGreaterThan(0);
    $chargedBytes = $usage?->admitted_bytes;

    lbMoveStore($store, $path);
    $this->artisan('logs:flush-buffers')->assertSuccessful();
    LogStore::flush();

    $usage = lbUsage($workspace);
    expect(LogBuffer::size($workspace->id))->toBe(0)
        ->and(LogStore::entries($workspace)->count())->toBe(2)
        ->and($usage?->admitted_rows)->toBe(2)
        ->and($usage?->admitted_bytes)->toBe($chargedBytes);
});

test('an unreachable external store remains charged across failed flushes', function () {
    [$workspace, $machine, $store] = lbMachine(Plan::Business, true);
    lbBreakStore($store);

    lbShip($machine, [lbLine('one'), lbLine('two')]);
    $usage = lbUsage($workspace);
    $chargedBytes = $usage?->admitted_bytes;
    expect($usage?->admitted_rows)->toBe(2)
        ->and($chargedBytes)->toBeGreaterThan(0);

    $this->artisan('logs:flush-buffers')->assertSuccessful();

    $usage = lbUsage($workspace);
    expect($usage?->admitted_rows)->toBe(2)
        ->and($usage?->admitted_bytes)->toBe($chargedBytes)
        ->and(LogBuffer::size($workspace->id))->toBe(2);
});
