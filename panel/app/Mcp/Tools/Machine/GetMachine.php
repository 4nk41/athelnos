<?php

namespace App\Mcp\Tools\Machine;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;

final class GetMachine extends Tool
{
    public function name(): string
    {
        return 'get_machine';
    }

    public function title(): string
    {
        return 'Get a machine';
    }

    public function description(): string
    {
        return 'Everything about one machine, as its page in the panel shows it: status, environment, group, IP and provider; facts (hostname, OS and version, kernel, architecture, CPU cores and model, total memory, whether Docker is there and its version, boot time, hosting region and zone, network interfaces); usage (CPU %, memory used and total, each disk’s size, use and %; CPU, memory and disk % are null unless it’s reporting now, and readingAt says when they were read); '
            .'a summary of its services by status, with any that aren’t running; its service groups; backups (schedule, destination, last backup and the latest run); maintenance window; its status page (address, whether it’s live) and whether the fleet status page shows it; the latest updates check (how many waiting, security ones, reboot needed); its last 10 jobs; its scheduled tasks (cron jobs and systemd timers: the command, schedule and when in plain words, user, last and next run where timers say, and the service it belongs to where that’s clear); and panel URLs. '
            .'Drive health (driveHealth) is the latest passive read-only per-drive SATA SMART/NVMe snapshot: overall status, freshness (current, stale, unknown or never), observedAt, and each drive’s name, kind, health (ok, failing or unknown), temperature Celsius, error counters, and status (supported, unsupported, permission_denied or error) kept separate from healthy. '
            .'Kernel events (kernelEvents) are opt-in host OOM kills, boot and boot-change events and reboot-required marker sightings, with source, timestamp, summary and a maintenance flag distinguishing deliberate maintenance from unexpected restarts; list_kernel_events searches them. '
            .'Mount health (mountHealth) is the passive expected-mount projection: each expected CIFS, NFS or local mount’s state (ok, missing, unreachable, hung, low-space, inode-low or unknown), thresholds and overrides. get_mount_health reads it directly. '
            .'Use list_services for the services themselves.';
    }

    public function inputSchema(): array
    {
        return Schema::object(['machine' => Schema::machine()], ['machine']);
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, ['machine' => ['required', ServerWork::reference()]]);

        return MachineView::detail($context->machine($data['machine']), $context);
    }
}
