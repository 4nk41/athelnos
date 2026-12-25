<?php

namespace App\Mcp\Tools\Machine;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Support\Audit\NotAudited;
use App\Support\Machines\MountHealth;

final class GetMountHealth extends Tool
{
    public function name(): string
    {
        return 'get_mount_health';
    }

    public function title(): string
    {
        return 'Read a machine’s expected mount health';
    }

    public function description(): string
    {
        return 'Reads the workspace-scoped expected mounts for one machine and their latest passive health: state (ok, missing, unreachable, hung, low-space, inode-low or unknown), severity, reason, since, observedAt, ageSeconds, staleAfterSeconds and timeoutSeconds. Each entry also has its resolved thresholds, per-mount overrides, capacity and inode percentages, probeState and probeObservedAt. Mounts are compared with the daemon’s bounded filesystem sample and mount_probes report (CIFS, NFS or local); the panel never runs shell commands, opens a share, probes TCP 445 or blocks waiting on a mount. This read creates no job and sends no gateway request.';
    }

    public function inputSchema(): array
    {
        return Schema::object(['machine' => Schema::machine()], ['machine']);
    }

    #[NotAudited('A passive read of expected mount health')]
    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, ['machine' => ['required', ServerWork::reference()]]);
        $machine = $context->machine($data['machine']);

        return [
            'machine' => ['id' => $machine->id, 'name' => $machine->name],
            ...MountHealth::of($machine),
        ];
    }
}
