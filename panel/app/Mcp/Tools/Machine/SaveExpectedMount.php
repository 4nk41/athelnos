<?php

namespace App\Mcp\Tools\Machine;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\ExpectedMount;
use App\Models\Machine;
use App\Support\Machines\ExpectedMountSettings;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

final class SaveExpectedMount extends Tool
{
    public function name(): string
    {
        return 'save_expected_mount';
    }

    public function title(): string
    {
        return 'Save an expected mount';
    }

    public function description(): string
    {
        return 'Creates or updates one workspace expected mount: mountPath (absolute path, up to 200 characters), fsType (local, cifs or nfs; nfs4 and smb are folded into nfs and cifs), optional source label, optional machine scoped to this workspace (left out for every machine; a machine-specific entry overrides a workspace entry for the same path), enabled, and per-mount thresholds warningPercent, criticalPercent, clearPercent, inodeWarningPercent, inodeCriticalPercent, inodeClearPercent, timeoutSeconds (1–30) and staleAfterSeconds (30–3600). Thresholds must satisfy clear < warning <= critical; null clears an override. This only saves configuration: it never enables a mount check on a live machine, touches a share or runs a command.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'id' => Schema::integer('The existing expected mount id to update. Leave out to create one.', 1),
            'machine' => Schema::string('Optional machine in this workspace (id or name) to scope it to. Blank clears the scope.', maxLength: 120),
            'mountPath' => Schema::string('Absolute mount path, like /mnt/data.', maxLength: ExpectedMount::MAX_PATH),
            'fsType' => Schema::string('Filesystem type: local, cifs (smb/smb3 too) or nfs (nfs4 too).', ExpectedMount::FS_TYPES),
            'source' => Schema::string('Optional share or device label for people. Never contacted or executed.', maxLength: ExpectedMount::MAX_SOURCE),
            'enabled' => Schema::boolean('Whether this expected mount is evaluated.'),
            'warningPercent' => Schema::integer('Space warning threshold.', 1, 99),
            'criticalPercent' => Schema::integer('Space critical threshold.', 1, 100),
            'clearPercent' => Schema::integer('Space clear threshold for hysteresis.', 0, 99),
            'inodeWarningPercent' => Schema::integer('Inode warning threshold.', 1, 99),
            'inodeCriticalPercent' => Schema::integer('Inode critical threshold.', 1, 100),
            'inodeClearPercent' => Schema::integer('Inode clear threshold for hysteresis.', 0, 99),
            'timeoutSeconds' => Schema::integer('Bounded daemon probe timeout in seconds.', ExpectedMount::MIN_TIMEOUT_SECONDS, ExpectedMount::MAX_TIMEOUT_SECONDS),
            'staleAfterSeconds' => Schema::integer('How long a mount observation stays current, in seconds.', ExpectedMount::MIN_STALE_SECONDS, ExpectedMount::MAX_STALE_SECONDS),
        ]);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function idempotent(): bool
    {
        return true;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $workspace = $context->workspace;
        $data = $this->validate($arguments, [
            'id' => ['sometimes', 'integer', 'min:1'],
            'machine' => ['sometimes', 'nullable', 'string', 'max:120'],
            'mountPath' => ['sometimes', 'string', 'max:'.ExpectedMount::MAX_PATH],
            'fsType' => ['sometimes', 'string', 'max:32'],
            'source' => ['sometimes', 'nullable', 'string', 'max:'.ExpectedMount::MAX_SOURCE],
            'enabled' => ['sometimes', 'boolean'],
            'warningPercent' => ['sometimes', 'nullable', 'integer'],
            'criticalPercent' => ['sometimes', 'nullable', 'integer'],
            'clearPercent' => ['sometimes', 'nullable', 'integer'],
            'inodeWarningPercent' => ['sometimes', 'nullable', 'integer'],
            'inodeCriticalPercent' => ['sometimes', 'nullable', 'integer'],
            'inodeClearPercent' => ['sometimes', 'nullable', 'integer'],
            'timeoutSeconds' => ['sometimes', 'nullable', 'integer'],
            'staleAfterSeconds' => ['sometimes', 'nullable', 'integer'],
        ]);

        $mount = null;
        if (isset($data['id'])) {
            $mount = $workspace->expectedMounts()->find((int) $data['id']);
            if ($mount === null) {
                throw new ToolError('No expected mount with that id in '.$workspace->name.'.');
            }
        } elseif (! isset($data['machine']) && ! array_key_exists('mountPath', $data) && ! array_key_exists('fsType', $data)) {
            throw new ToolError('Give mountPath and fsType to create an expected mount.');
        }

        $settings = [
            'mount_path' => $data['mountPath'] ?? null,
            'fs_type' => $data['fsType'] ?? null,
        ];
        foreach ([
            'warningPercent' => 'warning_percent',
            'criticalPercent' => 'critical_percent',
            'clearPercent' => 'clear_percent',
            'inodeWarningPercent' => 'inode_warning_percent',
            'inodeCriticalPercent' => 'inode_critical_percent',
            'inodeClearPercent' => 'inode_clear_percent',
            'timeoutSeconds' => 'probe_timeout_seconds',
            'staleAfterSeconds' => 'stale_after_seconds',
        ] as $from => $to) {
            if (array_key_exists($from, $data)) {
                $settings[$to] = $data[$from];
            }
        }
        if (array_key_exists('source', $data)) {
            $settings['source'] = $data['source'];
        }
        if (array_key_exists('enabled', $data)) {
            $settings['enabled'] = $data['enabled'];
        }
        if (array_key_exists('machine', $data)) {
            if ($data['machine'] === null || trim((string) $data['machine']) === '') {
                $settings['machine_id'] = null;
            } else {
                $machine = $this->machine($context, $data['machine']);
                $settings['machine_id'] = $machine->id;
            }
        }
        $settings = array_filter($settings, fn ($value, $key) => array_key_exists($key, array_flip([
            'mount_path', 'fs_type', 'source', 'machine_id', 'enabled',
            'warning_percent', 'critical_percent', 'clear_percent',
            'inode_warning_percent', 'inode_critical_percent', 'inode_clear_percent',
            'probe_timeout_seconds', 'stale_after_seconds',
        ])) && ($value !== null || in_array($key, ['source', 'machine_id', 'warning_percent', 'critical_percent', 'clear_percent', 'inode_warning_percent', 'inode_critical_percent', 'inode_clear_percent', 'probe_timeout_seconds', 'stale_after_seconds'], true)), ARRAY_FILTER_USE_BOTH);

        if ($mount === null && (! isset($settings['mount_path']) || ! isset($settings['fs_type']))) {
            throw new ToolError('Give mountPath and fsType to create an expected mount.');
        }

        try {
            $saved = ExpectedMountSettings::save($workspace, $settings, $mount);
        } catch (ValidationException $e) {
            throw new ToolError('Invalid arguments: '.implode(' ', array_values(Arr::flatten($e->errors()))));
        }

        $context->record($mount === null ? 'expected_mount.create' : 'expected_mount.update', $saved->mount_path, meta: ['mount' => $saved->mount_path, 'fs_type' => $saved->fs_type]);

        return [
            'mount' => $saved->toPageProps(),
            'note' => 'Saved configuration only. The panel does not probe shares or change anything on a live machine.',
        ];
    }

    private function machine(McpContext $context, string $reference): Machine
    {
        $reference = trim($reference);
        if ($reference !== '' && ctype_digit($reference) && ($machine = $context->workspace->machines()->find((int) $reference)) !== null) {
            return $machine;
        }
        $matches = $context->workspace->machines()->whereRaw('lower(name) = ?', [mb_strtolower($reference)])->get();
        if ($matches->count() === 1) {
            return $matches->first();
        }

        throw new ToolError("No machine “{$reference}” in {$context->workspace->name}.");
    }
}
