<?php

namespace App\Mcp\Tools\Diagnostics;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Mcp\Tools\Machine\ServerWork;
use App\Support\Diagnostics\CheckResults;

final class ListCheckResults extends Tool
{
    public function name(): string
    {
        return 'list_check_results';
    }

    public function title(): string
    {
        return 'List stored check results';
    }

    public function description(): string
    {
        return 'Reads the workspace’s stored, typed diagnostic check results from external sources, newest observed first. This is a passive, read-only path: it creates no job, sends no gateway request and never contacts a machine. '
            .'Each result has id, source, externalId, checkKey, checkName, checkType, status (pass, warn, fail or unknown), service, summary, bounded details, machine (id and name when tied to one), observedAt, receivedAt, ageSeconds and readOnly true. '
            .'Filters: machine (id or name in this workspace), source, check_key, check_type, status, service, from and to (inclusive ISO 8601 timestamps with timezone, spanning at most 366 days). Results always stay inside this workspace. limit is 1–200 (default 50); offset pages through the rest.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'machine' => Schema::machine('Only results for this machine: its id or name.'),
            'source' => Schema::string('Only results from this external source.', maxLength: 40),
            'check_key' => Schema::string('Only results for this check key.', maxLength: 120),
            'check_type' => Schema::string('Only this kind of check.', CheckResults::TYPES),
            'status' => Schema::string('Only results with this status.', CheckResults::STATUSES),
            'service' => Schema::string('Only results tied to this service key or name.', maxLength: 300),
            'from' => Schema::string('Only results observed at or after this ISO 8601 time with timezone.', maxLength: 40),
            'to' => Schema::string('Only results observed at or before this ISO 8601 time with timezone.', maxLength: 40),
            'limit' => Schema::integer('How many results to return (1–200, default 50).', 1, CheckResults::MAX_LIMIT),
            'offset' => Schema::integer('How many results to skip (0–10000, default 0).', 0, CheckResults::MAX_OFFSET),
        ]);
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $input = $arguments;
        if (array_key_exists('machine', $input) && $input['machine'] !== null) {
            $data = $this->validate(['machine' => $input['machine']], ['machine' => ['required', ServerWork::reference()]]);
            $machine = $context->machine($data['machine']);
            $input['machine_id'] = $machine->id;
        }
        unset($input['machine']);

        return CheckResults::listing($context->workspace, $input);
    }
}
