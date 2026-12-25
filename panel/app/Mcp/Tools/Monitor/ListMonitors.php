<?php

namespace App\Mcp\Tools\Monitor;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Models\Monitor;
use App\Support\Monitors\MonitorSchedulerHealth;
use Illuminate\Validation\Rule;

final class ListMonitors extends Tool
{
    public const MAX = 200;

    public function name(): string
    {
        return 'list_monitors';
    }

    public function title(): string
    {
        return 'List uptime monitors';
    }

    public function description(): string
    {
        return 'Lists the workspace’s uptime monitors (URLs and ports AthelnOS checks from outside your machines, or heartbeats that report to the panel), sorted by name like the Monitors page. Each has its id, name, type (http, tcp or heartbeat), target (the URL, host:port, or heartbeat cadence), currentStatus (authoritative for current state: up; down; pending = waiting for the first scheduled check or one failed check not yet confirmed, see error; paused; stale = scheduled checks stopped arriving; unknown = no reliable current state; late = a heartbeat is past cadence but within grace; disabled = heartbeat not configured), and the legacy fields status (last debounced result: up; down; pending; paused; late; disabled), since when that result changed, lastCheckedAt (last probe or heartbeat receipt time, including manual checks), lastScheduledCheckAt (last scheduled check time), lastHeartbeatAt, lastHeartbeatResult, lastHeartbeatSource and lastHeartbeatMessage. A manual check changes lastCheckedAt and may change status, but not lastScheduledCheckAt or scheduled health. Each also has response time and error, uptime over the last 7 and 30 days (percent, null before any check), check interval, the machine it’s linked to, the HTTPS certificate’s expiry, and alerts: enabled, muted (by mute_monitor or because its machine is in maintenance) and until when. Heartbeat monitors also include heartbeatState (never, ok, late, failed, missing, paused, disabled), cadence, grace; the token is never listed. '
            .'The response includes schedulerHealth at the top level: scheduler (healthy, stale or unknown), probe (healthy, stale, unknown or failed) and ISO timestamps lastTickAt, lastStartedAt, lastSuccessfulRunAt and lastFailedRunAt. It reports health and timestamps only. '
            .'Filter by status (the legacy last recorded status), currentStatus (freshness-aware current state), type, machine, or query (matches name, URL or host); muted true lists only monitors whose alerts are held. Both status filters apply before paging. Paged with limit (default 50) and offset. `plan` says how many monitors the plan allows and the shortest interval. Use get_monitor for one monitor’s history and incidents.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'status' => Schema::string('Only monitors with this legacy last recorded status (not freshness-aware; use currentStatus for current state).', Monitors::STATUSES),
            'currentStatus' => Schema::string('Only monitors with this current status: up, down, pending, paused, stale or unknown.', Monitors::CURRENT_STATUSES),
            'type' => Schema::string('Only http (a URL), tcp (a port) or heartbeat monitors.', Monitor::TYPES),
            'machine' => Schema::machine('Only monitors linked to this machine: its id or name.'),
            'query' => Schema::string('Text to look for in the name, URL or host (any case).', maxLength: 200),
            'muted' => Schema::boolean('true: only monitors whose alerts are held (muted, or their machine is in maintenance). false: only those that would alert.'),
            'limit' => Schema::integer('How many to return (default 50).', 1, self::MAX),
            'offset' => Schema::integer('How many to skip, for the next page.', 0),
        ]);
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, [
            'status' => ['nullable', Rule::in(Monitors::STATUSES)],
            'currentStatus' => ['nullable', Rule::in(Monitors::CURRENT_STATUSES)],
            'type' => ['nullable', Rule::in(Monitor::TYPES)],
            'machine' => ['nullable', Monitors::reference()],
            'query' => ['nullable', 'string', 'max:200'],
            'muted' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'between:1,'.self::MAX],
            'offset' => ['nullable', 'integer', 'min:0'],
        ]);
        $machine = isset($data['machine']) ? $context->machine($data['machine']) : null;
        $limit = (int) ($data['limit'] ?? 50);
        $offset = (int) ($data['offset'] ?? 0);
        $query = mb_strtolower(trim((string) ($data['query'] ?? '')));

        $monitors = $context->workspace->monitors()->with('machine')->orderBy('name')
            ->when($machine, fn ($q) => $q->where('machine_id', $machine->id))
            ->when(isset($data['type']), fn ($q) => $q->where('type', $data['type']))
            ->when(($data['status'] ?? null) === 'paused', fn ($q) => $q->where('paused', true))
            ->when(isset($data['status']) && $data['status'] !== 'paused', fn ($q) => $q->where('paused', false)->where('status', $data['status']))
            ->get()
            ->filter(fn (Monitor $m) => $query === '' || collect([$m->name, $m->url, $m->host])
                ->contains(fn ($v) => $v !== null && str_contains(mb_strtolower($v), $query)))
            ->filter(fn (Monitor $m) => ! isset($data['currentStatus']) || $m->currentStatus() === $data['currentStatus'])
            ->filter(fn (Monitor $m) => ! isset($data['muted']) || $m->muted() === (bool) $data['muted'])
            ->values();

        $page = $monitors->slice($offset, $limit)->values();
        $workspace = $context->workspace;

        return [
            'total' => $monitors->count(),
            'count' => $page->count(),
            'offset' => $offset,
            'more' => $offset + $page->count() < $monitors->count(),
            'monitors' => $page->map(fn (Monitor $m) => Monitors::row($m, $context))->all(),
            'schedulerHealth' => MonitorSchedulerHealth::snapshot(),
            'plan' => [
                'monitors' => $workspace->monitors()->count(),
                'monitorLimit' => $workspace->monitorLimit(),
                'minIntervalSeconds' => $workspace->minMonitorInterval(),
            ],
            'url' => $context->url('/monitors'),
        ];
    }
}
