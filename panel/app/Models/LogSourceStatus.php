<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Last safe receipt and admission outcome for one machine's log source.
 * It never stores log messages or secrets.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $machine_id
 * @property CarbonImmutable|null $last_receipt_at
 * @property CarbonImmutable|null $last_received_at
 * @property CarbonImmutable|null $last_accepted_at
 * @property string|null $last_drop_reason
 * @property CarbonImmutable|null $last_dropped_at
 * @property CarbonImmutable|null $last_drop_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Workspace $workspace
 * @property-read Machine $machine
 */
class LogSourceStatus extends Model
{
    protected $table = 'log_source_status';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'workspace_id' => 'integer',
            'machine_id' => 'integer',
            'last_receipt_at' => 'datetime',
            'last_received_at' => 'datetime',
            'last_accepted_at' => 'datetime',
            'last_dropped_at' => 'datetime',
            'last_drop_at' => 'datetime',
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
