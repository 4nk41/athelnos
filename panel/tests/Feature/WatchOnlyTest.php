<?php

use App\Enums\Plan;
use App\Mcp\Tools\MachineTools;
use App\Mcp\Tools\ServiceTools;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\DaemonJobQueue;
use App\Support\Machines\WatchOnly;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config()->set('mcp.groups', [ServiceTools::class, MachineTools::class]);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
});

/** @return array{0: Workspace, 1: Machine, 2: string} */
function watchOnlySetup(): array
{
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Acme']);
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'daemon_version' => 'v0.2.0',
        'inventory' => ['scanned_at' => now()->getTimestamp(), 'complete' => true, 'listeners' => [], 'services' => [
            ['key' => 'docker:life', 'name' => 'managed-app', 'kind' => 'app', 'manager' => 'docker', 'status' => 'running', 'ports' => [],
                'capabilities' => ['metrics', 'lifecycle', 'logs'], 'details' => ['managed' => 'true']],
            ['key' => 'docker:watch', 'name' => 'watchy', 'kind' => 'app', 'manager' => 'docker', 'status' => 'running', 'ports' => [],
                'capabilities' => ['metrics', 'logs'], 'details' => ['managed' => 'true']],
            ['key' => 'docker:flagged', 'name' => 'flagged-app', 'kind' => 'app', 'manager' => 'docker', 'status' => 'running', 'ports' => [],
                'watch_only' => true, 'capabilities' => ['lifecycle'], 'details' => ['managed' => 'true']],
            ['key' => 'systemd:legacy.service', 'name' => 'legacy.service', 'kind' => 'web', 'manager' => 'systemd', 'status' => 'running', 'ports' => [],
                'details' => ['managed' => 'true']],
        ]],
    ])->save();

    return [$workspace, $machine, mcpKey($workspace)];
}

test('services and machines expose explicit watch-only capability states and good messages', function () {
    config()->set('daemon.commands_enabled', true);
    [$workspace, $machine, $key] = watchOnlySetup();
    $base = $workspace->url().'/machines/'.$machine->id.'/services/';

    $states = ['observe_only', 'command_exec_disabled', 'lifecycle_disabled', 'scan_only'];

    $this->actingAs($workspace->owner)->get($workspace->url().'/machines')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('machines.0.watchOnly', false)
            ->where('machines.0.capabilityStates', [])
            ->where('machines.0.watch.mode', 'managed')
            ->where('machines.0.watch.commandExecEnabled', true)
            ->where('machines.0.watch.lifecycleEnabled', true));

    $this->actingAs($workspace->owner)->get($workspace->url().'/services')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('services', function ($services) use ($states) {
            $rows = collect($services)->keyBy('key');
            $watch = $rows['docker:watch'];
            $life = $rows['docker:life'];

            return $watch['watchOnly'] === true
                && $watch['capabilityStates'] === $states
                && $watch['watch']['reason'] === 'lifecycle_capability_missing'
                && str_contains((string) $watch['watch']['message'], 'watch-only')
                && $life['watchOnly'] === false
                && $life['capabilityStates'] === []
                && $life['watch']['mode'] === 'managed';
        }));

    $this->actingAs($workspace->owner)->get($base.'docker:watch')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('service.watchOnly', true)
            ->where('service.capabilityStates', $states)
            ->where('service.watch.mode', 'watch_only')
            ->where('service.watch.observeOnly', true)
            ->where('service.watch.scanOnly', true)
            ->where('service.watch.commandExecEnabled', false)
            ->where('service.watch.lifecycleEnabled', false)
            ->where('service.watch.reason', 'lifecycle_capability_missing')
            ->where('service.watch.message', fn ($message) => str_contains((string) $message, 'watch-only')
                && str_contains((string) $message, 'command execution and lifecycle actions are disabled')));

    $watch = mcpCall($workspace, $key, 'get_service', ['machine' => 'web-1', 'service' => 'docker:watch']);
    expect($watch['error'])->toBeFalse()
        ->and($watch['data']['service']['watchOnly'])->toBeTrue()
        ->and($watch['data']['service']['capabilityStates'])->toBe($states)
        ->and($watch['data']['controls']['watchOnly'])->toBeTrue()
        ->and($watch['data']['controls']['capabilityStates'])->toBe($states)
        ->and($watch['data']['controls']['canControl'])->toBeFalse()
        ->and($watch['data']['controls']['canRunCommands'])->toBeFalse()
        ->and($watch['data']['controls']['unavailable'])->toContain('watch-only')
        ->and($watch['data']['controls']['note'])->toContain('watch-only');

    $life = mcpCall($workspace, $key, 'get_service', ['machine' => 'web-1', 'service' => 'docker:life']);
    expect($life['error'])->toBeFalse()
        ->and($life['data']['controls']['watchOnly'])->toBeFalse()
        ->and($life['data']['controls']['canControl'])->toBeTrue()
        ->and($life['data']['controls']['canRunCommands'])->toBeTrue();

    $listed = collect(mcpCall($workspace, $key, 'list_services', ['machine' => 'web-1'])['data']['services'])->keyBy('key');
    expect($listed['docker:watch']['watchOnly'])->toBeTrue()
        ->and($listed['docker:life']['watchOnly'])->toBeFalse()
        ->and($listed['docker:flagged']['watchOnly'])->toBeTrue();

    $machineData = mcpCall($workspace, $key, 'get_machine', ['machine' => 'web-1']);
    expect($machineData['data']['watchOnly'])->toBeFalse()
        ->and($machineData['data']['capabilityStates'])->toBe([])
        ->and($machineData['data']['watch']['mode'])->toBe('managed');

    $service = ['key' => 'docker:custom', 'name' => 'custom', 'capabilities' => ['lifecycle']];
    expect(WatchOnly::serviceState($machine, $service)['watchOnly'])->toBeFalse()
        ->and(WatchOnly::serviceState($machine, ['key' => 'docker:no-caps', 'name' => 'no-caps'])['watchOnly'])->toBeFalse()
        ->and(WatchOnly::serviceState($machine, ['key' => 'docker:scan', 'name' => 'scanner', 'mode' => 'scan_only'])['reason'])->toBe('service_watch_only')
        ->and(WatchOnly::serviceState($machine, ['key' => 'docker:obs', 'name' => 'observer', 'details' => ['observe_only' => 'true']])['reason'])->toBe('service_watch_only')
        ->and(WatchOnly::serviceState($machine, ['key' => 'docker:logs', 'name' => 'logs-only', 'capabilities' => ['logs']])['reason'])->toBe('lifecycle_capability_missing')
        ->and(WatchOnly::serviceState($machine, ['key' => 'docker:logs', 'name' => 'logs-only', 'capabilities' => ['logs']])['states'])->toBe($states);
});

test('shell, lifecycle and control attempts on a watch-only service are refused while observation stays available', function () {
    config()->set('daemon.commands_enabled', true);
    [$workspace, $machine, $key] = watchOnlySetup();
    $actions = $workspace->url().'/machines/'.$machine->id.'/services/docker:watch/actions';

    foreach ([
        ['run_command', ['machine' => 'web-1', 'service' => 'docker:watch', 'command' => 'id']],
        ['restart_service', ['machine' => 'web-1', 'service' => 'docker:watch']],
        ['stop_service', ['machine' => 'web-1', 'service' => 'docker:watch', 'confirm' => 'watchy']],
        ['remove_service', ['machine' => 'web-1', 'service' => 'docker:watch', 'confirm' => 'watchy']],
        ['repair_service', ['machine' => 'web-1', 'service' => 'docker:watch']],
        ['clone_service', ['machine' => 'web-1', 'service' => 'docker:watch', 'name' => 'watchy-copy', 'port' => 18080, 'copy_data' => false]],
    ] as [$tool, $arguments]) {
        $refused = mcpCall($workspace, $key, $tool, $arguments);
        expect($refused['error'])->toBeTrue($tool)
            ->and($refused['text'])->toContain('watch-only')
            ->and($refused['text'])->toContain('command execution and lifecycle actions are disabled');
    }

    $this->actingAs($workspace->owner)->postJson($actions, ['action' => 'restart'])
        ->assertStatus(409)->assertJsonPath('code', 'watch_only');
    $this->actingAs($workspace->owner)->postJson($actions, ['action' => 'exec', 'command' => 'id'])
        ->assertStatus(409)->assertJsonPath('code', 'watch_only');
    $this->actingAs($workspace->owner)->postJson($actions, ['action' => 'stop'])
        ->assertStatus(409)->assertJsonPath('code', 'watch_only');

    try {
        app(DaemonJobQueue::class)->queue($machine, $workspace->owner, 'service_exec', ['type' => 'service_exec', 'service' => 'docker:watch', 'command' => 'id'], 'docker:watch');
        $this->fail('A direct queue call should have been refused for a watch-only service.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('watch-only');
    }

    expect(DaemonJob::query()->count())->toBe(0);
    Http::assertNothingSent();

    $logs = mcpCall($workspace, $key, 'get_service_logs', ['machine' => 'web-1', 'service' => 'docker:watch', 'lines' => 20]);
    expect($logs['error'])->toBeFalse()
        ->and(DaemonJob::query()->sole()->kind)->toBe('service_logs');
});

test('the default panel keeps its unchanged watch-only behaviour and old refusal message', function () {
    config()->set('daemon.commands_enabled', false);
    [$workspace, $machine, $key] = watchOnlySetup();
    $base = $workspace->url().'/machines/'.$machine->id.'/services/';
    $states = ['observe_only', 'command_exec_disabled', 'lifecycle_disabled', 'scan_only'];

    $this->actingAs($workspace->owner)->get($workspace->url().'/machines')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('machines.0.watchOnly', true)
            ->where('machines.0.capabilityStates', $states)
            ->where('machines.0.watch.mode', 'watch_only')
            ->where('machines.0.watch.reason', 'panel_read_only')
            ->where('machines.0.watch.message', WatchOnly::PANEL_WATCH_MESSAGE));

    $this->actingAs($workspace->owner)->get($base.'docker:life')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('service.watchOnly', true)
            ->where('service.capabilityStates', $states)
            ->where('service.watch.reason', 'panel_read_only')
            ->where('service.watch.message', WatchOnly::PANEL_WATCH_MESSAGE));

    $service = mcpCall($workspace, $key, 'get_service', ['machine' => 'web-1', 'service' => 'docker:life']);
    expect($service['error'])->toBeFalse()
        ->and($service['data']['controls']['watchOnly'])->toBeTrue()
        ->and($service['data']['controls']['canControl'])->toBeFalse()
        ->and($service['data']['controls']['canRunCommands'])->toBeFalse()
        ->and($service['data']['controls']['unavailable'])->toBe(WatchOnly::PANEL_WATCH_MESSAGE)
        ->and($service['data']['controls']['note'])->toBe(WatchOnly::PANEL_WATCH_MESSAGE);

    expect(app(DaemonJobQueue::class)->unavailable($machine))->toBe(WatchOnly::PANEL_MESSAGE);

    foreach ([
        ['restart_service', ['machine' => 'web-1', 'service' => 'docker:life']],
        ['run_command', ['machine' => 'web-1', 'service' => 'docker:life', 'command' => 'id']],
    ] as [$tool, $arguments]) {
        $refused = mcpCall($workspace, $key, $tool, $arguments);
        expect($refused['error'])->toBeTrue($tool)
            ->and($refused['text'])->toContain('isn’t turned on');
    }

    $this->actingAs($workspace->owner)->postJson($base.'docker:life/actions', ['action' => 'restart'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'watch_only')
        ->assertJsonPath('error', WatchOnly::PANEL_MESSAGE);

    expect(DaemonJob::query()->count())->toBe(0);
    Http::assertNothingSent();
});
