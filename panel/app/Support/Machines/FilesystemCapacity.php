<?php

namespace App\Support\Machines;

use App\Models\Machine;

/**
 * Read-only projection of the newest timestamped filesystem sample reported
 * by a machine's daemon. Facts only label mounts; they never supply usage or
 * an observation time. Connectivity is deliberately not part of freshness.
 *
 * @phpstan-type Filesystem array{
 *     mount: string,
 *     device: string|null,
 *     fsType: string|null,
 *     totalBytes: int,
 *     usedBytes: int,
 *     availableBytes: int,
 *     percent: int,
 *     observedAt: string
 * }
 * @phpstan-type Projection array{
 *     observedAt: string|null,
 *     ageSeconds: int|null,
 *     freshness: 'fresh'|'stale'|'unknown',
 *     filesystems: list<Filesystem>
 * }
 */
final class FilesystemCapacity
{
    /** A measurement is fresh for this long; older measurements are stale. */
    public const FRESH_SECONDS = 15 * 60;

    /** @return Projection */
    public static function of(Machine $machine): array
    {
        $snapshot = $machine->filesystem_snapshot;
        $observedAt = $machine->filesystem_snapshot_at;

        if (! is_array($snapshot) || $snapshot === [] || $observedAt === null) {
            return self::unknown();
        }

        $devices = self::devices($machine->facts);
        $filesystems = [];
        foreach ($snapshot as $disk) {
            if (! is_array($disk) || ! is_string($disk['mount'] ?? null) || $disk['mount'] === '') {
                continue;
            }
            if (! is_numeric($disk['used'] ?? null) || ! is_numeric($disk['total'] ?? null)) {
                continue;
            }
            $total = (int) $disk['total'];
            if ($total <= 0) {
                continue;
            }
            $used = max(0, min($total, (int) $disk['used']));
            $facts = $devices[$disk['mount']] ?? ['device' => null, 'fsType' => null];

            $filesystems[] = [
                'mount' => $disk['mount'],
                'device' => $facts['device'],
                'fsType' => $facts['fsType'],
                'totalBytes' => $total,
                'usedBytes' => $used,
                'availableBytes' => $total - $used,
                'percent' => max(0, min(100, (int) floor($used / $total * 100))),
                'observedAt' => $observedAt->toIso8601String(),
            ];
        }

        if ($filesystems === []) {
            return self::unknown();
        }

        $age = max(0, now()->getTimestamp() - $observedAt->getTimestamp());

        return [
            'observedAt' => $observedAt->toIso8601String(),
            'ageSeconds' => $age,
            'freshness' => $age <= self::FRESH_SECONDS ? 'fresh' : 'stale',
            'filesystems' => $filesystems,
        ];
    }

    /** @return Projection */
    private static function unknown(): array
    {
        return [
            'observedAt' => null,
            'ageSeconds' => null,
            'freshness' => 'unknown',
            'filesystems' => [],
        ];
    }

    /** @return array<string, array{device: string|null, fsType: string|null}> */
    private static function devices(mixed $facts): array
    {
        $devices = [];
        $disks = is_array($facts) && is_array($facts['disks'] ?? null) ? $facts['disks'] : [];
        foreach ($disks as $disk) {
            if (! is_array($disk) || ! is_string($disk['mount'] ?? null) || $disk['mount'] === '') {
                continue;
            }
            $devices[$disk['mount']] = [
                'device' => is_string($disk['device'] ?? null) && $disk['device'] !== '' ? $disk['device'] : null,
                'fsType' => is_string($disk['fs_type'] ?? null) && $disk['fs_type'] !== '' ? $disk['fs_type'] : null,
            ];
        }

        return $devices;
    }
}
