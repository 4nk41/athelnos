<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One bounded, read-only host kernel event reported by an opted-in daemon.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $machine_id
 * @property string $kind
 * @property string $severity
 * @property string $source
 * @property int $occurred_at
 * @property string $summary
 * @property string|null $detail
 * @property array<string, string>|null $data
 * @property bool $maintenance
 * @property string $fingerprint
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Machine $machine
 * @property-read Workspace $workspace
 */
class MachineKernelEvent extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'integer',
            'data' => 'array',
            'maintenance' => 'boolean',
        ];
    }

    /** @return BelongsTo<Machine, $this> */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return array<string, mixed> */
    public function toView(): array
    {
        $machine = $this->relationLoaded('machine') ? $this->getRelation('machine') : null;

        return [
            'id' => $this->id,
            'machineId' => $this->machine_id,
            'machine' => $machine instanceof Machine
                ? ['id' => $machine->id, 'name' => $machine->name]
                : null,
            'kind' => $this->kind,
            'severity' => $this->severity,
            'source' => $this->source,
            'summary' => $this->summary,
            'detail' => $this->detail,
            'at' => CarbonImmutable::createFromTimestamp($this->occurred_at)->toIso8601String(),
            'timestamp' => $this->occurred_at,
            'maintenance' => $this->maintenance,
            'unexpected' => ! $this->maintenance,
            'data' => $this->data ?? [],
        ];
    }
}
