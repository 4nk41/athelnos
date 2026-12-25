<?php

namespace App\Mcp\Tools\Machine;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Models\DiscoveredSystemdService;
use App\Models\Machine;
use App\Support\Machines\DiscoveredSystemdServices;

final class ListDiscoveredSystemdServices extends Tool
{
    private const DEFAULT_LIMIT = 50;

    private const MAX_LIMIT = 200;

    private const MAX_OFFSET = 10000;

    private const REFRESH_HINT = 'rescan_machine';

    public function name(): string
    {
        return 'list_discovered_systemd_services';
    }

    public function title(): string
    {
        return 'List discovered systemd services';
    }

    public function description(): string
    {
        return 'Lists the passive systemd discovery catalogue for the workspace: the systemd units machines have reported, with the evidence history AthelnOS keeps. This tool is read-only and passive: it never refreshes, scans, removes or adopts anything, and creates no catalogue rows. A fresh authoritative membership report is delivered by the existing daemon inventory scan; the refreshHint field names an existing action without dispatching it. '
            .'Each machine block has its id and name, online (from the server connection), fresh and fresh_seconds, as_of (server time), truncated, and services. Each service has service_key, unit, state (observed, unknown or removed), status (observed, unknown, removed, offline or aged), first_seen_at, last_seen_at, last_removed_at and last_report_at. '
            .'Unknown, removed and aged rows are past or unclassified evidence, never current membership: a removed unit stays labelled removed, an unclassified report marks old observations unknown, and stale reports are aged. '
            .'Without machine, only the workspace’s machines that have catalogue rows are listed, bounded and paged. With machine (its id or name), only that machine in this workspace is read. limit bounds machines and services per machine; offset pages machines or, with machine, that machine’s services. No raw daemon errors or report details are shown.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'machine' => Schema::machine('Only this machine: its id or its name. Leave out to list every machine in the workspace that has catalogue rows.'),
            'limit' => Schema::integer('How many machines (without machine) and services per machine to return (1–200, default 50).', 1, self::MAX_LIMIT),
            'offset' => Schema::integer('How many machines (without machine) or services (with machine) to skip (0–10000, default 0).', 0, self::MAX_OFFSET),
        ]);
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, [
            'machine' => ['sometimes', 'required', ServerWork::reference()],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
            'offset' => ['sometimes', 'integer', 'min:0', 'max:'.self::MAX_OFFSET],
        ]);

        $limit = (int) ($data['limit'] ?? self::DEFAULT_LIMIT);
        $offset = (int) ($data['offset'] ?? 0);
        $asOf = now()->toIso8601String();

        if (isset($data['machine'])) {
            $machine = $context->machine($data['machine']);
            $total = DiscoveredSystemdService::query()->where('machine_id', $machine->id)->count();
            $block = $this->block($machine, $limit, $offset, $total);
            $count = (int) $block['count'];

            return [
                'as_of' => $asOf,
                'fresh_seconds' => DiscoveredSystemdServices::FRESH_SECONDS,
                'limit' => $limit,
                'total' => $total,
                'count' => $count,
                'offset' => $offset,
                'more' => $offset + $count < $total,
                'machines' => [$block],
                'refreshHint' => self::REFRESH_HINT,
            ];
        }

        $query = $context->workspace->machines()
            ->whereIn('id', DiscoveredSystemdService::query()->select('machine_id'))
            ->orderBy('name')
            ->orderBy('id');
        $total = (clone $query)->count();
        $machines = $query->skip($offset)->take($limit)->get();
        $counts = DiscoveredSystemdService::query()
            ->whereIn('machine_id', $machines->pluck('id'))
            ->selectRaw('machine_id, count(*) as total')
            ->groupBy('machine_id')
            ->pluck('total', 'machine_id');

        $blocks = $machines->map(fn (Machine $machine) => $this->block($machine, $limit, 0, (int) ($counts[$machine->id] ?? 0)))->values()->all();
        $count = count($blocks);

        return [
            'as_of' => $asOf,
            'fresh_seconds' => DiscoveredSystemdServices::FRESH_SECONDS,
            'limit' => $limit,
            'total' => $total,
            'count' => $count,
            'offset' => $offset,
            'more' => $offset + $count < $total,
            'machines' => $blocks,
            'refreshHint' => self::REFRESH_HINT,
        ];
    }

    /** @return array<string, mixed> */
    private function block(Machine $machine, int $limit, int $offset, int $total): array
    {
        if ($offset === 0) {
            $read = DiscoveredSystemdServices::read($machine, $limit);
            $services = $read['services'];
        } else {
            $fetch = min(DiscoveredSystemdServices::MAX_READ_LIMIT, $offset + $limit);
            $read = DiscoveredSystemdServices::read($machine, $fetch);
            $services = array_slice($read['services'], $offset, $limit);
        }

        $count = count($services);
        $more = $offset + $count < $total;

        return [
            'machine_id' => $machine->id,
            'machine' => ['id' => $machine->id, 'name' => $machine->name],
            'name' => $machine->name,
            'online' => $read['online'],
            'fresh' => $read['fresh'],
            'fresh_seconds' => $read['fresh_seconds'],
            'as_of' => $read['as_of'],
            'truncated' => $more,
            'total' => $total,
            'count' => $count,
            'offset' => $offset,
            'more' => $more,
            'services' => $services,
        ];
    }
}
