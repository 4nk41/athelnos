<?php

namespace App\Mcp\Tools\Diagnostics;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\DiagnosticCheckResult;
use App\Support\Diagnostics\CheckResults;

final class GetCheckResult extends Tool
{
    public function name(): string
    {
        return 'get_check_result';
    }

    public function title(): string
    {
        return 'Get a stored check result';
    }

    public function description(): string
    {
        return 'Reads one stored, typed diagnostic check result from this workspace by its id, as list_check_results shows it. This is a passive, read-only read: it creates no job, sends no gateway request and never contacts a machine. Results from another workspace are not visible.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'result' => Schema::integer('The stored check result id.', 1),
        ], ['result']);
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, ['result' => ['required', 'integer', 'min:1']]);
        $id = (int) $data['result'];
        $result = DiagnosticCheckResult::query()
            ->where('workspace_id', $context->workspace->id)
            ->with('machine:id,name')
            ->whereKey($id)
            ->first();

        if ($result === null) {
            throw new ToolError("No check result #{$id} in {$context->workspace->name}. list_check_results shows stored results.");
        }

        return [
            'result' => CheckResults::present($result),
            'readOnly' => true,
        ];
    }
}
