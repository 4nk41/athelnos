<?php

use App\Enums\Plan;
use App\Models\Machine;
use App\Models\Workspace;
use App\Notifications\MonitorAlert;
use App\Support\Health\MachineWatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

beforeEach(function () {
    Notification::fake();
});

function alertThresholdWorkspace(array $attributes = []): Workspace
{
    return Workspace::factory()->onPlan(Plan::Pro)->create($attributes);
}

function alertThresholdMachine(Workspace $workspace, array $attributes = []): Machine
{
    $seen = $attributes['last_seen_at'] ?? now();
    $machine = Machine::factory()->for($workspace)->create([
        'name' => 'web-1',
        'environment' => 'production',
        ...$attributes,
    ]);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => $seen,
    ])->save();

    return $machine->fresh();
}

function alertThresholdDisk(string $mount, int $percent, int $totalGb = 100): array
{
    $total = $totalGb << 30;

    return ['mount' => $mount, 'used' => (int) floor($total * $percent / 100), 'total' => $total];
}

test('per-host and per-mount disk thresholds alarm and clear with hysteresis', function () {
    $workspace = alertThresholdWorkspace(['alert_thresholds' => [
        'disk_critical' => 81, 'disk_clear' => 71,
        'hosts' => ['web-1' => [
            'disk_critical' => 91, 'disk_clear' => 86,
            'mounts' => ['/data' => ['disk_critical' => 80, 'disk_clear' => 70]],
        ]],
    ]]);
    $facts = ['disks' => [
        ['mount' => '/', 'device' => '/dev/sda1', 'fs_type' => 'ext4', 'total_bytes' => 100 << 30],
        ['mount' => '/data', 'device' => '/dev/sdb1', 'fs_type' => 'ext4', 'total_bytes' => 100 << 30],
    ]];
    $machine = alertThresholdMachine($workspace, [
        'facts' => $facts,
        'disks' => [alertThresholdDisk('/', 85), alertThresholdDisk('/data', 85)],
    ]);
    $watch = fn () => app(MachineWatcher::class)->check($machine->fresh());

    expect($watch())->toBe(1);
    Notification::assertSentToTimes($workspace->owner, MonitorAlert::class, 1);
    Notification::assertSentTo($workspace->owner, MonitorAlert::class,
        fn (MonitorAlert $mail) => str_contains($mail->subject, '/data') && str_contains($mail->subject, '85%'));
    $state = $machine->fresh()->alert_state;
    expect($state['mounts']['/data']['disk'] ?? null)->not->toBeNull()
        ->and($state['mounts']['/']['disk'] ?? null)->toBeNull();

    // Still above clear, so it stays active without a second alert.
    $machine->forceFill(['disks' => [alertThresholdDisk('/', 85), alertThresholdDisk('/data', 72)]])->save();
    expect($watch())->toBe(0)
        ->and($machine->fresh()->alert_state['mounts']['/data']['disk'] ?? null)->not->toBeNull();

    $machine->forceFill(['disks' => [alertThresholdDisk('/', 85), alertThresholdDisk('/data', 69)]])->save();
    expect($watch())->toBe(1);
    Notification::assertSentTo($workspace->owner, MonitorAlert::class,
        fn (MonitorAlert $mail) => str_contains($mail->subject, 'back to normal') && str_contains(implode(' ', $mail->lines), '69%'));
    expect($machine->fresh()->alert_state['mounts']['/data']['disk'] ?? null)->toBeNull();

    // Both mounts now cross their own host/mount thresholds again.
    $machine->forceFill(['disks' => [alertThresholdDisk('/', 92), alertThresholdDisk('/data', 82)]])->save();
    expect($watch())->toBe(2);
    Notification::assertSentToTimes($workspace->owner, MonitorAlert::class, 4);
});

test('memory thresholds debounce for ten minutes and clear only below the clear line', function () {
    $this->freezeTime();
    $workspace = alertThresholdWorkspace(['alert_thresholds' => ['memory_critical' => 70, 'memory_clear' => 60]]);
    $machine = alertThresholdMachine($workspace, [
        'facts' => ['memory_bytes' => 1000 * 1048576],
        'memory_used_mb' => 750,
    ]);
    $watch = function () use ($machine) {
        $machine->forceFill(['last_seen_at' => now()])->save();

        return app(MachineWatcher::class)->check($machine->fresh());
    };

    expect($watch())->toBe(0)
        ->and($machine->fresh()->alert_state['memory_high'] ?? null)->not->toBeNull()
        ->and($machine->fresh()->alert_state['memory'] ?? null)->toBeNull();

    $this->travel(5)->minutes();
    expect($watch())->toBe(0);
    $this->travel(6)->minutes();
    expect($watch())->toBe(1);
    Notification::assertSentTo($workspace->owner, MonitorAlert::class,
        fn (MonitorAlert $mail) => $mail->subject === 'web-1 is using 75% of its memory');

    $machine->forceFill(['memory_used_mb' => 650])->save();
    expect($watch())->toBe(0)
        ->and($machine->fresh()->alert_state['memory'] ?? null)->not->toBeNull();

    $machine->forceFill(['memory_used_mb' => 590])->save();
    expect($watch())->toBe(1);
    Notification::assertSentTo($workspace->owner, MonitorAlert::class,
        fn (MonitorAlert $mail) => $mail->subject === 'web-1’s memory is back to normal'
            && str_contains(implode(' ', $mail->lines), '59%'));
    expect($machine->fresh()->alert_state['memory'] ?? null)->toBeNull();
});

test('inode and I/O thresholds are opt-in per mount and clear with hysteresis', function () {
    $workspace = alertThresholdWorkspace(['alert_thresholds' => [
        'mounts' => ['/data' => [
            'inode_critical' => 80, 'inode_clear' => 70,
            'io_critical' => 50, 'io_clear' => 20,
        ]],
    ]]);
    $at = now()->getTimestamp();
    $machine = alertThresholdMachine($workspace, ['filesystem_metrics' => [
        ['mount' => '/data', 'inode_percent' => 85, 'io_mbps' => 55.0, 'at' => $at],
        ['mount' => '/root', 'inode_percent' => 99, 'io_mbps' => 999.0, 'at' => $at],
    ]]);
    $watch = fn () => app(MachineWatcher::class)->check($machine->fresh());

    expect($watch())->toBe(2);
    Notification::assertSentToTimes($workspace->owner, MonitorAlert::class, 2);
    Notification::assertSentTo($workspace->owner, MonitorAlert::class,
        fn (MonitorAlert $mail) => str_contains($mail->subject, '/data') && str_contains($mail->subject, 'inodes'));
    Notification::assertSentTo($workspace->owner, MonitorAlert::class,
        fn (MonitorAlert $mail) => str_contains($mail->subject, '/data') && str_contains($mail->subject, 'disk I/O'));
    $state = $machine->fresh()->alert_state;
    expect($state['mounts']['/data']['inode'] ?? null)->not->toBeNull()
        ->and($state['mounts']['/data']['io'] ?? null)->not->toBeNull()
        ->and($state['mounts']['/root'] ?? null)->toBeNull();

    expect($watch())->toBe(0);

    $machine->forceFill(['filesystem_metrics' => [
        ['mount' => '/data', 'inode_percent' => 75, 'io_mbps' => 30.0, 'at' => $at],
    ]])->save();
    expect($watch())->toBe(0)
        ->and($machine->fresh()->alert_state['mounts']['/data']['inode'] ?? null)->not->toBeNull()
        ->and($machine->fresh()->alert_state['mounts']['/data']['io'] ?? null)->not->toBeNull();

    $machine->forceFill(['filesystem_metrics' => [
        ['mount' => '/data', 'inode_percent' => 65, 'io_mbps' => 15.0, 'at' => $at],
    ]])->save();
    expect($watch())->toBe(2);
    Notification::assertSentTo($workspace->owner, MonitorAlert::class,
        fn (MonitorAlert $mail) => $mail->subject === 'web-1’s inodes are back to normal');
    Notification::assertSentTo($workspace->owner, MonitorAlert::class,
        fn (MonitorAlert $mail) => $mail->subject === 'web-1’s disk I/O is back to normal');
    expect($machine->fresh()->alert_state['mounts']['/data']['inode'] ?? null)->toBeNull()
        ->and($machine->fresh()->alert_state['mounts']['/data']['io'] ?? null)->toBeNull();

    $machine->forceFill(['filesystem_metrics' => [
        ['mount' => '/data', 'inode_percent' => 82, 'io_mbps' => 52.0, 'at' => $at],
    ]])->save();
    expect($watch())->toBe(2);

    $other = alertThresholdWorkspace();
    $otherMachine = alertThresholdMachine($other, ['name' => 'other-1', 'filesystem_metrics' => [
        ['mount' => '/data', 'inode_percent' => 99, 'io_mbps' => 999.0, 'at' => $at],
    ]]);
    expect(app(MachineWatcher::class)->check($otherMachine))->toBe(0);
    Notification::assertSentToTimes($other->owner, MonitorAlert::class, 0);
});

test('late and degraded telemetry alerts fire once and clear when readings recover', function () {
    $this->freezeTime();
    $workspace = alertThresholdWorkspace(['alert_thresholds' => [
        'telemetry_late_seconds' => 120,
        'telemetry_degraded_seconds' => 300,
    ]]);
    $machine = alertThresholdMachine($workspace, [
        'last_seen_at' => now()->subSeconds(180),
        'telemetry_ts' => now()->subSeconds(180)->getTimestamp(),
        'cpu_percent' => 10,
        'memory_used_mb' => 500,
    ]);
    $watch = fn () => app(MachineWatcher::class)->check($machine->fresh());

    expect($watch())->toBe(1);
    Notification::assertSentTo($workspace->owner, MonitorAlert::class,
        fn (MonitorAlert $mail) => $mail->subject === 'web-1’s telemetry is late');
    expect($machine->fresh()->alert_state['telemetry_late'] ?? null)->not->toBeNull();
    expect($watch())->toBe(0);

    $machine->forceFill(['last_seen_at' => now(), 'telemetry_ts' => now()->getTimestamp()])->save();
    expect($watch())->toBe(1);
    Notification::assertSentTo($workspace->owner, MonitorAlert::class,
        fn (MonitorAlert $mail) => $mail->subject === 'web-1’s telemetry is arriving again');
    expect($machine->fresh()->alert_state['telemetry_late'] ?? null)->toBeNull();

    $machine->forceFill(['cpu_percent' => null])->save();
    expect($watch())->toBe(1);
    Notification::assertSentTo($workspace->owner, MonitorAlert::class,
        fn (MonitorAlert $mail) => $mail->subject === 'web-1’s telemetry is degraded');
    expect($machine->fresh()->alert_state['telemetry_degraded'] ?? null)->not->toBeNull();

    $machine->forceFill(['cpu_percent' => 12])->save();
    expect($watch())->toBe(1);
    Notification::assertSentTo($workspace->owner, MonitorAlert::class,
        fn (MonitorAlert $mail) => $mail->subject === 'web-1’s telemetry is complete again');
    expect($machine->fresh()->alert_state['telemetry_degraded'] ?? null)->toBeNull();

    $machine->forceFill(['telemetry_ts' => now()->subSeconds(400)->getTimestamp()])->save();
    expect($watch())->toBe(1);
    Notification::assertSentToTimes($workspace->owner, MonitorAlert::class, 5);

    $machine->forceFill(['telemetry_ts' => now()->getTimestamp()])->save();
    expect($watch())->toBe(1);
    Notification::assertSentToTimes($workspace->owner, MonitorAlert::class, 6);

    $development = alertThresholdMachine($workspace, [
        'name' => 'dev-box',
        'environment' => 'development',
        'last_seen_at' => now()->subSeconds(180),
        'telemetry_ts' => now()->subSeconds(180)->getTimestamp(),
    ]);
    expect(app(MachineWatcher::class)->check($development))->toBe(0);
    Notification::assertSentToTimes($workspace->owner, MonitorAlert::class, 6);
});

test('gateway telemetry stores per-mount inode percentage and I/O rate', function () {
    $this->travelTo(Carbon::parse('2026-12-25 12:00:00', 'UTC'));
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    $workspace = alertThresholdWorkspace();
    $machine = alertThresholdMachine($workspace);
    $disk = fn (int $inodeUsed, int $inodeFree, int $read, int $write) => [
        'mount' => '/data', 'used_bytes' => 10 << 30, 'free_bytes' => 90 << 30,
        'inodes_used' => $inodeUsed, 'inodes_free' => $inodeFree,
        'read_bytes' => $read, 'write_bytes' => $write,
    ];
    $ingest = fn (int $ts, array $diskSample) => $this->withHeaders(['X-Gateway-Secret' => 'test-gateway-secret'])
        ->postJson('/api/gateway/machines/'.$machine->uid.'/ingest', ['envelopes' => [[
            'v' => 1, 'kind' => 'telemetry', 'payload' => ['samples' => [[
                'ts' => $ts, 'cpu_percent' => 20, 'mem_used' => 500 << 20, 'disks' => [$diskSample],
            ]]],
        ]]]);

    $ingest(now()->subSeconds(60)->getTimestamp(), $disk(900, 100, 0, 0))->assertOk();
    $first = $machine->fresh()->filesystem_metrics;
    expect($first)->toHaveCount(1)
        ->and($first[0]['mount'])->toBe('/data')
        ->and($first[0]['inode_percent'])->toBe(90)
        ->and($first[0]['io_mbps'])->toBeNull();

    $ingest(now()->getTimestamp(), $disk(950, 50, 30 * 1048576, 30 * 1048576))->assertOk();
    $second = $machine->fresh()->filesystem_metrics;
    expect($second[0]['inode_percent'])->toBe(95)
        ->and((float) $second[0]['io_mbps'])->toBe(1.0)
        ->and($second[0]['at'])->toBe(now()->getTimestamp());
});
