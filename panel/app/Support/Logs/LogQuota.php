<?php

namespace App\Support\Logs;

use App\Models\LogUsageDay;
use App\Models\Workspace;
use Carbon\CarbonImmutable;

final class LogQuota
{
    public static function take(Workspace $workspace, int $lines): int
    {
        if ($lines <= 0) {
            return 0;
        }

        return LogAdmission::reserveRows($workspace, $lines);
    }

    /** @return array{limit: int, kept: int, dropped: int, fullAt: string|null, resetsAt: string, exempt: bool} */
    public static function today(Workspace $workspace): array
    {
        $day = self::day();
        $usage = LogUsageDay::query()
            ->where('workspace_id', $workspace->id)
            ->where('day', $day)
            ->first();
        $kept = (int) ($usage->admitted_rows ?? 0);
        $dropped = (int) ($usage->dropped_rows ?? 0);
        $fullAt = $usage?->full_at;

        return [
            'limit' => $workspace->logLinesPerDay(),
            'kept' => $kept,
            'dropped' => $dropped,
            'fullAt' => $fullAt?->toIso8601String(),
            'resetsAt' => CarbonImmutable::now('UTC')->addDay()->startOfDay()->toIso8601String(),
            'exempt' => false,
        ];
    }

    public static function keptToday(Workspace|int $workspace): int
    {
        $id = $workspace instanceof Workspace ? $workspace->id : $workspace;

        return (int) LogUsageDay::query()
            ->where('workspace_id', $id)
            ->where('day', self::day())
            ->value('admitted_rows');
    }

    public static function droppedToday(Workspace|int $workspace): int
    {
        $id = $workspace instanceof Workspace ? $workspace->id : $workspace;

        return (int) LogUsageDay::query()
            ->where('workspace_id', $id)
            ->where('day', self::day())
            ->value('dropped_rows');
    }

    private static function day(): string
    {
        return CarbonImmutable::now('UTC')->toDateString();
    }
}
