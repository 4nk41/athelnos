<?php

namespace App\Mcp\Tools\Machine;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Support\Machines\KernelEvents;
use Illuminate\Validation\Rule;

final class ListKernelEvents extends Tool
{
    public function name(): string
    {
        return 'list_kernel_events';
    }

    public function title(): string
    {
        return 'List kernel events';
    }

    public function description(): string
    {
        return 'Lists the workspace’s opt-in host kernel events: OOM kills, boots, boot changes and reboot-required marker sightings reported by machines whose machine policy turns kernelEvents on. '
            .'Each event has id, machineId, machine (id and name), kind, severity, source, summary, detail, at (ISO 8601), timestamp (Unix), maintenance (true when it fell inside a planned maintenance window or the machine’s maintenance period), unexpected (the opposite) and bounded data. '
            .'Filters narrow by machine (its id or name), kind, maintenance, source, since and until (Unix timestamps), and query (searches summary, source, detail and kind). '
            .'Results are newest first and paged with limit (1–200, default 50) and offset (0–10000); count, total, offset, limit and more describe the page. This is read-only: it only reads events already stored, never contacts a machine and changes nothing.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'machine' => Schema::machine('Only this machine: its id or its name. Leave out for every machine in the workspace.'),
            'kind' => Schema::string('Only this kind of event.', KernelEvents::KINDS),
            'maintenance' => Schema::boolean('true for events during deliberate maintenance; false for unexpected ones.'),
            'source' => Schema::string('Only events from this exact source, like kernel.oom or /run/reboot-required.', maxLength: KernelEvents::MAX_SOURCE),
            'since' => Schema::integer('Only events at or after this Unix timestamp.', 0),
            'until' => Schema::integer('Only events at or before this Unix timestamp.', 0),
            'query' => Schema::string('Search summary, source, detail and kind.', maxLength: 200),
            'limit' => Schema::integer('How many events to return (1–200, default 50).', 1, KernelEvents::MAX_LIMIT),
            'offset' => Schema::integer('How many events to skip (0–10000, default 0).', 0, KernelEvents::MAX_OFFSET),
        ]);
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate(ServerWork::trimmed($arguments, 'machine', 'source', 'query'), [
            'machine' => ['sometimes', 'required', ServerWork::reference()],
            'kind' => ['sometimes', 'required', Rule::in(KernelEvents::KINDS)],
            'maintenance' => ['sometimes', 'required', 'boolean'],
            'source' => ['sometimes', 'nullable', 'string', 'max:'.KernelEvents::MAX_SOURCE],
            'since' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'until' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'query' => ['sometimes', 'nullable', 'string', 'max:200'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.KernelEvents::MAX_LIMIT],
            'offset' => ['sometimes', 'integer', 'min:0', 'max:'.KernelEvents::MAX_OFFSET],
        ], [
            'kind.in' => 'Pick oom_kill, boot, boot_change or reboot_required.',
        ]);

        $filters = [];
        if (isset($data['machine'])) {
            $filters['machine_id'] = $context->machine($data['machine'])->id;
        }
        foreach (['kind', 'maintenance', 'source', 'since', 'until', 'query', 'limit', 'offset'] as $key) {
            if (array_key_exists($key, $data)) {
                $filters[$key] = $data[$key];
            }
        }

        return KernelEvents::search($context->workspace, $filters);
    }
}
