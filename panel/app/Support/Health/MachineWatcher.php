<?php

namespace App\Support\Health;

use App\Enums\MachineEnvironment;
use App\Models\Activity;
use App\Models\Machine;
use App\Support\Alerts\AlertPolicy;
use App\Support\Integrations\Incidents\IncidentRouter;
use App\Support\Machines\MountHealth;
use App\Support\Monitors\MonitorAlerts;
use Throwable;

class MachineWatcher
{
    public const OFFLINE_ALERT_SECONDS = 300;

    public const DISK_ALERT = 90;

    public const DISK_CLEAR = 85;

    public const MEMORY_ALERT = WorkspaceHealth::MEMORY_WARN;

    public const MEMORY_ALERT_MINUTES = 10;

    public const MEMORY_CLEAR = 85;

    public function __construct(
        private readonly MonitorAlerts $alerts,
        private readonly ServiceWatcher $services,
    ) {}

    public function run(): int
    {
        $sent = 0;

        Machine::query()
            ->with('workspace')
            ->whereNotNull('uid')
            ->whereNotNull('last_seen_at')
            ->chunkById(200, function ($machines) use (&$sent): void {
                foreach ($machines as $machine) {
                    // One machine's check failing (a report it sent in a shape nothing expects,
                    // say) must never stop the machines after it, in other workspaces too.
                    try {
                        if ($machine->workspace->isActive()) {
                            $sent += $this->check($machine);
                        }
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });

        return $sent;
    }

    public function check(Machine $machine): int
    {
        $state = $machine->alert_state ?? [];
        $before = $state;
        $sent = 0;
        $workspace = $machine->workspace;
        $policy = app(AlertPolicy::class);
        $url = $workspace->url('/machines/'.$machine->id);
        $quiet = $machine->last_seen_at->lt(now()->subSeconds(self::OFFLINE_ALERT_SECONDS));
        $online = $machine->isOnline();

        $watchOffline = $machine->environment !== MachineEnvironment::Development;
        $maintenance = $machine->inMaintenance();

        if ($quiet && $watchOffline && ! isset($state['offline']) && $machine->last_seen_at->lt(now()->subDay())) {
            $state['offline'] = $machine->last_seen_at->getTimestamp();
        } elseif ($quiet && $watchOffline && ! isset($state['offline']) && ! $maintenance) {
            $state['offline'] = $machine->last_seen_at->getTimestamp();
            Activity::system($machine->workspace_id, 'machine.offline', $machine->name, $machine);
            $this->alerts->notify($machine->workspace, 'machine.offline', "{$machine->name} stopped reporting", [
                "Nothing from it since {$machine->last_seen_at->diffForHumans()}.",
                'It may be down or unreachable, or the AthelnOS daemon stopped. Check it in your provider’s console; if it’s running, restart the daemon with “systemctl restart athelnosd”.',
            ], $url, true, 'Open the machine', ['machine' => ['id' => $machine->id, 'name' => $machine->name]]);
            app(IncidentRouter::class)->machineOffline($machine);
            $sent++;
        } elseif ($online && isset($state['offline'])) {
            $seconds = now()->getTimestamp() - $state['offline'];
            unset($state['offline']);
            Activity::system($machine->workspace_id, 'machine.online', $machine->name, $machine, ['seconds' => $seconds]);
            app(IncidentRouter::class)->machineOnline($machine, $seconds);
            $subject = "{$machine->name} is reporting again";
            $lines = ['Back after '.MonitorAlerts::duration($seconds).' without a report.'];
            $about = ['machine' => ['id' => $machine->id, 'name' => $machine->name]];
            $maintenance
                ? $this->alerts->resolvedQuietly($machine->workspace, 'machine.online', $subject, $lines, $url, 'Open the machine', $about)
                : $this->alerts->notify($machine->workspace, 'machine.online', $subject, $lines, $url, false, 'Open the machine', $about);
            $sent += $maintenance ? 0 : 1;
        }

        $sent += $this->disk($machine, $state, $online, $maintenance, $url, $policy);
        $sent += $this->memory($machine, $state, $online && ! $maintenance, $url, $policy);
        $sent += $this->signals($machine, $state, $url, $policy, $maintenance);
        $sent += $this->mounts($machine, $state, $online && ! $maintenance, $url);

        if ($online) {
            $services = $state['services'] ?? [];
            // What it reported about its services is the machine's own to write; its offline,
            // disk and memory alerts above are still kept if reading that fails.
            try {
                $sent += $this->services->check($machine, $services, $maintenance);
                $state['services'] = $services;
            } catch (Throwable $e) {
                report($e);
            }
        }

        if ($state !== $before) {
            $machine->forceFill(['alert_state' => $state === [] ? null : $state])->saveQuietly();
        }

        return $sent;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function disk(Machine $machine, array &$state, bool $online, bool $maintenance, string $url, AlertPolicy $policy): int
    {
        $workspace = $machine->workspace;
        if (! $policy->hasSignalConfig($workspace, $machine, 'disk')) {
            if ($online && $machine->disk_percent !== null) {
                if ($machine->disk_percent >= self::DISK_ALERT && ! isset($state['disk']) && ! $maintenance) {
                    $state['disk'] = now()->getTimestamp();
                    $disk = $machine->volumes()[0] ?? null;
                    $free = $disk ? WorkspaceHealth::bytes($disk['total'] - $disk['used']) : null;
                    Activity::system($machine->workspace_id, 'machine.disk_full', $machine->name, $machine, ['percent' => $machine->disk_percent, 'mount' => $disk['mount'] ?? null]);
                    $this->alerts->notify($machine->workspace, 'machine.disk', "{$machine->name}’s disk is {$machine->disk_percent}% full", [
                        ($disk ? ($disk['mount'] === '/' ? 'The main disk' : "The disk at {$disk['mount']}")." has {$free} left." : 'It’s nearly out of space.'),
                        'When it fills, databases stop writing and apps usually crash. “See what’s using it” on the machine’s page shows what’s filling it and what’s safe to clear, or resize the disk.',
                    ], $url, true, 'Open the machine', ['machine' => ['id' => $machine->id, 'name' => $machine->name, 'disk_percent' => $machine->disk_percent]]);

                    return 1;
                }

                if ($machine->disk_percent < self::DISK_CLEAR && isset($state['disk'])) {
                    unset($state['disk']);
                }
            }

            return 0;
        }

        if (! $online || $maintenance) {
            return 0;
        }

        $volumes = $machine->volumes();
        if ($volumes === [] && $machine->disk_percent !== null) {
            $volumes = [['mount' => '/', 'used' => $machine->disk_percent, 'total' => 100]];
        }

        $sent = 0;
        foreach ($volumes as $disk) {
            if ($disk['total'] <= 0) {
                continue;
            }
            $mount = $disk['mount'];
            $percent = (int) floor($disk['used'] / $disk['total'] * 100);
            $threshold = $policy->thresholdFor($workspace, $machine, $mount, 'disk');
            if ($threshold['critical'] === null) {
                continue;
            }
            $active = isset($state['mounts'][$mount]['disk']);
            if ($percent >= $threshold['critical'] && ! $active) {
                $state['mounts'][$mount]['disk'] = now()->getTimestamp();
                $free = WorkspaceHealth::bytes(max(0, $disk['total'] - $disk['used']));
                Activity::system($machine->workspace_id, 'machine.disk_full', $machine->name, $machine, ['percent' => $percent, 'mount' => $mount]);
                $subject = $mount === '/'
                    ? "{$machine->name}’s disk is {$percent}% full"
                    : "{$machine->name}’s disk at {$mount} is {$percent}% full";
                $this->alerts->notify($workspace, 'machine.disk', $subject, [
                    ($mount === '/' ? 'The main disk' : "The disk at {$mount}")." has {$free} left.",
                    'When it fills, databases stop writing and apps usually crash. “See what’s using it” on the machine’s page shows what’s filling it and what’s safe to clear, or resize the disk.',
                ], $url, true, 'Open the machine', [
                    'machine' => ['id' => $machine->id, 'name' => $machine->name, 'disk_percent' => $percent, 'mount' => $mount],
                    'mount' => $mount,
                ]);
                $sent++;
            } elseif ($active && $percent < $threshold['clear']) {
                unset($state['mounts'][$mount]['disk']);
                $this->alerts->notify($workspace, 'machine.disk_ok', "{$machine->name}’s disk is back to normal", [
                    ($mount === '/' ? 'The main disk' : "The disk at {$mount}")." is {$percent}% full now.",
                ], $url, false, 'Open the machine', [
                    'machine' => ['id' => $machine->id, 'name' => $machine->name, 'disk_percent' => $percent, 'mount' => $mount],
                    'mount' => $mount,
                ]);
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function memory(Machine $machine, array &$state, bool $watch, string $url, AlertPolicy $policy): int
    {
        $total = (int) ($machine->facts['memory_bytes'] ?? 0);
        if (! $watch || $total <= 0 || $machine->memory_used_mb === null) {
            unset($state['memory_high']);

            return 0;
        }
        $threshold = $policy->thresholdFor($machine->workspace, $machine, null, 'memory');
        $critical = $threshold['critical'] ?? self::MEMORY_ALERT;
        $clear = $threshold['clear'] ?? self::MEMORY_CLEAR;
        $percent = (int) floor($machine->memory_used_mb * 1048576 / $total * 100);
        $extra = ['machine' => ['id' => $machine->id, 'name' => $machine->name, 'memory_percent' => $percent]];

        if ($percent >= $critical) {
            $state['memory_high'] ??= now()->getTimestamp();
            if (isset($state['memory']) || now()->getTimestamp() - $state['memory_high'] < self::MEMORY_ALERT_MINUTES * 60) {
                return 0;
            }
            $state['memory'] = now()->getTimestamp();
            $this->alerts->notify($machine->workspace, 'machine.memory', "{$machine->name} is using {$percent}% of its memory", [
                'It’s been over '.$critical.'% for '.MonitorAlerts::duration(now()->getTimestamp() - $state['memory_high']).'.',
                'When memory runs out, Linux stops the biggest process, often your database. See which service uses most on the machine page, then give it a limit or move to a bigger server.',
            ], $url, true, 'Open the machine', $extra);

            return 1;
        }

        unset($state['memory_high']);
        if ($percent < $clear) {
            if (isset($state['memory'])) {
                unset($state['memory']);
                $this->alerts->notify($machine->workspace, 'machine.memory_ok', "{$machine->name}’s memory is back to normal", [
                    "It’s using {$percent}% now.",
                ], $url, false, 'Open the machine', $extra);

                return 1;
            }
        }

        return 0;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function signals(Machine $machine, array &$state, string $url, AlertPolicy $policy, bool $maintenance): int
    {
        $workspace = $machine->workspace;
        $sent = 0;
        $watch = $machine->isOnline() && ! $maintenance;

        if ($watch) {
            foreach (is_array($machine->filesystem_metrics) ? $machine->filesystem_metrics : [] as $metric) {
                if (! is_array($metric) || ! is_string($metric['mount'] ?? null) || $metric['mount'] === '') {
                    continue;
                }
                $mount = $metric['mount'];
                $about = [
                    'machine' => ['id' => $machine->id, 'name' => $machine->name, 'mount' => $mount],
                    'mount' => $mount,
                ];

                $inode = $policy->thresholdFor($workspace, $machine, $mount, 'inode');
                if ($inode['configured'] && $inode['critical'] !== null && is_numeric($metric['inode_percent'] ?? null)) {
                    $value = (float) $metric['inode_percent'];
                    $active = isset($state['mounts'][$mount]['inode']);
                    if ($value >= $inode['critical'] && ! $active) {
                        $state['mounts'][$mount]['inode'] = now()->getTimestamp();
                        $this->alerts->notify($workspace, 'machine.inode', "{$machine->name}’s {$mount} is using {$value}% of its inodes", [
                            'Many small files, often a cache or log directory, can exhaust inodes before the disk is full.',
                        ], $url, true, 'Open the machine', [
                            ...$about,
                            'machine' => [...$about['machine'], 'inode_percent' => $value],
                        ]);
                        $sent++;
                    } elseif ($active && $value < (int) $inode['clear']) {
                        unset($state['mounts'][$mount]['inode']);
                        $this->alerts->notify($workspace, 'machine.inode_ok', "{$machine->name}’s inodes are back to normal", [
                            "{$mount} is using {$value}% of its inodes.",
                        ], $url, false, 'Open the machine', $about);
                        $sent++;
                    }
                }

                $io = $policy->thresholdFor($workspace, $machine, $mount, 'io');
                if ($io['configured'] && $io['critical'] !== null && is_numeric($metric['io_mbps'] ?? null)) {
                    $value = (float) $metric['io_mbps'];
                    $active = isset($state['mounts'][$mount]['io']);
                    if ($value >= $io['critical'] && ! $active) {
                        $state['mounts'][$mount]['io'] = now()->getTimestamp();
                        $this->alerts->notify($workspace, 'machine.io', "{$machine->name}’s disk I/O on {$mount} is {$value} MB/s", [
                            'Heavy disk I/O makes everything on the machine wait. Check what is writing or reading so much.',
                        ], $url, true, 'Open the machine', [
                            ...$about,
                            'machine' => [...$about['machine'], 'io_mbps' => $value],
                        ]);
                        $sent++;
                    } elseif ($active && $value < (int) $io['clear']) {
                        unset($state['mounts'][$mount]['io']);
                        $this->alerts->notify($workspace, 'machine.io_ok', "{$machine->name}’s disk I/O is back to normal", [
                            "{$mount} is at {$value} MB/s.",
                        ], $url, false, 'Open the machine', $about);
                        $sent++;
                    }
                }
            }
        }

        if (! $maintenance && $machine->environment !== MachineEnvironment::Development) {
            $sent += $this->telemetry($machine, $state, $url, $policy);
        }

        return $sent;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function telemetry(Machine $machine, array &$state, string $url, AlertPolicy $policy): int
    {
        $workspace = $machine->workspace;
        $sent = 0;
        $about = ['machine' => ['id' => $machine->id, 'name' => $machine->name]];

        $lateSeconds = $policy->scalarThreshold($workspace, $machine, 'telemetry_late_seconds');
        if ($lateSeconds !== null && $machine->last_seen_at !== null) {
            $age = max(0, now()->getTimestamp() - $machine->last_seen_at->getTimestamp());
            $active = isset($state['telemetry_late']);
            if ($age >= $lateSeconds && ! $active) {
                $state['telemetry_late'] = now()->getTimestamp();
                $this->alerts->notify($workspace, 'telemetry.late', "{$machine->name}’s telemetry is late", [
                    'Nothing has arrived for '.MonitorAlerts::duration($age).'.',
                ], $url, true, 'Open the machine', $about, 'warning');
                $sent++;
            } elseif ($active && $age < $lateSeconds) {
                unset($state['telemetry_late']);
                $this->alerts->notify($workspace, 'telemetry.late_ok', "{$machine->name}’s telemetry is arriving again", [
                    'The latest report arrived '.MonitorAlerts::duration($age).' ago.',
                ], $url, false, 'Open the machine', $about, 'info');
                $sent++;
            }
        }

        $degradedSeconds = $policy->scalarThreshold($workspace, $machine, 'telemetry_degraded_seconds');
        if ($degradedSeconds !== null) {
            $at = $machine->telemetry_ts ?? $machine->last_seen_at?->getTimestamp();
            $stale = $at === null || now()->getTimestamp() - (int) $at >= $degradedSeconds;
            $incomplete = $machine->cpu_percent === null || $machine->memory_used_mb === null;
            $degraded = $stale || $incomplete;
            $active = isset($state['telemetry_degraded']);
            if ($degraded && ! $active) {
                $state['telemetry_degraded'] = now()->getTimestamp();
                $this->alerts->notify($workspace, 'telemetry.degraded', "{$machine->name}’s telemetry is degraded", [
                    'Its latest report is missing CPU or memory readings, or is older than '.MonitorAlerts::duration($degradedSeconds).'.',
                ], $url, true, 'Open the machine', $about, 'warning');
                $sent++;
            } elseif (! $degraded && $active) {
                unset($state['telemetry_degraded']);
                $this->alerts->notify($workspace, 'telemetry.degraded_ok', "{$machine->name}’s telemetry is complete again", [
                    'CPU and memory readings are arriving.',
                ], $url, false, 'Open the machine', $about, 'info');
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * Alert on expected-mount health transitions with hysteresis kept in the
     * machine's alert_state. Reading the projection is passive and bounded;
     * a daemon-reported hung mount never blocks work on the machine.
     *
     * @param  array<string, mixed>  $state
     */
    private function mounts(Machine $machine, array &$state, bool $watch, string $url): int
    {
        if (! $watch) {
            return 0;
        }

        $previous = is_array($state['expected_mounts'] ?? null) ? $state['expected_mounts'] : [];
        $assessment = MountHealth::assess($machine, $previous);
        $next = [];
        $sent = 0;

        foreach ($assessment['projection']['mounts'] as $mount) {
            $key = $mount['mount'];
            $internal = $assessment['state'][$key] ?? [];
            $before = is_array($previous[$key] ?? null) ? $previous[$key] : [];
            $previousState = $before['state'] ?? null;
            $previousSeverity = $before['severity'] ?? null;
            $problem = in_array($mount['state'], MountHealth::PROBLEM_STATES, true);

            $next[$key] = [
                'state' => $mount['state'],
                'severity' => $mount['severity'],
                'since' => $internal['since'] ?? ($mount['since'] === null ? null : strtotime((string) $mount['since'])),
                'space' => $internal['space'] ?? null,
                'inode' => $internal['inode'] ?? null,
            ];

            if ($problem) {
                $changed = $previousState !== $mount['state'];
                $escalated = $previousState === $mount['state'] && $mount['severity'] === 'critical' && $previousSeverity !== 'critical';
                if (! $changed && ! $escalated) {
                    continue;
                }
                $meta = [
                    'mount' => $key,
                    'state' => $mount['state'],
                    'severity' => $mount['severity'],
                    'percent' => $mount['percent'],
                    'inode_percent' => $mount['inodePercent'],
                ];
                Activity::system($machine->workspace_id, 'machine.mount', $machine->name, $machine, $meta);
                $this->alerts->notify(
                    $machine->workspace,
                    'machine.mount',
                    $this->mountSubject($machine, $key, $mount['state']),
                    $this->mountLines($mount),
                    $url,
                    true,
                    'Open the machine',
                    [
                        'machine' => ['id' => $machine->id, 'name' => $machine->name],
                        'mount' => $key,
                        'state' => $mount['state'],
                        'severity' => $mount['severity'],
                    ],
                );
                $sent++;
            } elseif (is_string($previousState) && in_array($previousState, MountHealth::PROBLEM_STATES, true)) {
                Activity::system($machine->workspace_id, 'machine.mount_ok', $machine->name, $machine, ['mount' => $key, 'previous' => $previousState]);
                $this->alerts->notify(
                    $machine->workspace,
                    'machine.mount_ok',
                    "{$machine->name}’s mount {$key} is ok again",
                    ['The expected mount is present, reachable and within its thresholds.'],
                    $url,
                    false,
                    'Open the machine',
                    [
                        'machine' => ['id' => $machine->id, 'name' => $machine->name],
                        'mount' => $key,
                    ],
                );
                $sent++;
            }
        }

        if ($next === []) {
            unset($state['expected_mounts']);
        } else {
            $state['expected_mounts'] = $next;
        }

        return $sent;
    }

    private function mountSubject(Machine $machine, string $mount, string $state): string
    {
        $what = match ($state) {
            'missing' => 'is missing',
            'unreachable' => 'is unreachable',
            'hung' => 'is hung or stale',
            'low-space' => 'is low on space',
            'inode-low' => 'is low on inodes',
            default => 'has a problem',
        };

        return "{$machine->name}’s mount {$mount} {$what}";
    }

    /**
     * @param  array<string, mixed>  $mount
     * @return list<string>
     */
    private function mountLines(array $mount): array
    {
        $reason = is_string($mount['reason'] ?? null) && $mount['reason'] !== ''
            ? $mount['reason']
            : 'The expected mount is not healthy.';
        $hint = match ($mount['state'] ?? null) {
            'missing' => 'Check the mount unit or /etc/fstab on the machine. The panel never mounts or edits it.',
            'unreachable' => 'Check the share address, network path, credentials and mount service on the machine.',
            'hung' => 'The daemon bounds mount probes so one hung share cannot block the rest of its telemetry. Check the mount service or share on the machine.',
            'low-space' => 'Free space on the mount or grow it. It clears below the configured clear threshold.',
            'inode-low' => 'Prune or move small files such as caches, sessions and logs. It clears below the configured clear threshold.',
            default => 'Open the machine to review its expected mounts.',
        };

        return [$reason, $hint];
    }
}
