<?php

namespace App\Support\Logs;

use App\Enums\Limit;
use App\Models\LogSourceStatus;
use App\Models\LogUsageDay;
use App\Models\Machine;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use UnhandledMatchError;

/** @phpstan-import-type LogRow from LogIngest */
final class LogAdmission
{
    public const CAPTURE_WINDOW_SECONDS = 86_400;

    public const CAPTURE_WINDOW_MS = self::CAPTURE_WINDOW_SECONDS * 1000;

    /**
     * Conservative byte ceiling until plan and self-hosted limit definitions
     * outside this slice expose log_storage_bytes. Five hundred and twelve MiB.
     */
    public const DEFAULT_STORAGE_BYTES = 512 * 1024 * 1024;

    public const STORAGE_BYTES_DEFAULT = self::DEFAULT_STORAGE_BYTES;

    public const OUTSIDE_WINDOW = 'outside_window';

    public const QUOTA_FULL = 'quota_full';

    public const STORAGE_FULL = 'storage_full';

    /** @var list<string> */
    public const DROP_REASONS = [
        self::OUTSIDE_WINDOW,
        self::QUOTA_FULL,
        self::STORAGE_FULL,
        'logs_disabled',
        'invalid_line',
        'buffer_full',
        'other',
    ];

    public static function captureWindowMs(): int
    {
        $ms = config('athelnos.log_capture_window_ms');
        if (is_numeric($ms)) {
            return max(1, (int) $ms);
        }

        $seconds = config('athelnos.log_capture_window_seconds');
        if (is_numeric($seconds)) {
            return max(1000, (int) round((float) $seconds * 1000));
        }

        $hours = config('athelnos.log_capture_window_hours');
        if (is_numeric($hours)) {
            return max(1000, (int) round((float) $hours * 3_600_000));
        }

        return self::CAPTURE_WINDOW_MS;
    }

    public static function withinWindow(int $loggedAtMs, ?int $nowMs = null): bool
    {
        $nowMs ??= now()->getTimestampMs();

        return abs($loggedAtMs - $nowMs) < self::captureWindowMs();
    }

    /**
     * UTF-8 bytes of the stored string fields of one log row.
     *
     * @param  array<string, mixed>|LogRow  $row
     */
    public static function bytesForRow(array $row): int
    {
        return strlen((string) ($row['service_key'] ?? ''))
            + strlen((string) ($row['service'] ?? ''))
            + strlen((string) ($row['level'] ?? ''))
            + strlen((string) ($row['stream'] ?? ''))
            + strlen((string) ($row['message'] ?? ''));
    }

    /** @param  array<string, mixed>|LogRow  $row */
    public static function rowBytes(array $row): int
    {
        return self::bytesForRow($row);
    }

    public static function byteLimit(Workspace $workspace): int
    {
        foreach (['athelnos.log_storage_bytes', 'athelnos.self_hosted.log_storage_bytes', 'athelnos.logs.storage_bytes'] as $key) {
            $value = config($key);
            if ($value !== null && $value !== '' && is_numeric($value)) {
                return max(0, (int) $value);
            }
        }

        try {
            $limit = $workspace->limitOf(Limit::LogStorageBytes);
            if ($limit !== null) {
                return max(0, $limit);
            }
        } catch (UnhandledMatchError) {
            // Plan/self-hosted limit maps are outside this slice; use the conservative default.
        }

        return self::DEFAULT_STORAGE_BYTES;
    }

    public static function storageLimit(Workspace $workspace): int
    {
        return self::byteLimit($workspace);
    }

    public static function utcDay(int $ms): string
    {
        return gmdate('Y-m-d', intdiv($ms, 1000));
    }

    public static function safeReason(?string $reason): string
    {
        return $reason !== null && in_array($reason, self::DROP_REASONS, true) ? $reason : 'other';
    }

    /**
     * Record and reserve rows at admission time. Returns the rows that fit
     * within the capture window and workspace ceilings; everything else is
     * counted as dropped with a bounded reason. Reservations are never
     * refunded here; pruning releases them only after physical deletion.
     *
     * @param  list<LogRow>  $rows
     * @return list<LogRow>
     */
    public static function admit(Machine $machine, array $rows, ?int $nowMs = null): array
    {
        $nowMs ??= now()->getTimestampMs();
        $workspace = $machine->workspace;
        if ($workspace === null) {
            return $rows;
        }

        $at = CarbonImmutable::createFromTimestampMsUTC($nowMs);

        $prepared = [];
        $targetDays = [];
        $windowDrops = 0;
        $windowBytes = 0;
        $retentionMs = max(0, $workspace->logRetentionDays()) * 86_400_000;

        foreach ($rows as $row) {
            $loggedAt = (int) $row['logged_at'];
            $outside = ! self::withinWindow($loggedAt, $nowMs)
                || ($retentionMs > 0 && $loggedAt < $nowMs - $retentionMs);
            if ($outside) {
                $windowDrops++;
                $windowBytes += self::bytesForRow($row);

                continue;
            }
            $day = self::utcDay($loggedAt);
            $prepared[] = ['row' => $row, 'day' => $day, 'bytes' => self::bytesForRow($row)];
            $targetDays[$day] = true;
        }

        $dropDay = self::utcDay($nowMs);
        if ($windowDrops > 0) {
            $targetDays[$dropDay] = true;
        }

        $outcome = DB::transaction(function () use ($workspace, $prepared, $targetDays, $windowDrops, $windowBytes, $dropDay, $at): array {
            $workspaceId = $workspace->id;
            $days = array_keys($targetDays);
            if ($days !== []) {
                $insert = array_map(fn (string $day): array => [
                    'workspace_id' => $workspaceId,
                    'day' => $day,
                    'admitted_rows' => 0,
                    'admitted_bytes' => 0,
                    'dropped_rows' => 0,
                    'dropped_bytes' => 0,
                    'created_at' => $at,
                    'updated_at' => $at,
                ], $days);
                DB::table('log_usage_days')->insertOrIgnore($insert);
            }

            $allUsage = LogUsageDay::query()
                ->where('workspace_id', $workspaceId)
                ->lockForUpdate()
                ->get()
                ->keyBy('day');

            if ($allUsage->isNotEmpty()) {
                foreach ($allUsage as $usage) {
                    self::seedLegacyCache($usage, $workspaceId);
                }
            }

            $limitRows = $workspace->logLinesPerDay();
            $limitBytes = self::byteLimit($workspace);
            $activeBytes = (int) $allUsage->sum('admitted_bytes');
            $acceptedIndexes = [];
            $acceptedRows = 0;
            $droppedRows = $windowDrops;
            $droppedBytes = $windowBytes;
            $lastReason = $windowDrops > 0 ? self::OUTSIDE_WINDOW : null;

            if ($windowDrops > 0 && isset($allUsage[$dropDay])) {
                $usage = $allUsage[$dropDay];
                $usage->dropped_rows += $windowDrops;
                $usage->dropped_bytes += $windowBytes;
            }

            foreach ($prepared as $index => $item) {
                $usage = $allUsage[$item['day']] ?? null;
                if ($usage === null) {
                    continue;
                }

                if ($usage->admitted_rows >= $limitRows) {
                    $usage->dropped_rows++;
                    $usage->dropped_bytes += $item['bytes'];
                    if ($usage->full_at === null) {
                        $usage->full_at = $at;
                    }
                    $droppedRows++;
                    $droppedBytes += $item['bytes'];
                    $lastReason = self::QUOTA_FULL;

                    continue;
                }

                if ($activeBytes + $item['bytes'] > $limitBytes) {
                    $usage->dropped_rows++;
                    $usage->dropped_bytes += $item['bytes'];
                    if ($usage->full_at === null) {
                        $usage->full_at = $at;
                    }
                    $droppedRows++;
                    $droppedBytes += $item['bytes'];
                    $lastReason = self::STORAGE_FULL;

                    continue;
                }

                $usage->admitted_rows++;
                $usage->admitted_bytes += $item['bytes'];
                $activeBytes += $item['bytes'];
                $acceptedRows++;
                $acceptedIndexes[] = $index;
            }

            foreach ($allUsage as $usage) {
                if ($usage->isDirty()) {
                    $usage->save();
                }
            }

            return [
                'accepted' => $acceptedIndexes,
                'accepted_rows' => $acceptedRows,
                'dropped_rows' => $droppedRows,
                'last_reason' => $lastReason,
            ];
        });

        $accepted = array_map(fn (int $index): array => $prepared[$index]['row'], $outcome['accepted']);

        self::recordSourceStatus(
            $workspace->id,
            $machine->id,
            $outcome['accepted_rows'] > 0,
            $outcome['dropped_rows'] > 0,
            $outcome['last_reason'],
            $at,
        );

        return $accepted;
    }

    public static function recordReceipt(Machine $machine, ?int $nowMs = null): void
    {
        $nowMs ??= now()->getTimestampMs();
        $workspace = $machine->workspace;
        if ($workspace === null) {
            return;
        }

        self::recordSourceStatus($workspace->id, $machine->id, false, false, null, CarbonImmutable::createFromTimestampMsUTC($nowMs));
    }

    /** Reserve row quota only (no line bytes). Returns the accepted row count. */
    public static function reserveRows(Workspace $workspace, int $lines, ?string $day = null): int
    {
        if ($lines <= 0) {
            return 0;
        }
        $day ??= CarbonImmutable::now('UTC')->toDateString();
        $at = CarbonImmutable::now('UTC');

        return DB::transaction(function () use ($workspace, $lines, $day, $at): int {
            DB::table('log_usage_days')->insertOrIgnore([[
                'workspace_id' => $workspace->id,
                'day' => $day,
                'admitted_rows' => 0,
                'admitted_bytes' => 0,
                'dropped_rows' => 0,
                'dropped_bytes' => 0,
                'created_at' => $at,
                'updated_at' => $at,
            ]]);

            $usage = LogUsageDay::query()
                ->where('workspace_id', $workspace->id)
                ->where('day', $day)
                ->lockForUpdate()
                ->firstOrFail();

            self::seedLegacyCache($usage, $workspace->id);

            $limit = $workspace->logLinesPerDay();
            $room = max(0, $limit - $usage->admitted_rows);
            $kept = min($lines, $room);
            $dropped = $lines - $kept;
            $usage->admitted_rows += $kept;
            if ($dropped > 0) {
                $usage->dropped_rows += $dropped;
                if ($usage->full_at === null) {
                    $usage->full_at = $at;
                }
            }
            if ($usage->isDirty()) {
                $usage->save();
            }

            return $kept;
        });
    }

    /**
     * Release reserved rows/bytes for one UTC day after its physical rows
     * were purged. Only call after the deletion succeeded.
     */
    public static function releasePurged(Workspace|int $workspace, string $day, int $rows, int $bytes, ?int $nowMs = null): void
    {
        if ($rows <= 0 && $bytes <= 0) {
            return;
        }
        $workspaceId = $workspace instanceof Workspace ? $workspace->id : $workspace;
        $at = $nowMs === null
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::createFromTimestampMsUTC($nowMs);

        DB::transaction(function () use ($workspaceId, $day, $rows, $bytes, $at): void {
            $usage = LogUsageDay::query()
                ->where('workspace_id', $workspaceId)
                ->where('day', $day)
                ->lockForUpdate()
                ->first();
            if ($usage === null) {
                return;
            }

            $usage->admitted_rows = max(0, $usage->admitted_rows - max(0, $rows));
            $usage->admitted_bytes = max(0, $usage->admitted_bytes - max(0, $bytes));
            $usage->purged_at = $at;
            $usage->save();
        });
    }

    /** Alias for releasePurged(). */
    public static function release(Workspace|int $workspace, string $day, int $rows, int $bytes, ?int $nowMs = null): void
    {
        self::releasePurged($workspace, $day, $rows, $bytes, $nowMs);
    }

    public static function usedBytes(Workspace|int $workspace): int
    {
        $workspaceId = $workspace instanceof Workspace ? $workspace->id : $workspace;

        return (int) LogUsageDay::query()->where('workspace_id', $workspaceId)->sum('admitted_bytes');
    }

    public static function usedRows(Workspace|int $workspace, ?string $day = null): int
    {
        $workspaceId = $workspace instanceof Workspace ? $workspace->id : $workspace;
        $query = LogUsageDay::query()->where('workspace_id', $workspaceId);
        if ($day !== null) {
            $query->where('day', $day);
        }

        return (int) $query->sum('admitted_rows');
    }

    private static function seedLegacyCache(LogUsageDay $usage, int $workspaceId): void
    {
        if ($usage->admitted_rows !== 0 || $usage->dropped_rows !== 0) {
            return;
        }
        $legacyDay = str_replace('-', '', $usage->day);
        $kept = Cache::get("log-quota:{$workspaceId}:{$legacyDay}:kept");
        if (is_numeric($kept)) {
            $usage->admitted_rows = max(0, (int) $kept);
        }
        $dropped = Cache::get("log-quota:{$workspaceId}:{$legacyDay}:dropped");
        if (is_numeric($dropped)) {
            $usage->dropped_rows = max(0, (int) $dropped);
        }
        $fullAt = Cache::get("log-quota:{$workspaceId}:{$legacyDay}:full-at");
        if (is_numeric($fullAt) && $usage->full_at === null) {
            $usage->full_at = CarbonImmutable::createFromTimestamp((int) $fullAt);
        }
    }

    private static function recordSourceStatus(
        int $workspaceId,
        int $machineId,
        bool $accepted,
        bool $dropped,
        ?string $reason,
        CarbonImmutable $at,
    ): void {
        $status = LogSourceStatus::query()->firstOrNew([
            'workspace_id' => $workspaceId,
            'machine_id' => $machineId,
        ]);
        $status->last_receipt_at = $at;
        $status->last_received_at = $at;
        if ($accepted) {
            $status->last_accepted_at = $at;
        }
        if ($dropped) {
            $status->last_drop_reason = self::safeReason($reason);
            $status->last_dropped_at = $at;
            $status->last_drop_at = $at;
        }
        $status->save();
    }
}
