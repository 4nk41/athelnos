<?php

use App\Enums\Plan;
use App\Models\Machine;
use App\Models\StatusPage;
use App\Models\Workspace;
use App\Models\WorkspaceStatusPage;
use App\Support\Monitors\HostResolver;
use App\Support\Monitors\MonitorProbe;
use App\Support\Monitors\ProbeResult;
use App\Support\Network\DestinationPolicy;
use App\Support\StatusPages\FleetStatusReport;
use App\Support\StatusPages\StatusReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

beforeEach(function () {
    config()->set('monitors.check_certificates', false);
    Cache::flush();
});

function freshnessProbe(ProbeResult $result): MonitorProbe
{
    return new class($result) extends MonitorProbe
    {
        public function __construct(private readonly ProbeResult $result)
        {
            parent::__construct(new DestinationPolicy(app(HostResolver::class)), new HostResolver);
        }

        public function check(iterable $monitors): array
        {
            $results = [];
            foreach ($monitors as $monitor) {
                $results[$monitor->id] = $this->result;
            }

            return $results;
        }
    };
}

function freshnessMachine(Workspace $workspace, array $services = []): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => 'Web One']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'inventory' => ['scanned_at' => now()->getTimestamp(), 'complete' => true, 'listeners' => [], 'services' => $services],
    ])->save();

    return $machine;
}

test('stale monitor evidence makes the machine status page unknown or degraded, and only a scheduled check restores it', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00'));

    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $machine = freshnessMachine($workspace, [[
        'key' => 'docker:aaa', 'name' => 'shop', 'kind' => 'app', 'manager' => 'docker',
        'status' => 'running', 'ports' => [], 'confidence' => 90,
    ]]);
    $page = StatusPage::query()->forceCreate([
        'machine_id' => $machine->id, 'slug' => 'web-one', 'enabled' => true, 'public' => true,
        'include_new' => true, 'show_uptime' => false,
    ]);
    $monitor = $workspace->monitors()->create([
        'machine_id' => $machine->id, 'name' => 'Shop', 'type' => 'http', 'url' => 'https://shop.example.com/',
        'interval_seconds' => 60, 'timeout_seconds' => 10, 'status' => 'up', 'alerts' => true,
        'last_checked_at' => now(), 'last_scheduled_check_at' => now(), 'last_response_ms' => 87,
        'next_check_at' => now()->addSeconds(60),
    ]);
    $proven = $monitor->last_scheduled_check_at;

    $this->getJson('/status/web-one/status.json')
        ->assertOk()
        ->assertJsonPath('status.status', StatusReport::OPERATIONAL)
        ->assertJsonPath('components.0.name', 'Shop')
        ->assertJsonPath('components.0.status', StatusReport::OPERATIONAL)
        ->assertJsonPath('components.0.response_ms', 87);

    $this->travel(3)->minutes();
    $machine->forceFill(['last_seen_at' => now()])->save();

    $this->getJson('/status/web-one/status.json')
        ->assertOk()
        ->assertJsonPath('components.0.name', 'Shop')
        ->assertJsonPath('components.0.status', StatusReport::UNKNOWN)
        ->assertJsonPath('components.0.response_ms', null)
        ->assertJsonPath('status.status', StatusReport::DEGRADED)
        ->assertJsonPath('status.label', 'Some services aren’t reporting right now.');

    app()->instance(MonitorProbe::class, freshnessProbe(new ProbeResult(true, 55, 200)));
    $this->artisan('monitors:run')->expectsOutput('Checked 1 monitor.')->assertSuccessful();

    $manual = $monitor->fresh();
    expect($manual->last_scheduled_check_at->equalTo($proven))->toBeTrue()
        ->and($manual->last_checked_at->greaterThan($proven))->toBeTrue()
        ->and($manual->currentStatus())->toBe('stale');

    $this->getJson('/status/web-one/status.json')
        ->assertJsonPath('components.0.status', StatusReport::UNKNOWN)
        ->assertJsonPath('components.0.response_ms', null)
        ->assertJsonPath('status.status', StatusReport::DEGRADED);

    app()->instance(MonitorProbe::class, freshnessProbe(new ProbeResult(true, 42, 200)));
    $this->artisan('monitors:run --scheduled')->expectsOutput('Checked 1 monitor.')->assertSuccessful();

    expect($monitor->fresh()->currentStatus())->toBe('up');

    $this->getJson('/status/web-one/status.json')
        ->assertOk()
        ->assertJsonPath('components.0.status', StatusReport::OPERATIONAL)
        ->assertJsonPath('components.0.response_ms', 42)
        ->assertJsonPath('status.status', StatusReport::OPERATIONAL);
});

test('stale standalone monitors are not green on the public fleet page and recover after the public cache ttl', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00'));

    $workspace = Workspace::factory()->onPlan(Plan::Business)->create();
    $site = $workspace->monitors()->create([
        'name' => 'Website', 'type' => 'http', 'url' => 'https://www.example.com/',
        'interval_seconds' => 60, 'timeout_seconds' => 10, 'status' => 'up', 'alerts' => true,
        'last_checked_at' => now(), 'last_scheduled_check_at' => now(), 'last_response_ms' => 140,
        'next_check_at' => now()->addSeconds(60),
    ]);
    $fleet = new WorkspaceStatusPage([
        'slug' => 'acme', 'enabled' => true, 'public' => true, 'show_uptime' => false, 'monitors' => [$site->id],
    ]);
    $fleet->workspace_id = $workspace->id;
    $fleet->save();

    $this->getJson('/status/acme/status.json')
        ->assertOk()
        ->assertJsonPath('status.status', StatusReport::OPERATIONAL)
        ->assertJsonPath('components.0.name', 'Website')
        ->assertJsonPath('components.0.group', null)
        ->assertJsonPath('components.0.status', StatusReport::OPERATIONAL)
        ->assertJsonPath('components.0.response_ms', 140);

    $this->travel(3)->minutes();

    $this->getJson('/status/acme/status.json')
        ->assertOk()
        ->assertJsonPath('components.0.name', 'Website')
        ->assertJsonPath('components.0.status', StatusReport::UNKNOWN)
        ->assertJsonPath('components.0.response_ms', null)
        ->assertJsonPath('status.status', StatusReport::UNKNOWN)
        ->assertJsonPath('status.label', 'Not reporting');

    app()->instance(MonitorProbe::class, freshnessProbe(new ProbeResult(true, 33, 200)));
    $this->artisan('monitors:run --scheduled')->expectsOutput('Checked 1 monitor.')->assertSuccessful();

    $this->getJson('/status/acme/status.json')
        ->assertJsonPath('status.status', StatusReport::UNKNOWN);

    $this->travel(FleetStatusReport::PUBLIC_TTL_SECONDS + 1)->seconds();

    $this->getJson('/status/acme/status.json')
        ->assertOk()
        ->assertJsonPath('components.0.name', 'Website')
        ->assertJsonPath('components.0.status', StatusReport::OPERATIONAL)
        ->assertJsonPath('components.0.response_ms', 33)
        ->assertJsonPath('status.status', StatusReport::OPERATIONAL);
});

test('mixed monitor freshness degrades without calling one down monitor a major outage', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00'));

    $workspace = Workspace::factory()->onPlan(Plan::Business)->create();
    $make = fn (array $attributes) => $workspace->monitors()->create([
        'name' => 'Monitor', 'type' => 'http', 'url' => 'https://example.com/', 'interval_seconds' => 60,
        'timeout_seconds' => 10, 'alerts' => true, 'status' => 'up', 'last_checked_at' => now(),
        'last_scheduled_check_at' => now(), ...$attributes,
    ]);
    $freshUp = $make(['name' => 'Fresh Up', 'last_response_ms' => 75]);
    $staleUp = $make(['name' => 'Stale Up', 'last_scheduled_check_at' => now()->subMinutes(3), 'last_response_ms' => 88]);
    $freshDown = $make(['name' => 'Fresh Down', 'status' => 'down', 'last_response_ms' => 120]);

    $fleet = new WorkspaceStatusPage([
        'slug' => 'acme', 'enabled' => true, 'public' => false, 'show_uptime' => false,
        'monitors' => [$freshUp->id, $staleUp->id],
    ]);
    $fleet->workspace_id = $workspace->id;
    $fleet->save();

    $report = (new FleetStatusReport($fleet->fresh()))->toArray();
    $components = collect($report['sections'])->flatMap(fn ($s) => $s['components'])->keyBy('label');

    expect($report['overall'])->toBe(['status' => StatusReport::DEGRADED, 'label' => 'Some services aren’t reporting right now.'])
        ->and($report['sections'][0]['name'])->toBeNull()
        ->and($components['Fresh Up']['status'])->toBe(StatusReport::OPERATIONAL)
        ->and($components['Fresh Up']['responseMs'])->toBe(75)
        ->and($components['Stale Up']['status'])->toBe(StatusReport::UNKNOWN)
        ->and($components['Stale Up']['responseMs'])->toBeNull();

    $fleet->update(['monitors' => [$freshDown->id, $staleUp->id]]);
    $report = (new FleetStatusReport($fleet->fresh()))->toArray();

    expect($report['overall'])->toBe(['status' => StatusReport::DOWN, 'label' => 'Partial outage']);

    $machine = freshnessMachine($workspace);
    $page = StatusPage::query()->forceCreate([
        'machine_id' => $machine->id, 'slug' => 'web-one', 'enabled' => true, 'public' => true,
        'include_new' => true, 'show_uptime' => false, 'services' => [],
    ]);
    $staleOnMachine = $workspace->monitors()->create([
        'machine_id' => $machine->id, 'name' => 'Only monitor', 'type' => 'http', 'url' => 'https://only.example.com/',
        'interval_seconds' => 60, 'timeout_seconds' => 10, 'status' => 'up', 'alerts' => true,
        'last_checked_at' => now(), 'last_scheduled_check_at' => now()->subMinutes(3), 'last_response_ms' => 90,
    ]);

    $machineReport = (new StatusReport($page->fresh()))->toArray();
    $component = collect($machineReport['sections'])->flatMap(fn ($s) => $s['components'])->firstWhere('key', 'monitor:'.$staleOnMachine->id);

    expect($machineReport['overall'])->toBe(['status' => StatusReport::UNKNOWN, 'label' => 'Not reporting'])
        ->and($component['status'])->toBe(StatusReport::UNKNOWN)
        ->and($component['responseMs'])->toBeNull()
        ->and(FleetStatusReport::overall([
            [...$machineReport['overall'], 'components' => [StatusReport::UNKNOWN], 'unknownMonitors' => 1],
            ['status' => StatusReport::DOWN, 'label' => 'Major outage', 'components' => [StatusReport::DOWN]],
        ]))->toBe(['status' => StatusReport::DOWN, 'label' => 'Partial outage']);

    $workspace->monitors()->whereKey($freshUp->id)->update(['machine_id' => $machine->id]);
    $machine->forceFill(['last_seen_at' => now()->subHour()])->save();
    expect((new StatusReport($page->fresh()))->toArray()['overall']['status'])->toBe(StatusReport::DEGRADED);
});
