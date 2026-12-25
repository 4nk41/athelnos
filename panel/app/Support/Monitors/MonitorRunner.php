<?php

namespace App\Support\Monitors;

use App\Models\Activity;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorIncident;
use App\Support\StatusPages\StatusSubscriptions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class MonitorRunner
{
    public const BATCH = 50;

    public const CERTIFICATE_EVERY_HOURS = 6;

    public function __construct(
        private readonly MonitorProbe $probe,
        private readonly MonitorAlerts $alerts,
    ) {}

    public function runDue(): int
    {
        $due = $this->due();

        foreach ($due->chunk(self::BATCH) as $batch) {
            $this->run($batch);
        }

        return $due->count();
    }

    /**
     * Run due monitors for the scheduler lane. Only this path advances
     * last_scheduled_check_at and the next scheduled due time.
     */
    public function runDueScheduled(): int
    {
        $persisted = 0;

        foreach ($this->due()->chunk(self::BATCH) as $batch) {
            $persisted += $this->execute($batch, scheduled: true, requireAllResults: true);
        }

        return $persisted;
    }

    /** @return Collection<int, Monitor> */
    private function due(): Collection
    {
        return Monitor::query()
            ->with('workspace')
            ->where('paused', false)
            ->where(fn ($q) => $q->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()))
            ->orderBy('next_check_at')
            ->limit(1000)
            ->get()
            ->filter(fn (Monitor $m) => $m->workspace->isActive())
            ->values();
    }

    /**
     * @param  Collection<int, Monitor>  $monitors
     */
    public function run(Collection $monitors): void
    {
        $this->execute($monitors, scheduled: false, requireAllResults: false);
    }

    /**
     * @param  Collection<int, Monitor>  $monitors
     */
    private function execute(Collection $monitors, bool $scheduled, bool $requireAllResults): int
    {
        $heartbeats = $monitors->filter(fn (Monitor $monitor) => $monitor->isHeartbeat())->values();
        $probes = $monitors->reject(fn (Monitor $monitor) => $monitor->isHeartbeat())->values();
        $persisted = 0;
        $missing = 0;

        foreach ($heartbeats as $monitor) {
            if ($this->applyHeartbeat($monitor, $scheduled)) {
                $persisted++;
            }
        }

        if ($probes->isEmpty()) {
            return $persisted;
        }

        $results = $this->probe->check($probes);

        foreach ($probes as $monitor) {
            if (isset($results[$monitor->id])) {
                if ($this->applyResult($monitor, $results[$monitor->id], $scheduled)) {
                    $persisted++;
                }
            } else {
                $missing++;
            }
        }

        if ($requireAllResults && $missing > 0) {
            throw new RuntimeException("Monitor runner returned no result for {$missing} due monitor(s).");
        }

        return $persisted;
    }

    public function applyHeartbeat(Monitor $monitor, bool $scheduled = false): bool
    {
        $now = now();
        $wasDown = false;
        $goesDown = false;
        $incident = null;
        $missing = false;
        $cause = null;

        $written = DB::transaction(function () use ($monitor, $scheduled, $now, &$wasDown, &$goesDown, &$incident, &$missing, &$cause): bool {
            if ($scheduled) {
                $fresh = Monitor::query()->whereKey($monitor->getKey())->lockForUpdate()->first();
                if ($fresh === null || $fresh->paused || ! $fresh->isHeartbeat()
                    || ($fresh->next_check_at !== null && $fresh->next_check_at->gt($now))) {
                    return false;
                }
                if ($fresh->last_heartbeat_at?->toIso8601String() !== $monitor->last_heartbeat_at?->toIso8601String()
                    || $fresh->last_heartbeat_result !== $monitor->last_heartbeat_result
                    || (int) $fresh->cadence_seconds !== (int) $monitor->cadence_seconds
                    || (int) $fresh->grace_seconds !== (int) $monitor->grace_seconds) {
                    return false;
                }
                $monitor->setRawAttributes($fresh->getAttributes(), true);
            }

            $state = $monitor->heartbeatState($now);
            $wasDown = $monitor->status === 'down';

            if ($monitor->paused || $state === 'paused') {
                return false;
            }

            if ($state === 'never' || $state === 'disabled') {
                if ($monitor->status !== 'pending' || $monitor->failures !== 0 || $monitor->last_error !== null) {
                    $monitor->forceFill(['status' => 'pending', 'failures' => 0, 'last_error' => null])->save();
                }
                $monitor->forceFill(['next_check_at' => $now->copy()->addSeconds($monitor->heartbeatCadence())])->save();

                return true;
            }

            if ($state === 'ok' || $state === 'late') {
                $changed = $monitor->status !== 'up';
                if ($changed) {
                    $monitor->status = 'up';
                    $monitor->status_changed_at = $now;
                }
                $monitor->failures = 0;
                $monitor->last_error = null;

                $last = $monitor->last_heartbeat_at ?? $now;
                $next = $state === 'late'
                    ? $last->copy()->addSeconds($monitor->heartbeatCadence() + $monitor->heartbeatGrace() + 1)
                    : $last->copy()->addSeconds($monitor->heartbeatCadence() + 1);
                if ($next->lte($now)) {
                    $next = $now->copy()->addSeconds(max(1, $monitor->heartbeatCadence()));
                }
                $monitor->next_check_at = $next;
                $monitor->save();

                if ($wasDown) {
                    $incident = $monitor->openIncident()->first();
                    $incident?->update(['resolved_at' => $now]);
                    Activity::system($monitor->workspace_id, 'monitor.up', $monitor->name, $monitor->machine_id ? $monitor->machine : null, [
                        'monitor_id' => $monitor->id,
                        'heartbeat' => true,
                        'seconds' => $incident ? (int) $incident->started_at->diffInSeconds($now) : null,
                    ]);
                }

                return true;
            }

            $missing = $state === 'missing';
            $cause = $missing
                ? 'No heartbeat received since '.($monitor->last_heartbeat_at?->toIso8601String() ?? 'the last report').'.'
                : mb_substr($monitor->last_heartbeat_message ?? 'Heartbeat reported a failure.', 0, 300);

            if ($monitor->status !== 'down') {
                $monitor->status = 'down';
                $monitor->status_changed_at = $now;
                $monitor->failures = max(1, $monitor->failures + 1);
                $monitor->last_error = $cause;
                $monitor->next_check_at = $now->copy()->addSeconds(max(30, min($monitor->heartbeatCadence(), 300)));
                $monitor->save();
                $goesDown = true;

                $incident = $monitor->incidents()->create([
                    'started_at' => $now,
                    'cause' => $cause,
                ]);

                if ($missing) {
                    MonitorCheck::query()->create([
                        'monitor_id' => $monitor->id,
                        'checked_at' => $now,
                        'ok' => false,
                        'response_ms' => null,
                        'status_code' => null,
                        'error' => mb_substr($cause, 0, 300),
                    ]);
                    $monitor->recordDay(false, null, $now);
                    $monitor->save();
                }

                Activity::system($monitor->workspace_id, 'monitor.down', $monitor->name, $monitor->machine_id ? $monitor->machine : null, [
                    'monitor_id' => $monitor->id,
                    'heartbeat' => true,
                    'cause' => $cause,
                    'missing' => $missing,
                ]);
            } else {
                if ($monitor->last_error === null || $monitor->last_error !== $cause) {
                    $monitor->last_error = $cause;
                }
                $monitor->next_check_at = $now->copy()->addSeconds(max(30, min($monitor->heartbeatCadence(), 300)));
                $monitor->save();
            }

            return true;
        });

        if (! $written) {
            return false;
        }

        if ($wasDown && $goesDown === false && $incident === null && $monitor->status === 'up') {
            $this->alerts->heartbeatRecovered($monitor, null);
            $this->tellSubscribers($monitor, null, down: false);
        } elseif ($wasDown && $monitor->status === 'up') {
            $this->alerts->heartbeatRecovered($monitor, $incident);
            $this->tellSubscribers($monitor, $incident, down: false);
        } elseif ($goesDown && $incident !== null) {
            $this->alerts->heartbeatDown($monitor, $incident, $missing);
            $this->tellSubscribers($monitor, $incident, down: true);
        }

        return true;
    }

    public function apply(Monitor $monitor, ProbeResult $result): void
    {
        $this->applyResult($monitor, $result, scheduled: false);
    }

    private function applyResult(Monitor $monitor, ProbeResult $result, bool $scheduled): bool
    {
        $now = now();
        $wasDown = false;
        $goesDown = false;
        $incident = null;

        // Keep the check row and the monitor state it proves in one database
        // transaction. Notification and status-page network calls run after the
        // commit, so a slow or failing webhook cannot roll back recorded history.
        $written = DB::transaction(function () use ($monitor, $result, $scheduled, $now, &$wasDown, &$goesDown, &$incident): bool {
            if ($scheduled) {
                $fresh = Monitor::query()->whereKey($monitor->getKey())->lockForUpdate()->first();
                if ($fresh === null
                    || $fresh->paused
                    || ($fresh->next_check_at !== null && $fresh->next_check_at->gt($now))
                    || ! $this->sameCheckSemantics($fresh, $monitor)) {
                    return false;
                }
                $monitor->setRawAttributes($fresh->getAttributes(), true);
            }

            MonitorCheck::query()->create([
                'monitor_id' => $monitor->id,
                'checked_at' => $now,
                'ok' => $result->ok,
                'response_ms' => $result->responseMs,
                'status_code' => $result->statusCode,
                'error' => $result->error,
                'details' => $result->details === [] ? null : $result->details,
            ]);

            $monitor->recordDay($result->ok, $result->responseMs, $now);
            $monitor->last_checked_at = $now;
            $monitor->last_response_ms = $result->responseMs;
            $monitor->last_error = $result->error;
            if ($scheduled) {
                $monitor->last_scheduled_check_at = $now;
            }

            if ($result->ok) {
                $wasDown = $monitor->status === 'down';
                if ($monitor->status !== 'up') {
                    $monitor->status = 'up';
                    $monitor->status_changed_at = $now;
                }
                $monitor->failures = 0;
                if ($scheduled) {
                    $monitor->next_check_at = $now->copy()->addSeconds($monitor->interval_seconds);
                }
                $monitor->save();

                if ($wasDown) {
                    $incident = $monitor->openIncident()->first();
                    $incident?->update(['resolved_at' => $now]);
                    Activity::system($monitor->workspace_id, 'monitor.up', $monitor->name, $monitor->machine_id ? $monitor->machine : null, [
                        'monitor_id' => $monitor->id,
                        'seconds' => $incident ? (int) $incident->started_at->diffInSeconds($now) : null,
                    ]);
                }
            } else {
                $monitor->failures++;
                $confirmed = $monitor->failures >= Monitor::CONFIRM_AFTER;
                $goesDown = $confirmed && $monitor->status !== 'down';

                if ($goesDown) {
                    $monitor->status = 'down';
                    $monitor->status_changed_at = $now;
                }
                if ($scheduled) {
                    $monitor->next_check_at = $now->copy()->addSeconds($confirmed ? $monitor->interval_seconds : min(30, $monitor->interval_seconds));
                }
                $monitor->save();

                if ($goesDown) {
                    $incident = $monitor->incidents()->create([
                        'started_at' => $now,
                        'cause' => $result->error ?? 'Check failed.',
                    ]);
                    Activity::system($monitor->workspace_id, 'monitor.down', $monitor->name, $monitor->machine_id ? $monitor->machine : null, [
                        'monitor_id' => $monitor->id,
                        'cause' => $incident->cause,
                    ]);
                }
            }

            return true;
        });

        if (! $written) {
            return false;
        }

        if ($result->ok && $wasDown) {
            $this->alerts->recovered($monitor, $incident);
            $this->tellSubscribers($monitor, $incident, down: false);
        } elseif (! $result->ok && $goesDown && $incident !== null) {
            $this->alerts->down($monitor, $incident);
            $this->tellSubscribers($monitor, $incident, down: true);
        }

        $this->certificate($monitor);

        return true;
    }

    private function sameCheckSemantics(Monitor $fresh, Monitor $probed): bool
    {
        foreach ([
            'type', 'url', 'host', 'port', 'expected_status', 'keyword',
            'expected_header_name', 'expected_header_value', 'follow_redirects',
            'expected_redirect_location', 'expected_final_url', 'expected_final_origin',
            'dns_record_type', 'expected_dns_value',
            'cadence_seconds', 'grace_seconds',
            'interval_seconds', 'timeout_seconds',
        ] as $field) {
            if ($fresh->getAttribute($field) !== $probed->getAttribute($field)) {
                return false;
            }
        }

        return true;
    }

    private function tellSubscribers(Monitor $monitor, ?MonitorIncident $incident, bool $down): void
    {
        if ($monitor->machine?->inMaintenance()) {
            return;
        }
        StatusSubscriptions::outage($monitor, $incident, $down);
    }

    private function certificate(Monitor $monitor): void
    {
        if (! config('monitors.check_certificates') || ! $monitor->isHttps()) {
            return;
        }
        if ($monitor->ssl_checked_at !== null && $monitor->ssl_checked_at->gt(now()->subHours(self::CERTIFICATE_EVERY_HOURS))) {
            return;
        }

        $expires = $this->probe->certificateExpiry($monitor);
        $monitor->ssl_checked_at = now();
        if ($expires !== null) {
            $monitor->ssl_expires_at = $expires;
        }

        $soon = $monitor->ssl_expires_at !== null && $monitor->ssl_expires_at->lt(now()->addDays(Monitor::SSL_WARN_DAYS));
        if (! $soon) {
            $monitor->ssl_alerted_at = null;
        } elseif ($monitor->ssl_alerted_at === null && ! $monitor->muted()) {
            $this->alerts->certificateExpiring($monitor);
        }

        $monitor->save();
    }
}
