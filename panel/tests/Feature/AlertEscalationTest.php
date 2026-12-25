<?php

use App\Enums\Plan;
use App\Jobs\DeliverAlert;
use App\Models\Activity;
use App\Models\AlertDelivery;
use App\Models\Monitor;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Alerts\AlertDeliveryQueue;
use App\Support\Alerts\AlertEscalation;
use App\Support\Alerts\AlertPolicy;
use App\Support\Monitors\HostResolver;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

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

function alertEscalationWorkspace(array $attributes = []): Workspace
{
    return Workspace::factory()->onPlan(Plan::Pro)->create([
        'alert_webhook_url' => 'https://hooks.example.com/alerts',
        ...$attributes,
    ]);
}

function alertEscalationMonitor(Workspace $workspace, array $attributes = []): Monitor
{
    return $workspace->monitors()->create([
        'name' => 'Shop', 'type' => 'http', 'url' => 'https://shop.example.com/',
        'interval_seconds' => 60, 'timeout_seconds' => 10, 'status' => 'down', 'alerts' => true,
        ...$attributes,
    ]);
}

test('an escalation arms only matching unacknowledged deliveries and sends one follow-up', function () {
    $this->freezeTime();
    Notification::fake();
    Queue::fake();
    $workspace = alertEscalationWorkspace(['alert_escalation' => [
        'enabled' => true, 'after_seconds' => 120, 'severity' => 'critical', 'channels' => ['webhook'],
    ]]);
    $monitor = alertEscalationMonitor($workspace);

    app(AlertDeliveryQueue::class)->enqueueMonitor(
        $monitor,
        'monitor.down',
        'Shop is down',
        ['Returned 503.'],
        $workspace->url('/monitors/'.$monitor->id),
        true,
        'Open the monitor',
        [],
        'incident:1',
    );

    $rows = AlertDelivery::query()->orderBy('id')->get();
    expect($rows->pluck('channel')->all())->toBe(['mail', 'webhook']);
    $mail = $rows->firstWhere('channel', 'mail');
    $webhook = $rows->firstWhere('channel', 'webhook');
    expect($mail->escalate_at)->toBeNull()
        ->and($webhook->escalate_at)->not->toBeNull()
        ->and((int) round($webhook->escalate_at->getTimestamp() - now()->getTimestamp()))->toBe(120);

    expect(app(AlertEscalation::class)->escalateDue())->toBe(0);

    $this->travel(121)->seconds();
    expect(app(AlertEscalation::class)->escalateDue())->toBe(1);

    $webhook->refresh();
    expect($webhook->escalated_at)->not->toBeNull()
        ->and($webhook->escalation_level)->toBe(1)
        ->and($webhook->escalate_at)->toBeNull();

    $followUp = AlertDelivery::query()->where('escalation_level', 1)->whereKeyNot($webhook->id)->sole();
    expect($followUp->event)->toBe('monitor.down')
        ->and($followUp->severity)->toBe('critical')
        ->and($followUp->channel)->toBe('webhook')
        ->and($followUp->target)->toBe('https://hooks.example.com/alerts')
        ->and($followUp->monitor_id)->toBe($monitor->id)
        ->and($followUp->target_type)->toBe('monitor')
        ->and($followUp->target_key)->toBe((string) $monitor->id)
        ->and($followUp->payload['subject'])->toBe('Escalation: Shop is down')
        ->and($followUp->payload['escalation'])->toBe(['from' => $webhook->id, 'level' => 1])
        ->and($followUp->escalated_at)->not->toBeNull()
        ->and($followUp->escalate_at)->toBeNull();

    // Follow-ups never chain, even after more time passes.
    $this->travel(600)->seconds();
    expect(app(AlertEscalation::class)->escalateDue())->toBe(0)
        ->and(AlertDelivery::query()->where('escalation_level', 1)->whereKeyNot($webhook->id)->count())->toBe(1);
    Queue::assertPushed(DeliverAlert::class, 3);
});

test('escalation respects severity filtering and only arms problem alerts', function () {
    Notification::fake();
    Queue::fake();
    $critical = alertEscalationWorkspace([
        'alert_email' => false,
        'alert_escalation' => ['enabled' => true, 'after_seconds' => 60, 'severity' => 'critical', 'channels' => ['webhook']],
    ]);
    app(AlertDeliveryQueue::class)->enqueueMonitor(
        alertEscalationMonitor($critical),
        'certificate.expiring',
        'Certificate expires soon',
        ['It expires tomorrow.'],
        $critical->url('/monitors/1'),
        true,
        'Open the monitor',
        [],
        'expires:1',
    );
    expect(AlertDelivery::query()->where('workspace_id', $critical->id)->whereNotNull('escalate_at')->count())->toBe(0);

    $any = alertEscalationWorkspace([
        'alert_email' => false,
        'alert_escalation' => ['enabled' => true, 'after_seconds' => 60, 'severity' => 'any', 'channels' => ['webhook']],
    ]);
    $anyMonitor = alertEscalationMonitor($any);
    app(AlertDeliveryQueue::class)->enqueueMonitor(
        $anyMonitor,
        'certificate.expiring',
        'Certificate expires soon',
        ['It expires tomorrow.'],
        $any->url('/monitors/'.$anyMonitor->id),
        true,
        'Open the monitor',
        [],
        'expires:1',
    );
    expect(AlertDelivery::query()->where('workspace_id', $any->id)->whereNotNull('escalate_at')->count())->toBe(1);

    foreach (['monitor.up', 'certificate.expiring'] as $index => $event) {
        $monitor = alertEscalationMonitor($any, ['name' => 'Other '.$index, 'status' => 'up']);
        app(AlertDeliveryQueue::class)->enqueueMonitor(
            $monitor,
            $event,
            'Recovered',
            ['All good.'],
            $any->url('/monitors/'.$monitor->id),
            false,
            'Open the monitor',
            [],
            'recovered:'.$index,
        );
    }
    expect(AlertDelivery::query()->where('workspace_id', $any->id)->whereNotNull('escalate_at')->count())->toBe(1);

    $disabled = alertEscalationWorkspace([
        'alert_email' => false,
        'alert_escalation' => ['enabled' => false, 'after_seconds' => 60, 'severity' => 'any', 'channels' => ['webhook']],
    ]);
    app(AlertDeliveryQueue::class)->enqueueMonitor(
        alertEscalationMonitor($disabled),
        'monitor.down',
        'Shop is down',
        ['Returned 503.'],
        $disabled->url('/monitors/1'),
        true,
        'Open the monitor',
        [],
        'incident:9',
    );
    expect(AlertDelivery::query()->where('workspace_id', $disabled->id)->whereNotNull('escalate_at')->count())->toBe(0);
});

test('acknowledging a delivery or event stops escalation and is workspace scoped', function () {
    $this->freezeTime();
    Notification::fake();
    Queue::fake();
    $workspace = alertEscalationWorkspace([
        'alert_email' => false,
        'alert_escalation' => ['enabled' => true, 'after_seconds' => 60, 'severity' => 'critical', 'channels' => ['webhook']],
    ]);
    $firstMonitor = alertEscalationMonitor($workspace, ['name' => 'First']);
    app(AlertDeliveryQueue::class)->enqueueMonitor(
        $firstMonitor,
        'monitor.down',
        'First is down',
        ['Returned 503.'],
        $workspace->url('/monitors/'.$firstMonitor->id),
        true,
        'Open the monitor',
        [],
        'incident:1',
    );
    $first = AlertDelivery::query()->where('workspace_id', $workspace->id)->sole();

    $this->actingAs($workspace->owner)
        ->postJson($workspace->url('/monitor-alerts/acknowledge'), ['id' => $first->id])
        ->assertOk()
        ->assertJson(['ok' => true, 'acknowledged' => 1]);
    $first->refresh();
    expect($first->acknowledged_at)->not->toBeNull()
        ->and($first->acknowledged_by)->toBe($workspace->owner_id)
        ->and($first->escalate_at)->toBeNull();
    expect(Activity::query()->where('workspace_id', $workspace->id)->where('action', 'alerts.acknowledge')->count())->toBe(1);

    $secondMonitor = alertEscalationMonitor($workspace, ['name' => 'Second']);
    app(AlertDeliveryQueue::class)->enqueueMonitor(
        $secondMonitor,
        'monitor.down',
        'Second is down',
        ['Returned 503.'],
        $workspace->url('/monitors/'.$secondMonitor->id),
        true,
        'Open the monitor',
        [],
        'incident:2',
    );
    $second = AlertDelivery::query()->where('workspace_id', $workspace->id)->where('monitor_id', $secondMonitor->id)->sole();

    $this->actingAs($workspace->owner)
        ->postJson($workspace->url('/monitor-alerts/acknowledge'), [
            'event' => 'monitor.down',
            'target' => (string) $secondMonitor->id,
        ])
        ->assertOk()
        ->assertJson(['ok' => true, 'acknowledged' => 1]);
    $second->refresh();
    expect($second->acknowledged_at)->not->toBeNull()
        ->and($second->acknowledged_by)->toBe($workspace->owner_id)
        ->and($second->escalate_at)->toBeNull();

    $this->travel(61)->seconds();
    expect(app(AlertEscalation::class)->escalateDue())->toBe(0);

    $thirdMonitor = alertEscalationMonitor($workspace, ['name' => 'Third']);
    app(AlertDeliveryQueue::class)->enqueueMonitor(
        $thirdMonitor,
        'monitor.down',
        'Third is down',
        ['Returned 503.'],
        $workspace->url('/monitors/'.$thirdMonitor->id),
        true,
        'Open the monitor',
        [],
        'incident:3',
    );
    $third = AlertDelivery::query()->where('workspace_id', $workspace->id)->where('monitor_id', $thirdMonitor->id)->sole();
    expect($third->escalate_at)->not->toBeNull();

    $other = alertEscalationWorkspace(['alert_email' => false]);
    $this->actingAs($other->owner)
        ->postJson($other->url('/monitor-alerts/acknowledge'), ['id' => $third->id])
        ->assertNotFound();
    expect($third->fresh()->acknowledged_at)->toBeNull()
        ->and(app(AlertEscalation::class)->acknowledgeEvent($other, 'monitor.down', (string) $thirdMonitor->id, $other->owner))->toBe(0);

    $stranger = User::factory()->create();
    expect(app(AlertEscalation::class)->acknowledge($workspace, $third->id, $stranger))->toBeNull()
        ->and($third->fresh()->acknowledged_at)->toBeNull();

    $this->travel(61)->seconds();
    expect(app(AlertEscalation::class)->escalateDue())->toBe(1);
    expect($third->fresh()->escalated_at)->not->toBeNull();
});

test('escalation policy defaults are disabled and the migration rolls back cleanly', function () {
    $workspace = alertEscalationWorkspace();
    expect(AlertPolicy::escalation($workspace))->toBe(AlertPolicy::ESCALATION_DEFAULTS);

    $migration = require database_path('migrations/2026_12_31_020300_add_alert_routing_thresholds_and_escalation.php');
    $migration->down();
    expect(Schema::hasColumn('workspaces', 'alert_routing'))->toBeFalse()
        ->and(Schema::hasColumn('workspaces', 'alert_thresholds'))->toBeFalse()
        ->and(Schema::hasColumn('workspaces', 'alert_escalation'))->toBeFalse()
        ->and(Schema::hasColumn('machines', 'filesystem_metrics'))->toBeFalse()
        ->and(Schema::hasColumns('alert_deliveries', [
            'severity', 'target_type', 'target_key', 'acknowledged_at', 'acknowledged_by',
            'escalate_at', 'escalated_at', 'escalation_level',
        ]))->toBeFalse();

    $migration->up();
    expect(Schema::hasColumns('workspaces', ['alert_routing', 'alert_thresholds', 'alert_escalation']))->toBeTrue()
        ->and(Schema::hasColumn('machines', 'filesystem_metrics'))->toBeTrue()
        ->and(Schema::hasColumns('alert_deliveries', [
            'severity', 'target_type', 'target_key', 'acknowledged_at', 'acknowledged_by',
            'escalate_at', 'escalated_at', 'escalation_level',
        ]))->toBeTrue();
});
