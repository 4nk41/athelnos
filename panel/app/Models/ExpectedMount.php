<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $workspace_id
 * @property int|null $machine_id
 * @property string $mount_path
 * @property string $fs_type
 * @property string|null $source
 * @property bool $enabled
 * @property int|null $warning_percent
 * @property int|null $critical_percent
 * @property int|null $clear_percent
 * @property int|null $inode_warning_percent
 * @property int|null $inode_critical_percent
 * @property int|null $inode_clear_percent
 * @property int|null $probe_timeout_seconds
 * @property int|null $stale_after_seconds
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Workspace $workspace
 * @property-read Machine|null $machine
 */
class ExpectedMount extends Model
{
    public const FS_TYPES = ['local', 'cifs', 'nfs'];

    public const MAX_PER_WORKSPACE = 64;

    public const DEFAULT_WARNING = 85;

    public const DEFAULT_CRITICAL = 95;

    public const DEFAULT_CLEAR = 80;

    public const DEFAULT_INODE_WARNING = 85;

    public const DEFAULT_INODE_CRITICAL = 95;

    public const DEFAULT_INODE_CLEAR = 80;

    public const DEFAULT_TIMEOUT_SECONDS = 5;

    public const MIN_TIMEOUT_SECONDS = 1;

    public const MAX_TIMEOUT_SECONDS = 30;

    public const DEFAULT_STALE_SECONDS = 180;

    public const MIN_STALE_SECONDS = 30;

    public const MAX_STALE_SECONDS = 3600;

    public const MAX_PATH = 200;

    public const MAX_SOURCE = 255;

    protected $guarded = ['id', 'workspace_id'];

    protected $attributes = [
        'fs_type' => 'local',
        'enabled' => true,
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'warning_percent' => 'integer',
            'critical_percent' => 'integer',
            'clear_percent' => 'integer',
            'inode_warning_percent' => 'integer',
            'inode_critical_percent' => 'integer',
            'inode_clear_percent' => 'integer',
            'probe_timeout_seconds' => 'integer',
            'stale_after_seconds' => 'integer',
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

    /** @return array{space: array{clear: int, warning: int, critical: int}, inodes: array{clear: int, warning: int, critical: int}, timeoutSeconds: int, staleAfterSeconds: int} */
    public function thresholds(): array
    {
        return [
            'space' => [
                'clear' => $this->clear_percent ?? self::DEFAULT_CLEAR,
                'warning' => $this->warning_percent ?? self::DEFAULT_WARNING,
                'critical' => $this->critical_percent ?? self::DEFAULT_CRITICAL,
            ],
            'inodes' => [
                'clear' => $this->inode_clear_percent ?? self::DEFAULT_INODE_CLEAR,
                'warning' => $this->inode_warning_percent ?? self::DEFAULT_INODE_WARNING,
                'critical' => $this->inode_critical_percent ?? self::DEFAULT_INODE_CRITICAL,
            ],
            'timeoutSeconds' => $this->probe_timeout_seconds ?? self::DEFAULT_TIMEOUT_SECONDS,
            'staleAfterSeconds' => $this->stale_after_seconds ?? self::DEFAULT_STALE_SECONDS,
        ];
    }

    /** @return array<string, int> */
    public static function defaults(): array
    {
        return [
            'warningPercent' => self::DEFAULT_WARNING,
            'criticalPercent' => self::DEFAULT_CRITICAL,
            'clearPercent' => self::DEFAULT_CLEAR,
            'inodeWarningPercent' => self::DEFAULT_INODE_WARNING,
            'inodeCriticalPercent' => self::DEFAULT_INODE_CRITICAL,
            'inodeClearPercent' => self::DEFAULT_INODE_CLEAR,
            'timeoutSeconds' => self::DEFAULT_TIMEOUT_SECONDS,
            'staleAfterSeconds' => self::DEFAULT_STALE_SECONDS,
        ];
    }

    /** @return array<string, mixed> */
    public function toPageProps(): array
    {
        $thresholds = $this->thresholds();

        return [
            'id' => $this->id,
            'workspaceId' => $this->workspace_id,
            'machineId' => $this->machine_id,
            'mountPath' => $this->mount_path,
            'mount' => $this->mount_path,
            'fsType' => $this->fs_type,
            'source' => $this->source,
            'enabled' => $this->enabled,
            'thresholds' => [
                'warningPercent' => $thresholds['space']['warning'],
                'criticalPercent' => $thresholds['space']['critical'],
                'clearPercent' => $thresholds['space']['clear'],
                'inodeWarningPercent' => $thresholds['inodes']['warning'],
                'inodeCriticalPercent' => $thresholds['inodes']['critical'],
                'inodeClearPercent' => $thresholds['inodes']['clear'],
                'timeoutSeconds' => $thresholds['timeoutSeconds'],
                'staleAfterSeconds' => $thresholds['staleAfterSeconds'],
            ],
            'overrides' => [
                'warningPercent' => $this->warning_percent,
                'criticalPercent' => $this->critical_percent,
                'clearPercent' => $this->clear_percent,
                'inodeWarningPercent' => $this->inode_warning_percent,
                'inodeCriticalPercent' => $this->inode_critical_percent,
                'inodeClearPercent' => $this->inode_clear_percent,
                'timeoutSeconds' => $this->probe_timeout_seconds,
                'staleAfterSeconds' => $this->stale_after_seconds,
            ],
            'defaults' => self::defaults(),
        ];
    }
}
