<?php

namespace App\Console\Commands;

use App\Models\Activity;
use App\Models\AuditArchive;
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

            $gzip = function_exists('gzencode');
            if ($gzip) {
                $payload = gzencode($json, 9);
                if ($payload === false) {
                    $this->error('Could not compress the archive.');

                    return self::FAILURE;
                }
                $path .= '.gz';
            } else {
                $payload = $json;
            }

            $storage = Storage::disk($disk);
            if (! $storage->put($path, $payload, ['visibility' => 'private'])) {
                $this->error("The {$disk} disk did not accept {$path}.");

                return self::FAILURE;
            }
            if (! $storage->exists($path)) {
                $this->error("The {$disk} disk reported success but {$path} is missing.");

                return self::FAILURE;
            }
        } catch (Throwable $e) {
            $this->error("Could not write to the {$disk} disk: {$e->getMessage()}");

            return self::FAILURE;
        }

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

        $this->info("Archived {$entries->count()} entries (#{$first}–#{$through}) to {$disk}:{$path}.");

        return self::SUCCESS;
    }
}
