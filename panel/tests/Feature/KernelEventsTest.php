<?php

use App\Enums\Plan;
use App\Mcp\Tools\MachineTools;
use App\Models\Machine;
use App\Models\MachineKernelEvent;
use App\Models\MaintenanceWindow;
use App\Models\Workspace;
use App\Support\Machines\KernelEvents;
use App\Support\Machines\MachinePolicies;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

function keMachine(Workspace $workspace, string $name = 'web-1'): Machine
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

function keEnable(Workspace $workspace): void
{
    MachinePolicies::defaultFor($workspace)->update(['kernel_events' => true]);
}

/** @param array<string, mixed> $payload */
function keSend(Machine $machine, string $kind, array $payload): TestResponse
{
    config()->set('daemon.gateway_secret', 'test-gateway-secret');

    return test()->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', [
        'envelopes' => [['v' => 1, 'kind' => $kind, 'payload' => $payload]],
    ], ['X-Gateway-Secret' => 'test-gateway-secret']);
}

/** @return list<array<string, mixed>> */
function keControls(): array
{
    return collect(Http::recorded())->map(fn ($pair) => $pair[0])
        ->filter(fn ($r) => str_ends_with($r->url(), '/control') && ($r->data()['control']['type'] ?? null) === 'reconfigure')
        ->map(fn ($r) => ['uid' => Str::between($r->url(), '/machines/', '/control'), ...$r->data()['control']])
        ->values()->all();
}

test('kernel events are off by default and only ingest after the policy opts in', function () {
    $this->travelTo('2026-12-25 12:00:00');
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = keMachine($workspace);
    $policy = MachinePolicies::defaultFor($workspace);

    expect($policy->kernel_events)->toBeFalse()
        ->and($policy->settings()['kernel_events'])->toBeFalse()
        ->and($policy->toPageProps()['kernel_events'])->toBeFalse()
        ->and($policy->toDaemon())->not->toHaveKey('kernel_events');

    $event = ['kind' => 'oom_kill', 'source' => 'kernel.oom', 'ts' => now()->getTimestamp() - 5, 'data' => ['process' => 'php-fpm', 'pid' => '42']];
    keSend($machine, 'event', $event)->assertOk();
    keSend($machine, 'kernel_events', ['events' => [$event]])->assertOk();
    keSend($machine, 'telemetry', ['samples' => [], 'kernel_events' => [$event]])->assertOk();

    expect(MachineKernelEvent::query()->count())->toBe(0)
        ->and(KernelEvents::view($machine)['enabled'])->toBeFalse()
        ->and(KernelEvents::view($machine)['total'])->toBe(0);

    keEnable($workspace);
    $policy->refresh();
    expect($policy->kernel_events)->toBeTrue()
        ->and($policy->toPageProps()['kernel_events'])->toBeTrue()
        ->and($policy->toDaemon())->toHaveKey('kernel_events', true);

    keSend($machine, 'event', $event)->assertOk();
    expect(MachineKernelEvent::query()->count())->toBe(1);
});

test('hello sends the opt-in policy and turns off a daemon that reports it without opting in', function () {
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['ok' => true])]);
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = keMachine($workspace);

    $hello = fn (array $extra) => $this->postJson('/api/gateway/hello', [
        'serial' => $machine->certificate_serial,
        'hello' => [
            'machine_id' => $machine->uid,
            'daemon_version' => 'v0.2.0',
            'supported_majors' => [1],
            'facts' => ['hostname' => 'web-1'],
            ...$extra,
        ],
    ], ['X-Gateway-Secret' => 'test-gateway-secret'])->assertOk();

    $hello(['kernel_events' => true]);
    expect(keControls())->toHaveCount(1)
        ->and(keControls()[0])->toBe(['uid' => $machine->uid, 'type' => 'reconfigure', 'kernel_events' => false]);

    keEnable($workspace);
    $hello(['kernel_events' => false]);
    expect(keControls())->toHaveCount(2)
        ->and(keControls()[1])->toBe(['uid' => $machine->uid, 'type' => 'reconfigure', 'kernel_events' => true]);
});

test('oom, boot and reboot-required events keep source and timestamp and deduplicate replays', function () {
    $this->travelTo('2026-12-25 12:00:00');
    config()->set('mcp.groups', [MachineTools::class]);
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = keMachine($workspace);
    keEnable($workspace);
    $now = now()->getTimestamp();

    keSend($machine, 'event', [
        'kind' => 'oom_kill',
        'data' => ['source' => 'kernel.oom', 'ts' => $now - 60, 'process' => 'php-fpm', 'pid' => '4242'],
    ])->assertOk();
    keSend($machine, 'kernel_events', ['events' => [[
        'kind' => 'boot',
        'ts' => $now - 300,
        'data' => ['boot_id' => 'boot-abc'],
    ], [
        'kind' => 'boot_change',
        'source' => '/proc/sys/kernel/random/boot_id',
        'occurred_at' => $now - 240,
        'data' => ['previous' => 'boot-old', 'current' => 'boot-abc'],
    ]]])->assertOk();
    keSend($machine, 'telemetry', [
        'samples' => [],
        'kernel_events' => [[
            'kind' => 'reboot_required',
            'ts' => $now - 120,
        ]],
    ])->assertOk();

    $events = MachineKernelEvent::query()->orderBy('occurred_at')->get()->keyBy('kind');
    expect($events)->toHaveCount(4)
        ->and($events['oom_kill']->source)->toBe('kernel.oom')
        ->and($events['oom_kill']->severity)->toBe('critical')
        ->and($events['oom_kill']->summary)->toBe('OOM kill: php-fpm (pid 4242)')
        ->and($events['oom_kill']->occurred_at)->toBe($now - 60)
        ->and($events['boot']->source)->toBe('/proc/sys/kernel/random/boot_id')
        ->and($events['boot']->severity)->toBe('info')
        ->and($events['boot']->summary)->toBe('Machine boot observed')
        ->and($events['boot']->occurred_at)->toBe($now - 300)
        ->and($events['boot_change']->severity)->toBe('warning')
        ->and($events['boot_change']->summary)->toBe('Machine boot changed')
        ->and($events['reboot_required']->source)->toBe('/run/reboot-required')
        ->and($events['reboot_required']->occurred_at)->toBe($now - 120);

    $view = KernelEvents::view($machine);
    $reboot = collect($view['events'])->firstWhere('kind', 'reboot_required');
    expect($view['enabled'])->toBeTrue()
        ->and($view['total'])->toBe(4)
        ->and($view['events'][0]['kind'])->toBe('oom_kill')
        ->and($reboot['kind'])->toBe('reboot_required')
        ->and($reboot['source'])->toBe('/run/reboot-required')
        ->and($reboot['timestamp'])->toBe($now - 120)
        ->and($reboot['at'])->toBe('2026-12-25T11:58:00+00:00')
        ->and($reboot['maintenance'])->toBeFalse()
        ->and($reboot['unexpected'])->toBeTrue();

    // The same event again is stored once.
    keSend($machine, 'event', [
        'kind' => 'oom_kill',
        'data' => ['source' => 'kernel.oom', 'ts' => $now - 60, 'process' => 'php-fpm', 'pid' => '4242'],
    ])->assertOk();
    expect(MachineKernelEvent::query()->count())->toBe(4);

    $this->actingAs($workspace->owner)
        ->get($workspace->url().'/machines/'.$machine->id)
        ->assertInertia(fn (Assert $page) => $page
            ->where('machine.kernelEvents.enabled', true)
            ->where('machine.kernelEvents.total', 4)
            ->where('machine.kernelEvents.events.0.kind', 'oom_kill')
            ->where('machine.kernelEvents.events.0.source', 'kernel.oom')
            ->where('machine.kernelEvents.events.0.timestamp', $now - 60));

    $mcp = mcpCall($workspace, mcpKey($workspace), 'get_machine', ['machine' => 'web-1']);
    expect($mcp['error'])->toBeFalse()
        ->and($mcp['data']['kernelEvents']['enabled'])->toBeTrue()
        ->and($mcp['data']['kernelEvents']['total'])->toBe(4)
        ->and($mcp['data']['kernelEvents']['events'][0]['kind'])->toBe('oom_kill')
        ->and(collect($mcp['data']['kernelEvents']['events'])->firstWhere('kind', 'reboot_required')['source'])->toBe('/run/reboot-required');
});

test('deliberate maintenance distinguishes planned restarts from unexpected ones', function () {
    $this->travelTo('2026-12-25 12:00:00');
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    keEnable($workspace);
    $now = now()->getTimestamp();

    $planned = keMachine($workspace, 'planned-1');
    $planned->forceFill(['maintenance_until' => now()->addHour()])->save();
    keSend($planned, 'event', ['kind' => 'boot', 'ts' => $now - 300])->assertOk();

    $windowed = keMachine($workspace, 'windowed-1');
    MaintenanceWindow::query()->create([
        'workspace_id' => $workspace->id,
        'machine_id' => $windowed->id,
        'created_by' => $workspace->owner_id,
        'starts_at' => now()->subHours(2),
        'ends_at' => now()->addHour(),
        'action' => 'reboot',
        'state' => 'active',
    ]);
    keSend($windowed, 'event', ['kind' => 'boot_change', 'ts' => $now - 600])->assertOk();

    $surprise = keMachine($workspace, 'surprise-1');
    keSend($surprise, 'event', ['kind' => 'boot', 'ts' => $now - 300])->assertOk();

    $plannedEvent = KernelEvents::view($planned)['events'][0];
    $windowEvent = KernelEvents::view($windowed)['events'][0];
    $surpriseEvent = KernelEvents::view($surprise)['events'][0];

    expect($plannedEvent)->toMatchArray(['kind' => 'boot', 'maintenance' => true, 'unexpected' => false])
        ->and($windowEvent)->toMatchArray(['kind' => 'boot_change', 'maintenance' => true, 'unexpected' => false])
        ->and($surpriseEvent)->toMatchArray(['kind' => 'boot', 'maintenance' => false, 'unexpected' => true]);
});

test('kernel events are isolated by workspace and by machine', function () {
    $this->travelTo('2026-12-25 12:00:00');
    config()->set('mcp.groups', [MachineTools::class]);
    $mine = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Mine']);
    $theirs = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Theirs']);
    keEnable($mine);
    keEnable($theirs);
    $mineMachine = keMachine($mine, 'mine-1');
    $theirsMachine = keMachine($theirs, 'theirs-1');
    $now = now()->getTimestamp();

    keSend($mineMachine, 'event', ['kind' => 'oom_kill', 'ts' => $now - 10, 'data' => ['process' => 'mine']])->assertOk();
    keSend($theirsMachine, 'event', ['kind' => 'oom_kill', 'ts' => $now - 10, 'data' => ['process' => 'theirs']])->assertOk();

    $mineSearch = KernelEvents::search($mine);
    expect($mineSearch['total'])->toBe(1)
        ->and($mineSearch['events'][0]['summary'])->toBe('OOM kill: mine')
        ->and(KernelEvents::search($mine, ['machine_id' => $theirsMachine->id])['total'])->toBe(0)
        ->and(KernelEvents::view($mineMachine)['events'][0]['summary'])->toBe('OOM kill: mine')
        ->and(KernelEvents::view($theirsMachine)['events'][0]['summary'])->toBe('OOM kill: theirs');

    $key = mcpKey($mine);
    $listed = mcpCall($mine, $key, 'list_kernel_events');
    expect($listed['error'])->toBeFalse()
        ->and($listed['data']['total'])->toBe(1)
        ->and($listed['data']['events'][0]['machine']['name'])->toBe('mine-1');

    foreach ([(string) $theirsMachine->id, 'theirs-1'] as $reference) {
        $denied = mcpCall($mine, $key, 'list_kernel_events', ['machine' => $reference]);
        expect($denied['error'])->toBeTrue()
            ->and($denied['text'])->toContain('No machine');
    }
});

test('kernel event ingestion is bounded and normalizes oversize or invalid fields', function () {
    $this->travelTo('2026-12-25 12:00:00');
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = keMachine($workspace);
    keEnable($workspace);
    $now = now()->getTimestamp();

    $many = [];
    for ($i = 0; $i < 40; $i++) {
        $many['field'.$i] = str_repeat('v', 300);
    }
    keSend($machine, 'kernel_events', ['events' => [
        'not-an-array',
        ['kind' => 'panic', 'ts' => $now],
        [
            'kind' => 'OOM_KILL',
            'source' => str_repeat('s', 300),
            'summary' => str_repeat('m', 600),
            'detail' => str_repeat('d', 2000),
            'severity' => 'emergency',
            'ts' => $now + 10000,
            'data' => $many,
        ],
        [
            'kind' => 'boot',
            'ts' => -5,
            'data' => ['process' => true, 'pid' => 7, 'nested' => ['x' => 'y'], 'bad key' => 3],
        ],
    ]])->assertOk();

    expect(MachineKernelEvent::query()->count())->toBe(2);
    $oom = MachineKernelEvent::query()->where('kind', 'oom_kill')->sole();
    $boot = MachineKernelEvent::query()->where('kind', 'boot')->sole();

    $oomData = $oom->data ?? [];
    $firstValue = reset($oomData);
    expect(mb_strlen($oom->source))->toBe(KernelEvents::MAX_SOURCE)
        ->and(mb_strlen($oom->summary))->toBe(KernelEvents::MAX_SUMMARY)
        ->and(mb_strlen($oom->detail))->toBe(KernelEvents::MAX_DETAIL)
        ->and($oom->severity)->toBe('critical')
        ->and($oom->occurred_at)->toBe($now)
        ->and($oomData)->toHaveCount(KernelEvents::MAX_DATA_FIELDS)
        ->and(mb_strlen((string) array_key_first($oomData)))->toBeLessThanOrEqual(KernelEvents::MAX_DATA_KEY)
        ->and(mb_strlen((string) $firstValue))->toBe(KernelEvents::MAX_DATA_VALUE)
        ->and($boot->occurred_at)->toBe($now)
        ->and($boot->source)->toBe('/proc/sys/kernel/random/boot_id')
        ->and($boot->data)->toBe(['bad key' => '3', 'pid' => '7', 'process' => 'true']);
});

test('a kernel event batch keeps at most 100 and a machine keeps at most 500', function () {
    $this->travelTo('2026-12-25 12:00:00');
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = keMachine($workspace);
    keEnable($workspace);
    $now = now()->getTimestamp();

    $make = fn (int $from, int $to) => array_map(fn (int $i) => [
        'kind' => 'oom_kill',
        'ts' => $now - 10000 + $i,
        'summary' => 'event '.$i,
        'data' => ['process' => 'proc'.$i],
    ], range($from, $to));

    keSend($machine, 'kernel_events', ['events' => $make(1, 130)])->assertOk();
    expect(MachineKernelEvent::query()->count())->toBe(KernelEvents::MAX_BATCH);

    foreach ([[131, 230], [231, 330], [331, 430], [431, 530], [531, 630]] as [$from, $to]) {
        keSend($machine, 'kernel_events', ['events' => $make($from, $to)])->assertOk();
    }

    expect(MachineKernelEvent::query()->count())->toBe(KernelEvents::MAX_PER_MACHINE)
        ->and(MachineKernelEvent::query()->where('summary', 'event 131')->exists())->toBeTrue()
        ->and(MachineKernelEvent::query()->where('summary', 'event 100')->exists())->toBeFalse()
        ->and(MachineKernelEvent::query()->where('summary', 'event 1')->exists())->toBeFalse()
        ->and(MachineKernelEvent::query()->where('summary', 'event 630')->exists())->toBeTrue();
});

test('search filters and bounds are validated', function () {
    $this->travelTo('2026-12-25 12:00:00');
    config()->set('mcp.groups', [MachineTools::class]);
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = keMachine($workspace);
    keEnable($workspace);
    $now = now()->getTimestamp();

    keSend($machine, 'kernel_events', ['events' => [
        ['kind' => 'oom_kill', 'source' => 'kernel.oom', 'ts' => $now - 100, 'summary' => 'OOM killed worker', 'detail' => 'memory pressure'],
        ['kind' => 'boot', 'source' => '/proc/boot', 'ts' => $now - 50, 'summary' => 'Machine boot observed'],
        ['kind' => 'reboot_required', 'source' => '/run/reboot-required', 'ts' => $now - 20, 'summary' => 'Reboot required'],
    ]])->assertOk();

    $expected = KernelEvents::search($workspace, ['limit' => 1000]);
    expect($expected['limit'])->toBe(KernelEvents::MAX_LIMIT)
        ->and(KernelEvents::search($workspace, ['limit' => 0])['limit'])->toBe(1)
        ->and(KernelEvents::search($workspace, ['offset' => -5])['offset'])->toBe(0);

    $key = mcpKey($workspace);
    expect(mcpCall($workspace, $key, 'list_kernel_events', ['kind' => 'oom_kill'])['data']['total'])->toBe(1)
        ->and(mcpCall($workspace, $key, 'list_kernel_events', ['source' => 'kernel.oom'])['data']['total'])->toBe(1)
        ->and(mcpCall($workspace, $key, 'list_kernel_events', ['query' => 'pressure'])['data']['total'])->toBe(1)
        ->and(mcpCall($workspace, $key, 'list_kernel_events', ['since' => $now - 60])['data']['total'])->toBe(2)
        ->and(mcpCall($workspace, $key, 'list_kernel_events', ['until' => $now - 60])['data']['total'])->toBe(1)
        ->and(mcpCall($workspace, $key, 'list_kernel_events', ['maintenance' => false])['data']['total'])->toBe(3)
        ->and(mcpCall($workspace, $key, 'list_kernel_events', ['maintenance' => true])['data']['total'])->toBe(0)
        ->and(mcpCall($workspace, $key, 'list_kernel_events', ['limit' => 2])['data']['more'])->toBeTrue()
        ->and(mcpCall($workspace, $key, 'list_kernel_events', ['limit' => 2, 'offset' => 2])['data']['count'])->toBe(1);

    foreach ([
        ['limit' => 0],
        ['limit' => 201],
        ['offset' => -1],
        ['offset' => 10001],
        ['kind' => 'panic'],
        ['maintenance' => 'yes'],
        ['source' => str_repeat('s', 201)],
        ['query' => str_repeat('q', 201)],
        ['machine' => []],
    ] as $bad) {
        $invalid = mcpCall($workspace, $key, 'list_kernel_events', $bad);
        expect($invalid['error'])->toBeTrue()
            ->and($invalid['text'])->toContain('Invalid arguments');
    }
});

test('kernel event migrations roll back and apply again', function () {
    $policyMigration = require database_path('migrations/2026_12_31_020000_add_kernel_events_to_machine_policies.php');
    $eventsMigration = require database_path('migrations/2026_12_31_020100_create_machine_kernel_events_table.php');

    expect(Schema::hasColumn('machine_policies', 'kernel_events'))->toBeTrue()
        ->and(Schema::hasTable('machine_kernel_events'))->toBeTrue();

    $eventsMigration->down();
    $policyMigration->down();
    expect(Schema::hasTable('machine_kernel_events'))->toBeFalse()
        ->and(Schema::hasColumn('machine_policies', 'kernel_events'))->toBeFalse();

    $policyMigration->up();
    $eventsMigration->up();
    expect(Schema::hasColumn('machine_policies', 'kernel_events'))->toBeTrue()
        ->and(Schema::hasTable('machine_kernel_events'))->toBeTrue();
});
