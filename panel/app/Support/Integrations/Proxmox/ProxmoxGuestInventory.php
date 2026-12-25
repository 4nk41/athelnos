<?php

namespace App\Support\Integrations\Proxmox;

use App\Models\Integration;
use App\Models\IntegrationServer;
use App\Models\IntegrationSyncState;
use App\Models\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Reads the Proxmox guests AthelnOS already stored for a workspace, plus the
 * sync state of its Proxmox accounts. Passive: it makes no provider calls
 * and never links machines to guests by address. A guest's power state is
 * the state Proxmox last reported, not proof that its services work, and
 * LXC containers are always read only.
 */
final class ProxmoxGuestInventory
{
    public const string CURRENT = 'current';

    public const string STALE = 'stale';

    public const string UNKNOWN = 'unknown';

    public const int CURRENT_FOR_MINUTES = 15;

    private const string PROVIDER = 'proxmox';

    /**
     * @return array{
     *     freshness: string,
     *     checkedAt: string|null,
     *     lastSuccessAt: string|null,
     *     lastFailureAt: string|null,
     *     failureReason: string|null,
     *     total: int<0, max>,
     *     count: int<0, max>,
     *     offset: int<0, max>,
     *     more: bool,
     *     guests: list<array{
     *         integrationId: int,
     *         integrationLabel: string,
     *         vmid: string,
     *         name: string,
     *         kind: string,
     *         powerState: string,
     *         readOnly: bool
     *     }>
     * }
     */
    public function forWorkspace(Workspace $workspace, int $limit = 100, int $offset = 0): array
    {
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);

        /** @var Collection<int, Integration> $integrations */
        $integrations = Integration::query()
            ->where('workspace_id', $workspace->id)
            ->where('provider', self::PROVIDER)
            ->orderBy('label')
            ->orderBy('id')
            ->get(['id', 'workspace_id', 'provider', 'label']);
        $ids = $integrations->pluck('id')->all();

        /** @var Collection<int, IntegrationSyncState> $states */
        $states = $ids === [] ? collect() : IntegrationSyncState::query()
            ->where('workspace_id', $workspace->id)
            ->where('provider', self::PROVIDER)
            ->whereIn('integration_id', $ids)
            ->get()
            ->keyBy('integration_id');

        $summary = $this->summary($integrations, $states);
        if ($ids === []) {
            return [
                ...$summary,
                'total' => 0,
                'count' => 0,
                'offset' => $offset,
                'more' => false,
                'guests' => [],
            ];
        }

        $total = IntegrationServer::query()->whereIn('integration_id', $ids)->count();
        $labels = $integrations->pluck('label', 'id');
        /** @var Collection<int, IntegrationServer> $rows */
        $rows = $total === 0 || $offset >= $total ? collect() : IntegrationServer::query()
            ->whereIn('integration_id', $ids)
            ->orderBy('name')
            ->orderBy('server_id')
            ->orderBy('integration_id')
            ->orderBy('id')
            ->skip($offset)
            ->take($limit)
            ->get();

        $guests = [];
        foreach ($rows as $row) {
            $details = is_array($row->details) ? $row->details : [];
            $kind = ($details['type'] ?? null) === 'lxc' ? 'lxc' : 'qemu';

            $guests[] = [
                'integrationId' => $row->integration_id,
                'integrationLabel' => (string) ($labels[$row->integration_id] ?? ''),
                'vmid' => $row->server_id,
                'name' => $row->name,
                'kind' => $kind,
                'powerState' => is_string($details['status'] ?? null) ? $details['status'] : 'other',
                'readOnly' => $kind === 'lxc',
            ];
        }

        return [
            ...$summary,
            'total' => $total,
            'count' => count($guests),
            'offset' => $offset,
            'more' => $offset + count($guests) < $total,
            'guests' => $guests,
        ];
    }

    /**
     * @param  Collection<int, Integration>  $integrations
     * @param  Collection<int, IntegrationSyncState>  $states
     * @return array{freshness: string, checkedAt: string|null, lastSuccessAt: string|null, lastFailureAt: string|null, failureReason: string|null}
     */
    private function summary(Collection $integrations, Collection $states): array
    {
        if ($integrations->isEmpty()) {
            return ['freshness' => self::UNKNOWN, 'checkedAt' => null, 'lastSuccessAt' => null, 'lastFailureAt' => null, 'failureReason' => null];
        }

        $freshness = $integrations
            ->map(fn (Integration $integration): string => $this->freshnessOf($states->get($integration->id)))
            ->unique()
            ->values();
        $overall = match (true) {
            $freshness->every(fn (string $value) => $value === self::CURRENT) => self::CURRENT,
            $freshness->contains(fn (string $value) => $value !== self::UNKNOWN) => self::STALE,
            default => self::UNKNOWN,
        };

        $checkedAt = $this->latestTimestamp($states, 'last_attempt_at');
        $lastSuccessAt = $this->latestTimestamp($states, 'last_success_at');
        $lastFailureAt = $this->latestTimestamp($states, 'last_failure_at');
        $failureState = null;
        foreach ($states as $state) {
            if ($state->failure_reason === null || $state->last_failure_at === null) {
                continue;
            }
            if ($failureState === null || ($failureState->last_failure_at?->lte($state->last_failure_at) ?? false)) {
                $failureState = $state;
            }
        }

        return [
            'freshness' => $overall,
            'checkedAt' => $checkedAt?->toIso8601String(),
            'lastSuccessAt' => $lastSuccessAt?->toIso8601String(),
            'lastFailureAt' => $lastFailureAt?->toIso8601String(),
            'failureReason' => $failureState?->failure_reason,
        ];
    }

    private function freshnessOf(?IntegrationSyncState $state): string
    {
        if ($state === null || $state->last_success_at === null) {
            return self::UNKNOWN;
        }
        if ($state->failure_reason !== null) {
            return self::STALE;
        }
        if ($state->last_success_at->lt(now()->subMinutes(self::CURRENT_FOR_MINUTES))) {
            return self::STALE;
        }

        return self::CURRENT;
    }

    /** @param  Collection<int, IntegrationSyncState>  $states */
    private function latestTimestamp(Collection $states, string $column): ?CarbonInterface
    {
        $latest = null;
        foreach ($states as $state) {
            $value = match ($column) {
                'last_attempt_at' => $state->last_attempt_at,
                'last_success_at' => $state->last_success_at,
                'last_failure_at' => $state->last_failure_at,
                default => null,
            };
            if ($value !== null && ($latest === null || $value->gt($latest))) {
                $latest = $value;
            }
        }

        return $latest;
    }
}
