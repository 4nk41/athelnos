<?php

use App\Enums\Plan;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\Workspace;
use App\Support\Monitors\Heartbeat;
use App\Support\Monitors\MonitorRunner;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

afterEach(fn () => Carbon::setTestNow());

function heartbeatWorkspace(): Workspace
{
    return Workspace::factory()->onPlan(Plan::Pro)->create();
}

function heartbeatMonitor(Workspace $workspace, array $overrides = []): array
{
    $monitor = $workspace->monitors()->create([
        'name' => 'Backup cron',
        'type' => 'heartbeat',
        'interval_seconds' => 300,
        'cadence_seconds' => 300,
        'grace_seconds' => 60,
        'timeout_seconds' => 10,
        'status' => 'pending',
        'alerts' => true,
        'next_check_at' => now(),
        ...$overrides,
    ]);
    $token = Heartbeat::rotate($monitor);

    return [$monitor->fresh(), $token];
}

test('a heartbeat monitor reveals its token once, stores only a hash and rotates safely', function () {
    $workspace = heartbeatWorkspace();

    $response = $this->actingAs($workspace->owner)->post($workspace->url().'/monitors', [
        'name' => 'Nightly backup',
        'type' => 'heartbeat',
        'cadence' => 300,
        'grace' => 60,
        'alerts' => true,
    ]);

    $monitor = Monitor::query()->sole();
    $response->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionHas('heartbeatToken', fn ($token) => is_string($token) && str_starts_with($token, 'hb_'));
    $token = session('heartbeatToken');

    expect($monitor->heartbeat_token_hash)->not->toBe($token)
        ->and($monitor->heartbeat_token_hash)->toHaveLength(64)
        ->and($monitor->toArray())->not->toHaveKey('heartbeat_token_hash')
        ->and(json_encode($monitor->toPageProps()))->not->toContain($token)
        ->and($monitor->cadence_seconds)->toBe(300)
        ->and($monitor->grace_seconds)->toBe(60);

    $this->actingAs($workspace->owner)->get($workspace->url().'/monitors/'.$monitor->id)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('heartbeatToken', $token)
            ->where('monitor.heartbeatTokenSet', true)
            ->where('monitor.cadence', 300)
            ->where('monitor.grace', 60));

    $this->actingAs($workspace->owner)->post($workspace->url().'/monitors/'.$monitor->id.'/heartbeat/rotate')
        ->assertRedirect()
        ->assertSessionHas('heartbeatToken', fn ($fresh) => is_string($fresh) && $fresh !== $token);

    $rotated = session('heartbeatToken');

    $this->withToken($token)->postJson('/api/heartbeat', ['status' => 'pass'])->assertStatus(401);
    $this->withToken($rotated)->postJson('/api/heartbeat', ['status' => 'pass'])->assertStatus(202);
});

test('the public heartbeat endpoint is scoped, bounded and records source without exposing metadata', function () {
    $workspace = heartbeatWorkspace();
    [$monitor, $token] = heartbeatMonitor($workspace);
    [$other, $otherToken] = heartbeatMonitor($workspace, ['name' => 'Other job']);
    $foreign = heartbeatWorkspace();
    [, $foreignToken] = heartbeatMonitor($foreign, ['name' => 'Foreign job']);

    $this->postJson('/api/heartbeat', ['status' => 'pass'])->assertStatus(401);
    $this->withToken('hb_1_1_'.str_repeat('a', 64))->postJson('/api/heartbeat', ['status' => 'pass'])->assertStatus(401);
    $this->withToken(str_repeat('x', 5000))->postJson('/api/heartbeat', ['status' => 'pass'])->assertStatus(401);

    $reply = $this->withToken($token)->postJson('/api/heartbeat', [
        'status' => 'fail',
        'source' => 'backup01 / cron',
        'message' => "disk full\nnoise",
    ]);

    $reply->assertStatus(202)->assertExactJson(['ok' => true]);
    $monitor->refresh();
    expect($monitor->last_heartbeat_result)->toBe('fail')
        ->and($monitor->last_heartbeat_source)->toBe('backup01 / cron')
        ->and($monitor->last_heartbeat_message)->toBe('disk full noise')
        ->and($monitor->last_heartbeat_at)->not->toBeNull()
        ->and($other->fresh()->last_heartbeat_at)->toBeNull()
        ->and($foreign->fresh()->last_heartbeat_at)->toBeNull();

    // Tokens cannot cross monitors, even when ids are edited in a forged token.
    $parts = explode('_', $token);
    $forged = 'hb_'.$workspace->id.'_'.$other->id.'_'.$parts[3];
    $this->withToken($forged)->postJson('/api/heartbeat', ['status' => 'pass'])->assertStatus(401);
    $this->withToken($foreignToken)->postJson('/api/heartbeat', ['status' => 'pass'])->assertStatus(202);
    expect($monitor->fresh()->last_heartbeat_result)->toBe('fail')
        ->and($other->fresh()->last_heartbeat_at)->toBeNull();

    $this->withToken($token)->postJson('/api/heartbeat', ['status' => 'pass', 'message' => str_repeat('a', 500)])->assertStatus(422);
    $this->withToken($token)->postJson('/api/heartbeat', ['status' => 'bogus'])->assertStatus(422);
});

test('heartbeat states distinguish never, ok, late, explicit failure and missing', function () {
    $workspace = heartbeatWorkspace();
    Carbon::setTestNow(Carbon::parse('2026-12-25 12:00:00'));
    [$monitor, $token] = heartbeatMonitor($workspace, ['cadence_seconds' => 300, 'grace_seconds' => 60]);

    expect($monitor->heartbeatState())->toBe('never')
        ->and($monitor->currentStatus())->toBe('pending');

    $this->withToken($token)->postJson('/api/heartbeat', ['status' => 'pass', 'source' => 'host-a'])->assertStatus(202);
    $monitor->refresh();
    expect($monitor->heartbeatState())->toBe('ok')
        ->and($monitor->currentStatus())->toBe('up')
        ->and($monitor->freshnessAt()?->equalTo($monitor->last_heartbeat_at))->toBeTrue();

    Carbon::setTestNow(Carbon::parse('2026-12-25 12:05:00'));
    expect($monitor->fresh()->heartbeatState())->toBe('ok');

    Carbon::setTestNow(Carbon::parse('2026-12-25 12:05:01'));
    expect($monitor->fresh()->heartbeatState())->toBe('late')
        ->and($monitor->fresh()->currentStatus())->toBe('late');

    Carbon::setTestNow(Carbon::parse('2026-12-25 12:06:01'));
    expect($monitor->fresh()->heartbeatState())->toBe('missing');

    $this->withToken($token)->postJson('/api/heartbeat', ['status' => 'fail', 'message' => 'job exited 2'])->assertStatus(202);
    $failed = $monitor->fresh();
    expect($failed->heartbeatState())->toBe('failed')
        ->and($failed->currentStatus())->toBe('down')
        ->and(MonitorIncident::query()->where('monitor_id', $monitor->id)->whereNull('resolved_at')->count())->toBe(0);

    app(MonitorRunner::class)->run(collect([$failed->fresh('workspace')]));
    $down = $monitor->fresh();
    expect($down->status)->toBe('down')
        ->and(MonitorIncident::query()->where('monitor_id', $monitor->id)->whereNull('resolved_at')->count())->toBe(1);

    app(MonitorRunner::class)->run(collect([$down->fresh('workspace')]));
    expect(MonitorIncident::query()->where('monitor_id', $monitor->id)->count())->toBe(1);

    $this->withToken($token)->postJson('/api/heartbeat', ['status' => 'pass', 'source' => 'host-a'])->assertStatus(202);
    app(MonitorRunner::class)->run(collect([$monitor->fresh('workspace')]));
    $up = $monitor->fresh();
    expect($up->status)->toBe('up')
        ->and($up->heartbeatState())->toBe('ok')
        ->and(MonitorIncident::query()->where('monitor_id', $monitor->id)->whereNull('resolved_at')->count())->toBe(0)
        ->and(MonitorIncident::query()->where('monitor_id', $monitor->id)->count())->toBe(1);
});

test('a missed heartbeat records one incident and recovers after a receipt without real network calls', function () {
    $workspace = heartbeatWorkspace();
    Carbon::setTestNow(Carbon::parse('2026-12-25 12:00:00'));
    [$monitor, $token] = heartbeatMonitor($workspace, ['cadence_seconds' => 60, 'grace_seconds' => 30]);
    Http::fake();

    $this->withToken($token)->postJson('/api/heartbeat', ['status' => 'pass', 'source' => 'backup01'])->assertStatus(202);
    app(MonitorRunner::class)->runDueScheduled();
    expect($monitor->fresh()->status)->toBe('up');

    Carbon::setTestNow(Carbon::parse('2026-12-25 12:03:00'));
    Monitor::query()->whereKey($monitor->id)->update(['next_check_at' => now()]);
    app(MonitorRunner::class)->runDueScheduled();

    $down = $monitor->fresh();
    expect($down->status)->toBe('down')
        ->and($down->last_error)->toContain('No heartbeat received')
        ->and(MonitorIncident::query()->where('monitor_id', $monitor->id)->whereNull('resolved_at')->count())->toBe(1);

    Monitor::query()->whereKey($monitor->id)->update(['next_check_at' => now()]);
    app(MonitorRunner::class)->runDueScheduled();
    expect(MonitorIncident::query()->where('monitor_id', $monitor->id)->count())->toBe(1);

    $this->withToken($token)->postJson('/api/heartbeat', ['status' => 'pass', 'source' => 'backup01'])->assertStatus(202);
    app(MonitorRunner::class)->runDueScheduled();
    expect($monitor->fresh()->status)->toBe('up')
        ->and(MonitorIncident::query()->where('monitor_id', $monitor->id)->whereNull('resolved_at')->count())->toBe(0);

    Http::assertNothingSent();
});

test('MCP tools create, update and list heartbeat monitors without exposing the token after creation', function () {
    $workspace = heartbeatWorkspace();
    $key = mcpKey($workspace);

    $created = mcpCall($workspace, $key, 'create_monitor', ['type' => 'heartbeat', 'name' => 'Cron', 'cadence' => 120, 'grace' => 30]);
    $token = $created['data']['heartbeatToken'] ?? null;
    expect($created['error'])->toBeFalse()
        ->and($token)->toBeString()
        ->and($token)->toStartWith('hb_')
        ->and($created['data']['monitor']['heartbeat']['cadenceSeconds'] ?? null)->toBe(120);

    $listed = mcpCall($workspace, $key, 'list_monitors', []);
    expect($listed['data']['monitors'][0]['heartbeatState'] ?? null)->not->toBeNull()
        ->and(json_encode($listed))->not->toContain($token);

    $updated = mcpCall($workspace, $key, 'update_monitor', ['monitor' => $created['data']['monitor']['id'], 'cadence' => 180]);
    expect($updated['data']['monitor']['settings']['cadenceSeconds'] ?? null)->toBe(180)
        ->and(json_encode($updated))->not->toContain($token);
});
