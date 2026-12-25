<?php

namespace App\Support\Machines;

use App\Models\DiscoveredSystemdService;
use App\Models\Machine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Observation-only catalogue of the systemd units a machine reports. It never
 * manages, adopts, removes or acts on a unit; the machine's inventory still
 * belongs to the existing discovery and lifecycle code.
 *
 * Ingest contract:
 * - `inventory.systemd_membership.unit_keys`, when present and fully valid
 *   (including an empty list), is authoritative. A known unit absent from it
 *   is marked removed. A visible systemd service row that is not in the list
 *   makes the authority ambiguous: no unit is marked missing.
 * - Absent, null, oversized, malformed or disagreeing membership is unknown.
 *   Visible well-formed systemd service rows are still recorded as positive
 *   observations, previous observed rows become explicitly unknown, removed
 *   rows stay removed, and nothing is marked removed.
 * - A valid positive observation restores a removed row without resetting
 *   first_seen_at. Equal or older report replays are ignored after a report
 *   with the same or a newer scanned_at has been recorded.
 * - Freshness and age use server timestamps and Machine::isOnline(); the
 *   agent's scanned_at is only an ordering guard, never proof of freshness.
 *
 * Passive read contract (read()):
 * - returns at most a bounded list of normalised rows and timestamps, never
 *   raw daemon errors or report details.
 * - `online` comes from Machine::isOnline() (server last_seen_at plus the
 *   daemon's open connection), not from report or agent timestamps.
 * - per-row `state` is the stored evidence: observed, unknown (source did
 *   not authoritatively classify it) or removed. `status` resolves that with
 *   the live machine: removed wins, then offline, then aged (last report
 *   older than FRESH_SECONDS), then unknown, then observed. A unit still in
 *   the membership but not classified in services rows stays observed, never
 *   removed.
 */
final class DiscoveredSystemdServices
{
    /** Oldest catalogue rows beyond this per machine are pruned on ingest. */
    public const int MAX_CATALOGUE_ROWS = 5000;

    /** How long a server-recorded report keeps a row fresh in read(). */
    public const int FRESH_SECONDS = 300;

    public const int READ_LIMIT = 500;

    public const int MAX_READ_LIMIT = 2000;

    /**
     * Reconcile one accepted inventory report into the machine's catalogue.
     * Serialised per machine and guarded by the report's scanned_at so an
     * older or equal replay cannot destructively change newer observations.
     *
     * @param  array<string, mixed>  $inventory  cleaned inventory as persisted
     * @param  list<string>|null  $membership  validated membership, null when unknown
     * @param  array<string, mixed>|null  $previousInventory  last persisted inventory, for legacy baseline
     */
    public static function record(Machine $machine, array $inventory, ?array $membership, int $scannedAt, ?array $previousInventory = null): void
    {
        DB::transaction(function () use ($machine, $inventory, $membership, $scannedAt, $previousInventory) {
            $locked = Machine::query()->whereKey($machine->id)->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }

            $latest = DiscoveredSystemdService::query()->where('machine_id', $locked->id)->max('source_scanned_at');
            if ($latest !== null && (int) $latest >= $scannedAt) {
                return;
            }

            $now = now();
            $rows = self::serviceRowKeys($inventory['services'] ?? null);
            $authority = self::cleanMembership($membership);

            if ($authority !== null) {
                if ($rows['invalid']) {
                    $authority = null;
                } else {
                    $members = array_fill_keys($authority, true);
                    foreach ($rows['keys'] as $key) {
                        if (! isset($members[$key])) {
                            // Rows and membership disagree: discard authority,
                            // mark nothing missing, keep observations valid.
                            $authority = null;
                            break;
                        }
                    }
                }
            }

            /** @var Collection<string, DiscoveredSystemdService> $existing */
            $existing = DiscoveredSystemdService::query()
                ->where('machine_id', $locked->id)
                ->get()
                ->keyBy('service_key');

            if ($existing->isEmpty() && is_array($previousInventory)) {
                // Existing machines from before this catalogue: keep what
                // their last valid inventory visibly listed, without claiming
                // authority or marking anything missing.
                $baseline = self::serviceRowKeys($previousInventory['services'] ?? null);
                if (! $baseline['invalid']) {
                    foreach ($baseline['keys'] as $key) {
                        $row = DiscoveredSystemdService::query()->create([
                            'machine_id' => $locked->id,
                            'service_key' => $key,
                            'state' => DiscoveredSystemdService::OBSERVED,
                            'first_seen_at' => $now,
                            'last_seen_at' => $now,
                            'last_removed_at' => null,
                            'last_report_at' => $now,
                            'source_scanned_at' => $scannedAt,
                        ]);
                        $existing->put($key, $row);
                    }
                }
            }

            $observed = $authority ?? $rows['keys'];
            $observedSet = array_fill_keys($observed, true);

            foreach ($observed as $key) {
                $row = $existing->get($key);
                if (! $row instanceof DiscoveredSystemdService) {
                    $row = DiscoveredSystemdService::query()->create([
                        'machine_id' => $locked->id,
                        'service_key' => $key,
                        'state' => DiscoveredSystemdService::OBSERVED,
                        'first_seen_at' => $now,
                        'last_seen_at' => $now,
                        'last_removed_at' => null,
                        'last_report_at' => $now,
                        'source_scanned_at' => $scannedAt,
                    ]);
                    $existing->put($key, $row);

                    continue;
                }

                $row->forceFill([
                    'state' => DiscoveredSystemdService::OBSERVED,
                    'last_seen_at' => $now,
                    'last_report_at' => $now,
                    'source_scanned_at' => $scannedAt,
                ])->save();
            }

            foreach ($existing as $key => $row) {
                if (isset($observedSet[$key])) {
                    continue;
                }

                $fill = [
                    'last_report_at' => $now,
                    'source_scanned_at' => $scannedAt,
                ];

                if ($authority !== null) {
                    if ($row->state !== DiscoveredSystemdService::REMOVED) {
                        $fill['state'] = DiscoveredSystemdService::REMOVED;
                        $fill['last_removed_at'] = $now;
                    }
                } elseif ($row->state === DiscoveredSystemdService::OBSERVED) {
                    $fill['state'] = DiscoveredSystemdService::UNKNOWN;
                }

                $row->forceFill($fill)->save();
            }

            self::prune($locked->id);
        });
    }

    /**
     * Passive, bounded read of a machine's catalogue. See the class contract
     * for the state and status meanings.
     *
     * @return array{
     *     machine_id: int,
     *     online: bool,
     *     fresh: bool,
     *     fresh_seconds: int,
     *     as_of: string,
     *     truncated: bool,
     *     services: list<array{
     *         service_key: string,
     *         unit: string,
     *         state: string,
     *         status: string,
     *         first_seen_at: string|null,
     *         last_seen_at: string|null,
     *         last_removed_at: string|null,
     *         last_report_at: string|null
     *     }>
     * }
     */
    public static function read(Machine $machine, int $limit = self::READ_LIMIT): array
    {
        $limit = max(1, min($limit, self::MAX_READ_LIMIT));
        $online = $machine->isOnline();
        $now = now();
        $cutoff = $now->subSeconds(self::FRESH_SECONDS);

        $rows = DiscoveredSystemdService::query()
            ->where('machine_id', $machine->id)
            ->orderBy('service_key')
            ->limit($limit + 1)
            ->get();

        $truncated = $rows->count() > $limit;
        if ($truncated) {
            $rows = $rows->slice(0, $limit)->values();
        }

        $fresh = $rows->contains(fn (DiscoveredSystemdService $row) => $row->last_report_at !== null && $row->last_report_at->gte($cutoff));

        $stamp = fn (mixed $value): ?string => $value instanceof \DateTimeInterface
            ? CarbonImmutable::instance($value)->toIso8601String()
            : null;

        $services = [];
        foreach ($rows as $row) {
            $stale = $row->last_report_at === null || $row->last_report_at->lt($cutoff);
            $status = match (true) {
                $row->state === DiscoveredSystemdService::REMOVED => 'removed',
                ! $online => 'offline',
                $stale => 'aged',
                $row->state === DiscoveredSystemdService::UNKNOWN => 'unknown',
                default => 'observed',
            };

            $services[] = [
                'service_key' => $row->service_key,
                'unit' => substr($row->service_key, strlen('systemd:')),
                'state' => $row->state,
                'status' => $status,
                'first_seen_at' => $stamp($row->first_seen_at),
                'last_seen_at' => $stamp($row->last_seen_at),
                'last_removed_at' => $stamp($row->last_removed_at),
                'last_report_at' => $stamp($row->last_report_at),
            ];
        }

        return [
            'machine_id' => $machine->id,
            'online' => $online,
            'fresh' => $online && $fresh,
            'fresh_seconds' => self::FRESH_SECONDS,
            'as_of' => $now->toIso8601String(),
            'truncated' => $truncated,
            'services' => $services,
        ];
    }

    /**
     * @param  list<string>|null  $membership
     * @return list<string>|null
     */
    private static function cleanMembership(?array $membership): ?array
    {
        if ($membership === null) {
            return null;
        }

        return InventoryShape::systemdMembership(['systemd_membership' => ['unit_keys' => $membership]]);
    }

    /**
     * Systemd unit keys visibly listed by services rows. Non-systemd rows are
     * ignored unchanged; a malformed systemd-looking row is flagged so it can
     * never shrink an authoritative set by being dropped.
     *
     * @return array{keys: list<string>, invalid: bool}
     */
    private static function serviceRowKeys(mixed $services): array
    {
        $keys = [];
        $seen = [];
        $invalid = false;

        foreach (is_array($services) ? $services : [] as $service) {
            if (! is_array($service) || ! is_string($service['key'] ?? null) || ! str_starts_with($service['key'], 'systemd:')) {
                continue;
            }
            $key = InventoryShape::systemdUnitKey($service['key']);
            if ($key === null) {
                $invalid = true;

                continue;
            }
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $keys[] = $key;
            }
        }

        return ['keys' => $keys, 'invalid' => $invalid];
    }

    private static function prune(int $machineId): void
    {
        $remaining = DiscoveredSystemdService::query()->where('machine_id', $machineId)->count() - self::MAX_CATALOGUE_ROWS;
        if ($remaining <= 0) {
            return;
        }

        foreach ([DiscoveredSystemdService::REMOVED, DiscoveredSystemdService::UNKNOWN, DiscoveredSystemdService::OBSERVED] as $state) {
            if ($remaining <= 0) {
                break;
            }
            $ids = DiscoveredSystemdService::query()
                ->where('machine_id', $machineId)
                ->where('state', $state)
                ->orderBy('last_report_at')
                ->orderBy('id')
                ->limit($remaining)
                ->pluck('id')
                ->all();
            if ($ids === []) {
                continue;
            }
            DiscoveredSystemdService::query()->whereIn('id', $ids)->delete();
            $remaining -= count($ids);
        }
    }
}
