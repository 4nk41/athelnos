<?php

namespace App\Support\Logs;

use App\Models\LogSourceStatus;
use App\Models\LogUsageDay;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class LogCollectionStatus
{
    public const MAX_SOURCES = 200;

    /**
     * @return array{
     *     quota: array{kept: int, dropped: int, admittedBytes: int, droppedBytes: int, rowLimit: int, byteLimit: int, fullAt: string|null, resetsAt: string, exempt: bool, headroom: string},
     *     captureWindow: array{ms: int, seconds: int},
     *     sources: list<array{machineId: int, machineName: string, lastReceiptAt: string|null, lastAcceptedAt: string|null, lastDropReason: string|null, lastDroppedAt: string|null, state: string}>
     * }
     */
    public static function summary(Workspace $workspace): array
    {
        $quota = LogQuota::today($workspace);
        $day = CarbonImmutable::now('UTC')->toDateString();
        $usage = LogUsageDay::query()
            ->where('workspace_id', $workspace->id)
            ->where('day', $day)
            ->first();

        $windowMs = LogAdmission::captureWindowMs();
        $machines = $workspace->machines()
            ->orderBy('name')
            ->orderBy('id')
            ->limit(self::MAX_SOURCES)
            ->get(['id', 'name']);

        /** @var Collection<int, LogSourceStatus> $statuses */
        $statuses = LogSourceStatus::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('machine_id', $machines->modelKeys())
            ->get()
            ->keyBy('machine_id');

        $sources = [];
        foreach ($machines as $machine) {
            $status = $statuses->get($machine->id);
            $receipt = $status?->last_receipt_at?->toIso8601String();
            $accepted = $status?->last_accepted_at?->toIso8601String();
            $dropped = $status?->last_dropped_at?->toIso8601String();
            $reason = $status?->last_drop_reason;
            $reason = $reason === null ? null : LogAdmission::safeReason($reason);

            $sources[] = [
                'machineId' => (int) $machine->id,
                'machineName' => (string) $machine->name,
                'lastReceiptAt' => $receipt,
                'lastAcceptedAt' => $accepted,
                'lastDropReason' => $reason,
                'lastDroppedAt' => $dropped,
                'state' => match (true) {
                    $accepted !== null => 'accepted',
                    $dropped !== null || $reason !== null => 'dropped',
                    $receipt !== null => 'received',
                    default => 'never',
                },
            ];
        }

        $admittedBytes = (int) ($usage->admitted_bytes ?? 0);
        $byteLimit = LogAdmission::byteLimit($workspace);
        $rowLimit = (int) $quota['limit'];
        $ratio = max(
            $byteLimit > 0 ? $admittedBytes / $byteLimit : 1.0,
            $rowLimit > 0 ? ((int) $quota['kept']) / $rowLimit : 1.0,
        );
        $headroom = match (true) {
            $ratio >= 1.0 => 'full',
            $ratio >= 0.8 => 'near',
            default => 'ok',
        };

        return [
            'quota' => [
                'kept' => (int) $quota['kept'],
                'dropped' => (int) $quota['dropped'],
                'admittedBytes' => $admittedBytes,
                'droppedBytes' => (int) ($usage->dropped_bytes ?? 0),
                'rowLimit' => $rowLimit,
                'byteLimit' => $byteLimit,
                'fullAt' => $quota['fullAt'],
                'resetsAt' => $quota['resetsAt'],
                'exempt' => false,
                'headroom' => $headroom,
            ],
            'captureWindow' => [
                'ms' => $windowMs,
                'seconds' => max(1, (int) round($windowMs / 1000)),
            ],
            'sources' => $sources,
        ];
    }
}
