<?php

namespace App\Support\Machines;

use App\Models\Machine;
use Carbon\CarbonImmutable;

/**
 * Latest read-only per-drive SMART/NVMe health snapshot from the daemon.
 *
 * The snapshot is passive: reading it never asks the machine or a provider
 * for anything. A missing or old snapshot is reported as unknown/never, never
 * as healthy.
 *
 * @phpstan-type Drive array{
 *   name: string,
 *   model: string|null,
 *   serial: string|null,
 *   kind: string,
 *   health: string,
 *   status: string,
 *   temperatureC: int|null,
 *   reallocatedSectors: int|null,
 *   pendingSectors: int|null,
 *   uncorrectableSectors: int|null,
 *   mediaErrors: int|null,
 *   criticalWarning: int|null,
 *   detail: string|null,
 *   observedAt: int|null,
 *   errors: array{reallocatedSectors: int|null, pendingSectors: int|null, uncorrectableSectors: int|null, mediaErrors: int|null, criticalWarning: int|null}
 * }
 */
final class MachineDriveHealth
{
    public const FRESH_SECS = 900;

    public const MAX_DRIVES = 64;

    public const STATUSES = ['supported', 'unsupported', 'permission_denied', 'error'];

    public const HEALTH = ['ok', 'failing', 'unknown'];

    public const KINDS = ['sata', 'nvme'];

    public const FRESHNESS = ['current', 'stale', 'unknown', 'never'];

    /**
     * Sanitize and store the latest snapshot received on a telemetry batch.
     *
     * @param  array<array-key, mixed>  $drives
     * @return array{observed_at: int, drives: list<array<string, mixed>>}
     */
    public static function stored(array $drives): array
    {
        $now = now()->getTimestamp();
        $clean = [];

        foreach (array_slice(array_values($drives), 0, self::MAX_DRIVES) as $drive) {
            if (! is_array($drive)) {
                continue;
            }
            $one = self::one($drive, $now);
            if ($one !== null) {
                $clean[] = $one;
            }
        }

        usort($clean, fn (array $a, array $b) => strcmp($a['name'], $b['name']));
        $latest = $clean === []
            ? $now
            : max(array_map(fn (array $d) => (int) ($d['observedAt'] ?? $now), $clean));

        return ['observed_at' => $latest, 'drives' => $clean];
    }

    /**
     * Passive read view for the machine page, API and MCP: no host calls.
     *
     * @return array{status: string, overall: string, freshness: string, observedAt: string|null, staleAfterSeconds: int, drives: list<array<string, mixed>>}
     */
    public static function view(Machine $machine): array
    {
        $snapshot = $machine->drive_health;
        if ($snapshot === null) {
            return self::result('unknown', 'never', null, []);
        }
        if (! array_key_exists('drives', $snapshot) || ! is_array($snapshot['drives'])) {
            $observed = is_numeric($snapshot['observed_at'] ?? null)
                ? (int) $snapshot['observed_at']
                : null;

            return self::result('unknown', 'unknown', $observed, []);
        }

        $now = now()->getTimestamp();
        $drives = [];
        foreach (array_slice($snapshot['drives'], 0, self::MAX_DRIVES) as $raw) {
            if (! is_array($raw)) {
                continue;
            }
            $drive = self::one($raw, $now);
            if ($drive !== null) {
                $drives[] = $drive;
            }
        }
        usort($drives, fn (array $a, array $b) => strcmp($a['name'], $b['name']));

        $observedAt = null;
        foreach ($drives as $drive) {
            if (is_int($drive['observedAt'] ?? null)) {
                $observedAt = $observedAt === null ? $drive['observedAt'] : max($observedAt, $drive['observedAt']);
            }
        }
        if ($observedAt === null && is_numeric($snapshot['observed_at'] ?? null)) {
            $observedAt = (int) $snapshot['observed_at'];
        }

        $freshness = $observedAt === null
            ? 'unknown'
            : ($observedAt >= $now - self::FRESH_SECS ? 'current' : 'stale');

        return self::result(self::overall($drives), $freshness, $observedAt, $drives);
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>|null
     */
    private static function one(array $raw, int $now): ?array
    {
        $name = self::text($raw['name'] ?? null, 120);
        if ($name === null) {
            return null;
        }
        $kind = in_array($raw['kind'] ?? null, self::KINDS, true)
            ? $raw['kind']
            : (str_contains($name, 'nvme') ? 'nvme' : 'sata');
        $status = in_array($raw['status'] ?? null, self::STATUSES, true) ? $raw['status'] : 'error';
        $health = in_array($raw['health'] ?? null, self::HEALTH, true) ? $raw['health'] : 'unknown';
        if ($status !== 'supported') {
            $health = 'unknown';
        }
        $observedAt = is_numeric($raw['observedAt'] ?? $raw['observed_at'] ?? null)
            ? (int) ($raw['observedAt'] ?? $raw['observed_at'])
            : $now;
        if ($observedAt <= 0) {
            $observedAt = $now;
        }
        if ($observedAt > $now) {
            $observedAt = $now;
        }

        $temperature = $raw['temperatureC'] ?? $raw['temperature_c'] ?? null;
        $temperatureC = is_numeric($temperature)
            ? (int) round((float) $temperature)
            : null;
        if ($temperatureC !== null && ($temperatureC < -50 || $temperatureC > 150)) {
            $temperatureC = null;
        }

        $reallocated = self::counter($raw['reallocatedSectors'] ?? $raw['reallocated_sectors'] ?? null);
        $pending = self::counter($raw['pendingSectors'] ?? $raw['pending_sectors'] ?? null);
        $uncorrectable = self::counter($raw['uncorrectableSectors'] ?? $raw['uncorrectable_sectors'] ?? null);
        $media = self::counter($raw['mediaErrors'] ?? $raw['media_errors'] ?? null);
        $critical = self::counter($raw['criticalWarning'] ?? $raw['critical_warning'] ?? null);

        return [
            'name' => $name,
            'model' => self::text($raw['model'] ?? null, 120),
            'serial' => self::text($raw['serial'] ?? null, 120),
            'kind' => $kind,
            'health' => $health,
            'status' => $status,
            'temperatureC' => $temperatureC,
            'reallocatedSectors' => $reallocated,
            'pendingSectors' => $pending,
            'uncorrectableSectors' => $uncorrectable,
            'mediaErrors' => $media,
            'criticalWarning' => $critical,
            'errors' => [
                'reallocatedSectors' => $reallocated,
                'pendingSectors' => $pending,
                'uncorrectableSectors' => $uncorrectable,
                'mediaErrors' => $media,
                'criticalWarning' => $critical,
            ],
            'detail' => self::text($raw['detail'] ?? null, 200),
            'observedAt' => $observedAt,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $drives
     */
    private static function overall(array $drives): string
    {
        if ($drives === []) {
            return 'unknown';
        }
        $statuses = array_column($drives, 'status');
        $failing = collect($drives)->contains(fn (array $d) => ($d['status'] ?? null) === 'supported' && ($d['health'] ?? null) === 'failing');
        if ($failing) {
            return 'failing';
        }
        if (in_array('error', $statuses, true)) {
            return 'error';
        }
        if (in_array('permission_denied', $statuses, true)) {
            return 'permission_denied';
        }
        if (in_array('unsupported', $statuses, true)) {
            return 'unsupported';
        }
        $supported = array_values(array_filter($drives, fn (array $d) => ($d['status'] ?? null) === 'supported'));
        if ($supported !== [] && collect($supported)->every(fn (array $d) => ($d['health'] ?? null) === 'ok')) {
            return 'ok';
        }

        return 'unknown';
    }

    /**
     * @param  list<array<string, mixed>>  $drives
     * @return array{status: string, overall: string, freshness: string, observedAt: string|null, staleAfterSeconds: int, drives: list<array<string, mixed>>}
     */
    private static function result(string $overall, string $freshness, ?int $observedAt, array $drives): array
    {
        return [
            'status' => $overall,
            'overall' => $overall,
            'freshness' => $freshness,
            'observedAt' => $observedAt === null
                ? null
                : CarbonImmutable::createFromTimestamp($observedAt)->toIso8601String(),
            'staleAfterSeconds' => self::FRESH_SECS,
            'drives' => $drives,
        ];
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value));

        return $clean === '' ? null : mb_substr($clean, 0, $max);
    }

    private static function counter(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        return max(0, (int) $value);
    }
}
