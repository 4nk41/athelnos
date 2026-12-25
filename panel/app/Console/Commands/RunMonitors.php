<?php

namespace App\Console\Commands;

use App\Models\MonitorCheck;
use App\Support\Monitors\MonitorRunner;
use App\Support\Monitors\MonitorSchedulerHealth;
use Illuminate\Console\Command;
use Throwable;

class RunMonitors extends Command
{
    protected $signature = 'monitors:run
        {--scheduled : Run due checks in the scheduler lane and record run health}
        {--prune : Also delete checks older than a week}';

    protected $description = 'Check every uptime monitor that is due';

    public function handle(MonitorRunner $runner): int
    {
        $scheduled = (bool) $this->option('scheduled');

        if ($scheduled) {
            MonitorSchedulerHealth::recordStarted();
        }

        try {
            $checked = $scheduled ? $runner->runDueScheduled() : $runner->runDue();

            if ($scheduled) {
                MonitorSchedulerHealth::recordSuccess();
            }
        } catch (Throwable $e) {
            if ($scheduled) {
                MonitorSchedulerHealth::recordFailure();
            }

            throw $e;
        }

        $this->info("Checked {$checked} ".($checked === 1 ? 'monitor' : 'monitors').'.');

        if ($this->option('prune')) {
            $deleted = MonitorCheck::query()->where('checked_at', '<', now()->subDays(MonitorCheck::KEEP_DAYS))->delete();
            $this->info("Deleted {$deleted} old checks.");
        }

        return self::SUCCESS;
    }
}
