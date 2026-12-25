<?php

namespace App\Support\Machines;

use App\Models\ExpectedMount;
use App\Models\Machine;
use Carbon\CarbonImmutable;

/**
 * Passive read model for a machine's expected mounts. It only reads the
 * newest daemon-reported filesystem sample and bounded mount probe snapshot:
 * it never shells out, opens a network connection or calls TCP 445.
 *
 * @phpstan-type Probe array{mount: string, state: string, observed_at: int, latency_ms: int|null, timeout_seconds: int|null, error: string|null}
 * @phpstan-type MountResult array<string, mixed>
 */
final class MountHealth
{
    public const MAX_MOUNTS = 64;

    public const MAX_PROBES = 64;

    public const FRESH_SECONDS = 15 * 60;

    public const CHECK_METHOD = 'bounded_mount_probe';

    public const STATES = ['ok', 'missing', 'unreachable', 'hung', 'low-space', 'inode-low', 'unknown'];

    public const PROBLEM_STATES = ['missing', 'unreachable', 'hung', 'low-space', 'inode-low'];

    /**
     * Sanitize a bounded per-mount measurement list. Unlike the existing
     * machine-disk capacity projection, this keeps CIFS/NFS shares intact so
     * expected network mounts can be checked without changing disk telemetry.
     *
     * @return list<array{mount: string, used: int, total: int, inodes_used?: int, inodes_free?: int}>
     */
    public static function storedMeasurements(mixed $raw): array
    {
        $measurements = [];
        foreach (array_slice(is_array($raw) ? array_values($raw) : [], 0, self::MAX_MOUNTS) as $disk) {
            if (! is_array($disk) || ! is_string($disk['mount'] ?? null) || ! is_numeric($disk['used_bytes'] ?? null) || ! is_numeric($disk['free_bytes'] ?? null)) {
                continue;
            }
            $mount = self::normalizeMount($disk['mount']);
            if ($mount === null) {
                continue;
            }
            $used = max(0.0, (float) $disk['used_bytes']);
            $free = max(0.0, (float) $disk['free_bytes']);
            if ($used + $free >= (float) PHP_INT_MAX) {
                continue;
            }
            $entry = [
                'mount' => $mount,
                'used' => (int) $used,
                'total' => (int) $used + (int) $free,
            ];
            if (is_numeric($disk['inodes_used'] ?? null) && is_numeric($disk['inodes_free'] ?? null)) {
                $entry['inodes_used'] = max(0, (int) $disk['inodes_used']);
                $entry['inodes_free'] = max(0, (int) $disk['inodes_free']);
            }
            $measurements[$mount] = $entry;
        }
        ksort($measurements);

        return array_values($measurements);
    }

    /**
     * Sanitize a bounded daemon mount-probe report for storage. Unbounded
     * strings and lists are clipped, timestamps are clamped to the panel's
     * clock, and unrecognized states are dropped rather than guessed at.
     *
     * @return array{observed_at: int, probes: list<Probe>}
     */
    public static function storedProbes(mixed $raw, ?int $now = null): array
    {
        $now ??= now()->getTimestamp();
        $list = is_array($raw) && ! array_is_list($raw) && is_array($raw['probes'] ?? null)
            ? $raw['probes']
            : (is_array($raw) ? $raw : []);

        $probes = [];
        foreach (array_slice(array_values($list), 0, self::MAX_PROBES) as $rawProbe) {
            if (! is_array($rawProbe)) {
                continue;
            }
            $mount = self::normalizeMount($rawProbe['mount'] ?? $rawProbe['mount_path'] ?? $rawProbe['mountPath'] ?? null);
            if ($mount === null) {
                continue;
            }
            $state = self::probeState($rawProbe['state'] ?? $rawProbe['status'] ?? null, $rawProbe);
            if ($state === null) {
                continue;
            }
            $observedAt = self::timestamp($rawProbe['observed_at'] ?? $rawProbe['observedAt'] ?? $rawProbe['checked_at'] ?? $rawProbe['ts'] ?? null, $now);
            $rawLatency = $rawProbe['latency_ms'] ?? $rawProbe['latencyMs'] ?? null;
            $latency = is_numeric($rawLatency)
                ? max(0, min(60_000, (int) $rawLatency))
                : null;
            $rawTimeout = $rawProbe['timeout_seconds'] ?? $rawProbe['timeoutSeconds'] ?? null;
            $timeout = is_numeric($rawTimeout)
                ? max(ExpectedMount::MIN_TIMEOUT_SECONDS, min(ExpectedMount::MAX_TIMEOUT_SECONDS, (int) $rawTimeout))
                : null;
            $rawError = $rawProbe['error'] ?? $rawProbe['detail'] ?? null;
            $error = is_string($rawError)
                ? mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $rawError)), 0, 200)
                : null;

            $entry = [
                'mount' => $mount,
                'state' => $state,
                'observed_at' => $observedAt,
                'latency_ms' => $latency,
                'timeout_seconds' => $timeout,
                'error' => $error === '' ? null : $error,
            ];
            if (! isset($probes[$mount]) || $observedAt >= $probes[$mount]['observed_at']) {
                $probes[$mount] = $entry;
            }
        }

        ksort($probes);
        $probes = array_values($probes);

        return [
            'observed_at' => $probes === [] ? $now : max(array_column($probes, 'observed_at')),
            'probes' => $probes,
        ];
    }

    /** @return array<string, mixed> */
    public static function of(Machine $machine): array
    {
        return self::assess($machine)['projection'];
    }

    /**
     * @param  array<string, mixed>|null  $previous
     * @return array{projection: array<string, mixed>, state: array<string, array<string, mixed>>}
     */
    public static function assess(Machine $machine, ?array $previous = null): array
    {
        $previous ??= is_array($machine->alert_state['mounts'] ?? null) ? $machine->alert_state['mounts'] : [];
        $now = now()->getTimestamp();
        $snapshotAt = $machine->mount_snapshot_at?->getTimestamp() ?? $machine->filesystem_snapshot_at?->getTimestamp();
        $snapshotSource = $machine->mount_snapshot ?? $machine->filesystem_snapshot;
        $snapshot = self::snapshot($snapshotSource, $snapshotAt);
        $factMounts = self::factMounts($machine->facts);
        $probeData = self::probeSnapshot($machine, $now);
        $probes = $probeData['probes'];
        $probeObservedAt = $probeData['observed_at'];

        $expected = self::expectedFor($machine);
        $mounts = [];
        $state = [];
        $latest = null;
        $staleSeconds = [];

        foreach ($expected as $mountConfig) {
            $path = $mountConfig->mount_path;
            $thresholds = $mountConfig->thresholds();
            $key = $path;
            $disk = $snapshot[$path] ?? null;
            $probe = $probes[$path] ?? null;
            $previousMount = is_array($previous[$key] ?? null) ? $previous[$key] : [];
            $staleAfter = $thresholds['staleAfterSeconds'];
            $staleSeconds[] = $staleAfter;

            $observedAt = max($snapshotAt ?? 0, $probe['observed_at'] ?? 0);
            $observedAt = $observedAt > 0 ? $observedAt : null;
            if ($observedAt !== null) {
                $latest = $latest === null ? $observedAt : max($latest, $observedAt);
            }
            $age = $observedAt === null ? null : max(0, $now - $observedAt);

            $metrics = self::metrics($disk);
            $space = $metrics['percent'] === null ? null : self::metric(
                $metrics['percent'],
                $thresholds['space']['clear'],
                $thresholds['space']['warning'],
                $thresholds['space']['critical'],
                $previousMount['space'] ?? null,
            );
            $inode = $metrics['inodePercent'] === null ? null : self::metric(
                $metrics['inodePercent'],
                $thresholds['inodes']['clear'],
                $thresholds['inodes']['warning'],
                $thresholds['inodes']['critical'],
                $previousMount['inode'] ?? null,
            );

            $stateCode = 'unknown';
            $severity = 'unknown';
            $reason = 'No mount measurement has been reported yet.';
            $probeState = null;

            if ($probe !== null) {
                $probeState = $probe['state'];
                $probeAge = max(0, $now - $probe['observed_at']);
                if ($probe['state'] === 'missing') {
                    $stateCode = 'missing';
                    $severity = 'critical';
                    $reason = 'The daemon reported the expected mount is missing.';
                } elseif ($probe['state'] === 'unreachable') {
                    $stateCode = 'unreachable';
                    $severity = 'critical';
                    $reason = $probe['error'] ?? 'The daemon reported the mount is unreachable.';
                } elseif ($probe['state'] === 'hung') {
                    $stateCode = 'hung';
                    $severity = 'critical';
                    $reason = $probe['error'] ?? 'The bounded mount probe timed out.';
                } elseif ($probeAge > $staleAfter) {
                    $stateCode = 'hung';
                    $severity = 'critical';
                    $reason = 'The mount probe observation is stale.';
                } else {
                    [$stateCode, $severity, $reason] = self::fromMetrics($space, $inode, $thresholds);
                    if ($stateCode === 'ok') {
                        $reason = null;
                    }
                }
            } elseif ($snapshotAt === null) {
                $stateCode = 'unknown';
                $severity = 'unknown';
                $reason = 'No filesystem sample has been reported yet.';
            } elseif (max(0, $now - $snapshotAt) > $staleAfter) {
                $stateCode = 'hung';
                $severity = 'critical';
                $reason = 'The filesystem observation is stale beyond the mount timeout.';
            } elseif ($disk === null) {
                if (isset($factMounts[$path])) {
                    $stateCode = 'unreachable';
                    $severity = 'critical';
                    $reason = 'The mount is listed in machine facts but missing from the latest filesystem sample.';
                } else {
                    $stateCode = 'missing';
                    $severity = 'critical';
                    $reason = 'The expected mount is not present in the latest filesystem sample.';
                }
            } else {
                [$stateCode, $severity, $reason] = self::fromMetrics($space, $inode, $thresholds);
                if ($stateCode === 'ok') {
                    $reason = null;
                }
            }

            $since = null;
            if (in_array($stateCode, self::PROBLEM_STATES, true)) {
                $previousState = $previousMount['state'] ?? null;
                $previousSince = is_numeric($previousMount['since'] ?? null)
                    ? (int) $previousMount['since']
                    : null;
                $since = $previousState === $stateCode && $previousSince !== null ? $previousSince : $now;
            }

            $mounts[] = [
                'id' => $mountConfig->id,
                'mount' => $path,
                'fsType' => $mountConfig->fs_type,
                'source' => $mountConfig->source,
                'scope' => $mountConfig->machine_id === null ? 'workspace' : 'machine',
                'machineId' => $mountConfig->machine_id,
                'enabled' => true,
                'state' => $stateCode,
                'severity' => $severity,
                'reason' => $reason,
                'since' => $since === null ? null : CarbonImmutable::createFromTimestamp($since)->toIso8601String(),
                'observedAt' => $observedAt === null ? null : CarbonImmutable::createFromTimestamp($observedAt)->toIso8601String(),
                'ageSeconds' => $age,
                'staleAfterSeconds' => $staleAfter,
                'timeoutSeconds' => $thresholds['timeoutSeconds'],
                'usedBytes' => $metrics['usedBytes'],
                'totalBytes' => $metrics['totalBytes'],
                'availableBytes' => $metrics['availableBytes'],
                'percent' => $metrics['percent'],
                'inodePercent' => $metrics['inodePercent'],
                'inodesUsed' => $metrics['inodesUsed'],
                'inodesFree' => $metrics['inodesFree'],
                'probeState' => $probeState,
                'probeObservedAt' => $probe === null ? null : CarbonImmutable::createFromTimestamp($probe['observed_at'])->toIso8601String(),
                'probeError' => $probe['error'] ?? null,
                'thresholds' => [
                    'warningPercent' => $thresholds['space']['warning'],
                    'criticalPercent' => $thresholds['space']['critical'],
                    'clearPercent' => $thresholds['space']['clear'],
                    'inodeWarningPercent' => $thresholds['inodes']['warning'],
                    'inodeCriticalPercent' => $thresholds['inodes']['critical'],
                    'inodeClearPercent' => $thresholds['inodes']['clear'],
                    'timeoutSeconds' => $thresholds['timeoutSeconds'],
                    'staleAfterSeconds' => $thresholds['staleAfterSeconds'],
                ],
                'overrides' => [
                    'warningPercent' => $mountConfig->warning_percent,
                    'criticalPercent' => $mountConfig->critical_percent,
                    'clearPercent' => $mountConfig->clear_percent,
                    'inodeWarningPercent' => $mountConfig->inode_warning_percent,
                    'inodeCriticalPercent' => $mountConfig->inode_critical_percent,
                    'inodeClearPercent' => $mountConfig->inode_clear_percent,
                    'timeoutSeconds' => $mountConfig->probe_timeout_seconds,
                    'staleAfterSeconds' => $mountConfig->stale_after_seconds,
                ],
            ];

            $state[$key] = [
                'state' => $stateCode,
                'severity' => $severity,
                'since' => $since,
                'space' => $space,
                'inode' => $inode,
            ];
        }

        $age = $latest === null ? null : max(0, $now - $latest);
        $freshLimit = $staleSeconds === [] ? self::FRESH_SECONDS : min(self::FRESH_SECONDS, min($staleSeconds));
        $freshness = $latest === null ? 'unknown' : ($age <= $freshLimit ? 'fresh' : 'stale');

        return [
            'projection' => [
                'observedAt' => $latest === null ? null : CarbonImmutable::createFromTimestamp($latest)->toIso8601String(),
                'ageSeconds' => $age,
                'freshness' => $freshness,
                'checkMethod' => self::CHECK_METHOD,
                'usesTcp445' => false,
                'timeoutSeconds' => $expected === []
                    ? ExpectedMount::DEFAULT_TIMEOUT_SECONDS
                    : max(array_map(fn (ExpectedMount $m) => $m->thresholds()['timeoutSeconds'], $expected)),
                'mounts' => $mounts,
                'counts' => [
                    'total' => count($mounts),
                    'ok' => count(array_filter($mounts, fn (array $m) => $m['state'] === 'ok')),
                    'problems' => count(array_filter($mounts, fn (array $m) => in_array($m['state'], self::PROBLEM_STATES, true))),
                ],
            ],
            'state' => $state,
        ];
    }

    /**
     * @return list<ExpectedMount>
     */
    private static function expectedFor(Machine $machine): array
    {
        $rows = ExpectedMount::query()
            ->where('workspace_id', $machine->workspace_id)
            ->where('enabled', true)
            ->where(function ($query) use ($machine): void {
                $query->whereNull('machine_id')->orWhere('machine_id', $machine->id);
            })
            ->orderBy('id')
            ->limit(ExpectedMount::MAX_PER_WORKSPACE)
            ->get();

        $byPath = [];
        foreach ($rows as $row) {
            $path = self::normalizeMount($row->mount_path);
            if ($path === null) {
                continue;
            }
            if (! isset($byPath[$path]) || ($byPath[$path]->machine_id === null && $row->machine_id !== null)) {
                $byPath[$path] = $row;
            }
        }
        ksort($byPath);

        return array_values($byPath);
    }

    /**
     * @param  array<string, mixed>|null  $disk
     * @return array{usedBytes: int|null, totalBytes: int|null, availableBytes: int|null, percent: int|null, inodePercent: int|null, inodesUsed: int|null, inodesFree: int|null}
     */
    private static function metrics(?array $disk): array
    {
        if ($disk === null) {
            return [
                'usedBytes' => null, 'totalBytes' => null, 'availableBytes' => null,
                'percent' => null, 'inodePercent' => null, 'inodesUsed' => null, 'inodesFree' => null,
            ];
        }
        $used = max(0, (int) $disk['used']);
        $total = max(0, (int) $disk['total']);
        $available = max(0, $total - $used);
        $percent = $total > 0 ? max(0, min(100, (int) floor($used / $total * 100))) : null;

        $inodesUsed = isset($disk['inodes_used']) && is_numeric($disk['inodes_used']) ? max(0, (int) $disk['inodes_used']) : null;
        $inodesFree = isset($disk['inodes_free']) && is_numeric($disk['inodes_free']) ? max(0, (int) $disk['inodes_free']) : null;
        $inodePercent = null;
        if ($inodesUsed !== null && $inodesFree !== null && ($inodesUsed + $inodesFree) > 0) {
            $inodePercent = max(0, min(100, (int) floor($inodesUsed / ($inodesUsed + $inodesFree) * 100)));
        }

        return [
            'usedBytes' => $used,
            'totalBytes' => $total,
            'availableBytes' => $available,
            'percent' => $percent,
            'inodePercent' => $inodePercent,
            'inodesUsed' => $inodesUsed,
            'inodesFree' => $inodesFree,
        ];
    }

    /**
     * @param  array{severity: string, active: bool}|null  $space
     * @param  array{severity: string, active: bool}|null  $inode
     * @param  array{space: array{clear: int, warning: int, critical: int}, inodes: array{clear: int, warning: int, critical: int}}  $thresholds
     * @return array{0: string, 1: string, 2: string|null}
     */
    private static function fromMetrics(?array $space, ?array $inode, array $thresholds): array
    {
        $rank = ['critical' => 2, 'warning' => 1];
        if ($space === null && $inode === null) {
            return ['ok', 'ok', null];
        }
        if ($space !== null && ($inode === null || ($rank[$space['severity']] ?? 0) >= ($rank[$inode['severity']] ?? 0))) {
            $label = $space['severity'] === 'critical' ? 'Space is at or above the critical threshold.' : 'Space is at or above the warning threshold.';

            return ['low-space', $space['severity'], $label];
        }
        $label = $inode['severity'] === 'critical' ? 'Inode use is at or above the critical threshold.' : 'Inode use is at or above the warning threshold.';

        return ['inode-low', $inode['severity'], $label];
    }

    /**
     * @param  array<string, mixed>|null  $previous
     * @return array{severity: string, active: bool}|null
     */
    private static function metric(int $percent, int $clear, int $warning, int $critical, ?array $previous): ?array
    {
        if ($percent >= $critical) {
            return ['severity' => 'critical', 'active' => true];
        }
        if ($percent >= $warning) {
            return ['severity' => 'warning', 'active' => true];
        }
        $wasActive = is_array($previous) && ($previous['active'] ?? false) === true;
        if ($wasActive && $percent >= $clear) {
            return ['severity' => ($previous['severity'] ?? null) === 'critical' ? 'critical' : 'warning', 'active' => true];
        }

        return null;
    }

    /**
     * @return array<string, array{used: int, total: int, inodes_used?: int, inodes_free?: int}>
     */
    private static function snapshot(mixed $raw, ?int $snapshotAt): array
    {
        $snapshot = [];
        if (! is_array($raw) || $snapshotAt === null) {
            return $snapshot;
        }
        foreach (array_slice(array_values($raw), 0, self::MAX_MOUNTS) as $disk) {
            if (! is_array($disk) || ! is_string($disk['mount'] ?? null) || ! is_numeric($disk['used'] ?? null) || ! is_numeric($disk['total'] ?? null)) {
                continue;
            }
            $mount = self::normalizeMount($disk['mount']);
            if ($mount === null || (int) $disk['total'] <= 0) {
                continue;
            }
            $entry = ['used' => max(0, (int) $disk['used']), 'total' => max(0, (int) $disk['total'])];
            if (is_numeric($disk['inodes_used'] ?? null) && is_numeric($disk['inodes_free'] ?? null)) {
                $entry['inodes_used'] = max(0, (int) $disk['inodes_used']);
                $entry['inodes_free'] = max(0, (int) $disk['inodes_free']);
            }
            $snapshot[$mount] = $entry;
        }

        return $snapshot;
    }

    /** @return array<string, true> */
    private static function factMounts(mixed $facts): array
    {
        $mounts = [];
        $disks = is_array($facts) && is_array($facts['disks'] ?? null) ? $facts['disks'] : [];
        foreach ($disks as $disk) {
            if (! is_array($disk) || ! is_string($disk['mount'] ?? null)) {
                continue;
            }
            $mount = self::normalizeMount($disk['mount']);
            if ($mount !== null) {
                $mounts[$mount] = true;
            }
        }

        return $mounts;
    }

    /** @return array{observed_at: int|null, probes: array<string, Probe>} */
    private static function probeSnapshot(Machine $machine, int $now): array
    {
        $raw = $machine->mount_probe_snapshot;
        $observedAt = $machine->mount_probe_snapshot_at?->getTimestamp();
        if (is_array($raw) && is_numeric($raw['observed_at'] ?? null)) {
            $observedAt = max($observedAt ?? 0, (int) $raw['observed_at']);
        }
        $probes = [];
        $list = is_array($raw) && is_array($raw['probes'] ?? null) ? $raw['probes'] : (is_array($raw) && array_is_list($raw) ? $raw : []);
        foreach (array_slice($list, 0, self::MAX_PROBES) as $probe) {
            if (! is_array($probe)) {
                continue;
            }
            $mount = self::normalizeMount($probe['mount'] ?? null);
            $state = is_string($probe['state'] ?? null) && in_array($probe['state'], ['ok', 'missing', 'unreachable', 'hung'], true)
                ? $probe['state']
                : null;
            $ts = is_numeric($probe['observed_at'] ?? null) ? max(0, min($now, (int) $probe['observed_at'])) : $now;
            if ($mount === null || $state === null) {
                continue;
            }
            $probes[$mount] = [
                'mount' => $mount,
                'state' => $state,
                'observed_at' => $ts,
                'latency_ms' => is_numeric($probe['latency_ms'] ?? null) ? max(0, min(60_000, (int) $probe['latency_ms'])) : null,
                'timeout_seconds' => is_numeric($probe['timeout_seconds'] ?? null) ? max(1, min(30, (int) $probe['timeout_seconds'])) : null,
                'error' => is_string($probe['error'] ?? null) ? mb_substr($probe['error'], 0, 200) : null,
            ];
        }

        return ['observed_at' => $observedAt, 'probes' => $probes];
    }

    /** @param  array<string, mixed>  $probe */
    private static function probeState(mixed $raw, array $probe): ?string
    {
        if (($probe['timed_out'] ?? $probe['timedOut'] ?? false) === true) {
            return 'hung';
        }
        if (! is_string($raw)) {
            return null;
        }

        return match (strtolower(trim($raw))) {
            'ok', 'healthy', 'mounted', 'present' => 'ok',
            'missing', 'absent', 'not_mounted', 'unmounted' => 'missing',
            'unreachable', 'error', 'failed', 'io_error', 'denied' => 'unreachable',
            'hung', 'timeout', 'timed_out', 'stale' => 'hung',
            default => null,
        };
    }

    private static function normalizeMount(mixed $mount): ?string
    {
        if (! is_string($mount)) {
            return null;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $mount) === 1) {
            return null;
        }
        $mount = ExpectedMountSettings::normalizeMountPath($mount);
        if ($mount === '' || ! str_starts_with($mount, '/') || strlen($mount) > ExpectedMount::MAX_PATH) {
            return null;
        }

        return $mount;
    }

    private static function timestamp(mixed $value, int $now): int
    {
        if (is_numeric($value)) {
            $ts = (int) $value;
        } elseif (is_string($value) && ($parsed = strtotime($value)) !== false) {
            $ts = $parsed;
        } else {
            $ts = $now;
        }
        if ($ts <= 0) {
            return $now;
        }

        return min($ts, $now);
    }
}
