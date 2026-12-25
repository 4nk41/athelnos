<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One typed, read-only check observation ingested from an external source.
 * It is stored evidence only: reading or ingesting it never dispatches a job,
 * contacts a machine or enables a lifecycle or command action.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int|null $machine_id
 * @property string $source
 * @property string|null $external_id
 * @property string $check_key
 * @property string|null $check_name
 * @property string $check_type
 * @property string $status
 * @property string|null $service
 * @property string|null $summary
 * @property array<string, string>|null $details
 * @property CarbonImmutable $observed_at
 * @property CarbonImmutable $received_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Workspace $workspace
 * @property-read Machine|null $machine
 */
class DiagnosticCheckResult extends Model
{
    protected $guarded = ['id', 'workspace_id'];

    protected function casts(): array
    {
        return [
            'workspace_id' => 'integer',
            'machine_id' => 'integer',
            'details' => 'array',
            'observed_at' => 'immutable_datetime',
            'received_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<Machine, $this> */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }
}
