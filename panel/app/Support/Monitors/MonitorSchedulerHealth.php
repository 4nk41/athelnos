<?php

namespace App\Support\Monitors;

use App\Support\SchedulerHeartbeat;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Read-only view of the scheduler tick and the monitors:run --scheduled lane.
 *
 * The generic scheduler tick keeps using SchedulerHeartbeat::KEY. Scheduled
 * monitor runs share only timestamps in one cache entry, so the web, MCP and
 * scheduler processes see the same state on a shared cache (Redis in the
 * Compose stack). Reads never throw: a missing or unreadable cache is unknown.
 */
final class MonitorSchedulerHealth
{
    public const string SUMMARY_KEY = 'system:monitor-scheduler-summary';

    /** The generic tick runs every minute; allow three missed ticks. */
    public const int SCHEDULER_TICK_STALE_AFTER_SECONDS = 180;

    /** The scheduled monitor lane runs every 30 seconds; allow four missed runs. */
    public const int SCHEDULED_RUN_STALE_AFTER_SECONDS = 120;

    private const string STARTED = 'startedAt';

    private const string SUCCESS = 'successfulAt';

    private const string FAILURE = 'failedAt';

    private const string OUTCOME = 'lastOutcome';

    /**
     * @return array{
     *     scheduler: 'healthy'|'stale'|'unknown',
     *     probe: 'healthy'|'stale'|'unknown'|'failed',
     *     lastTickAt: string|null,
     *     lastStartedAt: string|null,
     *     lastSuccessfulRunAt: string|null,
     *     lastFailedRunAt: string|null
     * }
     */
    public static function snapshot(): array
    {
        $now = now()->getTimestamp();
        $tick = self::tick();
        $summary = self::summary();

        $started = self::timestamp($summary[self::STARTED] ?? null);
        $successful = self::timestamp($summary[self::SUCCESS] ?? null);
        $failed = self::timestamp($summary[self::FAILURE] ?? null);

        $scheduler = match (true) {
            $tick === null => 'unknown',
            $now - $tick <= self::SCHEDULER_TICK_STALE_AFTER_SECONDS => 'healthy',
            default => 'stale',
        };

        $probe = self::probe($summary, $now, $successful, $failed, $started);

        return [
            'scheduler' => $scheduler,
            'probe' => $probe,
            'lastTickAt' => self::iso($tick),
            'lastStartedAt' => self::iso($started),
            'lastSuccessfulRunAt' => self::iso($successful),
            'lastFailedRunAt' => self::iso($failed),
        ];
    }

    public static function recordStarted(): void
    {
        self::record(self::STARTED);
    }

    public static function recordSuccess(): void
    {
        self::record(self::SUCCESS, 'success');
    }

    public static function recordFailure(): void
    {
        self::record(self::FAILURE, 'failure');
    }

    /**
     * @param  array<string, mixed>|null  $summary
     * @return 'healthy'|'stale'|'unknown'|'failed'
     */
    private static function probe(?array $summary, int $now, ?int $successful, ?int $failed, ?int $started): string
    {
        if ($summary === null) {
            return 'unknown';
        }

        if ($successful === null && $failed === null) {
            if ($started !== null && $now - $started > self::SCHEDULED_RUN_STALE_AFTER_SECONDS) {
                return 'stale';
            }

            return 'unknown';
        }

        $outcome = is_string($summary[self::OUTCOME] ?? null) ? $summary[self::OUTCOME] : null;

        // Prefer the explicit outcome so a success and a failure in the same
        // second resolve in the order they happened. Older entries without it
        // fall back to the later timestamp, with a tie treated as a failure.
        $failure = match ($outcome) {
            'success' => false,
            'failure' => true,
            default => $failed !== null && ($successful === null || $failed >= $successful),
        };

        $completed = $failure ? $failed : $successful;
        if ($completed === null) {
            return 'unknown';
        }

        return $now - $completed > self::SCHEDULED_RUN_STALE_AFTER_SECONDS
            ? 'stale'
            : ($failure ? 'failed' : 'healthy');
    }

    private static function tick(): ?int
    {
        try {
            $value = Cache::get(SchedulerHeartbeat::KEY);
        } catch (Throwable) {
            return null;
        }

        if (! is_numeric($value) || (int) $value <= 0) {
            return null;
        }

        return (int) $value;
    }

    /** @return array<string, mixed>|null */
    private static function summary(): ?array
    {
        try {
            $value = Cache::get(self::SUMMARY_KEY);
        } catch (Throwable) {
            return null;
        }

        return is_array($value) ? $value : null;
    }

    private static function record(string $field, ?string $outcome = null): void
    {
        try {
            $summary = Cache::get(self::SUMMARY_KEY);
            $summary = is_array($summary) ? $summary : [];
            $summary[$field] = now()->timestamp;
            if ($outcome !== null) {
                $summary[self::OUTCOME] = $outcome;
            }
            Cache::forever(self::SUMMARY_KEY, $summary);
        } catch (Throwable) {
            // Health reporting must not stop monitoring when the cache is down.
        }
    }

    private static function timestamp(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private static function iso(?int $timestamp): ?string
    {
        return $timestamp === null
            ? null
            : CarbonImmutable::createFromTimestamp($timestamp, config('app.timezone'))->toIso8601String();
    }
}
