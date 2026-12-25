<?php

use App\Enums\Plan;
use App\Jobs\DeliverAlert;
use App\Mcp\Tools\MonitorTools;
use App\Models\AlertDelivery;
use App\Models\Machine;
use App\Models\Monitor;
use App\Models\Workspace;
use App\Notifications\MonitorAlert;
use App\Support\Alerts\AlertDeliveryQueue;
use App\Support\Alerts\AlertPolicy;
use App\Support\Alerts\AlertRouter;
use App\Support\Monitors\HostResolver;
use App\Support\Monitors\MonitorAlerts;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        public function resolve(string $host): array
        {
            $bare = trim($host, '[]');
            if (str_contains($bare, 'internal') || str_contains($bare, 'nowhere')) {
                return [];
            }

            return [filter_var($bare, FILTER_VALIDATE_IP) !== false ? $bare : '93.184.215.14'];
        }
    });
});

function alertRoutingWorkspace(array $attributes = []): Workspace
{
    return Workspace::factory()->onPlan(Plan::Pro)->create([
        'alert_webhook_url' => 'https://hooks.example.com/alerts',
        ...$attributes,
    ]);
}

function alertRoutingMonitor(Workspace $workspace, array $attributes = []): Monitor
{
    return $workspace->monitors()->create([
        'name' => 'Shop', 'type' => 'http', 'url' => 'https://shop.example.com/',
        'interval_seconds' => 60, 'timeout_seconds' => 10, 'status' => 'down', 'alerts' => true,
        ...$attributes,
    ]);
}

function alertRoutingNotify(Workspace $workspace, string $event, array $extra = [], ?string $severity = null): void
{
    app(MonitorAlerts::class)->notify(
        $workspace,
        $event,
        'Something happened',
        ['A line.'],
        $workspace->url('/alerts'),
        true,
        'Open it',
        $extra,
        $severity,
    );
}

test('routing rules select channels by event, severity and target, and no match keeps every channel', function () {
    Notification::fake();
    Http::fake();
    $workspace = alertRoutingWorkspace();
    $workspace->forceFill(['alert_routing' => [
        ['event' => 'monitor.down', 'severity' => 'critical', 'target_type' => 'host', 'target' => 'web-1', 'channels' => ['mail'], 'enabled' => true],
        ['event' => 'monitor.down', 'target_type' => 'host', 'target' => 'web-1', 'channels' => ['webhook'], 'enabled' => false],
        ['event' => 'backup.failed', 'severity' => 'warning', 'channels' => ['webhook'], 'enabled' => true],
        ['kind' => 'services', 'target_type' => 'workspace', 'target' => $workspace->slug, 'channels' => ['webhook'], 'enabled' => true],
    ]])->save();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $extra = ['machine' => ['id' => $machine->id, 'name' => 'web-1']];

    alertRoutingNotify($workspace, 'monitor.down', $extra);
    Notification::assertSentToTimes($workspace->owner, MonitorAlert::class, 1);
    Http::assertNothingSent();

    alertRoutingNotify($workspace, 'service.down', $extra);
    Notification::assertSentToTimes($workspace->owner, MonitorAlert::class, 1);
    Http::assertSentCount(1);

    alertRoutingNotify($workspace, 'backup.failed', [], 'warning');
    Notification::assertSentToTimes($workspace->owner, MonitorAlert::class, 1);
    Http::assertSentCount(2);

    // Matching nothing keeps the pre-policy behaviour: mail and webhook both go out.
    alertRoutingNotify($workspace, 'backup.failed');
    Notification::assertSentToTimes($workspace->owner, MonitorAlert::class, 2);
    Http::assertSentCount(3);
    Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://hooks.example.com/alerts'
        && $request['event'] === 'backup.failed');

    expect(AlertRouter::severityFor('monitor.down', true))->toBe('critical')
        ->and(AlertRouter::severityFor('certificate.expiring', true))->toBe('warning')
        ->and(AlertRouter::severityFor('telemetry.late', true))->toBe('warning')
        ->and(AlertRouter::severityFor('monitor.up', false))->toBe('info');
});

test('routing targets monitor hosts and keeps deliveries scoped to the owning workspace', function () {
    Notification::fake();
    Http::fake();
    Queue::fake();
    $first = alertRoutingWorkspace(['alert_routing' => [
        ['target_type' => 'monitor', 'target' => 'Shop', 'channels' => ['webhook'], 'enabled' => true],
    ]]);
    $second = alertRoutingWorkspace();
    $monitor = alertRoutingMonitor($first, ['name' => 'Shop']);

    $ids = app(AlertDeliveryQueue::class)->enqueueMonitor(
        $monitor,
        'monitor.down',
        'Shop is down',
        ['Returned 503.'],
        $first->url('/monitors/'.$monitor->id),
        true,
        'Open the monitor',
        [],
        'incident:1',
    );

    $delivery = AlertDelivery::query()->sole();
    expect($ids)->toBe([$delivery->id])
        ->and($delivery->channel)->toBe('webhook')
        ->and($delivery->severity)->toBe('critical')
        ->and($delivery->target_type)->toBe('monitor')
        ->and($delivery->target_key)->toBe((string) $monitor->id)
        ->and($delivery->payload['severity'])->toBe('critical');
    Queue::assertPushed(DeliverAlert::class, 1);

    $other = alertRoutingMonitor($second, ['name' => 'Shop']);
    app(AlertDeliveryQueue::class)->enqueueMonitor(
        $other,
        'monitor.down',
        'Shop is down',
        ['Returned 503.'],
        $second->url('/monitors/'.$other->id),
        true,
        'Open the monitor',
        [],
        'incident:1',
    );
    expect(AlertDelivery::query()->where('workspace_id', $second->id)->pluck('channel')->sort()->values()->all())
        ->toBe(['mail', 'webhook']);
});

test('workspaces without an alert policy keep every channel and baseline thresholds', function () {
    Notification::fake();
    Http::fake();
    $workspace = alertRoutingWorkspace();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);

    expect(AlertPolicy::routing($workspace))->toBe([])
        ->and(AlertPolicy::escalation($workspace))->toBe(AlertPolicy::ESCALATION_DEFAULTS)
        ->and(AlertRouter::channelsFor($workspace, 'backup.failed', 'critical'))->toBe(['mail', 'webhook', 'chat'])
        ->and(AlertPolicy::thresholdFor($workspace, $machine, '/', 'disk'))->toBe(['critical' => 90, 'clear' => 85, 'configured' => false])
        ->and(AlertPolicy::thresholdFor($workspace, $machine, '/', 'memory'))->toBe(['critical' => 92, 'clear' => 85, 'configured' => false])
        ->and(AlertPolicy::thresholdFor($workspace, $machine, '/', 'inode'))->toBe(['critical' => null, 'clear' => null, 'configured' => false]);

    alertRoutingNotify($workspace, 'backup.failed');
    Notification::assertSentToTimes($workspace->owner, MonitorAlert::class, 1);
    Http::assertSentCount(1);
});

test('alert policy validation rejects unsafe targets thresholds and escalation, and saves normalised settings', function () {
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create(['alert_webhook_url' => null]);
    $other = Workspace::factory()->onPlan(Plan::Pro)->create();
    Machine::factory()->for($other)->create(['name' => 'their-box']);
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $monitor = alertRoutingMonitor($workspace, ['name' => 'Shop']);
    $url = $workspace->url('/monitor-alerts');
    $put = fn (array $payload) => $this->actingAs($workspace->owner)->put($url, [
        'email' => true,
        'webhook' => '',
        ...$payload,
    ]);

    $put(['routing' => [['event' => 'monitor.down', 'target_type' => 'host', 'target' => 'their-box', 'channels' => ['mail']]]])
        ->assertSessionHasErrors(['routing.0.target']);
    $put(['routing' => [['event' => 'monitor.down', 'target' => 'web-1', 'channels' => ['mail']]]])
        ->assertSessionHasErrors(['routing.0.target_type']);
    $put(['routing' => [['kind' => 'nope', 'channels' => ['mail']]]])
        ->assertSessionHasErrors(['routing.0.kind']);
    $put(['thresholds' => ['hosts' => ['their-box' => ['disk_critical' => 80]]]])
        ->assertSessionHasErrors(['thresholds.hosts.their-box']);
    $put(['thresholds' => ['disk_critical' => 80, 'disk_clear' => 70, 'bogus' => 1]])
        ->assertSessionHasErrors(['thresholds.bogus']);
    $put(['thresholds' => ['disk_critical' => 70, 'disk_clear' => 80]])
        ->assertSessionHasErrors(['thresholds.disk_clear']);
    $put(['escalation' => ['enabled' => true, 'channels' => []]])
        ->assertSessionHasErrors(['escalation.channels']);
    $put(['escalation' => ['enabled' => true, 'after_seconds' => 10]])
        ->assertSessionHasErrors(['escalation.after_seconds']);

    expect($workspace->fresh()->alert_routing)->toBeNull()
        ->and($workspace->fresh()->alert_thresholds)->toBeNull();

    $put([
        'routing' => [[
            'event' => 'monitor.down', 'kind' => 'monitors', 'severity' => 'critical',
            'target_type' => 'host', 'target' => 'web-1', 'channels' => ['email', 'telegram'],
        ]],
        'thresholds' => [
            'disk_critical' => 80, 'disk_clear' => 70,
            'hosts' => ['web-1' => [
                'disk_critical' => 85, 'disk_clear' => 75,
                'mounts' => ['/data' => ['disk_critical' => 90, 'disk_clear' => 80]],
            ]],
            'mounts' => ['/var' => ['memory_critical' => 91, 'memory_clear' => 80]],
        ],
        'escalation' => ['enabled' => true, 'after_seconds' => 120, 'severity' => 'any', 'channels' => ['email', 'webhook']],
    ])->assertSessionHasNoErrors();

    $workspace->refresh();
    expect($workspace->alert_routing[0])->toMatchArray([
        'event' => 'monitor.down', 'kind' => 'monitors', 'severity' => 'critical',
        'target_type' => 'host', 'target' => 'web-1', 'channels' => ['mail', 'chat'], 'enabled' => true,
    ])->and($workspace->alert_thresholds['hosts']['web-1']['mounts']['/data']['disk_critical'])->toBe(90)
        ->and($workspace->alert_escalation)->toBe([
            'enabled' => true, 'after_seconds' => 120, 'severity' => 'any', 'channels' => ['mail', 'webhook'],
        ]);

    $this->actingAs($workspace->owner)->get($workspace->url('/monitors'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('alerts.routing.0.channels', ['mail', 'chat'])
            ->where('alerts.thresholds.hosts.web-1.disk_critical', 85)
            ->where('alerts.escalation.enabled', true)
            ->where('alerts.thresholdDefaults.disk.critical', 90));
    $this->actingAs($workspace->owner)->get($workspace->url('/settings/general'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('alerts.routing.0.target', 'web-1')
            ->where('alerts.thresholds.mounts', fn ($mounts) => ($mounts['/var']['memory_critical'] ?? null) === 91));
});

test('MCP reads and updates routing thresholds and escalation for the workspace', function () {
    config()->set('mcp.groups', [MonitorTools::class]);
    $workspace = alertRoutingWorkspace();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $key = mcpKey($workspace);

    $before = mcpCall($workspace, $key, 'get_alert_settings');
    expect($before['error'])->toBeFalse()
        ->and($before['data']['routing'])->toBe([])
        ->and($before['data']['thresholds'])->toBe([])
        ->and($before['data']['escalation'])->toBe(AlertPolicy::ESCALATION_DEFAULTS)
        ->and($before['data']['thresholdDefaults']['disk'])->toBe(['critical' => 90, 'clear' => 85, 'unit' => 'percent'])
        ->and($before['data']['thresholdDefaults']['io'])->toBe(['critical' => 100, 'clear' => 60, 'unit' => 'mbps']);

    $saved = mcpCall($workspace, $key, 'update_alert_settings', [
        'routing' => [['event' => 'monitor.down', 'target_type' => 'host', 'target' => 'web-1', 'channels' => ['webhook']]],
        'thresholds' => [
            'disk_critical' => 80, 'disk_clear' => 70,
            'hosts' => ['web-1' => ['disk_critical' => 85, 'disk_clear' => 75]],
        ],
        'escalation' => ['enabled' => true, 'after_seconds' => 120, 'severity' => 'critical', 'channels' => ['webhook']],
    ]);
    expect($saved['error'])->toBeFalse()
        ->and($saved['data']['routing'][0]['target'])->toBe('web-1')
        ->and($saved['data']['thresholds']['hosts']['web-1']['disk_critical'])->toBe(85)
        ->and($saved['data']['escalation']['enabled'])->toBeTrue()
        ->and($workspace->fresh()->alert_escalation['after_seconds'])->toBe(120);

    $read = mcpCall($workspace, $key, 'get_alert_settings');
    expect($read['data']['routing'][0]['channels'])->toBe(['webhook'])
        ->and($read['data']['thresholds']['disk_critical'])->toBe(80)
        ->and($read['data']['escalation']['channels'])->toBe(['webhook']);

    $bad = mcpCall($workspace, $key, 'update_alert_settings', ['thresholds' => ['disk_critical' => 60, 'disk_clear' => 70]]);
    expect($bad['error'])->toBeTrue()
        ->and($bad['text'])->toContain('clear threshold')
        ->and($workspace->fresh()->alert_thresholds['disk_critical'])->toBe(80);
});
