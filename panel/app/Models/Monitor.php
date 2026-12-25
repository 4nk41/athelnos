<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property int $workspace_id
 * @property int|null $machine_id
 * @property string $name
 * @property string $type
 * @property string|null $url
 * @property string|null $host
 * @property int|null $port
 * @property int $interval_seconds
 * @property int|null $cadence_seconds
 * @property int|null $grace_seconds
 * @property string|null $heartbeat_token_hash
 * @property CarbonImmutable|null $last_heartbeat_at
 * @property string|null $last_heartbeat_result
 * @property string|null $last_heartbeat_source
 * @property string|null $last_heartbeat_message
 * @property int $timeout_seconds
 * @property int|null $expected_status
 * @property string|null $keyword
 * @property string|null $expected_header_name
 * @property string|null $expected_header_value
 * @property bool $follow_redirects
 * @property string|null $expected_redirect_location
 * @property string|null $expected_final_url
 * @property string|null $expected_final_origin
 * @property string|null $dns_record_type
 * @property string|null $expected_dns_value
 * @property bool $paused
 * @property bool $alerts
 * @property string $status
 * @property int $failures
 * @property CarbonImmutable|null $next_check_at
 * @property CarbonImmutable|null $last_checked_at
 * @property CarbonImmutable|null $last_scheduled_check_at
 * @property int|null $last_response_ms
 * @property string|null $last_error
 * @property CarbonImmutable|null $status_changed_at
 * @property CarbonImmutable|null $ssl_expires_at
 * @property CarbonImmutable|null $ssl_checked_at
 * @property CarbonImmutable|null $ssl_alerted_at
 * @property array<string, array{0: int, 1: int, 2: int}>|null $daily
 * @property CarbonImmutable|null $muted_until
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Workspace $workspace
 * @property-read Machine|null $machine
 */
class Monitor extends Model
{
    public const TYPES = ['http', 'tcp', 'dns', 'heartbeat'];

    public const DNS_RECORD_TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT'];

    public const INTERVALS = [30, 60, 180, 300, 600, 1800];

    public const CONFIRM_AFTER = 2;

    public const DAYS = 90;

    public const SSL_WARN_DAYS = 14;

    /** Allowed scheduler delay before a proven check is considered old. */
    public const SCHEDULER_SLACK_SECONDS = 30;

    protected $guarded = ['id', 'workspace_id', 'daily', 'heartbeat_token_hash'];

    protected $hidden = ['heartbeat_token_hash'];

    protected function casts(): array
    {
        return [
            'paused' => 'boolean',
            'alerts' => 'boolean',
            'follow_redirects' => 'boolean',
            'next_check_at' => 'datetime',
            'last_checked_at' => 'datetime',
            'last_scheduled_check_at' => 'datetime',
            'status_changed_at' => 'datetime',
            'ssl_expires_at' => 'datetime',
            'ssl_checked_at' => 'datetime',
            'ssl_alerted_at' => 'datetime',
            'muted_until' => 'datetime',
            'cadence_seconds' => 'integer',
            'grace_seconds' => 'integer',
            'last_heartbeat_at' => 'datetime',
            'daily' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @return BelongsTo<Machine, $this>
     */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    /**
     * @return HasMany<MonitorCheck, $this>
     */
    public function checks(): HasMany
    {
        return $this->hasMany(MonitorCheck::class);
    }

    /**
     * @return HasMany<MonitorIncident, $this>
     */
    public function incidents(): HasMany
    {
        return $this->hasMany(MonitorIncident::class);
    }

    /**
     * @return HasOne<MonitorIncident, $this>
     */
    public function openIncident(): HasOne
    {
        return $this->hasOne(MonitorIncident::class)->whereNull('resolved_at')->latest('started_at');
    }

    public function muted(): bool
    {
        return ($this->muted_until !== null && $this->muted_until->isFuture())
            || ($this->machine_id !== null && $this->machine?->inMaintenance());
    }

    public function isHeartbeat(): bool
    {
        return $this->type === 'heartbeat';
    }

    public function heartbeatCadence(): int
    {
        return max(1, (int) ($this->cadence_seconds ?: $this->interval_seconds ?: 60));
    }

    public function heartbeatGrace(): int
    {
        return max(0, (int) ($this->grace_seconds ?? 0));
    }

    public function heartbeatConfigured(): bool
    {
        return $this->isHeartbeat() && is_string($this->heartbeat_token_hash) && $this->heartbeat_token_hash !== '' && $this->cadence_seconds !== null;
    }

    public function heartbeatState(?CarbonInterface $at = null): string
    {
        if ($this->paused) {
            return 'paused';
        }
        if (! $this->isHeartbeat()) {
            return $this->status;
        }
        if (! $this->heartbeatConfigured()) {
            return 'disabled';
        }
        if ($this->last_heartbeat_at === null) {
            return 'never';
        }
        if ($this->last_heartbeat_result === 'fail') {
            return 'failed';
        }

        $now = $at ?? now();
        $last = $this->last_heartbeat_at->getTimestamp();
        $cadence = $this->heartbeatCadence();
        $grace = $this->heartbeatGrace();

        if ($now->getTimestamp() <= $last + $cadence) {
            return 'ok';
        }
        if ($now->getTimestamp() <= $last + $cadence + $grace) {
            return 'late';
        }

        return 'missing';
    }

    public function freshnessAt(): ?CarbonImmutable
    {
        return $this->isHeartbeat()
            ? $this->last_heartbeat_at
            : $this->last_checked_at;
    }

    public function heartbeatCadenceLabel(): string
    {
        $seconds = $this->heartbeatCadence();

        return match (true) {
            $seconds < 60 => "{$seconds} s",
            $seconds % 3600 === 0 => ($seconds / 3600).' h',
            $seconds % 60 === 0 => ($seconds / 60).' min',
            default => "{$seconds} s",
        };
    }

    public function target(): string
    {
        if ($this->type === 'dns') {
            return (string) $this->host;
        }
        if ($this->isHeartbeat()) {
            return 'Heartbeat every '.$this->heartbeatCadenceLabel();
        }

        return $this->type === 'tcp' ? "{$this->host}:{$this->port}" : (string) $this->url;
    }

    public function isHttps(): bool
    {
        return $this->type === 'http' && str_starts_with(strtolower((string) $this->url), 'https://');
    }

    /**
     * Freshness window for a scheduled result: two configured intervals plus
     * scheduler slack and the monitor's own probe timeout.
     */
    public function scheduledFreshnessSeconds(): int
    {
        return 2 * (int) $this->interval_seconds
            + self::SCHEDULER_SLACK_SECONDS
            + (int) $this->timeout_seconds;
    }

    /**
     * Status shown to callers that need proven freshness, without changing the
     * stored debounced status (which stays the last persisted probe outcome).
     *
     * Only a successful scheduled run advances last_scheduled_check_at, so a
     * legacy, manual-only or webhook/workflow result never proves freshness.
     * New, resumed or reconfigured monitors get a grace window anchored at
     * next_check_at (or creation) before falling back to unknown or stale.
     */
    public function currentStatus(?CarbonInterface $at = null): string
    {
        if ($this->paused) {
            return 'paused';
        }
        if ($this->isHeartbeat()) {
            return match ($this->heartbeatState($at)) {
                'ok' => 'up',
                'late' => 'late',
                'failed', 'missing' => 'down',
                'never' => 'pending',
                'disabled' => 'disabled',
                default => 'pending',
            };
        }

        $now = ($at ?? now())->getTimestamp();
        $freshness = $this->scheduledFreshnessSeconds();

        if ($this->last_scheduled_check_at !== null) {
            return $now - $this->last_scheduled_check_at->getTimestamp() > $freshness
                ? 'stale'
                : (string) $this->status;
        }

        if ($this->next_check_at !== null) {
            if ($now - $this->next_check_at->getTimestamp() <= $freshness) {
                return 'pending';
            }

            return in_array($this->status, ['up', 'down'], true) || $this->last_checked_at !== null
                ? 'stale'
                : 'unknown';
        }

        if ($this->last_checked_at === null && in_array($this->status, ['up', 'down'], true)) {
            return (string) $this->status;
        }

        if ($this->created_at !== null && $now - $this->created_at->getTimestamp() <= $freshness) {
            return 'pending';
        }

        if ($this->last_checked_at !== null) {
            if ($now - $this->last_checked_at->getTimestamp() > $freshness) {
                return 'stale';
            }

            return in_array($this->status, ['up', 'down'], true) ? (string) $this->status : 'pending';
        }

        return in_array($this->status, ['up', 'down'], true) ? 'stale' : 'unknown';
    }

    public function recordDay(bool $ok, ?int $ms, ?CarbonInterface $at = null): void
    {
        $at ??= now();
        $daily = $this->daily ?? [];
        $day = $at->toDateString();
        [$checks, $passed, $total] = $daily[$day] ?? [0, 0, 0];
        $daily[$day] = [$checks + 1, $passed + ($ok ? 1 : 0), $total + ($ok ? (int) $ms : 0)];

        $cutoff = $at->copy()->subDays(self::DAYS - 1)->toDateString();
        $daily = array_filter($daily, fn (string $d) => $d >= $cutoff, ARRAY_FILTER_USE_KEY);
        ksort($daily);

        $this->daily = $daily;
    }

    public function uptime(int $days): ?float
    {
        $cutoff = now()->subDays($days - 1)->toDateString();
        $checks = 0;
        $ok = 0;

        foreach ($this->daily ?? [] as $day => [$c, $o]) {
            if ($day >= $cutoff) {
                $checks += $c;
                $ok += $o;
            }
        }

        return $checks === 0 ? null : round($ok / $checks * 100, 3);
    }

    /** @return list<array{day: string, percent: float|null}> */
    public function days(int $days): array
    {
        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = now()->subDays($i)->toDateString();
            [$checks, $ok] = $this->daily[$day] ?? [0, 0];
            $out[] = ['day' => $day, 'percent' => $checks === 0 ? null : round($ok / $checks * 100, 2)];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function toPageProps(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type,
            'url' => $this->url,
            'host' => $this->host,
            'port' => $this->port,
            'target' => $this->target(),
            'machineId' => $this->machine_id,
            'interval' => $this->interval_seconds,
            'timeout' => $this->timeout_seconds,
            'expectedStatus' => $this->expected_status,
            'keyword' => $this->keyword,
            'expectedHeaderName' => $this->expected_header_name,
            'expectedHeaderValue' => $this->expected_header_value,
            'followRedirects' => (bool) $this->follow_redirects,
            'expectedRedirectLocation' => $this->expected_redirect_location,
            'expectedFinalUrl' => $this->expected_final_url,
            'expectedFinalOrigin' => $this->expected_final_origin,
            'dnsRecordType' => $this->dns_record_type,
            'expectedDnsValue' => $this->expected_dns_value,
            'paused' => $this->paused,
            'alerts' => $this->alerts,
            'status' => $this->paused ? 'paused' : $this->status,
            'since' => $this->status_changed_at?->toIso8601String(),
            'lastCheckedAt' => $this->freshnessAt()?->toIso8601String(),
            'responseMs' => $this->last_response_ms,
            'error' => $this->last_error,
            'sslExpiresAt' => $this->ssl_expires_at?->toIso8601String(),
            'mutedUntil' => $this->muted_until?->isFuture() ? $this->muted_until->toIso8601String() : null,
            'uptime30' => $this->uptime(30),
            'days' => array_column($this->days(30), 'percent'),
            'cadence' => $this->isHeartbeat() ? $this->heartbeatCadence() : null,
            'grace' => $this->isHeartbeat() ? $this->heartbeatGrace() : null,
            'heartbeatState' => $this->isHeartbeat() ? $this->heartbeatState() : null,
            'lastHeartbeatAt' => $this->last_heartbeat_at?->toIso8601String(),
            'lastHeartbeatResult' => $this->last_heartbeat_result,
            'lastHeartbeatSource' => $this->last_heartbeat_source,
            'lastHeartbeatMessage' => $this->last_heartbeat_message,
            'heartbeatTokenSet' => $this->isHeartbeat() ? $this->heartbeatConfigured() : false,
            'heartbeatEndpoint' => $this->isHeartbeat() ? url('/api/heartbeat') : null,
        ];
    }
}
