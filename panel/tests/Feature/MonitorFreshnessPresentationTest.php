<?php

use App\Enums\Plan;
use App\Mcp\Scopes;
use App\Mcp\Tools\MonitorTools;
use App\Models\McpToken;
use App\Models\Monitor;
use App\Models\Workspace;
use App\Support\Monitors\HostResolver;
use App\Support\SchedulerHeartbeat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    config()->set('mcp.groups', [MonitorTools::class]);
    config()->set('monitors.check_certificates', false);

    app()->instance(HostResolver::class, new class extends HostResolver
    {
        public function resolve(string $host): array
        {
            if (str_contains($host, 'internal') || str_contains($host, 'nowhere')) {
                return [];
            }
            if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
                return $this->allowed(trim($host, '[]')) ? [trim($host, '[]')] : [];
            }

            return ['93.184.215.14'];
        }
    });
});

/** @return array{0: Workspace, 1: string, 2: string} */
function freshnessWorkspace(): array
{
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => 'Acme']);
    [, $apiKey] = McpToken::issueKey($workspace, $workspace->owner, 'CI', Scopes::ALL, McpToken::API);

    return [$workspace, $apiKey, mcpKey($workspace)];
}

/** @param  array<string, mixed>  $overrides */
function freshnessMonitor(Workspace $workspace, array $overrides = []): Monitor
{
    return $workspace->monitors()->create([
        'name' => 'Shop',
        'type' => 'http',
        'url' => 'https://shop.example.com/',
        'interval_seconds' => 60,
        'timeout_seconds' => 10,
        'status' => 'pending',
        'alerts' => true,
        ...$overrides,
    ]);
}

/** @param  array<string, mixed>  $body */
function freshnessApi(string $method, string $path, string $key, array $body = []): TestResponse
{
    return test()->withHeader('Authorization', "Bearer {$key}")->json($method, "/api/v1/{$path}", $body);
}

test('stale scheduled results stay stale through manual probes and recover on a scheduled run', function () {
    [$workspace, $apiKey, $mcpKey] = freshnessWorkspace();
    Http::fake(['https://shop.example.com/*' => Http::response('ok')]);
    $monitor = freshnessMonitor($workspace, ['next_check_at' => now()]);

    Cache::forever(SchedulerHeartbeat::KEY, now()->timestamp);
    $this->artisan('monitors:run --scheduled')->assertSuccessful();

    $monitor->refresh();
    expect($monitor->status)->toBe('up')
        ->and($monitor->last_scheduled_check_at)->not->toBeNull();
    $scheduledAt = $monitor->last_scheduled_check_at->toIso8601String();
    $checkedAt = $monitor->last_checked_at->toIso8601String();

    $this->actingAs($workspace->owner)->get($workspace->url('/monitors'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/Monitors')
            ->where('monitors.0.status', 'up')
            ->where('monitors.0.lastStatus', 'up')
            ->where('monitors.0.lastCheckedAt', $checkedAt)
            ->where('monitors.0.lastScheduledCheckAt', $scheduledAt)
            ->where('schedulerHealth.scheduler', 'healthy')
            ->where('schedulerHealth.probe', 'healthy')
            ->where('schedulerHealth.lastTickAt', fn ($value) => is_string($value) && $value !== '')
            ->where('schedulerHealth.lastSuccessfulRunAt', fn ($value) => is_string($value) && $value !== ''));

    $this->actingAs($workspace->owner)->get($workspace->url("/monitors/{$monitor->id}"))
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/MonitorShow')
            ->where('monitor.status', 'up')
            ->where('monitor.lastStatus', 'up')
            ->where('monitor.lastCheckedAt', $checkedAt)
            ->where('monitor.lastScheduledCheckAt', $scheduledAt)
            ->where('schedulerHealth.scheduler', 'healthy')
            ->where('schedulerHealth.probe', 'healthy'));

    $mcpList = mcpCall($workspace, $mcpKey, 'list_monitors');
    expect($mcpList['error'])->toBeFalse()
        ->and($mcpList['data']['monitors'][0])->toMatchArray([
            'status' => 'up',
            'currentStatus' => 'up',
            'lastCheckedAt' => $checkedAt,
            'lastScheduledCheckAt' => $scheduledAt,
        ])
        ->and($mcpList['data']['schedulerHealth'])->toMatchArray([
            'scheduler' => 'healthy',
            'probe' => 'healthy',
        ])
        ->and(array_keys($mcpList['data']['schedulerHealth']))->toEqualCanonicalizing([
            'scheduler', 'probe', 'lastTickAt', 'lastStartedAt', 'lastSuccessfulRunAt', 'lastFailedRunAt',
        ]);

    freshnessApi('GET', 'monitors', $apiKey)->assertOk()
        ->assertJsonPath('data.monitors.0.status', 'up')
        ->assertJsonPath('data.monitors.0.currentStatus', 'up')
        ->assertJsonPath('data.monitors.0.lastScheduledCheckAt', $scheduledAt)
        ->assertJsonPath('data.schedulerHealth.scheduler', 'healthy')
        ->assertJsonPath('data.schedulerHealth.probe', 'healthy');

    $this->travel(15)->minutes();

    $this->actingAs($workspace->owner)->get($workspace->url('/monitors'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('monitors.0.status', 'stale')
            ->where('monitors.0.lastStatus', 'up')
            ->where('monitors.0.lastCheckedAt', $checkedAt)
            ->where('monitors.0.lastScheduledCheckAt', $scheduledAt)
            ->where('schedulerHealth.scheduler', 'stale')
            ->where('schedulerHealth.probe', 'stale'));

    $this->actingAs($workspace->owner)->get($workspace->url("/monitors/{$monitor->id}"))
        ->assertInertia(fn (Assert $page) => $page
            ->where('monitor.status', 'stale')
            ->where('monitor.lastStatus', 'up')
            ->where('monitor.lastCheckedAt', $checkedAt)
            ->where('monitor.lastScheduledCheckAt', $scheduledAt)
            ->where('schedulerHealth.scheduler', 'stale')
            ->where('schedulerHealth.probe', 'stale'));

    $mcpList = mcpCall($workspace, $mcpKey, 'list_monitors');
    expect($mcpList['data']['monitors'][0])->toMatchArray([
        'status' => 'up',
        'currentStatus' => 'stale',
        'lastCheckedAt' => $checkedAt,
        'lastScheduledCheckAt' => $scheduledAt,
    ])->and($mcpList['data']['schedulerHealth'])->toMatchArray([
        'scheduler' => 'stale',
        'probe' => 'stale',
    ]);

    $mcpGet = mcpCall($workspace, $mcpKey, 'get_monitor', ['monitor' => $monitor->id]);
    expect($mcpGet['error'])->toBeFalse()
        ->and($mcpGet['data']['monitor'])->toMatchArray([
            'status' => 'up',
            'currentStatus' => 'stale',
            'lastCheckedAt' => $checkedAt,
            'lastScheduledCheckAt' => $scheduledAt,
        ])
        ->and($mcpGet['data']['schedulerHealth'])->toMatchArray(['scheduler' => 'stale', 'probe' => 'stale']);

    freshnessApi('GET', 'monitors', $apiKey)->assertOk()
        ->assertJsonPath('data.monitors.0.status', 'up')
        ->assertJsonPath('data.monitors.0.currentStatus', 'stale')
        ->assertJsonPath('data.monitors.0.lastScheduledCheckAt', $scheduledAt)
        ->assertJsonPath('data.schedulerHealth.scheduler', 'stale')
        ->assertJsonPath('data.schedulerHealth.probe', 'stale');

    freshnessApi('GET', "monitors/{$monitor->id}", $apiKey)->assertOk()
        ->assertJsonPath('data.monitor.status', 'up')
        ->assertJsonPath('data.monitor.currentStatus', 'stale')
        ->assertJsonPath('data.monitor.lastScheduledCheckAt', $scheduledAt)
        ->assertJsonPath('data.schedulerHealth.scheduler', 'stale');

    Cache::forever(SchedulerHeartbeat::KEY, now()->timestamp);

    $this->actingAs($workspace->owner)->get($workspace->url('/monitors'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('monitors.0.status', 'stale')
            ->where('monitors.0.lastStatus', 'up')
            ->where('monitors.0.lastCheckedAt', $checkedAt)
            ->where('monitors.0.lastScheduledCheckAt', $scheduledAt)
            ->where('schedulerHealth.scheduler', 'healthy')
            ->where('schedulerHealth.probe', 'stale'));

    $mcpList = mcpCall($workspace, $mcpKey, 'list_monitors');
    expect($mcpList['data']['schedulerHealth'])->toMatchArray([
        'scheduler' => 'healthy',
        'probe' => 'stale',
    ]);

    $manual = freshnessApi('POST', "monitors/{$monitor->id}/check", $apiKey)->assertOk()->json('data');
    expect($manual['check']['ok'])->toBeTrue()
        ->and($manual['monitor']['status'])->toBe('up')
        ->and($manual['monitor']['currentStatus'])->toBe('stale')
        ->and($manual['monitor']['lastScheduledCheckAt'])->toBe($scheduledAt)
        ->and($manual['monitor']['lastCheckedAt'])->not->toBe($checkedAt)
        ->and($manual['note'])->toContain('manual probe passed')
        ->and($manual['note'])->not->toContain('Shop is up.');

    $monitor->refresh();
    expect($monitor->currentStatus())->toBe('stale')
        ->and($monitor->last_scheduled_check_at?->toIso8601String())->toBe($scheduledAt);

    $monitor->forceFill(['next_check_at' => now()->subSecond()])->save();
    Cache::forever(SchedulerHeartbeat::KEY, now()->timestamp);
    $this->artisan('monitors:run --scheduled')->assertSuccessful();

    $monitor->refresh();
    expect($monitor->currentStatus())->toBe('up')
        ->and($monitor->last_scheduled_check_at?->toIso8601String())->not->toBe($scheduledAt);

    $this->actingAs($workspace->owner)->get($workspace->url('/monitors'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('monitors.0.status', 'up')
            ->where('monitors.0.lastStatus', 'up')
            ->where('monitors.0.lastScheduledCheckAt', $monitor->last_scheduled_check_at?->toIso8601String())
            ->where('schedulerHealth.scheduler', 'healthy')
            ->where('schedulerHealth.probe', 'healthy'));

    freshnessApi('GET', 'monitors', $apiKey)->assertOk()
        ->assertJsonPath('data.monitors.0.currentStatus', 'up')
        ->assertJsonPath('data.schedulerHealth.scheduler', 'healthy');
});

test('pending, old legacy stale and true unknown are distinct, and missing health is unknown', function () {
    [$workspace, $apiKey, $mcpKey] = freshnessWorkspace();
    $checkedAt = now()->subHour()->toIso8601String();
    $pending = freshnessMonitor($workspace, [
        'name' => 'New',
        'next_check_at' => now()->addMinute(),
    ]);
    $stale = freshnessMonitor($workspace, [
        'name' => 'Old',
        'url' => 'https://old.example.com/',
        'status' => 'up',
        'status_changed_at' => now()->subHour(),
        'last_checked_at' => now()->subHour(),
        'last_response_ms' => 120,
        'last_scheduled_check_at' => null,
        'next_check_at' => now()->subDay(),
        'created_at' => now()->subDay(),
    ]);
    $unknown = freshnessMonitor($workspace, [
        'name' => 'Unchecked',
        'url' => 'https://unchecked.example.com/',
        'status' => 'pending',
        'last_checked_at' => null,
        'last_scheduled_check_at' => null,
        'next_check_at' => now()->subDay(),
        'created_at' => now()->subDay(),
    ]);

    $this->actingAs($workspace->owner)->get($workspace->url('/monitors'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('monitors.0.name', 'New')
            ->where('monitors.0.status', 'pending')
            ->where('monitors.0.lastStatus', 'pending')
            ->where('monitors.0.lastScheduledCheckAt', null)
            ->where('monitors.1.name', 'Old')
            ->where('monitors.1.status', 'stale')
            ->where('monitors.1.lastStatus', 'up')
            ->where('monitors.1.lastCheckedAt', $checkedAt)
            ->where('monitors.1.lastScheduledCheckAt', null)
            ->where('monitors.2.name', 'Unchecked')
            ->where('monitors.2.status', 'unknown')
            ->where('monitors.2.lastStatus', 'pending')
            ->where('monitors.2.lastCheckedAt', null)
            ->where('monitors.2.lastScheduledCheckAt', null)
            ->where('schedulerHealth.scheduler', 'unknown')
            ->where('schedulerHealth.probe', 'unknown')
            ->where('schedulerHealth.lastTickAt', null)
            ->where('schedulerHealth.lastStartedAt', null)
            ->where('schedulerHealth.lastSuccessfulRunAt', null)
            ->where('schedulerHealth.lastFailedRunAt', null));

    $this->actingAs($workspace->owner)->get($workspace->url("/monitors/{$pending->id}"))
        ->assertInertia(fn (Assert $page) => $page
            ->where('monitor.status', 'pending')
            ->where('monitor.lastStatus', 'pending'));

    $this->actingAs($workspace->owner)->get($workspace->url("/monitors/{$stale->id}"))
        ->assertInertia(fn (Assert $page) => $page
            ->where('monitor.status', 'stale')
            ->where('monitor.lastStatus', 'up')
            ->where('monitor.lastCheckedAt', $checkedAt)
            ->where('monitor.lastScheduledCheckAt', null));

    $this->actingAs($workspace->owner)->get($workspace->url("/monitors/{$unknown->id}"))
        ->assertInertia(fn (Assert $page) => $page
            ->where('monitor.status', 'unknown')
            ->where('monitor.lastStatus', 'pending')
            ->where('monitor.lastCheckedAt', null)
            ->where('monitor.lastScheduledCheckAt', null));

    $mcpList = mcpCall($workspace, $mcpKey, 'list_monitors');
    $rows = collect($mcpList['data']['monitors'])->keyBy('name');
    expect($rows['New'])->toMatchArray(['status' => 'pending', 'currentStatus' => 'pending'])
        ->and($rows['Old'])->toMatchArray([
            'status' => 'up',
            'currentStatus' => 'stale',
            'lastCheckedAt' => $checkedAt,
            'lastScheduledCheckAt' => null,
        ])
        ->and($rows['Unchecked'])->toMatchArray([
            'status' => 'pending',
            'currentStatus' => 'unknown',
            'lastCheckedAt' => null,
            'lastScheduledCheckAt' => null,
        ])
        ->and($mcpList['data']['schedulerHealth'])->toMatchArray([
            'scheduler' => 'unknown',
            'probe' => 'unknown',
            'lastTickAt' => null,
            'lastStartedAt' => null,
            'lastSuccessfulRunAt' => null,
            'lastFailedRunAt' => null,
        ]);

    freshnessApi('GET', 'monitors', $apiKey)->assertOk()
        ->assertJsonPath('data.monitors.0.currentStatus', 'pending')
        ->assertJsonPath('data.monitors.1.currentStatus', 'stale')
        ->assertJsonPath('data.monitors.2.currentStatus', 'unknown')
        ->assertJsonPath('data.schedulerHealth.scheduler', 'unknown')
        ->assertJsonPath('data.schedulerHealth.probe', 'unknown');

    freshnessApi('GET', "monitors/{$stale->id}", $apiKey)->assertOk()
        ->assertJsonPath('data.monitor.status', 'up')
        ->assertJsonPath('data.monitor.currentStatus', 'stale')
        ->assertJsonPath('data.monitor.lastCheckedAt', $checkedAt)
        ->assertJsonPath('data.schedulerHealth.scheduler', 'unknown');

    freshnessApi('GET', "monitors/{$unknown->id}", $apiKey)->assertOk()
        ->assertJsonPath('data.monitor.status', 'pending')
        ->assertJsonPath('data.monitor.currentStatus', 'unknown')
        ->assertJsonPath('data.monitor.lastCheckedAt', null)
        ->assertJsonPath('data.schedulerHealth.scheduler', 'unknown');
});

test('currentStatus list filtering pages independently of the legacy status filter', function () {
    [$workspace, $apiKey, $mcpKey] = freshnessWorkspace();
    foreach (['Stale A', 'Stale B', 'Stale C'] as $name) {
        freshnessMonitor($workspace, [
            'name' => $name,
            'url' => 'https://'.strtolower(str_replace(' ', '-', $name)).'.example.com/',
            'status' => 'up',
            'status_changed_at' => now()->subDay(),
            'last_checked_at' => now()->subDay(),
            'last_scheduled_check_at' => now()->subDays(10),
        ]);
    }
    freshnessMonitor($workspace, [
        'name' => 'Fresh',
        'url' => 'https://fresh.example.com/',
        'status' => 'up',
        'status_changed_at' => now(),
        'last_checked_at' => now(),
        'last_scheduled_check_at' => now(),
    ]);
    freshnessMonitor($workspace, [
        'name' => 'Down Legacy',
        'url' => 'https://down.example.com/',
        'status' => 'down',
        'status_changed_at' => now(),
        'last_checked_at' => now(),
        'last_scheduled_check_at' => now(),
        'last_error' => 'Returned 503.',
    ]);

    $legacyUp = mcpCall($workspace, $mcpKey, 'list_monitors', ['status' => 'up']);
    expect($legacyUp['data']['total'])->toBe(4)
        ->and(collect($legacyUp['data']['monitors'])->pluck('name')->all())->toBe(['Fresh', 'Stale A', 'Stale B', 'Stale C']);

    $currentUp = mcpCall($workspace, $mcpKey, 'list_monitors', ['currentStatus' => 'up']);
    expect($currentUp['data']['total'])->toBe(1)
        ->and($currentUp['data']['monitors'][0]['name'])->toBe('Fresh');

    $stalePage = mcpCall($workspace, $mcpKey, 'list_monitors', ['currentStatus' => 'stale', 'limit' => 2, 'offset' => 2]);
    expect($stalePage['data'])->toMatchArray(['total' => 3, 'count' => 1, 'more' => false])
        ->and($stalePage['data']['monitors'][0]['name'])->toBe('Stale C')
        ->and($stalePage['data']['monitors'][0])->toMatchArray([
            'status' => 'up',
            'currentStatus' => 'stale',
        ]);

    $crossed = mcpCall($workspace, $mcpKey, 'list_monitors', ['status' => 'down', 'currentStatus' => 'stale']);
    expect($crossed['data']['total'])->toBe(0);

    freshnessApi('GET', 'monitors?currentStatus=stale&status=up&limit=2&offset=2', $apiKey)->assertOk()
        ->assertJsonPath('data.total', 3)
        ->assertJsonPath('data.count', 1)
        ->assertJsonPath('data.more', false)
        ->assertJsonPath('data.monitors.0.name', 'Stale C');

    freshnessApi('GET', 'monitors?status=up', $apiKey)->assertOk()
        ->assertJsonPath('data.total', 4);

    freshnessApi('GET', 'monitors?currentStatus=up', $apiKey)->assertOk()
        ->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.monitors.0.name', 'Fresh');

    expect(mcpCall($workspace, $mcpKey, 'list_monitors', ['currentStatus' => 'sleeping'])['text'])->toContain('Invalid arguments');
});
