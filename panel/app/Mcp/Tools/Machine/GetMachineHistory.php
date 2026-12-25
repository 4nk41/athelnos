<?php

namespace App\Mcp\Tools\Machine;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Support\Machines\MachineHistory;

final class GetMachineHistory extends Tool
{
    public function name(): string
    {
        return 'get_machine_history';
    }

    public function title(): string
    {
        return 'Read machine history';
    }

    public function description(): string
    {
        return 'Historical readings from a machine’s minute samples: CPU percent (average and max), memory bytes (average used and max), disk percent (max), 1, 5 and 15 minute load averages, process count, network rx and tx bytes, and the sample count. '
            .'from and to are inclusive ISO 8601 UTC timestamps, within the last 30 days and spanning at most 30 days. bucket auto (the default) groups readings with avg/max SQL aggregation and fills gaps into at most 120 points; bucket minute returns observed rows ordered by ts then id, with limit default 500 and max 2000. Over the limit is an error, not truncation. Each point has at and ts plus a units map.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'machine' => Schema::machine(),
            'from' => Schema::string('Start of the range, inclusive: ISO 8601 UTC, like 2026-10-05T12:00:00Z.', maxLength: 40),
            'to' => Schema::string('End of the range, inclusive: ISO 8601 UTC, after from and at most 30 days later.', maxLength: 40),
            'bucket' => Schema::string('auto (default) aggregates into at most 120 points; minute returns observed minute rows.', MachineHistory::BUCKETS),
            'limit' => Schema::integer('For bucket=minute: how many observed rows to allow (default 500, max 2000). More than this is an error.', 1, MachineHistory::MAX_LIMIT),
        ], ['machine', 'from', 'to']);
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, ['machine' => ['required', ServerWork::reference()]]);
        $machine = $context->machine($data['machine']);

        return MachineHistory::report($machine, $arguments);
    }
}
