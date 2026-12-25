<?php

namespace App\Mcp\Tools\Monitor;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Support\Monitors\Heartbeat;
use App\Support\Monitors\MonitorRunner;
use App\Support\Monitors\MonitorSettings;

use function Illuminate\Support\defer;

final class CreateMonitor extends Tool
{
    public function name(): string
    {
        return 'create_monitor';
    }

    public function title(): string
    {
        return 'Add an uptime monitor';
    }

    public function description(): string
    {
        return 'Adds an uptime monitor that AthelnOS checks from outside your machines, or a heartbeat monitor that waits for your service or cron to POST to the panel. type http checks a URL (up: any 2xx or 3xx answer, or exactly expected_status; keyword, header assertion, redirect/final-destination assertions are optional, and redirects are not followed unless follow_redirects is true, then at most 3 hops re-pinned to public addresses); type tcp checks that host:port accepts connections; type dns checks a hostname’s A, AAAA, CNAME, MX or TXT records, optionally matching expected_dns_value; type heartbeat waits for an authenticated beacon every cadence seconds (default 300) and alerts when it is missing after grace seconds (default 60) or explicitly failed. Give url for http, host and port for tcp, host and dns_record_type for dns, or cadence and grace for heartbeat (type is taken from that when left out). '
            .'interval defaults to every minute (or the plan’s shortest, if that’s longer), timeout to 10 s, alerts to on, and name to the URL’s hostname (or host:port). Two failed checks in a row count as down: an incident opens and alerts go out (see get_alert_settings); the first passing check closes it. The address must be reachable from the internet: private and internal addresses are refused, and the plan limits how many monitors there are and how often they’re checked. '
            .'The first check runs within a few seconds of adding it: call get_monitor a little later to see it. Returns the new monitor.';
    }

    public function inputSchema(): array
    {
        return Schema::object(MonitorInput::properties());
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function openWorld(): bool
    {
        return true;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        Monitors::throttle($context, 'create', 30, 'That’s a lot of monitors added in a minute.');
        $workspace = $context->workspace;
        if (($full = MonitorSettings::limitReached($workspace)) !== null) {
            throw new ToolError($full);
        }

        $data = app(MonitorSettings::class)->validate(MonitorInput::from($context, $arguments), $workspace);

        $monitor = $workspace->monitors()->create([
            ...$data,
            'status' => 'pending',
            'next_check_at' => now(),
        ]);
        $heartbeatToken = $monitor->isHeartbeat() ? Heartbeat::rotate($monitor) : null;
        $context->record('monitor.add', $monitor->name, $monitor->machine, ['target' => $monitor->target()]);

        $runner = app(MonitorRunner::class);
        defer(fn () => $runner->run(collect([$monitor->fresh(['workspace'])])));

        return [
            'monitor' => Monitors::detail($monitor->fresh('machine'), $context),
            ...($heartbeatToken !== null ? [
                'heartbeatToken' => $heartbeatToken,
                'heartbeatEndpoint' => url('/api/heartbeat'),
            ] : []),
            'note' => $heartbeatToken !== null
                ? "Added {$monitor->name}. Send heartbeats with POST ".url('/api/heartbeat').' and Authorization: Bearer <heartbeatToken>; the token is shown only in this response. '.Heartbeat::CAVEAT
                : "Added {$monitor->name}. The first check runs within a few seconds: call get_monitor to see it.",
        ];
    }
}
