<?php

namespace App\Console\Commands;

use App\Models\Activity;
use App\Models\AuditArchive;
use App\Support\Audit\AuditArchiveHealth;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Copies activity entries older than a cutoff to an operator's archive disk
 * without deleting them. logs:prune keeps the panel's own retention. The
 * audit_archives cursor makes each entry upload once, even across runs.
 */
class ArchiveActivity extends Command
{
    protected $signature = 'audit:archive
        {--disk= : The filesystems.php disk to write to (default: athelnos.audit_archive.disk)}
        {--prefix= : The key prefix (default: athelnos.audit_archive.prefix)}
        {--days= : Archive entries older than this many days (default: athelnos.audit_archive.after_days)}
        {--limit= : The most entries to upload in one run (default: athelnos.audit_archive.batch)}
        {--dry-run : Show what would be uploaded without writing anything}';

    protected $description = 'Archive activity entries older than a cutoff to an S3-compatible or local disk, once each';

    public function handle(): int
    {
        $disk = trim((string) ($this->option('disk') ?: config('athelnos.audit_archive.disk')));
        $recordHealth = ! $this->hasOverrides() && ! (bool) $this->option('dry-run');
        if ($disk === '') {
            $this->error('No archive disk is configured. Set ATHELNOS_AUDIT_ARCHIVE_DISK (or pass --disk) to a filesystems.php disk.');

            return self::FAILURE;
        }

        $prefix = trim((string) ($this->option('prefix') ?: config('athelnos.audit_archive.prefix')), '/');
        $days = max(0, (int) ($this->option('days') ?? config('athelnos.audit_archive.after_days')));
        $limit = max(1, min(50_000, (int) ($this->option('limit') ?? config('athelnos.audit_archive.batch'))));
        $after = (int) AuditArchive::query()->max('through_id');

        $entries = Activity::query()
            ->where('id', '>', $after)
            ->where('created_at', '<', now()->subDays($days))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        if ($entries->isEmpty()) {
            $this->info("Nothing to archive: no activity after #{$after} is older than {$days} day(s).");
            if ($recordHealth) {
                AuditArchiveHealth::recordSuccess($disk, $prefix, 'empty');
            }

            return self::SUCCESS;
        }

        $first = (int) $entries->first()->id;
        $through = (int) $entries->last()->id;
        $at = now();
        $name = "audit-{$first}-{$through}.jsonl";
        $path = ($prefix === '' ? '' : $prefix.'/').$at->format('Y/m/d').'/'.$name;

        if ($this->option('dry-run')) {
            $this->info("Would archive {$entries->count()} entries (#{$first}–#{$through}) to {$disk}:{$path}.");

            return self::SUCCESS;
        }

        try {
            $json = $entries->map(fn (Activity $entry) => json_encode([
                'id' => $entry->id,
                'workspace_id' => $entry->workspace_id,
                'user_id' => $entry->user_id,
                'impersonation_session_id' => $entry->impersonation_session_id,
                'actor_name' => $entry->actor_name,
                'actor_email' => $entry->actor_email,
                'machine_id' => $entry->machine_id,
                'action' => $entry->action,
                'subject' => $entry->subject,
                'meta' => $entry->meta,
                'source' => $entry->source,
                'ip' => $entry->ip,
                'user_agent' => $entry->user_agent,
                'request_id' => $entry->request_id,
                'created_at' => $entry->created_at->toIso8601String(),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))->implode("\n")."\n";
        } catch (Throwable) {
            return $this->failArchive('Could not encode the archive.', $disk, $prefix, 'encoding_failed', $recordHealth);
        }

        $gzip = function_exists('gzencode');
        if ($gzip) {
            $payload = gzencode($json, 9);
            if ($payload === false) {
                return $this->failArchive('Could not compress the archive.', $disk, $prefix, 'compression_failed', $recordHealth);
            }
            $path .= '.gz';
        } else {
            $payload = $json;
        }

        try {
            $storage = Storage::disk($disk);
            if (! $storage->put($path, $payload, ['visibility' => 'private'])) {
                return $this->failArchive("The {$disk} disk did not accept {$path}.", $disk, $prefix, 'write_failed', $recordHealth);
            }
            if (! $storage->exists($path)) {
                return $this->failArchive("The {$disk} disk reported success but {$path} is missing.", $disk, $prefix, 'readback_failed', $recordHealth);
            }
        } catch (Throwable) {
            return $this->failArchive("Could not write to the {$disk} disk.", $disk, $prefix, 'storage_error', $recordHealth);
        }

        try {
            AuditArchive::query()->create([
                'from_id' => $first,
                'through_id' => $through,
                'disk' => $disk,
                'path' => $path,
                'sha256' => hash('sha256', $payload),
                'format' => 'jsonl-v1',
                'entries' => $entries->count(),
                'bytes' => strlen($payload),
            ]);
        } catch (Throwable) {
            return $this->failArchive("Could not record the archived range on the {$disk} disk.", $disk, $prefix, 'cursor_failed', $recordHealth);
        }

        if ($recordHealth) {
            AuditArchiveHealth::recordSuccess($disk, $prefix, 'export');
        }

        $this->info("Archived {$entries->count()} entries (#{$first}–#{$through}) to {$disk}:{$path}.");

        return self::SUCCESS;
    }

    private function hasOverrides(): bool
    {
        foreach (['disk', 'prefix', 'days', 'limit'] as $option) {
            if ($this->option($option) !== null) {
                return true;
            }
        }

        return false;
    }

    private function failArchive(string $message, string $disk, string $prefix, string $reason, bool $recordHealth): int
    {
        $this->error($message);
        if ($recordHealth) {
            AuditArchiveHealth::recordFailure($disk, $prefix, $reason);
        }

        return self::FAILURE;
    }
}
