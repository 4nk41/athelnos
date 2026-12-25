<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One systemd unit key a machine has reported in its catalogue: when it was
 * first and last seen, whether a source has since marked it removed, and
 * when that last happened. It holds no unit arguments, environment, paths
 * or raw report text.
 *
 * @property int $id
 * @property int $machine_id
 * @property string $service_key
 * @property string $state observed, unknown or removed
 * @property CarbonImmutable|null $first_seen_at
 * @property CarbonImmutable|null $last_seen_at
 * @property CarbonImmutable|null $last_removed_at the last removal seen, kept after a unit returns
 * @property CarbonImmutable|null $last_report_at when a report last evaluated this row (server time)
 * @property int|null $source_scanned_at the report's own scanned_at, used only to reject old replays
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Machine $machine
 */
class DiscoveredSystemdService extends Model
{
    public const string OBSERVED = 'observed';

    public const string UNKNOWN = 'unknown';

    public const string REMOVED = 'removed';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'first_seen_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
            'last_removed_at' => 'immutable_datetime',
            'last_report_at' => 'immutable_datetime',
            'source_scanned_at' => 'integer',
        ];
    }

    /** @return BelongsTo<Machine, $this> */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }
}
