<?php

use App\Enums\Plan;
use App\Models\Machine;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\Workspace;
use App\Support\Monitors\HostResolver;
use App\Support\Monitors\MonitorProbe;
use App\Support\Monitors\MonitorRunner;
use App\Support\Monitors\MonitorSchedulerHealth;
use App\Support\Monitors\MonitorSettings;
use App\Support\Monitors\ProbeResult;
use App\Support\Network\DestinationPolicy;
use App\Support\SchedulerHeartbeat;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

beforeEach(function () {
    config()->set('monitors.check_certificates', false);
    Cache::flush();

    app()->instance(HostResolver::class, new class extends HostResolver
    {
        public function resolve(string $host): array
        {
            if (str_contains($host, 'nowhere')) {
                return [];
            }

            return ['93.184.215.14'];
        }
    });
});

function scheduledHealthWorkspace(): Workspace
{
    return Workspace::factory()->onPlan(Plan::Pro)->create();
}

/** @param  array<string, mixed>  $overrides */
function scheduledHealthMonitor(Workspace $workspace, array $overrides = []): Monitor
{
    return $workspace->monitors()->create([
        'name' => 'Shop',
        'type' => 'http',
        'url' => 'https://shop.example.com/',
        'interval_seconds' => 60,
        'timeout_seconds' => 10,
        'status' => 'pending',
        'alerts' => true,
        'next_check_at' => now(),
        ...$overrides,
    ]);
}

/** @param  array<string, mixed>  $overrides */
function scheduledHealthSettings(Monitor $monitor, array $overrides = []): array
{
    return [
        'name' => $monitor->name,
        'type' => $monitor->type,
        'url' => $monitor->url,
        'host' => $monitor->host,
        'port' => $monitor->port,
        'interval_seconds' => $monitor->interval_seconds,
        'timeout_seconds' => $monitor->timeout_seconds,
        'expected_status' => $monitor->expected_status,
        'keyword' => $monitor->keyword,
        'machine_id' => $monitor->machine_id,
        'alerts' => $monitor->alerts,
        ...$overrides,
    ];
}

test('scheduled probes prove freshness, an interruption ages stale, and manual checks do not recover it', function () {
    Http::fake(['*' => Http::response('ok')]);

    $workspace = scheduledHealthWorkspace();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now()])->save();

    $monitor = scheduledHealthMonitor($workspace, [
        'machine_id' => $machine->id,
        'next_check_at' => now()->subSecond(),
    ]);

    $this->artisan('monitors:run --scheduled')
        ->expectsOutput('Checked 1 monitor.')
        ->assertSuccessful();

    $monitor = $monitor->fresh();
    $proven = $monitor->last_scheduled_check_at;
    $nextDue = $monitor->next_check_at->getTimestamp();

    expect($proven)->not->toBeNull()
        ->and($monitor->currentStatus())->toBe('up')
        ->and($monitor->checks()->count())->toBe(1);

    // Skip several scheduled cycles while the agent keeps reporting fresh telemetry.
    $this->travel(3)->minutes();
    $machine->forceFill(['last_seen_at' => now()])->save();

    expect($monitor->fresh()->currentStatus())->toBe('stale');

    // A successful plain CLI (manual) check records history but is not proof of schedule freshness.
    $this->artisan('monitors:run')
        ->expectsOutput('Checked 1 monitor.')
        ->assertSuccessful();

    $manual = $monitor->fresh();
    expect($manual->last_scheduled_check_at->equalTo($proven))->toBeTrue()
        ->and($manual->last_checked_at->greaterThan($proven))->toBeTrue()
        ->and($manual->next_check_at->getTimestamp())->toBe($nextDue)
        ->and($manual->currentStatus())->toBe('stale')
        ->and($manual->checks()->count())->toBe(2);

    $this->artisan('monitors:run --scheduled')
        ->expectsOutput('Checked 1 monitor.')
        ->assertSuccessful();

    $recovered = $monitor->fresh();
    expect($recovered->last_scheduled_check_at->greaterThan($proven))->toBeTrue()
        ->and($recovered->currentStatus())->toBe('up')
        ->and($recovered->checks()->count())->toBe(3);
});

test('a scheduled result for a target changed in flight is skipped and picked up next sweep', function () {
    $workspace = scheduledHealthWorkspace();
    $monitor = scheduledHealthMonitor($workspace, ['next_check_at' => now()->subSecond()]);

    $probe = new class(new DestinationPolicy(app(HostResolver::class)), app(HostResolver::class)) extends MonitorProbe
    {
        public array $targets = [];

        private bool $edited = false;

        public function check(iterable $monitors): array
        {
            $results = [];
            foreach ($monitors as $monitor) {
                $this->targets[] = $monitor->url;
                if (! $this->edited) {
                    $this->edited = true;
                    Monitor::query()->whereKey($monitor->id)->update(['url' => 'https://moved.example.com/']);
                }
                $results[$monitor->id] = new ProbeResult(true, 12, 200);
            }

            return $results;
        }
    };
    app()->instance(MonitorProbe::class, $probe);

    $this->artisan('monitors:run --scheduled')
        ->expectsOutput('Checked 0 monitors.')
        ->assertSuccessful();

    $skipped = $monitor->fresh();
    expect($probe->targets)->toBe(['https://shop.example.com/'])
        ->and($skipped->url)->toBe('https://moved.example.com/')
        ->and($skipped->last_scheduled_check_at)->toBeNull()
        ->and($skipped->last_checked_at)->toBeNull()
        ->and($skipped->status)->toBe('pending')
        ->and(MonitorCheck::query()->count())->toBe(0);

    $this->artisan('monitors:run --scheduled')
        ->expectsOutput('Checked 1 monitor.')
        ->assertSuccessful();

    $seen = $monitor->fresh();
    expect($probe->targets)->toBe(['https://shop.example.com/', 'https://moved.example.com/'])
        ->and($seen->last_scheduled_check_at)->not->toBeNull()
        ->and($seen->last_checked_at)->not->toBeNull()
        ->and($seen->status)->toBe('up')
        ->and($seen->checks()->count())->toBe(1);
});

test('new, paused, unknown and legacy manual-only monitors report the right current status', function () {
    $workspace = scheduledHealthWorkspace();

    $new = scheduledHealthMonitor($workspace, ['next_check_at' => now()]);
    expect($new->currentStatus())->toBe('pending');

    $this->travel(3)->minutes();
    expect($new->fresh()->currentStatus())->toBe('unknown');

    $paused = scheduledHealthMonitor($workspace, [
        'paused' => true,
        'status' => 'up',
        'last_checked_at' => now(),
        'last_scheduled_check_at' => now(),
        'next_check_at' => now()->addHour(),
    ]);
    expect($paused->currentStatus())->toBe('paused');

    $legacy = scheduledHealthMonitor($workspace, [
        'status' => 'up',
        'last_checked_at' => now(),
        'next_check_at' => now()->subHour(),
    ]);
    expect($legacy->last_scheduled_check_at)->toBeNull()
        ->and($legacy->currentStatus())->toBe('stale');
});

test('initial and manual checks keep the next scheduled due time and do not prove freshness', function () {
    Http::fake(['*' => Http::response('ok')]);

    $workspace = scheduledHealthWorkspace();
    $monitor = scheduledHealthMonitor($workspace, ['next_check_at' => now()]);
    $due = $monitor->next_check_at->getTimestamp();

    $this->artisan('monitors:run')
        ->expectsOutput('Checked 1 monitor.')
        ->assertSuccessful();

    $checked = $monitor->fresh();
    expect($checked->status)->toBe('up')
        ->and($checked->last_checked_at)->not->toBeNull()
        ->and($checked->last_scheduled_check_at)->toBeNull()
        ->and($checked->next_check_at->getTimestamp())->toBe($due)
        ->and($checked->currentStatus())->toBe('pending');

    $this->artisan('monitors:run --scheduled')
        ->expectsOutput('Checked 1 monitor.')
        ->assertSuccessful();

    $scheduled = $monitor->fresh();
    expect($scheduled->last_scheduled_check_at)->not->toBeNull()
        ->and($scheduled->next_check_at->isFuture())->toBeTrue()
        ->and($scheduled->currentStatus())->toBe('up');
});

test('reconfiguring semantics or resuming clears scheduled proof but keeps history', function () {
    Http::fake(['*' => Http::response('ok')]);

    $workspace = scheduledHealthWorkspace();
    $monitor = scheduledHealthMonitor($workspace, ['next_check_at' => now()->subSecond()]);

    $this->artisan('monitors:run --scheduled')->assertSuccessful();
    $monitor = $monitor->fresh();
    $proven = $monitor->last_scheduled_check_at;
    expect($proven)->not->toBeNull()
        ->and($monitor->currentStatus())->toBe('up');

    // Alerts alone do not reset freshness.
    MonitorSettings::update($monitor, scheduledHealthSettings($monitor, ['alerts' => false]));
    $alertsOnly = $monitor->fresh();
    expect($alertsOnly->alerts)->toBeFalse()
        ->and($alertsOnly->last_scheduled_check_at->equalTo($proven))->toBeTrue()
        ->and($alertsOnly->currentStatus())->toBe('up')
        ->and($alertsOnly->checks()->count())->toBe(1);

    // A check-semantics change clears proof and brings the next due forward.
    MonitorSettings::update($alertsOnly, scheduledHealthSettings($alertsOnly, ['keyword' => 'ok']));
    $reconfigured = $alertsOnly->fresh();
    expect($reconfigured->last_scheduled_check_at)->toBeNull()
        ->and($reconfigured->next_check_at->lte(now()))->toBeTrue()
        ->and($reconfigured->checks()->count())->toBe(1)
        ->and($reconfigured->currentStatus())->toBe('pending');

    $this->travel(3)->minutes();
    expect($reconfigured->fresh()->currentStatus())->toBe('stale');

    $this->artisan('monitors:run --scheduled')->assertSuccessful();
    $monitor = $reconfigured->fresh();
    expect($monitor->currentStatus())->toBe('up')
        ->and($monitor->checks()->count())->toBe(2);

    MonitorSettings::pause($monitor, true);
    expect($monitor->fresh()->currentStatus())->toBe('paused');

    MonitorSettings::pause($monitor->fresh(), false);
    $resumed = $monitor->fresh();
    expect($resumed->last_scheduled_check_at)->toBeNull()
        ->and($resumed->next_check_at->lte(now()))->toBeTrue()
        ->and($resumed->currentStatus())->toBe('pending')
        ->and($resumed->checks()->count())->toBe(2);

    $this->travel(3)->minutes();
    expect($resumed->fresh()->currentStatus())->toBe('stale');

    $this->artisan('monitors:run --scheduled')->assertSuccessful();
    expect($resumed->fresh()->currentStatus())->toBe('up')
        ->and($resumed->fresh()->checks()->count())->toBe(3);
});

test('alerts disabled still probes, genuine failures debounce down, and stale keeps the last result', function () {
    Notification::fake();

    $workspace = scheduledHealthWorkspace();
    $workspace->forceFill(['alert_webhook_url' => 'https://hooks.example.com/services/T/B/x'])->save();

    Http::fake(function (HttpRequest $request) {
        if (str_contains($request->url(), 'hooks.example.com')) {
            return Http::response('ok');
        }

        return Http::response('nope', 503);
    });

    $monitor = scheduledHealthMonitor($workspace, [
        'alerts' => false,
        'next_check_at' => now()->subSecond(),
    ]);

    $this->artisan('monitors:run --scheduled')
        ->expectsOutput('Checked 1 monitor.')
        ->assertSuccessful();

    $first = $monitor->fresh();
    expect($first->status)->toBe('pending')
        ->and($first->failures)->toBe(1)
        ->and($first->last_error)->toBe('Returned 503.')
        ->and($first->last_scheduled_check_at)->not->toBeNull()
        ->and($first->currentStatus())->toBe('pending');

    $this->travel(31)->seconds();

    $this->artisan('monitors:run --scheduled')
        ->expectsOutput('Checked 1 monitor.')
        ->assertSuccessful();

    $down = $monitor->fresh();
    $proven = $down->last_scheduled_check_at;
    expect($down->status)->toBe('down')
        ->and($down->failures)->toBe(2)
        ->and($down->incidents()->count())->toBe(1)
        ->and($down->currentStatus())->toBe('down')
        ->and($down->checks()->count())->toBe(2);

    Notification::assertNothingSent();
    Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), 'hooks.example.com'));

    $this->travel(3)->minutes();
    $stale = $down->fresh();
    expect($stale->currentStatus())->toBe('stale')
        ->and($stale->status)->toBe('down')
        ->and($stale->last_error)->toBe('Returned 503.')
        ->and($stale->last_scheduled_check_at->equalTo($proven))->toBeTrue()
        ->and($stale->incidents()->count())->toBe(1);
});

test('a zero-due scheduled sweep is healthy run health and does not freshen any monitor', function () {
    $workspace = scheduledHealthWorkspace();
    $future = scheduledHealthMonitor($workspace, [
        'next_check_at' => now()->addMinute(),
        'last_checked_at' => now(),
    ]);
    $paused = scheduledHealthMonitor($workspace, [
        'paused' => true,
        'next_check_at' => now()->subMinute(),
        'last_checked_at' => now(),
    ]);

    Cache::forever(SchedulerHeartbeat::KEY, now()->timestamp);

    $this->artisan('monitors:run --scheduled')
        ->expectsOutput('Checked 0 monitors.')
        ->assertSuccessful();

    $snapshot = MonitorSchedulerHealth::snapshot();
    expect($snapshot)->toHaveKeys(['scheduler', 'probe', 'lastTickAt', 'lastStartedAt', 'lastSuccessfulRunAt', 'lastFailedRunAt'])
        ->and(array_keys($snapshot))->toBe(['scheduler', 'probe', 'lastTickAt', 'lastStartedAt', 'lastSuccessfulRunAt', 'lastFailedRunAt'])
        ->and($snapshot['scheduler'])->toBe('healthy')
        ->and($snapshot['probe'])->toBe('healthy')
        ->and($snapshot['lastTickAt'])->not->toBeNull()
        ->and($snapshot['lastStartedAt'])->not->toBeNull()
        ->and($snapshot['lastSuccessfulRunAt'])->not->toBeNull()
        ->and($snapshot['lastFailedRunAt'])->toBeNull()
        ->and($future->fresh()->last_scheduled_check_at)->toBeNull()
        ->and($paused->fresh()->last_scheduled_check_at)->toBeNull();
});

test('a started probe with no completion is unknown fresh and stale after the threshold', function () {
    MonitorSchedulerHealth::recordStarted();

    $fresh = MonitorSchedulerHealth::snapshot();
    expect($fresh['probe'])->toBe('unknown')
        ->and($fresh['lastStartedAt'])->not->toBeNull()
        ->and($fresh['lastSuccessfulRunAt'])->toBeNull()
        ->and($fresh['lastFailedRunAt'])->toBeNull();

    $this->travel(MonitorSchedulerHealth::SCHEDULED_RUN_STALE_AFTER_SECONDS + 1)->seconds();

    $stale = MonitorSchedulerHealth::snapshot();
    expect($stale['probe'])->toBe('stale')
        ->and($stale['lastStartedAt'])->toBe($fresh['lastStartedAt'])
        ->and($stale['lastSuccessfulRunAt'])->toBeNull()
        ->and($stale['lastFailedRunAt'])->toBeNull();
});

test('scheduler health distinguishes a lost tick, runner failure, same-second recovery and stale probe', function () {
    Http::fake(['*' => Http::response('ok')]);
    $workspace = scheduledHealthWorkspace();
    $monitor = scheduledHealthMonitor($workspace, ['next_check_at' => now()->subSecond()]);

    expect(MonitorSchedulerHealth::snapshot())->toMatchArray([
        'scheduler' => 'unknown',
        'probe' => 'unknown',
        'lastTickAt' => null,
        'lastStartedAt' => null,
        'lastSuccessfulRunAt' => null,
        'lastFailedRunAt' => null,
    ]);

    Cache::forever(SchedulerHeartbeat::KEY, now()->timestamp);
    $this->artisan('monitors:run --scheduled')
        ->expectsOutput('Checked 1 monitor.')
        ->assertSuccessful();

    $healthy = MonitorSchedulerHealth::snapshot();
    $lastSuccess = $healthy['lastSuccessfulRunAt'];
    expect($healthy['scheduler'])->toBe('healthy')
        ->and($healthy['probe'])->toBe('healthy')
        ->and($lastSuccess)->not->toBeNull()
        ->and($healthy['lastFailedRunAt'])->toBeNull();

    // A lost scheduler tick is distinct from a healthy probe summary.
    Cache::forever(SchedulerHeartbeat::KEY, now()->subSeconds(MonitorSchedulerHealth::SCHEDULER_TICK_STALE_AFTER_SECONDS + 1)->timestamp);
    $lostTick = MonitorSchedulerHealth::snapshot();
    expect($lostTick['scheduler'])->toBe('stale')
        ->and($lostTick['probe'])->toBe('healthy');

    Cache::forever(SchedulerHeartbeat::KEY, now()->timestamp);
    $this->travel(10)->seconds();

    $real = app(MonitorRunner::class);
    $this->mock(MonitorRunner::class, function ($mock) {
        $mock->shouldReceive('runDueScheduled')->once()->andThrow(new RuntimeException('runner exploded'));
    });

    expect(fn () => Artisan::call('monitors:run', ['--scheduled' => true]))
        ->toThrow(RuntimeException::class, 'runner exploded');

    $failed = MonitorSchedulerHealth::snapshot();
    expect($failed['scheduler'])->toBe('healthy')
        ->and($failed['probe'])->toBe('failed')
        ->and($failed['lastSuccessfulRunAt'])->toBe($lastSuccess)
        ->and($failed['lastFailedRunAt'])->not->toBeNull()
        ->and($failed['lastFailedRunAt'])->not->toBe($lastSuccess);

    // Same second: a failure followed by a success resolves to healthy.
    app()->instance(MonitorRunner::class, $real);
    $this->artisan('monitors:run --scheduled')
        ->expectsOutput('Checked 0 monitors.')
        ->assertSuccessful();

    $recovered = MonitorSchedulerHealth::snapshot();
    expect($recovered['probe'])->toBe('healthy')
        ->and($recovered['lastSuccessfulRunAt'])->not->toBe($lastSuccess)
        ->and($recovered['lastSuccessfulRunAt'])->toBe($recovered['lastFailedRunAt']);

    $this->travel(MonitorSchedulerHealth::SCHEDULED_RUN_STALE_AFTER_SECONDS + 1)->seconds();
    $probeStale = MonitorSchedulerHealth::snapshot();
    expect($probeStale['probe'])->toBe('stale')
        ->and($probeStale['scheduler'])->toBe('healthy');
});

test('a missing probe result fails the scheduled run without stamping the monitor', function () {
    $workspace = scheduledHealthWorkspace();
    $monitor = scheduledHealthMonitor($workspace, ['next_check_at' => now()->subSecond()]);

    app()->instance(MonitorProbe::class, new class(new DestinationPolicy(app(HostResolver::class)), app(HostResolver::class)) extends MonitorProbe
    {
        public function check(iterable $monitors): array
        {
            return [];
        }
    });

    expect(fn () => Artisan::call('monitors:run', ['--scheduled' => true]))
        ->toThrow(RuntimeException::class);

    $snapshot = MonitorSchedulerHealth::snapshot();
    expect($monitor->fresh()->last_scheduled_check_at)->toBeNull()
        ->and(MonitorCheck::query()->count())->toBe(0)
        ->and($snapshot['probe'])->toBe('failed')
        ->and($snapshot['lastSuccessfulRunAt'])->toBeNull()
        ->and($snapshot['lastFailedRunAt'])->not->toBeNull();
});

test('an unreadable cache makes scheduler health unknown without throwing', function () {
    Cache::shouldReceive('get')->twice()->andThrow(new RuntimeException('cache unavailable'));

    $snapshot = MonitorSchedulerHealth::snapshot();
    expect($snapshot['scheduler'])->toBe('unknown')
        ->and($snapshot['probe'])->toBe('unknown')
        ->and($snapshot['lastTickAt'])->toBeNull()
        ->and($snapshot['lastStartedAt'])->toBeNull()
        ->and($snapshot['lastSuccessfulRunAt'])->toBeNull()
        ->and($snapshot['lastFailedRunAt'])->toBeNull();
});

test('the scheduler wiring runs monitors:run with --scheduled every thirty seconds', function () {
    require base_path('routes/console.php');

    $events = collect(app(Schedule::class)->events());
    $monitorEvents = $events->filter(fn ($event) => str_contains((string) $event->command, 'monitors:run'));

    $scheduled = $monitorEvents->first(fn ($event) => str_contains((string) $event->command, 'monitors:run --scheduled'));
    $heartbeat = $events->first(fn ($event) => $event->description === 'scheduler-heartbeat');

    expect($scheduled)->not->toBeNull()
        ->and($scheduled->expression)->toBe('* * * * *')
        ->and($scheduled->repeatSeconds)->toBe(30)
        ->and($monitorEvents->contains(fn ($event) => str_contains((string) $event->command, 'monitors:run --prune')))->toBeTrue()
        ->and($heartbeat)->not->toBeNull()
        ->and($heartbeat->expression)->toBe('* * * * *');
});
