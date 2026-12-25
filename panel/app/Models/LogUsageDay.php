<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Durable daily log admission accounting for one workspace.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $day a Y-m-d UTC date
 * @property int $admitted_rows
 * @property int $admitted_bytes
 * @property int $dropped_rows
 * @property int $dropped_bytes
 * @property CarbonImmutable|null $full_at
 * @property CarbonImmutable|null $purged_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Workspace $workspace
 */
class LogUsageDay extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'workspace_id' => 'integer',
            'admitted_rows' => 'integer',
            'admitted_bytes' => 'integer',
            'dropped_rows' => 'integer',
            'dropped_bytes' => 'integer',
            'full_at' => 'datetime',
            'purged_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
