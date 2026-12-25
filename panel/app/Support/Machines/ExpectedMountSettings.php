<?php

namespace App\Support\Machines;

use App\Models\ExpectedMount;
use App\Models\Workspace;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ExpectedMountSettings
{
    /**
     * @param  array<string, mixed>  $input
     */
    public static function save(Workspace $workspace, array $input, ?ExpectedMount $mount = null): ExpectedMount
    {
        $data = self::validated($input, $workspace, $mount);

        if ($mount === null) {
            $mount = new ExpectedMount;
            $mount->forceFill(['workspace_id' => $workspace->id]);
        }

        $mount->fill($data);
        $mount->save();

        return $mount->refresh();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function validated(array $input, Workspace $workspace, ?ExpectedMount $mount = null): array
    {
        $input = self::normalizeKeys($input);
        $current = $mount === null ? [] : [
            'mount_path' => $mount->mount_path,
            'fs_type' => $mount->fs_type,
            'source' => $mount->source,
            'machine_id' => $mount->machine_id,
            'enabled' => $mount->enabled,
            'warning_percent' => $mount->warning_percent,
            'critical_percent' => $mount->critical_percent,
            'clear_percent' => $mount->clear_percent,
            'inode_warning_percent' => $mount->inode_warning_percent,
            'inode_critical_percent' => $mount->inode_critical_percent,
            'inode_clear_percent' => $mount->inode_clear_percent,
            'probe_timeout_seconds' => $mount->probe_timeout_seconds,
            'stale_after_seconds' => $mount->stale_after_seconds,
        ];

        $candidate = array_replace($current, array_intersect_key($input, array_flip([
            'mount_path', 'fs_type', 'source', 'machine_id', 'enabled',
            'warning_percent', 'critical_percent', 'clear_percent',
            'inode_warning_percent', 'inode_critical_percent', 'inode_clear_percent',
            'probe_timeout_seconds', 'stale_after_seconds',
        ])));

        if (is_string($candidate['mount_path'] ?? null)) {
            $candidate['mount_path'] = self::normalizeMountPath($candidate['mount_path']);
        }
        if (is_string($candidate['fs_type'] ?? null)) {
            $candidate['fs_type'] = self::normalizeFsType($candidate['fs_type']);
        }
        if (is_string($candidate['source'] ?? null)) {
            $candidate['source'] = trim($candidate['source']);
            if ($candidate['source'] === '') {
                $candidate['source'] = null;
            }
        }

        $data = Validator::make($candidate, [
            'mount_path' => ['required', 'string', 'max:'.ExpectedMount::MAX_PATH, 'regex:#^/[^\x00-\x1F\x7F]*$#', function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && preg_match('#(?:^|/)\.\.(?:/|$)#', $value) === 1) {
                    $fail('The mount path cannot contain a .. segment.');
                }
            }],
            'fs_type' => ['required', Rule::in(ExpectedMount::FS_TYPES)],
            'source' => ['nullable', 'string', 'max:'.ExpectedMount::MAX_SOURCE, 'regex:/^[^\x00-\x1F\x7F]*$/'],
            'machine_id' => ['nullable', 'integer', Rule::exists('machines', 'id')->where('workspace_id', $workspace->id)],
            'enabled' => ['sometimes', 'boolean'],
            'warning_percent' => ['nullable', 'integer', 'between:1,99'],
            'critical_percent' => ['nullable', 'integer', 'between:1,100'],
            'clear_percent' => ['nullable', 'integer', 'between:0,99'],
            'inode_warning_percent' => ['nullable', 'integer', 'between:1,99'],
            'inode_critical_percent' => ['nullable', 'integer', 'between:1,100'],
            'inode_clear_percent' => ['nullable', 'integer', 'between:0,99'],
            'probe_timeout_seconds' => ['nullable', 'integer', 'between:'.ExpectedMount::MIN_TIMEOUT_SECONDS.','.ExpectedMount::MAX_TIMEOUT_SECONDS],
            'stale_after_seconds' => ['nullable', 'integer', 'between:'.ExpectedMount::MIN_STALE_SECONDS.','.ExpectedMount::MAX_STALE_SECONDS],
        ], [
            'mount_path.required' => 'Enter the mount path to expect, like /mnt/data.',
            'mount_path.regex' => 'The mount path must be an absolute path without control characters.',
            'fs_type.in' => 'The filesystem type must be local, cifs or nfs.',
            'machine_id.exists' => 'That machine is not in this workspace.',
        ])->validate();

        $data['enabled'] = (bool) ($data['enabled'] ?? $current['enabled'] ?? true);
        $data['source'] = $data['source'] ?? null;
        $data['machine_id'] = isset($data['machine_id']) ? (int) $data['machine_id'] : null;
        $data['mount_path'] = self::normalizeMountPath((string) $data['mount_path']);
        $data['fs_type'] = self::normalizeFsType((string) $data['fs_type']);

        $defaults = ExpectedMount::defaults();
        $space = [
            'clear' => (int) ($data['clear_percent'] ?? $defaults['clearPercent']),
            'warning' => (int) ($data['warning_percent'] ?? $defaults['warningPercent']),
            'critical' => (int) ($data['critical_percent'] ?? $defaults['criticalPercent']),
        ];
        $inodes = [
            'clear' => (int) ($data['inode_clear_percent'] ?? $defaults['inodeClearPercent']),
            'warning' => (int) ($data['inode_warning_percent'] ?? $defaults['inodeWarningPercent']),
            'critical' => (int) ($data['inode_critical_percent'] ?? $defaults['inodeCriticalPercent']),
        ];
        $timeout = (int) ($data['probe_timeout_seconds'] ?? $defaults['timeoutSeconds']);
        $stale = (int) ($data['stale_after_seconds'] ?? $defaults['staleAfterSeconds']);

        $errors = [];
        if (! ($space['clear'] < $space['warning'] && $space['warning'] <= $space['critical'])) {
            $errors['thresholds'][] = 'Space thresholds must satisfy clear < warning <= critical.';
        }
        if (! ($inodes['clear'] < $inodes['warning'] && $inodes['warning'] <= $inodes['critical'])) {
            $errors['thresholds'][] = 'Inode thresholds must satisfy clear < warning <= critical.';
        }
        if ($stale < $timeout) {
            $errors['stale_after_seconds'][] = 'The stale timeout cannot be shorter than the probe timeout.';
        }

        $duplicate = ExpectedMount::query()
            ->where('workspace_id', $workspace->id)
            ->where('mount_path', $data['mount_path'])
            ->when($data['machine_id'] === null,
                fn ($query) => $query->whereNull('machine_id'),
                fn ($query) => $query->where('machine_id', $data['machine_id']))
            ->when($mount?->exists, fn ($query) => $query->whereKeyNot($mount->id))
            ->exists();
        if ($duplicate) {
            $errors['mount_path'][] = 'This workspace already expects that mount at this scope.';
        }

        if (! $mount?->exists && $workspace->expectedMounts()->count() >= ExpectedMount::MAX_PER_WORKSPACE) {
            $errors['mount_path'][] = 'A workspace can expect at most '.ExpectedMount::MAX_PER_WORKSPACE.' mounts.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'mount_path' => $data['mount_path'],
            'fs_type' => $data['fs_type'],
            'source' => $data['source'],
            'machine_id' => $data['machine_id'],
            'enabled' => $data['enabled'],
            'warning_percent' => $data['warning_percent'] ?? null,
            'critical_percent' => $data['critical_percent'] ?? null,
            'clear_percent' => $data['clear_percent'] ?? null,
            'inode_warning_percent' => $data['inode_warning_percent'] ?? null,
            'inode_critical_percent' => $data['inode_critical_percent'] ?? null,
            'inode_clear_percent' => $data['inode_clear_percent'] ?? null,
            'probe_timeout_seconds' => $data['probe_timeout_seconds'] ?? null,
            'stale_after_seconds' => $data['stale_after_seconds'] ?? null,
        ];
    }

    public static function normalizeMountPath(string $path): string
    {
        $path = trim($path);
        $path = (string) preg_replace('#/+#', '/', $path);
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }

        return $path === '' ? '/' : $path;
    }

    public static function normalizeFsType(string $fsType): string
    {
        return match (strtolower(trim($fsType))) {
            'nfs', 'nfs4' => 'nfs',
            'cifs', 'smb', 'smb3', 'smbfs' => 'cifs',
            default => strtolower(trim($fsType)),
        };
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function normalizeKeys(array $input): array
    {
        $map = [
            'mountPath' => 'mount_path',
            'fsType' => 'fs_type',
            'machineId' => 'machine_id',
            'warningPercent' => 'warning_percent',
            'criticalPercent' => 'critical_percent',
            'clearPercent' => 'clear_percent',
            'inodeWarningPercent' => 'inode_warning_percent',
            'inodeCriticalPercent' => 'inode_critical_percent',
            'inodeClearPercent' => 'inode_clear_percent',
            'timeoutSeconds' => 'probe_timeout_seconds',
            'probeTimeoutSeconds' => 'probe_timeout_seconds',
            'staleAfterSeconds' => 'stale_after_seconds',
        ];

        foreach ($map as $from => $to) {
            if (array_key_exists($from, $input) && ! array_key_exists($to, $input)) {
                $input[$to] = $input[$from];
            }
            unset($input[$from]);
        }

        return $input;
    }
}
