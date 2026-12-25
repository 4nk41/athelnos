<?php

use App\Enums\Plan;
use App\Jobs\DeliverAlert;
use App\Models\AlertDelivery;
use App\Models\Monitor;
use App\Models\Workspace;
use App\Notifications\MonitorAlert;
use App\Support\Alerts\AlertDeliveryQueue;
use App\Support\Monitors\HostResolver;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config()->set('monitors.check_certificates', false);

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

function alertDeliveryMonitor(array $workspaceOverrides = []): Monitor
{
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create($workspaceOverrides);
    $workspace->forceFill(['alert_webhook_url' => 'https://hooks.example.com/services/a/b'])->save();

    return $workspace->monitors()->create([
        'name' => 'Shop', 'type' => 'http', 'url' => 'https://shop.example.com/',
        'interval_seconds' => 60, 'timeout_seconds' => 10, 'status' => 'down', 'alerts' => true,
    ]);
}

function queueAlert(Monitor $monitor, string $event = 'monitor.down', string $anchor = 'incident:1'): array
{
    Queue::fake();

    return app(AlertDeliveryQueue::class)->enqueueMonitor(
        $monitor,
        $event,
        'Shop is down',
        ['Shop', 'Returned 503.'],
        $monitor->workspace->url('/monitors/'.$monitor->id),
        true,
        'Open the monitor',
        [],
        $anchor,
    );
}

test('a monitor alert queues one row per route instead of sending inside the check', function () {
    Notification::fake();
    config()->set('mail.default', 'smtp');
    $monitor = alertDeliveryMonitor();

    $ids = queueAlert($monitor);

    expect($ids)->toHaveCount(2)
        ->and(AlertDelivery::query()->orderBy('id')->pluck('channel')->all())->toBe(['mail', 'webhook'])
        ->and(AlertDelivery::query()->pluck('state')->unique()->all())->toBe([AlertDelivery::QUEUED])
        ->and(AlertDelivery::query()->pluck('attempts')->unique()->all())->toBe([0]);
    Notification::assertNothingSent();
    Queue::assertPushed(DeliverAlert::class, 2);

    expect(queueAlert($monitor))->toBe([]);
    expect(AlertDelivery::query()->count())->toBe(2);
});

test('a muted monitor, disabled alerts or muted alert kind queue nothing', function () {
    Queue::fake();
    $monitor = alertDeliveryMonitor();
    $monitor->forceFill(['alerts' => false])->save();
    expect(queueAlert($monitor))->toBe([]);

    $monitor->forceFill(['alerts' => true])->save();
    $monitor->workspace->forceFill(['alert_muted' => ['monitors']])->save();
    expect(queueAlert($monitor))->toBe([]);

    expect(AlertDelivery::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

test('transient webhook failures follow the 60, 300, 900 and 3600 second schedule and end failed after five attempts', function () {
    $this->freezeTime();
    config()->set('mail.default', 'log');
    Http::fake(['hooks.example.com/*' => Http::response('busy', 503)]);
    $monitor = alertDeliveryMonitor();
    queueAlert($monitor);
    $delivery = AlertDelivery::query()->where('channel', 'webhook')->firstOrFail();

    foreach (AlertDelivery::BACKOFF as $index => $delay) {
        app(AlertDeliveryQueue::class)->deliver($delivery->id);
        $delivery->refresh();
        $seconds = (int) round($delivery->next_attempt_at->getTimestamp() - now()->getTimestamp());
        expect($delivery->state)->toBe(AlertDelivery::QUEUED)
            ->and($delivery->attempts)->toBe($index + 1)
            ->and($seconds)->toBeGreaterThanOrEqual($delay - 1)
            ->and($seconds)->toBeLessThanOrEqual($delay);
        $this->travel($delay + 1)->seconds();
    }

    app(AlertDeliveryQueue::class)->deliver($delivery->id);
    expect($delivery->fresh()->state)->toBe(AlertDelivery::FAILED)
        ->and($delivery->fresh()->attempts)->toBe(5)
        ->and($delivery->fresh()->next_attempt_at)->toBeNull();
});

test('claiming a delivery is exclusive and an expired lease can be reclaimed', function () {
    $monitor = alertDeliveryMonitor();
    queueAlert($monitor);
    $delivery = AlertDelivery::query()->where('channel', 'mail')->firstOrFail();

    $first = AlertDelivery::claim($delivery->id);
    expect($first?->state)->toBe(AlertDelivery::SENDING)
        ->and($first?->attempts)->toBe(1)
        ->and(AlertDelivery::claim($delivery->id))->toBeNull();

    $this->travel(121)->seconds();
    $second = AlertDelivery::claim($delivery->id);
    expect($second?->state)->toBe(AlertDelivery::SENDING)
        ->and($second?->attempts)->toBe(2);
});

test('history is scoped to one workspace and monitor', function () {
    $first = alertDeliveryMonitor();
    $second = alertDeliveryMonitor();
    queueAlert($first);
    queueAlert($second);

    $firstIds = AlertDelivery::query()->where('workspace_id', $first->workspace_id)->pluck('id')->all();
    $secondIds = AlertDelivery::query()->where('workspace_id', $second->workspace_id)->pluck('id')->all();

    expect(collect(AlertDelivery::history($first->workspace_id, $first->id))->pluck('id')->sort()->values()->all())->toBe(collect($firstIds)->sort()->values()->all())
        ->and(collect(AlertDelivery::history($second->workspace_id, $second->id))->pluck('id')->sort()->values()->all())->toBe(collect($secondIds)->sort()->values()->all())
        ->and(array_intersect($firstIds, $secondIds))->toBe([]);
});

test('queued mail and webhook deliveries are recorded as accepted only after the transport takes them', function () {
    Notification::fake();
    config()->set('mail.default', 'smtp');
    Http::fake(['hooks.example.com/*' => Http::response('ok')]);
    $monitor = alertDeliveryMonitor();
    $ids = queueAlert($monitor);

    foreach ($ids as $id) {
        app(AlertDeliveryQueue::class)->deliver($id);
    }

    $rows = AlertDelivery::query()->orderBy('id')->get();
    expect($rows->pluck('state')->all())->toBe([AlertDelivery::ACCEPTED, AlertDelivery::ACCEPTED])
        ->and($rows->pluck('attempts')->all())->toBe([1, 1])
        ->and($rows->pluck('accepted_at')->filter()->count())->toBe(2);
    Notification::assertSentTo($monitor->workspace->owner, MonitorAlert::class, fn (MonitorAlert $n) => $n->subject === 'Shop is down');
});

test('a log or array mailer is skipped with an explicit reason, not reported as sent', function () {
    Notification::fake();
    config()->set('mail.default', 'log');
    $monitor = alertDeliveryMonitor();
    $mailId = collect(queueAlert($monitor))->sort()->first();
    $mail = AlertDelivery::query()->where('channel', 'mail')->firstOrFail();

    app(AlertDeliveryQueue::class)->deliver($mail->id);

    expect($mail->fresh()->state)->toBe(AlertDelivery::SKIPPED)
        ->and($mail->fresh()->reason_code)->toBe('mail_not_delivering')
        ->and($mail->fresh()->accepted_at)->toBeNull()
        ->and(is_int($mailId))->toBeTrue();
    Notification::assertNothingSent();
});

test('a transient webhook failure backs off and a later success is accepted', function () {
    config()->set('mail.default', 'log');
    Http::fake(['hooks.example.com/*' => Http::sequence()->push('busy', 503)->push('ok', 200)]);
    $monitor = alertDeliveryMonitor();
    queueAlert($monitor);
    $delivery = AlertDelivery::query()->where('channel', 'webhook')->firstOrFail();

    app(AlertDeliveryQueue::class)->deliver($delivery->id);

    $delivery->refresh();
    expect($delivery->state)->toBe(AlertDelivery::QUEUED)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->reason_code)->toBe('webhook_transient')
        ->and($delivery->accepted_at)->toBeNull()
        ->and($delivery->next_attempt_at?->isFuture())->toBeTrue();

    app(AlertDeliveryQueue::class)->deliverDue();
    expect($delivery->fresh()->attempts)->toBe(1);

    $this->travel(61)->seconds();
    app(AlertDeliveryQueue::class)->deliverDue();

    expect($delivery->fresh()->state)->toBe(AlertDelivery::ACCEPTED)
        ->and($delivery->fresh()->attempts)->toBe(2)
        ->and($delivery->fresh()->reason_code)->toBeNull();
});

test('a denied destination is a permanent failure and history hides targets from non-managers', function () {
    config()->set('mail.default', 'log');
    $monitor = alertDeliveryMonitor(['alert_webhook_url' => 'https://10.0.0.5/hook']);
    $monitor->workspace->forceFill(['alert_webhook_url' => 'https://10.0.0.5/hook'])->save();
    queueAlert($monitor);
    $delivery = AlertDelivery::query()->where('channel', 'webhook')->firstOrFail();

    app(AlertDeliveryQueue::class)->deliver($delivery->id);

    $delivery->refresh();
    expect($delivery->state)->toBe(AlertDelivery::FAILED)
        ->and($delivery->reason_code)->toBe('webhook_denied')
        ->and($delivery->next_attempt_at)->toBeNull();

    $viewer = AlertDelivery::history($monitor->workspace_id, $monitor->id, false)[0];
    $manager = AlertDelivery::history($monitor->workspace_id, $monitor->id, true)[0];
    expect($viewer['target'])->not->toContain('/hook')
        ->and($manager['target'])->toBe('https://10.0.0.5/hook');
});
