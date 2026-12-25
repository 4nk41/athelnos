<?php

namespace App\Models;

use App\Support\Integrations\IntegrationFailed;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The last sync attempt, last successful scan and safe failure code for one
 * connected integration, kept so a stale or failed scan is distinguishable
 * from a successful empty one. Never stores provider messages or secrets.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $integration_id
 * @property string $provider
 * @property CarbonImmutable|null $last_attempt_at
 * @property CarbonImmutable|null $last_success_at
 * @property CarbonImmutable|null $last_failure_at
 * @property string|null $failure_reason
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Workspace $workspace
 * @property-read Integration $integration
 */
class IntegrationSyncState extends Model
{
    public const string UNEXPECTED = 'unexpected';

    public const array REASONS = [
        IntegrationFailed::CREDENTIALS,
        IntegrationFailed::PERMISSION,
        IntegrationFailed::NOT_FOUND,
        IntegrationFailed::RATE_LIMITED,
        IntegrationFailed::UNAVAILABLE,
        IntegrationFailed::INVALID,
        IntegrationFailed::CONFLICT,
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'last_attempt_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
        ];
    }

    public static function recordAttempt(Integration $integration): void
    {
        self::query()->updateOrCreate(self::key($integration), [
            'last_attempt_at' => now(),
        ]);
    }

    public static function recordSuccess(Integration $integration): void
    {
        $now = now();

        self::query()->updateOrCreate(self::key($integration), [
            'last_attempt_at' => $now,
            'last_success_at' => $now,
            'failure_reason' => null,
        ]);
    }

    public static function recordFailure(Integration $integration, string $reason): void
    {
        $now = now();

        self::query()->updateOrCreate(self::key($integration), [
            'last_attempt_at' => $now,
            'last_failure_at' => $now,
            'failure_reason' => in_array($reason, self::REASONS, true) ? $reason : self::UNEXPECTED,
        ]);
    }

    /** @return array{workspace_id: int, provider: string, integration_id: int} */
    private static function key(Integration $integration): array
    {
        return [
            'workspace_id' => $integration->workspace_id,
            'provider' => $integration->provider,
            'integration_id' => $integration->id,
        ];
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<Integration, $this> */
    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }
}
