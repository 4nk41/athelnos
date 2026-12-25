<?php

namespace App\Support\Alerts;

use App\Models\AlertDelivery;
use App\Models\User;
use App\Models\Workspace;

/**
 * A bounded acknowledgement and escalation model: one person can acknowledge
 * a queued alert, and an unacknowledged escalated alert gets one follow-up
 * delivery. Both are off unless the workspace opts in.
 */
final class AlertEscalation
{
    public function __construct(private readonly AlertDeliveryQueue $queue) {}

    public function acknowledge(Workspace $workspace, int $deliveryId, ?User $user = null): ?AlertDelivery
    {
        if ($user !== null && ! $workspace->hasMember($user)) {
            return null;
        }

        $delivery = AlertDelivery::query()
            ->where('workspace_id', $workspace->id)
            ->whereKey($deliveryId)
            ->first();
        if (! $delivery instanceof AlertDelivery) {
            return null;
        }

        $delivery->forceFill([
            'acknowledged_at' => $delivery->acknowledged_at ?? now(),
            'acknowledged_by' => $delivery->acknowledged_by ?? $user?->id,
            'escalate_at' => null,
        ])->save();

        return $delivery;
    }

    public function acknowledgeEvent(Workspace $workspace, string $event, ?string $targetKey = null, ?User $user = null): int
    {
        if ($user !== null && ! $workspace->hasMember($user)) {
            return 0;
        }

        return AlertDelivery::query()
            ->where('workspace_id', $workspace->id)
            ->where('event', $event)
            ->whereNull('acknowledged_at')
            ->when($targetKey !== null, fn ($query) => $query->where('target_key', $targetKey))
            ->update([
                'acknowledged_at' => now(),
                'acknowledged_by' => $user?->id,
                'escalate_at' => null,
                'updated_at' => now(),
            ]);
    }

    public function escalateDue(int $limit = 100): int
    {
        $limit = max(1, min(500, $limit));
        $due = AlertDelivery::query()
            ->whereNull('acknowledged_at')
            ->whereNull('escalated_at')
            ->whereNotNull('escalate_at')
            ->where('escalate_at', '<=', now())
            ->where('escalation_level', 0)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $escalated = 0;
        foreach ($due as $delivery) {
            $workspace = $delivery->workspace()->first();
            if (! $workspace instanceof Workspace) {
                continue;
            }
            $policy = AlertPolicy::escalation($workspace);
            if (! $policy['enabled']) {
                continue;
            }
            $followUp = $this->queue->escalate($delivery, $policy);
            if ($followUp === null) {
                continue;
            }
            $delivery->forceFill([
                'escalated_at' => now(),
                'escalation_level' => 1,
                'escalate_at' => null,
            ])->save();
            $escalated++;
        }

        return $escalated;
    }
}
