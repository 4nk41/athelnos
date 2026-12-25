<?php

namespace App\Console\Commands;

use App\Models\AccountEvent;
use App\Models\Activity;
use App\Models\AdminAction;
use App\Models\AuditArchive;
use App\Models\ImpersonationSession;
use App\Models\LogEntry;
use App\Models\Machine;
use App\Models\MachineSample;
use App\Models\McpOAuthClient;
use App\Models\McpOAuthCode;
use App\Models\McpToken;
use App\Models\McpToolCall;
use App\Models\ServiceSample;
use App\Models\TrafficRollup;
use App\Models\Workspace;
use App\Models\WorkspaceLogStore;
use App\Support\Logs\LogAdmission;
use App\Support\Logs\LogCounts;
use App\Support\Logs\LogStore;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;

class PruneLogs extends Command
{
    protected $signature = 'logs:prune
        {--force : Delete activity past retention even when no completed archive covers it}';

    protected $description = 'Delete service log lines older than each workspace\'s plan keeps them, archived activity past the plan\'s 90 to 365 days (or any old activity with --force), account events past a year (failed sign-ins past 90 days), staff actions and View as history past two years, machine usage history older than 30 days, service usage readings past a day (thinned to one a minute after an hour), site traffic minutes past two days and hours past 90 days, and spent MCP access';

    public function handle(): int
    {
        $deleted = 0;
        $own = WorkspaceLogStore::query()->where('enabled', true)->pluck('prune', 'workspace_id');

        Workspace::query()->with('machines:id,workspace_id')->chunkById(100, function ($workspaces) use (&$deleted, $own): void {
            foreach ($workspaces as $workspace) {
                $machines = $workspace->machines->modelKeys();
                if ($machines === [] || ($own->has($workspace->id) && ! $own->get($workspace->id))) {
                    continue;
                }

                $cutoff = now()->subDays($workspace->logRetentionDays())->getTimestampMs();
                $connection = LogStore::connection($workspace);
                $external = LogStore::isExternal($workspace);

                try {
                    /** @var array<string, array{rows: int, bytes: int}> $purgedDays */
                    $purgedDays = [];
                    $expiredRows = 0;
                    LogEntry::on($connection)
                        ->whereIn('machine_id', $machines)
                        ->where('logged_at', '<', $cutoff)
                        ->select(['id', 'machine_id', 'service_key', 'service', 'logged_at', 'level', 'stream', 'message'])
                        ->chunkById(1000, function ($chunk) use (&$purgedDays, &$expiredRows): void {
                            foreach ($chunk as $row) {
                                $day = LogAdmission::utcDay((int) $row->logged_at);
                                $purgedDays[$day] ??= ['rows' => 0, 'bytes' => 0];
                                $purgedDays[$day]['rows']++;
                                $purgedDays[$day]['bytes'] += LogAdmission::bytesForRow([
                                    'service_key' => $row->service_key,
                                    'service' => $row->service,
                                    'level' => $row->level,
                                    'stream' => $row->stream,
                                    'message' => $row->message,
                                ]);
                                $expiredRows++;
                            }
                        });

                    $deletedNow = LogEntry::on($connection)
                        ->whereIn('machine_id', $machines)
                        ->where('logged_at', '<', $cutoff)
                        ->delete();
                    $deleted += $deletedNow;
                    if ($deletedNow === $expiredRows && $deletedNow > 0) {
                        foreach ($purgedDays as $day => $totals) {
                            LogAdmission::releasePurged($workspace, $day, $totals['rows'], $totals['bytes']);
                        }
                    }
                    LogCounts::prune(array_values($workspace->machines->map(fn (Machine $machine) => $machine->id)->all()), $cutoff, $connection);
                } catch (QueryException|PDOException $e) {
                    if (! $external) {
                        throw $e;
                    }
                    LogStore::markUnreachable($workspace, $e);
                    $this->warn("Couldn't reach workspace {$workspace->id}'s log database: ".LogStore::reason($e));
                } finally {
                    if ($external) {
                        DB::purge($connection);
                    }
                }
            }
        });

        $this->info("Deleted {$deleted} log lines.");

        $activity = 0;
        $force = (bool) $this->option('force');
        $archived = $force ? [] : $this->archivedActivityRanges();

        if ($force || $archived !== []) {
            Workspace::query()->select(['id', 'plan'])->chunkById(200, function ($workspaces) use (&$activity, $force, $archived): void {
                foreach ($workspaces->groupBy(fn (Workspace $w) => $w->activityRetentionDays()) as $days => $group) {
                    $query = Activity::query()
                        ->whereIn('workspace_id', $group->modelKeys())
                        ->where('created_at', '<', now()->subDays((int) $days));

                    if (! $force) {
                        $query->where(function ($query) use ($archived): void {
                            foreach ($archived as [$from, $through]) {
                                $query->orWhereBetween('id', [$from, $through]);
                            }
                        });
                    }

                    $activity += $query->delete();
                }
            });
        }
        $this->info("Deleted {$activity} activity entries.");

        $account = AccountEvent::prune();
        $this->info("Deleted {$account} account events.");

        $staff = AdminAction::query()->where('created_at', '<', now()->subDays(AdminAction::KEEP_DAYS))->delete();
        $viewAs = ImpersonationSession::prune();
        $this->info("Deleted {$staff} staff actions and {$viewAs} View as sessions and pages.");

        $samples = MachineSample::query()->where('ts', '<', now()->subDays(MachineSample::KEEP_DAYS)->getTimestamp())->delete();
        $this->info("Deleted {$samples} machine usage minutes.");

        $serviceSamples = ServiceSample::prune();
        $this->info("Deleted {$serviceSamples} service usage readings.");

        TrafficRollup::rollUp();
        $traffic = TrafficRollup::prune();
        $this->info("Deleted {$traffic} site traffic minutes and hours.");

        $calls = McpToolCall::query()->where('created_at', '<', now()->subDays(McpToolCall::KEEP_DAYS))->delete();
        McpOAuthCode::query()->where('expires_at', '<', now()->subDay())->delete();
        $ended = now()->subDays(30);
        $tokens = McpToken::query()
            ->where(fn ($q) => $q->where('revoked_at', '<', $ended)
                ->orWhere(fn ($q) => $q->where('kind', 'oauth')->where('refresh_expires_at', '<', $ended)))
            ->delete();
        McpOAuthClient::query()->where('created_at', '<', $ended)->doesntHave('tokens')->doesntHave('codes')->delete();
        $this->info("Deleted {$calls} MCP calls and {$tokens} ended MCP connections.");

        return self::SUCCESS;
    }

    /**
     * Activity IDs that a completed archive actually covers. A record is only
     * trusted when its entry count fills its whole id span, so gaps and
     * ambiguous or incomplete ranges are left alone.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function archivedActivityRanges(): array
    {
        /** @var list<array{0: int, 1: int}> $ranges */
        $ranges = [];

        foreach (AuditArchive::query()->orderBy('from_id')->orderBy('id')->get() as $archive) {
            $from = (int) $archive->from_id;
            $through = (int) $archive->through_id;
            $span = $through - $from + 1;

            if ($from < 1 || $span < 1 || (int) $archive->entries !== $span) {
                continue;
            }

            $last = array_key_last($ranges);
            if ($last !== null && $from <= $ranges[$last][1] + 1) {
                $ranges[$last] = [$ranges[$last][0], max($ranges[$last][1], $through)];

                continue;
            }

            $ranges[] = [$from, $through];
        }

        return $ranges;
    }
}
