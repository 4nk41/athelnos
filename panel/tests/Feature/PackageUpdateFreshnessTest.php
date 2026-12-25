<?php

use App\Jobs\CheckMachineUpdates;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Machines\PackageUpdates;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

function packageFreshnessWorkspace(): Workspace
{
    return Workspace::factory()->create();
}

/** @param  array<string, mixed>  $attributes */
function packageFreshnessMachine(Workspace $workspace, array $attributes = []): Machine
{
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-'.Str::lower(Str::random(5))]);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'connected_at' => now()->subDay(),
        'daemon_version' => 'v0.1.1-pre.26',
        ...$attributes,
    ])->save();

    return $machine;
}

/** @param  array<string, mixed>  $result */
function packageFreshnessCheck(Machine $machine, array $result, CarbonImmutable $at): DaemonJob
{
    $base = ['manager' => 'apt', 'security' => [], 'reboot_required' => false, 'applied' => false, 'held' => []];
    if (! array_key_exists('packages', $result) && ! array_key_exists('upgradable', $result)) {
        $base['packages'] = [];
    }
    $job = DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'kind' => 'package_updates',
        'state' => 'succeeded',
        'log' => [],
        'command' => ['job' => ['type' => 'package_updates', 'apply' => false, 'security_only' => false]],
        'result' => [...$base, ...$result],
        'finished_at' => $at,
    ]);
    PackageUpdates::ingest($job);

    return $job;
}

/** @return array<string, mixed> */
function packageFreshnessSnapshot(Workspace $workspace, Machine $machine): array
{
    return test()->actingAs($workspace->owner)
        ->getJson($workspace->url()."/machines/{$machine->id}/updates")
        ->assertOk()
        ->json();
}

test('freshness reports current, age, overdue and never through the machine snapshot', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00', 'UTC'));
    $workspace = packageFreshnessWorkspace();
    $machine = packageFreshnessMachine($workspace);

    $never = packageFreshnessSnapshot($workspace, $machine);
    expect($never['freshness'])->toBe(['state' => 'never', 'reason' => 'never_checked', 'ageSeconds' => null, 'estimated' => false])
        ->and($never['refresh'])->toBe(['state' => 'idle', 'reason' => null, 'jobId' => null])
        ->and($never['checkedAt'])->toBeNull();

    packageFreshnessCheck($machine, [
        'packages' => [['name' => 'openssl', 'installed' => '3.0.13-3.4', 'candidate' => '3.0.13-3.5', 'security' => true, 'arch' => 'amd64']],
        'reboot_required' => true,
    ], now()->subHour());

    $current = packageFreshnessSnapshot($workspace, $machine->fresh());
    expect($current['freshness'])->toBe(['state' => 'current', 'reason' => 'checked_recently', 'ageSeconds' => 3600, 'estimated' => false])
        ->and($current['refresh'])->toBe(['state' => 'idle', 'reason' => null, 'jobId' => null])
        ->and($current['checkedAt'])->toBe(now()->subHour()->toIso8601String())
        ->and($current['rebootRequired'])->toBeTrue();

    $this->travelTo(now()->addHours(21));
    $machine->forceFill(['last_seen_at' => now()])->save();

    $overdue = packageFreshnessSnapshot($workspace, $machine->fresh());
    expect($overdue['freshness'])->toBe(['state' => 'stale', 'reason' => 'overdue', 'ageSeconds' => 3600 + 21 * 3600, 'estimated' => false]);
});

test('offline and incomplete legacy results are not labelled current', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00', 'UTC'));
    $workspace = packageFreshnessWorkspace();

    $offline = packageFreshnessMachine($workspace);
    packageFreshnessCheck($offline, ['packages' => [['name' => 'curl', 'installed' => '1', 'candidate' => '2', 'security' => false, 'arch' => null]]], now()->subMinutes(5));
    $offline->forceFill(['last_seen_at' => now()->subMinutes(5)])->save();
    expect(packageFreshnessSnapshot($workspace, $offline->fresh())['freshness'])
        ->toMatchArray(['state' => 'stale', 'reason' => 'offline', 'ageSeconds' => 300]);

    $legacy = packageFreshnessMachine($workspace);
    $line = 'openssl/noble-updates 3.0.13-0ubuntu3.5 amd64 [upgradable from: 3.0.13-0ubuntu3.4]';
    packageFreshnessCheck($legacy, ['upgradable' => [$line], 'security' => [$line]], now()->subMinutes(2));
    $snapshot = packageFreshnessSnapshot($workspace, $legacy->fresh());
    expect($snapshot['complete'])->toBeFalse()
        ->and($snapshot['checkedAt'])->toBe(now()->subMinutes(2)->toIso8601String())
        ->and($snapshot['freshness'])->toBe(['state' => 'unknown', 'reason' => 'incomplete_result', 'ageSeconds' => 120, 'estimated' => false]);

    $partial = packageFreshnessMachine($workspace);
    packageFreshnessCheck($partial, ['upgradable' => [], 'security' => []], now()->subMinute());
    expect(packageFreshnessSnapshot($workspace, $partial->fresh())['freshness']['state'])->toBe('unknown')
        ->and(packageFreshnessSnapshot($workspace, $partial->fresh())['freshness']['reason'])->toBe('incomplete_result');
});

test('a refresh shows pending and then a safe failed reason without leaking the job error', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00', 'UTC'));
    $workspace = packageFreshnessWorkspace();
    $machine = packageFreshnessMachine($workspace);
    packageFreshnessCheck($machine, ['packages' => [['name' => 'curl', 'installed' => '1', 'candidate' => '2', 'security' => false, 'arch' => null]]], now()->subMinutes(5));

    $job = DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'kind' => 'package_updates',
        'state' => 'queued',
        'log' => [],
        'command' => ['job' => ['type' => 'package_updates', 'apply' => false, 'security_only' => false]],
    ]);

    expect(packageFreshnessSnapshot($workspace, $machine->fresh())['refresh'])
        ->toBe(['state' => 'queued', 'reason' => null, 'jobId' => $job->id]);

    $job->forceFill(['state' => 'running', 'updated_at' => now()])->save();
    expect(packageFreshnessSnapshot($workspace, $machine->fresh())['refresh'])
        ->toBe(['state' => 'running', 'reason' => null, 'jobId' => $job->id]);

    $job->forceFill([
        'state' => 'failed',
        'finished_at' => now()->addMinute(),
        'error' => ['message' => 'apt failed with token super-secret-value', 'phase' => 'run'],
    ])->save();

    $snapshot = packageFreshnessSnapshot($workspace, $machine->fresh());
    expect($snapshot['refresh'])->toBe(['state' => 'failed', 'reason' => 'failed', 'jobId' => $job->id])
        ->and($snapshot['freshness'])->toBe(['state' => 'stale', 'reason' => 'refresh_failed', 'ageSeconds' => 300, 'estimated' => false])
        ->and(json_encode($snapshot))->not->toContain('super-secret-value');

    $job->forceFill(['state' => 'cancelled', 'finished_at' => now()->addMinutes(2)])->save();
    $cancelled = packageFreshnessSnapshot($workspace, $machine->fresh());
    expect($cancelled['refresh'])->toBe(['state' => 'failed', 'reason' => 'cancelled', 'jobId' => $job->id])
        ->and($cancelled['freshness']['reason'])->toBe('refresh_cancelled');
});

test('a pending retry keeps the last failed refresh stale until it succeeds', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00', 'UTC'));
    $workspace = packageFreshnessWorkspace();
    $machine = packageFreshnessMachine($workspace);
    packageFreshnessCheck($machine, ['packages' => []], now()->subMinutes(5));

    DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'kind' => 'package_updates',
        'state' => 'failed',
        'log' => [],
        'command' => ['job' => ['type' => 'package_updates', 'apply' => false, 'security_only' => false]],
        'error' => ['message' => 'apt failed'],
        'finished_at' => now()->subMinutes(2),
    ]);
    expect(packageFreshnessSnapshot($workspace, $machine->fresh())['freshness'])
        ->toBe(['state' => 'stale', 'reason' => 'refresh_failed', 'ageSeconds' => 300, 'estimated' => false]);

    $retry = DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'kind' => 'package_updates',
        'state' => 'queued',
        'log' => [],
        'command' => ['job' => ['type' => 'package_updates', 'apply' => false, 'security_only' => false]],
    ]);

    $queued = packageFreshnessSnapshot($workspace, $machine->fresh());
    expect($queued['refresh'])->toBe(['state' => 'queued', 'reason' => null, 'jobId' => $retry->id])
        ->and($queued['freshness'])->toBe(['state' => 'stale', 'reason' => 'refresh_failed', 'ageSeconds' => 300, 'estimated' => false]);

    $retry->forceFill(['state' => 'running', 'updated_at' => now()])->save();
    $running = packageFreshnessSnapshot($workspace, $machine->fresh());
    expect($running['refresh'])->toBe(['state' => 'running', 'reason' => null, 'jobId' => $retry->id])
        ->and($running['freshness'])->toBe(['state' => 'stale', 'reason' => 'refresh_failed', 'ageSeconds' => 300, 'estimated' => false]);

    $this->travelTo(now()->addMinute());
    $retry->forceFill([
        'state' => 'succeeded',
        'result' => ['manager' => 'apt', 'packages' => [], 'security' => [], 'reboot_required' => false, 'applied' => false, 'held' => []],
        'finished_at' => now(),
    ])->save();
    PackageUpdates::ingest($retry);

    $recovered = packageFreshnessSnapshot($workspace, $machine->fresh());
    expect($recovered['freshness'])->toBe(['state' => 'current', 'reason' => 'checked_recently', 'ageSeconds' => 0, 'estimated' => false])
        ->and($recovered['refresh'])->toBe(['state' => 'idle', 'reason' => null, 'jobId' => null])
        ->and($recovered['checkedAt'])->toBe(now()->toIso8601String());
});

test('expired pending refreshes count as failures but active ones do not', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00', 'UTC'));
    $workspace = packageFreshnessWorkspace();

    $expiredMachine = packageFreshnessMachine($workspace);
    packageFreshnessCheck($expiredMachine, ['packages' => []], now()->subMinutes(20));
    DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $expiredMachine->id,
        'kind' => 'package_updates',
        'state' => 'queued',
        'log' => [],
        'command' => ['job' => ['type' => 'package_updates', 'apply' => false, 'security_only' => false]],
        'created_at' => now()->subMinutes(15),
        'updated_at' => now()->subMinutes(15),
    ]);
    $expired = packageFreshnessSnapshot($workspace, $expiredMachine->fresh());
    expect($expired['refresh'])->toMatchArray(['state' => 'failed', 'reason' => 'stale'])
        ->and($expired['freshness'])->toBe(['state' => 'stale', 'reason' => 'refresh_failed', 'ageSeconds' => 1200, 'estimated' => false]);

    $activeMachine = packageFreshnessMachine($workspace);
    packageFreshnessCheck($activeMachine, ['packages' => []], now()->subMinutes(5));
    $active = DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $activeMachine->id,
        'kind' => 'package_updates',
        'state' => 'queued',
        'log' => [],
        'command' => ['job' => ['type' => 'package_updates', 'apply' => false, 'security_only' => false]],
    ]);
    $current = packageFreshnessSnapshot($workspace, $activeMachine->fresh());
    expect($current['refresh'])->toBe(['state' => 'queued', 'reason' => null, 'jobId' => $active->id])
        ->and($current['freshness'])->toBe(['state' => 'current', 'reason' => 'checked_recently', 'ageSeconds' => 300, 'estimated' => false]);
});

test('never and incomplete snapshots stay conservative while a refresh is pending', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00', 'UTC'));
    $workspace = packageFreshnessWorkspace();

    $never = packageFreshnessMachine($workspace);
    $neverJob = DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $never->id,
        'kind' => 'package_updates',
        'state' => 'queued',
        'log' => [],
        'command' => ['job' => ['type' => 'package_updates', 'apply' => false, 'security_only' => false]],
    ]);
    $neverSnapshot = packageFreshnessSnapshot($workspace, $never->fresh());
    expect($neverSnapshot['freshness'])->toBe(['state' => 'never', 'reason' => 'never_checked', 'ageSeconds' => null, 'estimated' => false])
        ->and($neverSnapshot['refresh'])->toBe(['state' => 'queued', 'reason' => null, 'jobId' => $neverJob->id]);

    $incomplete = packageFreshnessMachine($workspace);
    $line = 'openssl/noble-updates 3.0.13-0ubuntu3.5 amd64 [upgradable from: 3.0.13-0ubuntu3.4]';
    packageFreshnessCheck($incomplete, ['upgradable' => [$line], 'security' => [$line]], now()->subMinutes(2));
    $pending = DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $incomplete->id,
        'kind' => 'package_updates',
        'state' => 'queued',
        'log' => [],
        'command' => ['job' => ['type' => 'package_updates', 'apply' => false, 'security_only' => false]],
    ]);
    $snapshot = packageFreshnessSnapshot($workspace, $incomplete->fresh());
    expect($snapshot['freshness'])->toBe(['state' => 'unknown', 'reason' => 'incomplete_result', 'ageSeconds' => 120, 'estimated' => false])
        ->and($snapshot['refresh'])->toBe(['state' => 'queued', 'reason' => null, 'jobId' => $pending->id]);
});

test('a completed install persists invalidation even with no follow-up and keeps historical fields as an estimate', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00', 'UTC'));
    Queue::fake();
    $workspace = packageFreshnessWorkspace();
    $machine = packageFreshnessMachine($workspace);
    packageFreshnessCheck($machine, [
        'packages' => [
            ['name' => 'openssl', 'installed' => '3.0.13-3.4', 'candidate' => '3.0.13-3.5', 'security' => true, 'arch' => 'amd64'],
            ['name' => 'curl', 'installed' => '8.5.0-10.5', 'candidate' => '8.5.0-10.6', 'security' => false, 'arch' => 'amd64'],
        ],
        'reboot_required' => false,
    ], now()->subHour());

    $install = DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'kind' => 'package_install',
        'state' => 'succeeded',
        'log' => [],
        'command' => ['job' => ['type' => 'package_install', 'packages' => ['curl']]],
        'result' => ['manager' => 'apt', 'applied' => true, 'reboot_required' => true, 'packages' => [], 'held' => []],
        'finished_at' => now()->subMinutes(30),
    ]);
    PackageUpdates::ingest($install, followUp: false);
    Queue::assertNothingPushed();

    $snapshot = packageFreshnessSnapshot($workspace, $machine->fresh());
    expect($snapshot['freshness'])->toBe(['state' => 'stale', 'reason' => 'install_completed', 'ageSeconds' => 3600, 'estimated' => true])
        ->and($snapshot['refresh'])->toBe(['state' => 'idle', 'reason' => null, 'jobId' => null])
        ->and($snapshot['checkedAt'])->toBe(now()->subHour()->toIso8601String())
        ->and($snapshot['packages'])->toHaveCount(1)
        ->and($snapshot['packages'][0]['name'])->toBe('openssl')
        ->and($snapshot['rebootRequired'])->toBeTrue();

    $legacyApply = DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'kind' => 'package_updates',
        'state' => 'succeeded',
        'log' => [],
        'command' => ['job' => ['type' => 'package_updates', 'apply' => true, 'security_only' => false]],
        'result' => ['manager' => 'apt', 'reboot_required' => false, 'packages' => [], 'held' => []],
        'finished_at' => now()->subMinutes(10),
    ]);
    PackageUpdates::ingest($legacyApply, followUp: false);
    expect($machine->fresh()->updates_invalidated_at)->not->toBeNull();

    Queue::fake();
    $withFollowUp = DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'kind' => 'package_install',
        'state' => 'succeeded',
        'log' => [],
        'command' => ['job' => ['type' => 'package_install', 'packages' => ['openssl']]],
        'result' => ['manager' => 'apt', 'applied' => true, 'reboot_required' => true, 'packages' => [], 'held' => []],
        'finished_at' => now()->subMinutes(5),
    ]);
    PackageUpdates::ingest($withFollowUp);
    Queue::assertPushed(CheckMachineUpdates::class, 1);
});

test('a newer valid empty check supersedes invalidation and older results cannot undo it', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00', 'UTC'));
    Queue::fake();
    $workspace = packageFreshnessWorkspace();
    $machine = packageFreshnessMachine($workspace);
    packageFreshnessCheck($machine, [
        'packages' => [['name' => 'curl', 'installed' => '8.5.0-10.5', 'candidate' => '8.5.0-10.6', 'security' => false, 'arch' => 'amd64']],
    ], now()->subHours(2));

    $install = DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'kind' => 'package_install',
        'state' => 'succeeded',
        'log' => [],
        'command' => ['job' => ['type' => 'package_install', 'packages' => ['curl']]],
        'result' => ['manager' => 'apt', 'applied' => true, 'reboot_required' => false, 'packages' => [], 'held' => []],
        'finished_at' => now()->subMinutes(30),
    ]);
    PackageUpdates::ingest($install, followUp: false);
    expect($machine->fresh()->updates_invalidated_at)->not->toBeNull();

    packageFreshnessCheck($machine, ['packages' => []], now()->subMinutes(10));
    $fresh = packageFreshnessSnapshot($workspace, $machine->fresh());
    expect($fresh['freshness'])->toBe(['state' => 'current', 'reason' => 'checked_recently', 'ageSeconds' => 600, 'estimated' => false])
        ->and($fresh['checkedAt'])->toBe(now()->subMinutes(10)->toIso8601String())
        ->and($fresh['packages'])->toBe([])
        ->and($fresh['complete'])->toBeTrue()
        ->and($machine->fresh()->updates_invalidated_at)->toBeNull();

    packageFreshnessCheck($machine, [
        'packages' => [['name' => 'old-package', 'installed' => '1', 'candidate' => '2', 'security' => false, 'arch' => null]],
    ], now()->subMinutes(20));
    DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'kind' => 'package_updates',
        'state' => 'failed',
        'log' => [],
        'command' => ['job' => ['type' => 'package_updates', 'apply' => false, 'security_only' => false]],
        'error' => ['message' => 'old failure'],
        'finished_at' => now()->subMinutes(15),
    ]);
    $oldInstall = DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'kind' => 'package_install',
        'state' => 'succeeded',
        'log' => [],
        'command' => ['job' => ['type' => 'package_install', 'packages' => ['openssl']]],
        'result' => ['manager' => 'apt', 'applied' => true, 'reboot_required' => true, 'packages' => [], 'held' => []],
        'finished_at' => now()->subMinutes(25),
    ]);
    PackageUpdates::ingest($oldInstall, followUp: false);

    $afterOld = packageFreshnessSnapshot($workspace, $machine->fresh());
    expect($afterOld['freshness'])->toBe(['state' => 'current', 'reason' => 'checked_recently', 'ageSeconds' => 600, 'estimated' => false])
        ->and($afterOld['refresh'])->toBe(['state' => 'idle', 'reason' => null, 'jobId' => null])
        ->and($afterOld['checkedAt'])->toBe(now()->subMinutes(10)->toIso8601String())
        ->and($afterOld['packages'])->toBe([])
        ->and($machine->fresh()->updates_invalidated_at)->toBeNull();
});

test('an invalid result does not replace a snapshot or masquerade as current', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00', 'UTC'));
    $workspace = packageFreshnessWorkspace();
    $machine = packageFreshnessMachine($workspace);
    packageFreshnessCheck($machine, [
        'packages' => [['name' => 'openssl', 'installed' => '3.0.13-3.4', 'candidate' => '3.0.13-3.5', 'security' => true, 'arch' => 'amd64']],
    ], now()->subHour());

    $invalid = DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $machine->id,
        'kind' => 'package_updates',
        'state' => 'succeeded',
        'log' => [],
        'command' => ['job' => ['type' => 'package_updates', 'apply' => false, 'security_only' => false]],
        'result' => ['manager' => 'apt', 'applied' => false],
        'finished_at' => now()->subMinutes(5),
    ]);
    PackageUpdates::ingest($invalid);

    $snapshot = packageFreshnessSnapshot($workspace, $machine->fresh());
    expect($snapshot['checkedAt'])->toBe(now()->subHour()->toIso8601String())
        ->and($snapshot['packages'])->toHaveCount(1)
        ->and($snapshot['freshness'])->toBe(['state' => 'stale', 'reason' => 'refresh_invalid', 'ageSeconds' => 3600, 'estimated' => false])
        ->and($snapshot['refresh'])->toBe(['state' => 'failed', 'reason' => 'invalid_result', 'jobId' => $invalid->id]);

    $never = packageFreshnessMachine($workspace);
    DaemonJob::query()->create([
        'id' => (string) Str::uuid(),
        'machine_id' => $never->id,
        'kind' => 'package_updates',
        'state' => 'succeeded',
        'log' => [],
        'command' => ['job' => ['type' => 'package_updates', 'apply' => false, 'security_only' => false]],
        'result' => [],
        'finished_at' => now()->subMinute(),
    ]);
    PackageUpdates::ingest(DaemonJob::query()->where('machine_id', $never->id)->sole());
    $neverSnapshot = packageFreshnessSnapshot($workspace, $never->fresh());
    expect($neverSnapshot['freshness']['state'])->toBe('never')
        ->and($neverSnapshot['freshness']['reason'])->toBe('never_checked')
        ->and($neverSnapshot['refresh']['state'])->toBe('failed')
        ->and($neverSnapshot['refresh']['reason'])->toBe('invalid_result')
        ->and($neverSnapshot['packages'])->toBe([])
        ->and($neverSnapshot['complete'])->toBeTrue();
});
