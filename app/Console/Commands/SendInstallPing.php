<?php

namespace App\Console\Commands;

use App\Support\Edition;
use App\Support\InstallPing;
use Illuminate\Console\Command;

class SendInstallPing extends Command
{
    protected $signature = 'install:ping {--show : Print exactly what would be sent, without sending it}';

    protected $description = 'Send the anonymous install ping now, or show what it sends';

    public function handle(): int
    {
        if ($this->option('show')) {
            $this->line(InstallPing::enabled()
                ? 'Would send to '.InstallPing::url().', as JSON:'
                : 'The install ping is off; nothing would be sent. Payload (local only):');
            $this->line((string) json_encode(InstallPing::payload(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $this->line(match (true) {
                ! Edition::selfHosted() => 'Only self-hosted installs send it, so this one never does.',
                ! InstallPing::enabled() => 'It\'s off (set ATHELNOS_TELEMETRY=true and ATHELNOS_TELEMETRY_URL to opt in).',
                default => 'No schedule is registered; run install:ping manually. Turn it off with ATHELNOS_TELEMETRY=false.',
            });

            return self::SUCCESS;
        }

        if (! InstallPing::enabled()) {
            $this->info(Edition::selfHosted()
                ? 'The install ping is off (set ATHELNOS_TELEMETRY=true and ATHELNOS_TELEMETRY_URL to opt in), so nothing was sent.'
                : 'Only self-hosted installs send the install ping, so nothing was sent.');

            return self::SUCCESS;
        }

        $error = InstallPing::send();
        if ($error !== null) {
            $this->warn($error);
        } else {
            $this->info('Sent.');
        }

        return self::SUCCESS;
    }
}
