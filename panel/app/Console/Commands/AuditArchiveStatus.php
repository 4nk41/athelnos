<?php

namespace App\Console\Commands;

use App\Models\AuditArchive;
use App\Models\Workspace;
use App\Support\Audit\AuditArchiveHealth;
use App\Support\Edition;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

class AuditArchiveStatus extends Command
{
    protected $signature = 'audit:archive-status';

    protected $description = 'Report local audit archive configuration, run health and retention without contacting the archive bucket';

    public function handle(): int
    {
        $disk = trim((string) config('athelnos.audit_archive.disk'));
        $prefix = trim((string) config('athelnos.audit_archive.prefix'), '/');
        $configured = $disk !== '';
        $edition = (string) config('athelnos.edition', 'self-hosted');
        $resolvable = $configured && $this->resolvable($disk);
        $enabled = $configured && $resolvable;

        $health = $configured ? AuditArchiveHealth::read($disk, $prefix) : AuditArchiveHealth::unknown();
        $state = match (true) {
            ! $configured => 'disabled',
            ! $resolvable => 'misconfigured',
            default => $health['state'],
        };
        $run = $health['run'];

        $report = [
            'configured' => $configured,
            'enabled' => $enabled,
            'state' => $state,
            'schedule' => [
                'configured' => Edition::selfHosted() && (bool) config('athelnos.audit_archive.disk'),
                'edition' => $edition,
            ],
            'storage' => [
                'configured' => $configured,
                'resolvable' => $resolvable,
            ],
            'run' => $run,
            'stale' => $run['stale'],
            'last_successful_export' => $configured ? $this->lastSuccessfulExport($disk, $prefix) : null,
            'retention' => $this->retention(),
            'checks' => [
                'bucket' => false,
                'verify_command' => 'audit:verify-archive',
                'note' => 'Status reads local configuration, audit_archives cursor rows and shared run health for configured runs without overrides, including manual CLI runs. It does not contact the archive bucket or check reachability; run audit:verify-archive separately to verify stored objects.',
            ],
        ];

        $this->line((string) json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }

    private function resolvable(string $disk): bool
    {
        try {
            Storage::disk($disk);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array{through_id: int, entries: int, format: string}|null
     */
    private function lastSuccessfulExport(string $disk, string $prefix): ?array
    {
        foreach (AuditArchive::query()->where('disk', $disk)->orderByDesc('id')->cursor() as $archive) {
            $path = (string) $archive->path;
            if ($prefix !== '' && ! str_starts_with($path, $prefix.'/')) {
                continue;
            }

            return [
                'through_id' => (int) $archive->through_id,
                'entries' => (int) $archive->entries,
                'format' => (string) $archive->format,
            ];
        }

        return null;
    }

    /**
     * @return array{archive_after_days: int, local_activity: array{enforced_by: string, policy: string, workspace_count: int, min_days: int|null, max_days: int|null, by_days: array<int, int>, note: string}, archived_objects: array{application_expiry: bool, enforced_by: string, note: string}}
     */
    private function retention(): array
    {
        $byDays = [];
        $count = 0;

        foreach (Workspace::query()->cursor() as $workspace) {
            $days = max(0, (int) $workspace->activityRetentionDays());
            $byDays[$days] = ($byDays[$days] ?? 0) + 1;
            $count++;
        }

        ksort($byDays);
        $keys = array_keys($byDays);

        return [
            'archive_after_days' => max(0, (int) config('athelnos.audit_archive.after_days')),
            'local_activity' => [
                'enforced_by' => 'logs:prune',
                'policy' => 'per_workspace',
                'workspace_count' => $count,
                'min_days' => $keys === [] ? null : min($keys),
                'max_days' => $keys === [] ? null : max($keys),
                'by_days' => $byDays,
                'note' => 'logs:prune deletes local activity per workspace after its own retention limit. audit:archive only copies entries older than archive_after_days and never deletes rows.',
            ],
            'archived_objects' => [
                'application_expiry' => false,
                'enforced_by' => 'storage_provider_lifecycle',
                'note' => 'The panel enforces no expiry on archived objects. Configure storage-provider lifecycle rules on the archive disk or bucket if archived objects should expire.',
            ],
        ];
    }
}
