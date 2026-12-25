<?php

namespace App\Support\Machines;

use App\Models\Machine;
use App\Models\MachineKernelEvent;
use App\Models\MaintenanceWindow;
use App\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Opt-in, bounded host kernel/OOM/boot/reboot-required event ingestion and
 * workspace-scoped read model. Nothing here talks to a host or the network.
 */
final class KernelEvents
{
    /** @var list<string> */
    public const KINDS = ['oom_kill', 'boot', 'boot_change', 'reboot_required'];

    /** @var list<string> */
    public const SEVERITIES = ['info', 'warning', 'critical'];

    public const MAX_BATCH = 100;

    public const MAX_PER_MACHINE = 500;

    public const MAX_SOURCE = 200;

    public const MAX_SUMMARY = 500;

    public const MAX_DETAIL = 1000;

    public const MAX_DATA_FIELDS = 24;

    public const MAX_DATA_KEY = 40;

    public const MAX_DATA_VALUE = 200;

    public const DEFAULT_LIMIT = 50;

    public const MAX_LIMIT = 200;

    public const MAX_OFFSET = 10000;

    /** @var array<string, string> */
    private const DEFAULT_SOURCES = [
        'oom_kill' => 'kernel.oom',
        'boot' => '/proc/sys/kernel/random/boot_id',
        'boot_change' => '/proc/sys/kernel/random/boot_id',
        'reboot_required' => '/run/reboot-required',
    ];

    /** @var array<string, string> */
    private const DEFAULT_SEVERITIES = [
        'oom_kill' => 'critical',
        'boot' => 'info',
        'boot_change' => 'warning',
        'reboot_required' => 'warning',
    ];

    public static function enabled(Machine $machine): bool
    {
        return (bool) MachinePolicies::for($machine)->kernel_events;
    }

    /**
     * Store the clean, bounded events from one daemon payload.
     */
    public static function ingest(Machine $machine, mixed $events): int
    {
        if (! self::enabled($machine) || ! is_array($events)) {
            return 0;
        }
        if (isset($events['events']) && is_array($events['events'])) {
            $events = $events['events'];
        } elseif (array_key_exists('kind', $events) || array_key_exists('type', $events)) {
            $events = [$events];
        }

        $stored = 0;
        $now = now()->getTimestamp();
        foreach (array_slice(array_values($events), 0, self::MAX_BATCH) as $raw) {
            if (! is_array($raw)) {
                continue;
            }
            $event = self::normalize($machine, $raw, $now);
            if ($event === null) {
                continue;
            }
            MachineKernelEvent::query()->updateOrCreate(
                ['machine_id' => $machine->id, 'fingerprint' => $event['fingerprint']],
                [...$event, 'workspace_id' => $machine->workspace_id],
            );
            $stored++;
        }

        if ($stored > 0) {
            self::prune($machine);
        }

        return $stored;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{count: int, total: int, offset: int, limit: int, more: bool, events: list<array<string, mixed>>}
     */
    public static function search(Workspace $workspace, array $filters = []): array
    {
        $limit = max(1, min(self::MAX_LIMIT, (int) ($filters['limit'] ?? self::DEFAULT_LIMIT)));
        $offset = max(0, min(self::MAX_OFFSET, (int) ($filters['offset'] ?? 0)));

        $query = MachineKernelEvent::query()
            ->where('workspace_id', $workspace->id)
            ->with('machine:id,name');

        if (($filters['machine_id'] ?? null) !== null) {
            $query->where('machine_id', (int) $filters['machine_id']);
        }
        if (is_string($filters['kind'] ?? null) && in_array($filters['kind'], self::KINDS, true)) {
            $query->where('kind', $filters['kind']);
        }
        if (array_key_exists('maintenance', $filters) && $filters['maintenance'] !== null) {
            $query->where('maintenance', (bool) $filters['maintenance']);
        }
        if (is_string($filters['source'] ?? null) && trim($filters['source']) !== '') {
            $query->where('source', trim($filters['source']));
        }
        if (is_numeric($filters['since'] ?? null)) {
            $query->where('occurred_at', '>=', (int) $filters['since']);
        }
        if (is_numeric($filters['until'] ?? null)) {
            $query->where('occurred_at', '<=', (int) $filters['until']);
        }
        if (is_string($filters['query'] ?? null) && trim($filters['query']) !== '') {
            $needle = '%'.mb_strtolower(trim($filters['query'])).'%';
            $query->where(function ($q) use ($needle) {
                $q->whereRaw('lower(summary) like ?', [$needle])
                    ->orWhereRaw('lower(source) like ?', [$needle])
                    ->orWhereRaw('lower(detail) like ?', [$needle])
                    ->orWhereRaw('lower(kind) like ?', [$needle]);
            });
        }

        $total = (clone $query)->count();
        $events = $query
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->offset($offset)
            ->limit($limit)
            ->get()
            ->map(fn (MachineKernelEvent $event) => $event->toView())
            ->all();
        $events = array_values($events);

        return [
            'count' => count($events),
            'total' => $total,
            'offset' => $offset,
            'limit' => $limit,
            'more' => $offset + count($events) < $total,
            'events' => $events,
        ];
    }

    /** @return array{enabled: bool, total: int, events: list<array<string, mixed>>} */
    public static function view(Machine $machine, int $limit = 20): array
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $query = MachineKernelEvent::query()
            ->where('workspace_id', $machine->workspace_id)
            ->where('machine_id', $machine->id);

        return [
            'enabled' => self::enabled($machine),
            'total' => (clone $query)->count(),
            'events' => array_values($query
                ->orderByDesc('occurred_at')
                ->orderByDesc('id')
                ->limit($limit)
                ->get()
                ->map(fn (MachineKernelEvent $event) => $event->toView())
                ->all()),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return array<string, mixed>|null
     */
    private static function normalize(Machine $machine, array $raw, int $now): ?array
    {
        $kind = $raw['kind'] ?? $raw['type'] ?? null;
        if (! is_string($kind)) {
            return null;
        }
        $kind = mb_strtolower(trim($kind));
        if (! in_array($kind, self::KINDS, true)) {
            return null;
        }

        $ts = $raw['ts'] ?? $raw['occurred_at'] ?? $raw['timestamp'] ?? $raw['at'] ?? null;
        $occurred = is_numeric($ts) ? (int) $ts : $now;
        if ($occurred <= 0) {
            $occurred = $now;
        }
        if ($occurred > $now + 300) {
            $occurred = $now;
        }

        $source = self::text($raw['source'] ?? null, self::MAX_SOURCE)
            ?? self::DEFAULT_SOURCES[$kind];
        $severity = is_string($raw['severity'] ?? null) && in_array(mb_strtolower($raw['severity']), self::SEVERITIES, true)
            ? mb_strtolower($raw['severity'])
            : self::DEFAULT_SEVERITIES[$kind];
        $data = self::data($raw['data'] ?? null);
        $summary = self::text($raw['summary'] ?? null, self::MAX_SUMMARY)
            ?? self::defaultSummary($kind, $data);
        $detail = self::text($raw['detail'] ?? null, self::MAX_DETAIL);
        $maintenance = ($raw['maintenance'] ?? false) === true || self::inMaintenance($machine, $occurred);

        $fingerprint = hash('sha256', implode("\0", [
            $kind,
            $source,
            (string) $occurred,
            $summary,
            (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]));

        return [
            'kind' => $kind,
            'severity' => $severity,
            'source' => $source,
            'occurred_at' => $occurred,
            'summary' => $summary,
            'detail' => $detail,
            'data' => $data === [] ? null : $data,
            'maintenance' => $maintenance,
            'fingerprint' => $fingerprint,
        ];
    }

    /** @param array<string, string> $data */
    private static function defaultSummary(string $kind, array $data): string
    {
        return match ($kind) {
            'oom_kill' => self::oomSummary($data),
            'boot' => 'Machine boot observed',
            'boot_change' => 'Machine boot changed',
            'reboot_required' => 'Reboot required',
            default => 'Kernel event',
        };
    }

    /** @param array<string, string> $data */
    private static function oomSummary(array $data): string
    {
        $process = trim($data['process'] ?? $data['comm'] ?? '');
        $pid = trim($data['pid'] ?? '');
        $summary = match (true) {
            $process !== '' && $pid !== '' => "OOM kill: {$process} (pid {$pid})",
            $process !== '' => "OOM kill: {$process}",
            $pid !== '' => "OOM kill: pid {$pid}",
            default => 'OOM kill',
        };

        return mb_substr($summary, 0, self::MAX_SUMMARY);
    }

    private static function inMaintenance(Machine $machine, int $occurred): bool
    {
        if ($machine->maintenance_until !== null && $machine->maintenance_until->getTimestamp() >= $occurred) {
            return true;
        }

        $at = CarbonImmutable::createFromTimestamp($occurred);

        return MaintenanceWindow::query()
            ->where('machine_id', $machine->id)
            ->whereIn('state', ['scheduled', 'active'])
            ->where('starts_at', '<=', $at)
            ->where('ends_at', '>=', $at)
            ->exists();
    }

    /** @return array<string, string> */
    private static function data(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $key => $item) {
            if (count($out) >= self::MAX_DATA_FIELDS) {
                break;
            }
            $cleanKey = self::text((string) $key, self::MAX_DATA_KEY);
            if ($cleanKey === null) {
                continue;
            }
            if (is_bool($item)) {
                $item = $item ? 'true' : 'false';
            } elseif (is_int($item) || is_float($item)) {
                $item = (string) $item;
            } elseif (! is_string($item)) {
                continue;
            }
            $clean = self::text($item, self::MAX_DATA_VALUE);
            if ($clean !== null) {
                $out[$cleanKey] = $clean;
            }
        }

        ksort($out);

        return $out;
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }
        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $value));

        return $clean === '' ? null : mb_substr($clean, 0, $max);
    }

    private static function prune(Machine $machine): void
    {
        $excess = MachineKernelEvent::query()->where('machine_id', $machine->id)->count() - self::MAX_PER_MACHINE;
        if ($excess <= 0) {
            return;
        }

        $oldest = MachineKernelEvent::query()
            ->where('machine_id', $machine->id)
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->limit($excess)
            ->pluck('id')
            ->all();

        if ($oldest !== []) {
            MachineKernelEvent::query()->whereIn('id', $oldest)->delete();
        }
    }
}
