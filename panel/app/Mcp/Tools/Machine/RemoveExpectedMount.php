<?php

namespace App\Mcp\Tools\Machine;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;

final class RemoveExpectedMount extends Tool
{
    public function name(): string
    {
        return 'remove_expected_mount';
    }

    public function title(): string
    {
        return 'Remove an expected mount';
    }

    public function description(): string
    {
        return 'Removes one expected mount from this workspace by id. This removes configuration only: it never unmounts anything, contacts a share or changes a live machine.';
    }

    public function inputSchema(): array
    {
        return Schema::object(['id' => Schema::integer('The expected mount id to remove.', 1)], ['id']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, ['id' => ['required', 'integer', 'min:1']]);
        $mount = $context->workspace->expectedMounts()->find((int) $data['id']);
        if ($mount === null) {
            throw new ToolError('No expected mount with that id in '.$context->workspace->name.'.');
        }
        $mountPath = $mount->mount_path;
        $mount->delete();
        $context->record('expected_mount.remove', $mountPath, meta: ['mount' => $mountPath]);

        return ['removed' => true, 'mount' => $mountPath];
    }
}
