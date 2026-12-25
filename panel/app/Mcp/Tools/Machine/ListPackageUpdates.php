<?php

namespace App\Mcp\Tools\Machine;

use App\Http\Controllers\UpdatesController;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\MachinePackageUpdate;
use App\Support\Machines\PackageUpdateFreshness;
use App\Support\Machines\PackageUpdates;

final class ListPackageUpdates extends Tool
{
    public function name(): string
    {
        return 'list_package_updates';
    }

    public function title(): string
    {
        return 'List OS updates across machines';
    }

    public function description(): string
    {
        return 'Lists the operating system package updates waiting across the workspace’s machines, one entry per package, from machines whose last check is current. A machine is current only when its last accepted check is recent, online and complete; stale, partly checked (incomplete) and never-checked machines are counted separately, and their stored package rows are history and are not included in the active package list or active summary totals. Each package has whether it’s a security update, the machines it waits on, the versions offered (each with the OS release and the machines offering it: exact versions in create_package_rollout must be one of these), the versions installed now, and the machines holding it at its version. '
            .'The summary counts updates, packages, security, machinesWithUpdates and current rebootRequired only from current snapshots, and includes freshness counts by state (current, stale, unknown, never) plus oldestCurrentCheck and newestCurrentCheck. Each machine entry keeps its legacy last stored counts and adds explicit freshness (state, reason, ageSeconds, estimated) and refresh (state, reason, jobId); reasons are safe codes, never raw job errors or credentials. Filter with security (only security updates), machine (one machine’s id or name) and query (part of a package name). Up to limit packages (1-500, default 100) from offset.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'security' => Schema::boolean('Only security updates.'),
            'machine' => Schema::machine('Only updates waiting on this machine: its id or name.'),
            'query' => Schema::string('Only packages whose name contains this.', maxLength: 120),
            'limit' => Schema::integer('How many packages to return (1–500, default 100).', 1, 500),
            'offset' => Schema::integer('How many to skip, for the next page (default 0).', 0),
        ]);
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, [
            'security' => ['sometimes', 'boolean'],
            'machine' => ['sometimes', 'nullable', ServerWork::reference()],
            'query' => ['sometimes', 'nullable', 'string', 'max:120'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'offset' => ['sometimes', 'integer', 'min:0'],
        ]);

        $machines = $context->workspace->machines()->whereNotNull('uid')->orderBy('name')->get();
        if (filled($data['machine'] ?? null)) {
            $only = $context->machine($data['machine']);
            $machines = $machines->where('id', $only->id)->values();
        }
        $rows = MachinePackageUpdate::query()->whereIn('machine_id', $machines->pluck('id'))->orderBy('name')
            ->get(['machine_id', 'name', 'installed', 'candidate', 'security']);
        $jobs = DaemonJob::query()
            ->whereIn('machine_id', $machines->pluck('id'))->where('kind', 'package_updates')
            ->whereIn('state', ['queued', 'running', 'succeeded', 'failed', 'cancelled', 'timed_out', 'refused'])
            ->orderByDesc('created_at')->orderByDesc('id')->get()
            ->filter(fn (DaemonJob $job) => PackageUpdates::isReadJob($job))
            ->groupBy('machine_id');
        $snapshots = [];
        foreach ($machines as $machine) {
            $machineJobs = $jobs->get($machine->id, collect());
            $snapshots[$machine->id] = PackageUpdateFreshness::snapshot($machine, $machineJobs);
        }
        $currentMachines = $machines->filter(fn (Machine $machine) => $snapshots[$machine->id]['freshness']['state'] === PackageUpdateFreshness::CURRENT)->values();
        $currentIds = $currentMachines->pluck('id');
        $currentRows = $rows->whereIn('machine_id', $currentIds)->values();

        $names = $machines->pluck('name', 'id');
        $search = mb_strtolower(trim((string) ($data['query'] ?? '')));
        $packages = collect(UpdatesController::packages($machines, $currentRows))
            ->filter(fn (array $p) => ! ($data['security'] ?? false) || $p['security'])
            ->filter(fn (array $p) => $search === '' || str_contains(mb_strtolower($p['name']), $search))
            ->values();

        $offset = (int) ($data['offset'] ?? 0);
        $page = $packages->slice($offset, (int) ($data['limit'] ?? 100))->values();
        $machineRef = fn (int $id) => ['id' => $id, 'name' => $names[$id] ?? null];

        $checked = $currentMachines->whereNotNull('updates_checked_at');
        $oldest = $checked->min('updates_checked_at');
        $newest = $checked->max('updates_checked_at');
        $perMachine = fn (MachinePackageUpdate $row) => $row->machine_id.'|'.$row->name;
        $freshness = ['current' => 0, 'stale' => 0, 'unknown' => 0, 'never' => 0];
        foreach ($machines as $machine) {
            $state = $snapshots[$machine->id]['freshness']['state'] ?? 'unknown';
            $freshness[$state] = ($freshness[$state] ?? 0) + 1;
        }

        $machineRows = [];
        foreach ($machines as $m) {
            $machineRows[] = [
                'id' => $m->id,
                'name' => $m->name,
                ...MachineView::updateSummary($m),
                ...$snapshots[$m->id],
            ];
        }

        return [
            'summary' => [
                'updates' => $currentRows->unique($perMachine)->count(),
                'packages' => $currentRows->pluck('name')->unique()->count(),
                'security' => $currentRows->where('security', true)->unique($perMachine)->count(),
                'machinesWithUpdates' => $currentRows->pluck('machine_id')->unique()->count(),
                'machines' => $machines->count(),
                'neverChecked' => $freshness['never'],
                'rebootRequired' => $currentMachines->filter(fn (Machine $m) => $m->needsReboot())->count(),
                'oldestCheck' => $oldest?->toIso8601String(),
                'freshness' => $freshness,
                'oldestCurrentCheck' => $oldest?->toIso8601String(),
                'newestCurrentCheck' => $newest?->toIso8601String(),
            ],
            'total' => $packages->count(),
            'count' => $page->count(),
            'offset' => $offset,
            'more' => $offset + $page->count() < $packages->count(),
            'packages' => $page->map(fn (array $p) => [
                'name' => $p['name'],
                'security' => $p['security'],
                'machines' => array_map($machineRef, $p['machineIds']),
                'versions' => array_map(fn (array $v) => [
                    'version' => $v['version'],
                    'osRelease' => $v['release'],
                    'os' => $v['os'],
                    'machines' => array_map($machineRef, $v['machineIds']),
                ], $p['versions']),
                'installed' => $p['installed'],
                'heldOn' => array_map($machineRef, $p['heldOn']),
            ])->all(),
            'machines' => $machineRows,
            'url' => $context->url('/updates'),
        ];
    }
}
