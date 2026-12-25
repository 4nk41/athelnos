<?php

namespace App\Mcp\Tools\Machine;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Support\Audit\NotAudited;
use App\Support\Machines\FilesystemCapacity;

final class GetFilesystemCapacity extends Tool
{
    public function name(): string
    {
        return 'get_filesystem_capacity';
    }

    public function title(): string
    {
        return 'Read a machine’s filesystem capacity';
    }

    public function description(): string
    {
        return 'Reads the machine’s last timestamped filesystem capacity sample: observedAt (ISO-8601, or null when never measured), ageSeconds, freshness (fresh for 15 minutes, stale after that, or unknown without a measurement), and up to eight filesystems with mount, device and fsType from facts (labels only), totalBytes, usedBytes, availableBytes, percent and observedAt. Facts alone never produce measured usage or a timestamp. This is a passive read: it creates no job, sends no gateway request and does not contact the machine. get_disk_usage scans the machine on demand.';
    }

    public function inputSchema(): array
    {
        return Schema::object(['machine' => Schema::machine()], ['machine']);
    }

    #[NotAudited('A passive read of the last filesystem capacity projection')]
    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, ['machine' => ['required', ServerWork::reference()]]);
        $machine = $context->machine($data['machine']);

        return [
            'machine' => ['id' => $machine->id, 'name' => $machine->name],
            ...FilesystemCapacity::of($machine),
        ];
    }
}
