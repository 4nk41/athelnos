<?php

namespace App\Mcp\Tools\Diagnostics;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\Tools\Machine\ServerWork;
use App\Support\Diagnostics\CheckResults;

final class IngestCheckResult extends Tool
{
    public function name(): string
    {
        return 'ingest_check_result';
    }

    public function title(): string
    {
        return 'Ingest an external check result';
    }

    public function description(): string
    {
        return 'Stores one typed, read-only diagnostic observation from an external check source (uptime, monitoring, backup or a security scan) inside this workspace, optionally tied to one machine and service. '
            .'Only bounded observation fields are accepted: source, check_key, status (pass, warn, fail or unknown), observed_at (ISO 8601 with timezone), and optional external_id, check_name, check_type (http, tcp, dns, heartbeat, process, backup, security or custom), service, summary and up to 20 details entries of text key/value pairs. '
            .'The stored record is passive evidence: nothing is sent to any machine, no daemon job is created and no command, shell or lifecycle action runs. Duplicate or unknown extra fields are refused. Read stored results with list_check_results or get_check_result.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'machine' => Schema::machine('Optional machine this check observed: its id or name in this workspace.'),
            'source' => Schema::string('Where the result came from, like uptime or monitoring (lowercase letters, digits, dots, underscores or dashes).', maxLength: 40),
            'external_id' => Schema::string('Optional id assigned by the external source.', maxLength: 120),
            'check_key' => Schema::string('The check identifier inside the source, like api-tls or disk-root.', maxLength: 120),
            'check_name' => Schema::string('Optional readable name for the check.', maxLength: 160),
            'check_type' => Schema::string('The kind of check.', CheckResults::TYPES),
            'status' => Schema::string('The observed status.', CheckResults::STATUSES),
            'service' => Schema::string('Optional service key or name on the machine.', maxLength: 300),
            'summary' => Schema::string('Optional short plain-text result summary.', maxLength: 500),
            'observed_at' => Schema::string('When the source observed the result, ISO 8601 with timezone, like 2026-12-25T10:00:00Z.', maxLength: 40),
            'details' => Schema::array(Schema::object([
                'key' => Schema::string('Detail key (lowercase letters, digits, dots, underscores or dashes).', maxLength: CheckResults::MAX_DETAIL_KEY),
                'value' => Schema::string('Detail value.', maxLength: CheckResults::MAX_DETAIL_VALUE),
            ], ['key', 'value']), 'Up to 20 text key/value details.', CheckResults::MAX_DETAILS),
        ], ['source', 'check_key', 'status', 'observed_at']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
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

        $result = CheckResults::ingest($context->workspace, $input);
        $context->record('diagnostic.ingest', $result->check_key, $result->machine, array_filter([
            'source' => $result->source,
            'status' => $result->status,
            'external_id' => $result->external_id,
        ], fn ($value) => $value !== null));

        return [
            'result' => CheckResults::present($result),
            'readOnly' => true,
            'note' => 'Stored as read-only diagnostic evidence. No machine was contacted and no job, command or lifecycle action was dispatched.',
        ];
    }
}
