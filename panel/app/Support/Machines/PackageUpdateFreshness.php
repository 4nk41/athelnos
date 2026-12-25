<?php

namespace App\Support\Machines;

use App\Models\DaemonJob;
use App\Models\Machine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class PackageUpdateFreshness
{
    public const string CURRENT = 'current';

    public const string STALE = 'stale';

    public const string NEVER = 'never';

    public const string UNKNOWN = 'unknown';

    public const string REFRESH_IDLE = 'idle';

    public const string REFRESH_QUEUED = 'queued';

    public const string REFRESH_RUNNING = 'running';

    public const string REFRESH_FAILED = 'failed';

    public const int OVERDUE_AFTER_HOURS = 20;

    private const int ACTIVE_LIMIT = 20;

    private const int FINISHED_LIMIT = 100;

    /**
     * @param  Collection<int, DaemonJob>|null  $jobs  Package update jobs already loaded for the machine
     * @return array{freshness: array{state: string, reason: string, ageSeconds: int|null, estimated: bool}, refresh: array{state: string, reason: string|null, jobId: string|null}}
     */
    public static function snapshot(Machine $machine, ?Collection $jobs = null): array
    {
        $refresh = self::resolveRefresh($machine, $jobs ?? self::jobsForMachine($machine));

        return [
            'freshness' => self::freshness($machine, $refresh),
            'refresh' => $refresh['payload'],
        ];
    }

    /**
     * Bounded read of the package update jobs needed to describe a refresh.
     * Fleet callers can load these for many machines and pass them into snapshot().
     *
     * @return Collection<int, DaemonJob>
     */
    public static function jobsForMachine(Machine $machine): Collection
    {
        $active = DaemonJob::query()
            ->where('machine_id', $machine->id)
            ->where('kind', 'package_updates')
            ->whereIn('state', ['queued', 'running'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::ACTIVE_LIMIT)
            ->get();

        $finished = DaemonJob::query()
            ->where('machine_id', $machine->id)
            ->where('kind', 'package_updates')
            ->whereIn('state', ['succeeded', 'failed', 'cancelled', 'timed_out', 'refused'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::FINISHED_LIMIT)
            ->get();

        return $active->concat($finished)
            ->unique('id')
            ->filter(fn (DaemonJob $job) => PackageUpdates::isReadJob($job))
            ->values();
    }

    /**
     * @param  array{payload: array{state: string, reason: string|null, jobId: string|null}, failedAt: CarbonImmutable|null, failureReason: string|null}  $refresh
     * @return array{state: string, reason: string, ageSeconds: int|null, estimated: bool}
     */
    private static function freshness(Machine $machine, array $refresh): array
    {
        $now = now();
        $checkedAt = $machine->updates_checked_at;
        $validated = PackageUpdates::validatedAt($machine);
        $invalidated = PackageUpdates::invalidatedAt($machine);
        $invalidatedActive = $invalidated !== null && ($validated === null || $invalidated->gte($validated));
        $estimated = $invalidatedActive;

        if ($checkedAt === null) {
            return ['state' => self::NEVER, 'reason' => 'never_checked', 'ageSeconds' => null, 'estimated' => $estimated];
        }

        $age = max(0, $now->getTimestamp() - $checkedAt->getTimestamp());

        if ($invalidatedActive) {
            return ['state' => self::STALE, 'reason' => 'install_completed', 'ageSeconds' => $age, 'estimated' => true];
        }

        if ($refresh['failedAt'] !== null && ($validated === null || $refresh['failedAt']->gte($validated))) {
            $reason = match ($refresh['failureReason']) {
                'cancelled' => 'refresh_cancelled',
                'invalid_result' => 'refresh_invalid',
                default => 'refresh_failed',
            };

            return ['state' => self::STALE, 'reason' => $reason, 'ageSeconds' => $age, 'estimated' => $estimated];
        }

        if (! $machine->updates_complete) {
            return ['state' => self::UNKNOWN, 'reason' => 'incomplete_result', 'ageSeconds' => $age, 'estimated' => $estimated];
        }

        if (! $machine->isOnline()) {
            return ['state' => self::STALE, 'reason' => 'offline', 'ageSeconds' => $age, 'estimated' => $estimated];
        }

        if ($age > self::OVERDUE_AFTER_HOURS * 3600) {
            return ['state' => self::STALE, 'reason' => 'overdue', 'ageSeconds' => $age, 'estimated' => $estimated];
        }

        return ['state' => self::CURRENT, 'reason' => 'checked_recently', 'ageSeconds' => $age, 'estimated' => $estimated];
    }

    /**
     * @param  Collection<int, DaemonJob>  $jobs
     * @return array{payload: array{state: string, reason: string|null, jobId: string|null}, failedAt: CarbonImmutable|null, failureReason: string|null}
     */
    private static function resolveRefresh(Machine $machine, Collection $jobs): array
    {
        $read = $jobs->filter(fn (DaemonJob $job) => PackageUpdates::isReadJob($job));
        $idle = ['payload' => ['state' => self::REFRESH_IDLE, 'reason' => null, 'jobId' => null], 'failedAt' => null, 'failureReason' => null];

        $pending = $read
            ->filter(fn (DaemonJob $job) => in_array($job->state, ['queued', 'running'], true) && ! $job->isStale())
            ->sortByDesc(fn (DaemonJob $job) => self::candidateTime($job)->format('U.u'))
            ->first();

        $evidence = PackageUpdates::validatedAt($machine);
        $latest = $read
            ->map(function (DaemonJob $job) {
                $active = in_array($job->state, ['queued', 'running'], true);
                if ($active && ! $job->isStale()) {
                    return null;
                }
                $at = self::candidateTime($job);

                if ($active) {
                    return ['job' => $job, 'at' => $at, 'reason' => 'stale', 'failed' => true];
                }
                if ($job->state === 'succeeded') {
                    if (PackageUpdates::supportsReadResult($job->result)) {
                        return ['job' => $job, 'at' => $at, 'reason' => null, 'failed' => false];
                    }

                    return ['job' => $job, 'at' => $at, 'reason' => 'invalid_result', 'failed' => true];
                }
                if (! in_array($job->state, ['failed', 'cancelled', 'timed_out', 'refused'], true)) {
                    return null;
                }
                $reason = match ($job->state) {
                    'cancelled' => 'cancelled',
                    'timed_out' => 'timed_out',
                    'refused' => 'refused',
                    default => 'failed',
                };

                return ['job' => $job, 'at' => $at, 'reason' => $reason, 'failed' => true];
            })
            ->filter()
            ->sortByDesc(fn (array $candidate) => $candidate['at']->format('U.u'))
            ->first();

        $failure = $latest !== null && $latest['failed'] && ($evidence === null || $latest['at']->gte($evidence))
            ? $latest
            : null;

        if ($pending !== null) {
            return [
                'payload' => ['state' => $pending->state === 'queued' ? self::REFRESH_QUEUED : self::REFRESH_RUNNING, 'reason' => null, 'jobId' => $pending->id],
                'failedAt' => $failure['at'] ?? null,
                'failureReason' => $failure['reason'] ?? null,
            ];
        }

        if ($failure === null) {
            return $idle;
        }

        return [
            'payload' => ['state' => self::REFRESH_FAILED, 'reason' => $failure['reason'], 'jobId' => $failure['job']->id],
            'failedAt' => $failure['at'],
            'failureReason' => $failure['reason'],
        ];
    }

    private static function candidateTime(DaemonJob $job): CarbonImmutable
    {
        $at = in_array($job->state, ['queued', 'running'], true)
            ? ($job->updated_at ?? $job->created_at ?? now())
            : ($job->finished_at ?? $job->updated_at ?? $job->created_at ?? now());

        return CarbonImmutable::instance($at);
    }
}
