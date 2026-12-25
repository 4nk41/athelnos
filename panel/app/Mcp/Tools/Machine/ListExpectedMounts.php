<?php

namespace App\Mcp\Tools\Machine;

use App\Mcp\McpContext;
use App\Mcp\Tool;
use App\Models\ExpectedMount;
use App\Support\Audit\NotAudited;

final class ListExpectedMounts extends Tool
{
    public function name(): string
    {
        return 'list_expected_mounts';
    }

    public function title(): string
    {
        return 'List expected mounts';
    }

    public function description(): string
    {
        return 'Lists the workspace’s expected-mount configuration, up to '.ExpectedMount::MAX_PER_WORKSPACE.' entries. Each entry has its mount path, fsType (local, cifs or nfs), optional source label, enabled flag, machine scope (null means every machine unless a machine-specific entry overrides it), resolved thresholds and the per-mount overrides. These are configuration and labels only: the panel never contacts a share or runs shell commands.';
    }

    #[NotAudited('A passive read of expected-mount configuration')]
    public function handle(McpContext $context, array $arguments): array
    {
        $mounts = $context->workspace->expectedMounts()->orderBy('mount_path')->orderByRaw('machine_id IS NOT NULL')->orderBy('id')->limit(ExpectedMount::MAX_PER_WORKSPACE)->get();

        return [
            'mounts' => $mounts->map(fn (ExpectedMount $mount) => $mount->toPageProps())->all(),
            'count' => $mounts->count(),
            'limits' => [
                'maxPerWorkspace' => ExpectedMount::MAX_PER_WORKSPACE,
                'maxPathLength' => ExpectedMount::MAX_PATH,
                'timeoutSeconds' => [ExpectedMount::MIN_TIMEOUT_SECONDS, ExpectedMount::MAX_TIMEOUT_SECONDS],
                'staleSeconds' => [ExpectedMount::MIN_STALE_SECONDS, ExpectedMount::MAX_STALE_SECONDS],
            ],
        ];
    }
}
