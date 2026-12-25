<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * A queued monitor alert for one channel and target. Rows are unique by their
 * dedupe key, claimed with a lease before sending, and kept for a short while
 * so recent alert delivery can be shown without keeping an endless history.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int|null $monitor_id
 * @property string $event
 * @property string|null $severity
 * @property string $channel
 * @property string $target
 * @property string|null $target_type
 * @property string|null $target_key
 * @property string $dedupe_key
 * @property array<string, mixed> $payload
 * @property string $state
 * @property int $attempts
 * @property CarbonImmutable|null $next_attempt_at
 * @property CarbonImmutable|null $claimed_at
 * @property CarbonImmutable|null $lease_expires_at
 * @property string|null $reason_code
 * @property string|null $reason
 * @property CarbonImmutable|null $accepted_at
 * @property CarbonImmutable|null $acknowledged_at
 * @property int|null $acknowledged_by
 * @property CarbonImmutable|null $escalate_at
 * @property CarbonImmutable|null $escalated_at
 * @property int $escalation_level
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Workspace $workspace
 * @property-read Monitor|null $monitor
 * @property-read User|null $acknowledgedBy
 */
class AlertDelivery extends Model
{
    use MassPrunable;

    public const string QUEUED = 'queued';

    public const string SENDING = 'sending';

    public const string ACCEPTED = 'accepted';

    public const string FAILED = 'failed';

    public const string SKIPPED = 'skipped';

    public const int MAX_ATTEMPTS = 5;

    /** @var list<int> */
    public const array BACKOFF = [60, 300, 900, 3600];

    public const int LEASE_SECONDS = 120;

    public const int KEEP_DAYS = 30;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'target' => 'encrypted',
            'payload' => 'encrypted:array',
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'claimed_at' => 'datetime',
            'lease_expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'escalate_at' => 'datetime',
            'escalated_at' => 'datetime',
            'escalation_level' => 'integer',
        ];
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<Monitor, $this> */
    public function monitor(): BelongsTo
    {
        return $this->belongsTo(Monitor::class);
    }

    /** @return BelongsTo<User, $this> */
    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(self::KEEP_DAYS));
    }

    public static function claim(int $id): ?self
    {
        $now = now();
        $affected = static::query()
            ->whereKey($id)
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->where(function (Builder $query) use ($now): void {
                $query->where(function (Builder $query) use ($now): void {
                    $query->where('state', self::QUEUED)
                        ->where(fn (Builder $q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now));
                })->orWhere(function (Builder $query) use ($now): void {
                    $query->where('state', self::SENDING)
                        ->whereNotNull('lease_expires_at')
                        ->where('lease_expires_at', '<=', $now);
                });
            })
            ->update([
                'state' => self::SENDING,
                'attempts' => DB::raw('attempts + 1'),
                'claimed_at' => $now,
                'lease_expires_at' => $now->copy()->addSeconds(self::LEASE_SECONDS),
                'updated_at' => $now,
            ]);

        return $affected === 1 ? static::query()->find($id) : null;
    }

    public function displayTarget(bool $manager = false): string
    {
        $target = (string) $this->target;
        if ($manager) {
            return $target;
        }

        return match ($this->channel) {
            'mail' => self::redactEmail($target),
            'webhook' => self::redactUrl($target),
            default => self::redactChatTarget($target),
        };
    }

    /** @return list<array<string, mixed>> */
    public static function history(int $workspaceId, ?int $monitorId = null, bool $manager = false, int $limit = 20): array
    {
        $limit = min(max($limit, 1), 100);

        return array_values(
            static::query()
                ->where('workspace_id', $workspaceId)
                ->when($monitorId !== null, fn (Builder $query) => $query->where('monitor_id', $monitorId))
                ->latest('id')
                ->limit($limit)
                ->get()
                ->map(function (self $delivery) use ($manager): array {
                    $target = $delivery->displayTarget($manager);
                    $reason = $delivery->reason;
                    if (! $manager && is_string($reason)) {
                        $reason = self::redactReason($reason, (string) $delivery->target, $target);
                    }

                    return [
                        'id' => $delivery->id,
                        'monitorId' => $delivery->monitor_id,
                        'event' => $delivery->event,
                        'severity' => $delivery->severity,
                        'channel' => $delivery->channel,
                        'target' => $target,
                        'targetType' => $delivery->target_type,
                        'targetKey' => $delivery->target_key,
                        'state' => $delivery->state,
                        'attempts' => $delivery->attempts,
                        'reasonCode' => $delivery->reason_code,
                        'reason' => $reason,
                        'queuedAt' => $delivery->created_at?->toIso8601String(),
                        'nextAttemptAt' => $delivery->next_attempt_at?->toIso8601String(),
                        'acceptedAt' => $delivery->accepted_at?->toIso8601String(),
                        'acknowledgedAt' => $delivery->acknowledged_at?->toIso8601String(),
                        'acknowledgedBy' => $delivery->acknowledged_by,
                        'escalateAt' => $delivery->escalate_at?->toIso8601String(),
                        'escalatedAt' => $delivery->escalated_at?->toIso8601String(),
                        'escalationLevel' => (int) $delivery->escalation_level,
                    ];
                })
                ->all()
        );
    }

    private static function redactReason(string $reason, string $rawTarget, string $displayTarget): string
    {
        if ($rawTarget !== '') {
            $reason = str_replace($rawTarget, $displayTarget, $reason);
        }
        $reason = (string) preg_replace_callback('#https?://[^\s]+#i', fn (array $match): string => self::redactUrl($match[0]), $reason);
        $reason = (string) preg_replace_callback('#[^\s@]+@[^\s@]+\.[^\s@]+#', fn (array $match): string => self::redactEmail($match[0]), $reason);

        return (string) preg_replace('#\b\d{3,20}:[A-Za-z0-9_-]{30,80}\b#', '***', $reason);
    }

    private static function redactEmail(string $target): string
    {
        $parts = explode('@', $target, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return mb_substr($target, 0, 1).'***';
        }

        return mb_substr($parts[0], 0, 1).'***@'.$parts[1];
    }

    private static function redactUrl(string $target): string
    {
        $parts = parse_url($target);
        if (! is_array($parts) || ! is_string($parts['scheme'] ?? null) || ! is_string($parts['host'] ?? null)) {
            return '***';
        }
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return strtolower($parts['scheme']).'://'.$parts['host'].$port.'/***';
    }

    private static function redactChatTarget(string $target): string
    {
        $destination = str_contains($target, ':') ? substr($target, strrpos($target, ':') + 1) : $target;
        $tail = mb_substr($destination, max(0, mb_strlen($destination) - 2));

        return '***'.$tail;
    }
}
